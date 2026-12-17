<?php

namespace App\Services\Request\Picture;

use App\Enums\RequestStatus;
use App\Enums\StepOutcome;
use App\Enums\StepVerb;
use App\Models\Request;
use App\Models\RequestPicture;
use App\Models\RequestSignal;
use App\Models\RequestStepOutcome;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Request\Dialog\ShadowRealityCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Журнал советов «следующий шаг»: записываем каждый новый совет и смотрим, что менеджер сделал на самом деле (план v4,
 * этап 2.2). Кнопкой «Шаг неверный» за 17 дней не воспользовались ни разу, поэтому главный сигнал — действия.
 *
 * Исход: сделал рекомендованное / сделал другое / ничего за срок / шаг снят событием (клиент, поставщик, система успели
 * раньше). «Ждать…» верно, если первым сдвинулся не менеджер. Это сигнал, не приговор: вердикт выносит куратор.
 */
class StepOutcomeService
{
    /** Чем действие менеджера может быть. Слова — для куратора. */
    public const TYPES = [
        'letter' => 'написал клиенту', 'remind' => 'напомнил клиенту', 'kp' => 'отправил КП', 'onec' => 'завёл КП в 1С', 'invoice' => 'выставил счёт',
        'supplier_letter' => 'написал поставщику', 'rfq' => 'запросил цены', 'choose' => 'выбрал поставщика', 'match' => 'подобрал карточку',
        'items' => 'поправил позиции', 'ball_client' => 'отметил «ход за клиентом»', 'close' => 'закрыл заявку',
        'client' => 'клиент написал', 'payment' => 'клиент оплатил', 'supplier' => 'поставщик ответил', 'auto_close' => 'закрыла система',
    ];

    /** Какими действиями выполняется шаг. «Ждать» — не здесь: там верно, когда менеджер ничего не делал. */
    private const EXPECTED = [
        'reply' => ['letter', 'remind', 'kp', 'invoice'],
        'invoice' => ['invoice'],
        'fix_document' => ['kp', 'invoice', 'onec'],
        // Проверил позиции и пошёл дальше: отдельного следа у проверки может не быть.
        'check_items' => ['items', 'match', 'onec', 'kp', 'rfq', 'invoice', 'letter', 'close'],
        'quote' => ['kp', 'onec'],
        'choose_supplier' => ['choose', 'kp', 'onec'],
        'ask_price' => ['rfq', 'supplier_letter'],
        'ask_more' => ['rfq', 'supplier_letter'],
        'identify' => ['match', 'items', 'letter', 'rfq'],
        'ask_client' => ['letter', 'remind', 'ball_client'],
        'promise' => ['letter', 'kp', 'invoice'],
        'reply_supplier' => ['supplier_letter', 'rfq'],
        'remind_quote' => ['remind', 'letter'],
        'remind_clarification' => ['remind', 'letter'],
        'remind_payment' => ['remind', 'letter'],
        'remind_supplier' => ['supplier_letter', 'rfq'],
        'close_paid' => ['close'], 'close_refused' => ['close'], 'close_no_offer' => ['close', 'letter'], 'close_silent' => ['close'], 'close_not_request' => ['close'],
    ];

    /** Действия, которые ожиданию не противоречат: напомнить, отметить «ход за клиентом», поправить позиции. */
    private const WAIT_OK = ['remind', 'ball_client', 'items', 'match', 'onec', 'choose'];

    public function __construct(private readonly RussianWorkingDayService $calendar) {}

