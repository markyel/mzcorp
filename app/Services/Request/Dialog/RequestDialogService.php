<?php

namespace App\Services\Request\Dialog;

use App\Models\EmailMessage;
use App\Models\Request;
use App\Models\RequestDialog;
use App\Models\RequestDialogStep;
use App\Prompts\Request\DialogStepPrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\Request\Picture\RequestPictureBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Пошаговый разбор переписки заявки «как человек»: каждое письмо — по порядку и только с тем, что было известно к его
 * моменту. Шаг 0 — суть письма (LetterEssenceService), затем решающая модель (DialogStepPrompt) видит состояние
 * (позиции, документы, открытые цели обеих сторон) и суть; правила кода (DialogState) доделывают то, что она путает.
 * Состояние хранится после каждого письма (request_dialogs), каждое письмо — шагом (request_dialog_steps).
 *
 * Работает в тени рядом с картиной заявки (решение владельца продукта 03.12.2026): на «Мой план» не влияет, «чей ход»
 * сверяется с картиной (RequestDialogCompare, requests:dialog-compare) — наблюдаем расхождения и добиваем.
 */
class RequestDialogService
{
    public function __construct(
        private readonly RequestPictureBuilder $builder,
        private readonly LetterEssenceService $essence,
        private readonly OpenAIChatService $chat,
    ) {
    }

    /** Заявка в охвате: разбор включён, создана не раньше services.request_dialog.since, не объединена в другую. */
    public static function covers(Request $r): bool
    {
        return (bool) config('services.request_dialog.enabled', false)
            && ! $r->merged_into_id
            && $r->created_at !== null
            && $r->created_at->gte(Carbon::parse((string) config('services.request_dialog.since', '2026-11-09')));
    }

    /**
     * Письма заявки по порядку — те же, что видит картина (RequestPictureBuilder), без автописем и писем связанных
     * заявок; с адресатами для сторон. Наше письмо на адрес, с которого писал клиент или его коллеги, — клиенту.
     *
     * @return list<array{key: string, email_id: ?int, at: string, who: string, from: string, to: list<string>, to_all: list<string>, text: string}>
     */
    public function letters(Request $r): array
    {
        $out = [];
        foreach ((array) ($this->builder->build($r)['letters'] ?? []) as $l) {
            if (($l['who'] ?? '') === 'auto' || ($l['request'] ?? null) !== null) {
                continue;
            }
            $emailId = is_int($l['id']) ? $l['id'] : null;
            $toAll = [];
            if ($emailId !== null && ($m = EmailMessage::query()->find($emailId, ['id', 'to_recipients', 'cc_recipients'])) !== null) {
                $toAll = collect(array_merge((array) $m->to_recipients, (array) $m->cc_recipients))->pluck('email')
                    ->map(fn ($e) => mb_strtolower(trim((string) $e)))->filter()->values()->all();
            }
            $out[] = ['key' => (string) $l['id'], 'email_id' => $emailId, 'at' => (string) $l['at'], 'who' => (string) $l['who'],
                'from' => mb_strtolower((string) $l['from']), 'to' => array_values((array) $l['to']), 'to_all' => $toAll, 'text' => (string) ($l['snippet'] ?? '')];
        }
        $clientMails = [];
        foreach ($out as $l) {
            if (in_array($l['who'], ['client', 'other'], true)) {
                $clientMails[$l['from']] = true;
            }
        }
        foreach ($out as &$l) {
            if ($l['who'] === 'we_supplier' && array_filter($l['to_all'] ?: $l['to'], fn ($x) => isset($clientMails[$x]))) {
                $l['who'] = 'we_client';
            }
        }
        unset($l);

        return $out;
    }

    /**
     * Разобрать новые письма по порядку, не больше $limit за раз. Письмо появилось раньше уже разобранных (позже
     * привязано к заявке) или сменилась версия правил — разбор с первого письма.
     *
     * @return array{done: int, left: int, error: ?string}
     */
    public function advance(Request $r, int $limit, bool $reset = false): array
    {
        $row = RequestDialog::query()->firstOrNew(['request_id' => $r->id]);
        $letters = $this->letters($r);
        $keys = array_column($letters, 'key');
        $done = (array) ($row->letter_keys ?? []);
        // Сигналы (s:…) разбор заново не запускают: сверяем порядок только писем.
        $lettersDone = array_values(array_filter($done, fn ($k) => ! str_starts_with((string) $k, 's:')));
        if ($reset || (int) $row->version !== DialogState::VERSION || array_slice($keys, 0, count($lettersDone)) !== $lettersDone) {
            if ($done !== [] && ! $reset) {
                Log::info('RequestDialog: restart from the first letter', ['request_id' => $r->id, 'version' => $row->version]);
            }
            RequestDialogStep::query()->where('request_id', $r->id)->delete();
            $row->fill(['version' => DialogState::VERSION, 'state' => null, 'letter_keys' => [], 'letters_done' => 0]);
            $done = [];
        }
        $state = DialogState::fromArray($row->state);
        $count = 0;
        $error = null;
        foreach ($this->pending($r, $letters, $done) as $l) {
            $no = count($done);
            // Сигнал системы — правилами, без модели, в лимит писем не входит.
            if (isset($l['signal'])) {
                $s = $l['signal'];
                $res = $state->applySignal($no, (string) $s->kind, (array) $s->payload, $s->request_item_id ? (int) $s->request_item_id : null, $s->user_id !== null);
                RequestDialogStep::query()->updateOrCreate(['request_id' => $r->id, 'letter_key' => $l['key']], [
                    'letter_no' => $no, 'who' => 'signal', 'sent_at' => $s->at, 'essence' => null,
                    'answer' => ['kind' => $s->kind, 'payload' => $s->payload, 'request_item_id' => $s->request_item_id, 'user_id' => $s->user_id],
                    'events' => $res['events'], 'changes' => $res['log'], 'owed_after' => $state->owed(),
                ]);
                $done[] = $l['key'];
                $row->fill(['state' => $state->toArray(), 'letter_keys' => $done, 'advanced_at' => now()])->save();

                continue;
            }
            if ($count >= $limit) {
                break;
            }
            try {
                $step = $this->step($r, $state, $no, $l);
            } catch (\Throwable $e) {
                $step = null;
                $error = mb_substr($e->getMessage(), 0, 500);
                Log::warning('RequestDialog: letter failed', ['request_id' => $r->id, 'letter' => $l['key'], 'error' => $error]);
            }
            if ($step === null) {
                $error ??= 'решающая модель не ответила';
                $row->fill(['last_error' => $error, 'failed_at' => now()])->save();

                break;
            }
            RequestDialogStep::query()->updateOrCreate(['request_id' => $r->id, 'letter_key' => $l['key']], $step + [
                'letter_no' => $no, 'who' => $l['who'], 'sent_at' => $l['at'] ? Carbon::parse($l['at']) : null, 'owed_after' => $state->owed(),
            ]);
            $done[] = $l['key'];
            $lettersDone[] = $l['key'];
            $row->fill(['state' => $state->toArray(), 'letter_keys' => $done, 'letters_done' => count($lettersDone), 'last_error' => null, 'failed_at' => null, 'advanced_at' => now()])->save();
            $count++;
        }

        return ['done' => $count, 'left' => max(0, count($letters) - count($lettersDone)), 'error' => $error];
    }

    /**
     * Ещё не разобранное — письма и сигналы заявки одной лентой по времени (письма — в своём порядке). Сигналы пишутся с
     * 09.12.2026: всё, что было до, тень видела только по письмам.
     *
     * @return list<array>
     */
    private function pending(Request $r, array $letters, array $done): array
    {
        $seen = array_flip($done);
        $out = [];
        foreach ($letters as $i => $l) {
            if (! isset($seen[$l['key']])) {
                $out[] = $l + ['sort' => [(string) $l['at'], 0, $i]];
            }
        }
        foreach (\App\Models\RequestSignal::query()->where('request_id', $r->id)->orderBy('at')->orderBy('id')->get() as $s) {
            $key = 's:'.$s->id;
            if (! isset($seen[$key])) {
                // Время писем — до минуты (RequestPictureBuilder::at); в ту же минуту сначала письмо, потом сигналы его разбора.
                $at = (string) RequestPictureBuilder::at($s->at);
                $out[] = ['key' => $key, 'at' => $at, 'signal' => $s, 'sort' => [$at, 1, (int) $s->id]];
            }
        }
        usort($out, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        return $out;
    }

    /** Одно письмо: суть → решающая модель → правила кода. null — модель не ответила (письмо разберём в следующий раз). */
    private function step(Request $r, DialogState $state, int $no, array $l): ?array
    {
        $sender = DialogState::sender($l['who']);
        $party = DialogState::party($l['who'], $l['from'], array_values(array_filter($l['to_all'] ?: $l['to'], fn ($x) => ! RequestPictureBuilder::isOurs($x))));
        // Поставщик пишет своему заводу, а мы только в копии, — его внутренняя переписка: в модель не идёт.
        if ($l['who'] === 'supplier' && $l['to_all'] !== [] && ! array_filter($l['to_all'], fn ($x) => RequestPictureBuilder::isOurs($x))) {
            $res = $state->internal($no, $l['who'], $sender, $party);

            return ['essence' => null, 'answer' => null, 'events' => $res['events'], 'changes' => $res['log']];
        }
        $essence = $this->essence->essence($l, $state->essenceContext($sender, $party));
        $state->addDocs($essence['docs']);
        $letter = DialogState::letterText($essence);
        $user = $state->prompt((string) $r->internal_code, $no, (string) $l['at'], $l['who'], $l['from'], $sender, $party, $letter);
        $answer = $this->decide($user);
        if ($answer === null) {
            return null;
        }
        $res = $state->apply($no, $l['who'], $sender, $party, $essence, $letter, $answer);

        return ['essence' => array_diff_key($essence, ['raw' => true]), 'answer' => $answer, 'events' => $res['events'], 'changes' => $res['log']];
    }

    private function decide(string $user): ?array
    {
        for ($t = 0; $t < 3; $t++) {
            try {
                $res = $this->chat->chat([['role' => 'system', 'content' => DialogStepPrompt::system()], ['role' => 'user', 'content' => $user]],
                    (string) config('services.request_dialog.model', 'gpt-4o-mini'), ['response_format' => ['type' => 'json_object'], 'temperature' => 0, 'max_tokens' => 2500]);
                $a = json_decode((string) ($res['content'] ?? ''), true);
                if (is_array($a)) {
                    return $a;
                }
            } catch (\Throwable $e) {
                Log::warning('RequestDialog: model failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        return null;
    }
}