    /** Шаг заявки сменился: прежний совет закрываем, новый записываем. Сбой журнала не мешает пересчёту шага. */
    public function record(Request $request, ?array $step, ?string $key): void
    {
        try {
            RequestStepOutcome::query()->where('request_id', $request->id)->whereNull('superseded_at')
                ->update(['superseded_at' => now(), 'next_verb' => $step['verb'] ?? RequestStepOutcome::CLOSED, 'updated_at' => now()]);
            $verb = StepVerb::fromLive($step['verb'] ?? null);
            if ($step === null || $key === null || $verb === null) {
                return; // закрыта либо шага нет в таблице («Ничего не делать», отгрузка) — следить не за чем
            }
            RequestStepOutcome::query()->create([
                'request_id' => $request->id, 'manager_id' => $request->assigned_user_id, 'step_key' => $key, 'verb' => (string) $step['verb'],
                'step_verb' => $verb, 'acts' => (bool) ($step['acts'] ?? false), 'basis' => mb_substr((string) ($step['basis'] ?? ''), 0, 1000), 'recommended_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('StepOutcome: not recorded', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
    }

    /** До какого срока ждём действия менеджера. */
    public function due(Carbon $at): Carbon
    {
        return Carbon::parse($this->calendar->addBusinessDays($at, max(1, (int) config('services.request_picture.outcome_days', 2))))->setTimeFrom($at);
    }

    /**
     * Подвести итоги по советам, у которых он уже ясен.
     *
     * @return Collection<int, RequestStepOutcome>  подведённые
     */
    public function resolve(bool $save = true): Collection
    {
        $done = collect();
        RequestStepOutcome::query()->whereNull('outcome')
            ->where(fn ($q) => $q->whereNotNull('superseded_at')->orWhere(fn ($x) => $x->where('acts', true)->where('recommended_at', '<', now()->subDay())))
            ->orderBy('id')->chunkById(200, function ($rows) use (&$done, $save) {
                foreach ($rows as $o) {
                    $due = $this->due($o->recommended_at);
                    if ($o->superseded_at === null && $due->isFuture()) {
                        continue;
                    }
                    $until = $o->superseded_at ?? $due;
                    [$outcome, $event] = self::decide($o->step_verb, $this->events($o->request_id, $o->recommended_at, $until), $o->superseded_at !== null, $due->isPast() && $until->gte($due));
                    $o->fill(['outcome' => $outcome, 'actual' => $event, 'resolved_at' => now()]);
                    $save && $o->save();
                    $done->push($o);
                }
            });

        return $done;
    }

    /**
     * Исход совета по событиям окна (по времени).
     *
     * @param  list<array{at: string, by: string, type: string, text?: string}>  $events  by: manager / client / supplier / system
     * @return array{0: StepOutcome, 1: ?array}  исход и событие, по которому он решён
     */
    public static function decide(StepVerb $verb, array $events, bool $superseded, bool $overdue): array
    {
        usort($events, fn ($a, $b) => strcmp($a['at'], $b['at']));
        $manager = array_values(array_filter($events, fn ($e) => $e['by'] === 'manager'));
        $others = array_values(array_filter($events, fn ($e) => $e['by'] !== 'manager'));

        if (in_array($verb, [StepVerb::WaitClient, StepVerb::WaitSupplier], true)) {
            $ok = $verb === StepVerb::WaitSupplier ? array_merge(self::WAIT_OK, ['letter', 'supplier_letter', 'rfq']) : array_merge(self::WAIT_OK, ['supplier_letter']);
            $acted = array_values(array_filter($manager, fn ($e) => ! in_array($e['type'], $ok, true)))[0] ?? null;
            // Ход той стороны, которую ждали (цена поставщика — не ответ клиента), или закрыла система.
            $side = $verb === StepVerb::WaitSupplier ? 'supplier' : 'client';
            $moved = array_values(array_filter($others, fn ($e) => in_array($e['by'], [$side, 'system'], true)))[0] ?? null;
            if ($acted !== null && ($moved === null || strcmp($acted['at'], $moved['at']) < 0)) {
                return [StepOutcome::Other, $acted];
            }

            return $moved !== null ? [StepOutcome::Done, $moved] : [StepOutcome::Dropped, $others[0] ?? null];
        }

        $expected = self::EXPECTED[$verb->value] ?? [];
        foreach ($manager as $e) {
            if (in_array($e['type'], $expected, true)) {
                return [StepOutcome::Done, $e];
            }
        }
        $first = $manager[0] ?? null;
        $before = $others[0] ?? null;
        if ($first !== null && ! ($superseded && $before !== null && strcmp($before['at'], $first['at']) < 0)) {
            return [StepOutcome::Other, $first];
        }
        if ($superseded && ! $overdue) {
            return [StepOutcome::Dropped, $before];
        }

        return [StepOutcome::Nothing, $first ?? $before];
    }

    /**
     * Что происходило по заявке в окне: письма и сообщения (из картины), документы, действия с позициями, запросы цен,
     * закрытие. Только действия людей и сторон; автописьма и разбор системой — не действие менеджера.
     *
     * @return list<array{at: string, by: string, type: string, text: string}>
     */
    public function events(int $requestId, Carbon $from, Carbon $until): array
    {
        $out = [];
        $letters = (array) ((RequestPicture::query()->where('request_id', $requestId)->first(['picture'])?->picture ?? [])['letters'] ?? []);
        // Письмо той же минуты — то, из-за которого шаг и появился (отправил КП → «Ждать клиента»), а не действие после него.
        $a = RequestPictureBuilder::at($from);
        $b = RequestPictureBuilder::at($until);
        $letters = array_values(array_filter($letters, fn ($l) => ($l['request'] ?? null) === null && strcmp((string) ($l['at'] ?? ''), (string) $a) > 0 && strcmp((string) ($l['at'] ?? ''), (string) $b) <= 0));
        $docs = DB::table('outbound_quotes')->whereIn('email_message_id', array_values(array_filter(array_column($letters, 'id'), 'is_int')))->pluck('document_type', 'email_message_id');
        foreach ($letters as $l) {
            $e = self::letterEvent($l, isset($docs[$l['id']]) ? (string) $docs[$l['id']] : null);
            if ($e !== null) {
                $out[] = $e;
            }
        }
        foreach (RequestSignal::query()->where('request_id', $requestId)->where('at', '>', $from->copy()->endOfMinute())->where('at', '<=', $until)->orderBy('at')->get() as $s) {
            $e = self::signalEvent($s->kind, (string) $s->at, $s->user_id !== null, (array) $s->payload);
            if ($e !== null) {
                $out[] = $e;
            }
        }
        usort($out, fn ($x, $y) => strcmp($x['at'], $y['at']));

        return $out;
    }

    /** @param  array<string, mixed>  $l  письмо картины */
    public static function letterEvent(array $l, ?string $documentType): ?array
    {
        $text = mb_substr(trim((string) ($l['snippet'] ?? '')), 0, 160);
        $base = fn (string $by, string $type) => ['at' => (string) $l['at'], 'by' => $by, 'type' => $type, 'text' => $text];

        return match ($l['who'] ?? '') {
            'client', 'other' => $base('client', 'client'),
            'supplier' => $base('supplier', 'supplier'),
            'we_supplier' => $base('manager', 'supplier_letter'),
            'we_client' => match (true) {
                str_ends_with((string) ($l['snippet'] ?? ''), '[notify]') => null, // уведомление бота — не менеджер
                $documentType !== null => $base('manager', str_contains($documentType, 'invoice') ? 'invoice' : 'kp'),
                preg_match(ShadowRealityCheck::OUR_PING, $text) === 1 => $base('manager', 'remind'),
                default => $base('manager', 'letter'),
            },
            default => null,
        };
    }

    /** @param  array<string, mixed>  $payload */
    public static function signalEvent(string $kind, string $at, bool $byUser, array $payload): ?array
    {
        $e = fn (string $by, string $type, string $text = '') => ['at' => mb_substr($at, 0, 16), 'by' => $by, 'type' => $type, 'text' => $text];
        $name = mb_substr((string) ($payload['name'] ?? ''), 0, 80);

        return match ($kind) {
            RequestSignal::QP_OFFER => $e('supplier', 'supplier', 'цена от '.($payload['supplier'] ?? 'поставщика')),
            RequestSignal::PAYMENT => $e('client', 'payment'),
            // Счёт и номер 1С приходят из 1С — их завёл человек, кто бы ни числился автором записи.
            RequestSignal::INVOICE => in_array($payload['event'] ?? '', ['invoice_moved_out', 'invoice_shared'], true) ? null : $e('manager', 'invoice', (string) ($payload['invoice'] ?? '')),
            RequestSignal::ONEC_NUMBER => ($payload['event'] ?? '') === 'onec_number_cleared' ? null : $e('manager', 'onec'),
            RequestSignal::QUOTE => $e('manager', 'kp'),
            RequestSignal::QP_RFQ => $e('manager', 'rfq', 'поставщиков: '.(int) ($payload['suppliers'] ?? 0)),
            RequestSignal::SUPPLIER_CHOSEN => $e('manager', 'choose', (string) ($payload['supplier'] ?? '')),
            RequestSignal::BALL_CLIENT => $e('manager', 'ball_client'),
            RequestSignal::STATUS => in_array($payload['to'] ?? '', [RequestStatus::ClosedLost->value, RequestStatus::ClosedWon->value], true)
                ? ($byUser ? $e('manager', 'close', (string) ($payload['reason'] ?? '')) : $e('system', 'auto_close', (string) ($payload['comment'] ?? ''))) : null,
            RequestSignal::ITEM_MATCHED => $byUser ? $e('manager', 'match', $name) : null,
            RequestSignal::ITEM_ADDED, RequestSignal::ITEM_UNMATCHED, RequestSignal::ITEM_RENAMED, RequestSignal::ITEM_QTY, RequestSignal::ITEM_REMOVED,
            RequestSignal::ITEM_RESTORED, RequestSignal::ITEM_DELETED, RequestSignal::ITEMS_REVIEWED, RequestSignal::STRUCTURE => $byUser ? $e('manager', 'items', $name) : null,
            default => null,
        };
    }
}
