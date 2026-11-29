<?php

namespace App\Services\Request\Picture;

use App\Prompts\Request\PictureDialogPrompt;
use App\Services\AI\OpenAIChatService;
use Illuminate\Support\Facades\Log;

/**
 * Слой ИИ картины заявки: то, что есть только в тексте писем, — суть писем, вопросы и просьбы сторон с ответами,
 * утверждения («оплатили», «отказались», «отклонили предложение»), цепочки «поставщик спросил → клиент ответил →
 * передали ли поставщику». Модель зовётся только когда изменился набор писем (отпечаток); иначе — прошлый разбор.
 *
 * apply() превращает разбор в долги и расхождения картины по правилам (стороны и глагол задают правила, не модель).
 * Разбор старее писем (новое письмо пришло, разбор ещё в очереди) применяется с пометкой stale, а письма после
 * него покрывает общее правило «последнее слово за клиентом».
 */
class RequestPictureDialog
{
    /** Свежие письма идут текстом, более старые с готовой сутью — сутью: длинная переписка не раздувает запрос. */
    private const RAW_TAIL = 12;

    private const WHO = ['client' => 'клиент', 'we_client' => 'мы → клиенту', 'we_supplier' => 'мы → поставщику', 'supplier' => 'поставщик', 'other' => 'другой адрес'];

    public function __construct(private readonly OpenAIChatService $chat)
    {
    }

    /** Письма людей (без автописем) — то, что разбирает модель. */
    public static function humanLetters(array $picture): array
    {
        return array_values(array_filter($picture['letters'] ?? [], fn ($l) => $l['who'] !== 'auto'));
    }

    public static function fingerprint(array $picture): string
    {
        return sha1(implode(',', array_map(fn ($l) => $l['id'].'×'.$l['copies'], self::humanLetters($picture))));
    }

    /** Разбор переписки моделью; null — писем нет или модель не ответила (картина живёт без слоя ИИ). */
    public function analyze(array $picture, ?array $previous = null): ?array
    {
        $letters = self::humanLetters($picture);
        if ($letters === []) {
            return null;
        }
        $known = (array) ($previous['gists'] ?? []);
        $listing = [];
        foreach ($letters as $i => $l) {
            $useGist = isset($known[(string) $l['id']]) && $i < count($letters) - self::RAW_TAIL;
            $party = self::WHO[$l['who']] ?? $l['who'];
            $addr = in_array($l['who'], ['supplier', 'other'], true) ? ' ('.$l['from'].')' : ($l['who'] === 'we_supplier' ? ' ('.implode(', ', $l['to']).')' : '');
            $listing[] = ['i' => $i, 'line' => '#'.$i.' '.RequestPictureBuilder::human($l['at']).($l['request'] ? ' [заявка '.$l['request'].']' : '')
                .($l['channel'] !== 'почта' ? ' ['.$l['channel'].']' : '').' · '.$party.$addr.': '
                .($useGist ? 'суть: '.$known[(string) $l['id']] : ($l['snippet'] !== '' ? $l['snippet'] : '(без текста)'))
                .($l['files'] ? ' [вложено '.count($l['files']).': '.mb_substr(implode(', ', $l['files']), 0, 120).']' : '')];
        }
        try {
            $res = $this->chat->chat([
                ['role' => 'system', 'content' => PictureDialogPrompt::system()],
                ['role' => 'user', 'content' => PictureDialogPrompt::user((string) $picture['request']['code'], $listing)],
            ], 'gpt-4o-mini', ['response_format' => ['type' => 'json_object'], 'temperature' => 0, 'max_tokens' => 6000]);
            $a = json_decode((string) ($res['content'] ?? ''), true);
        } catch (\Throwable $e) {
            Log::warning('RequestPictureDialog: model failed', ['request_id' => $picture['request']['id'] ?? null, 'error' => $e->getMessage()]);

            return null;
        }
        if (! is_array($a)) {
            Log::warning('RequestPictureDialog: not JSON', ['request_id' => $picture['request']['id'] ?? null]);

            return null;
        }

        $id = fn ($i) => is_numeric($i) && isset($letters[(int) $i]) ? $letters[(int) $i]['id'] : null;
        $at = fn ($i) => is_numeric($i) && isset($letters[(int) $i]) ? $letters[(int) $i]['at'] : null;
        $later = fn ($i, $j) => is_numeric($i) && is_numeric($j) && (int) $j > (int) $i ? $j : null; // ответ — только позже вопроса
        $party = fn ($v) => in_array($v, ['клиент', 'мы', 'поставщик'], true) ? $v : null;
        $gists = $known;
        foreach ((array) ($a['gists'] ?? []) as $g) {
            if ($id($g['i'] ?? null) !== null && trim((string) ($g['gist'] ?? '')) !== '') {
                $gists[(string) $id($g['i'])] = mb_substr(trim((string) $g['gist']), 0, 300);
            }
        }
        $questions = [];
        foreach ((array) ($a['questions'] ?? []) as $q) {
            if ($id($q['i'] ?? null) === null || $party($q['from'] ?? null) === null || $party($q['to'] ?? null) === null || trim((string) ($q['q'] ?? '')) === '') {
                continue;
            }
            $ans = $later($q['i'], $q['answer_i'] ?? null);
            $questions[] = ['letter_id' => $id($q['i']), 'at' => $at($q['i']), 'from' => $q['from'], 'to' => $q['to'], 'q' => mb_substr((string) $q['q'], 0, 200),
                'answer_letter_id' => $id($ans), 'answered_at' => $at($ans), 'answer' => $ans !== null ? mb_substr((string) ($q['answer'] ?? ''), 0, 200) : null];
        }
        $claims = [];
        foreach ((array) ($a['claims'] ?? []) as $c) {
            if ($id($c['i'] ?? null) !== null && in_array($c['who'] ?? null, ['клиент', 'поставщик'], true)) {
                $claims[] = ['letter_id' => $id($c['i']), 'at' => $at($c['i']), 'who' => $c['who'], 'kind' => (string) ($c['kind'] ?? 'другое'), 'text' => mb_substr((string) ($c['text'] ?? ''), 0, 200)];
            }
        }
        $chains = [];
        foreach ((array) ($a['chains'] ?? []) as $c) {
            $q = $c['supplier_q_i'] ?? null;
            if ($id($q) === null) {
                continue;
            }
            $asked = $later($q, $c['asked_client_i'] ?? null);
            $answered = $later($asked, $c['client_answer_i'] ?? null);
            $passed = $later($answered, $c['passed_back_i'] ?? null);
            $chains[] = ['letter_id' => $id($q), 'at' => $at($q), 'q' => mb_substr((string) ($c['q'] ?? ''), 0, 200),
                'asked_client_at' => $at($asked), 'client_answered_at' => $at($answered), 'passed_back_at' => $at($passed)];
        }

        return [
            'fingerprint' => self::fingerprint($picture),
            'letter_ids' => array_map(fn ($l) => $l['id'], $letters),
            'analyzed_until' => end($letters)['at'],
            'at' => RequestPictureBuilder::at(now()),
            'gists' => $gists,
            'questions' => $questions,
            'claims' => $claims,
            'chains' => $chains,
        ];
    }

    /** Разбор → долги, расхождения, суть писем в хронике. */
    public static function apply(array $picture, ?array $dialog): array
    {
        if ($dialog === null) {
            return $picture;
        }
        $stale = $dialog['fingerprint'] !== self::fingerprint($picture);
        $picture['dialog'] = $dialog + ['stale' => $stale];
        $analyzed = array_map('strval', (array) $dialog['letter_ids']);

        foreach ($picture['chronicle'] as &$c) {
            $gist = $c['kind'] === 'letter' && isset($c['head']) ? ($dialog['gists'][(string) $c['letter_id']] ?? null) : null;
            if ($gist !== null) {
                $c['text'] = $c['head'].': '.$gist.($c['tail'] ?? '');
            }
        }
        unset($c);

        $open = $picture['owed'] !== [] || ! in_array($picture['request']['status'] ?? null, ['closed_won', 'closed_lost'], true);
        if (! $open) {
            return $picture;
        }
        $owed = $picture['owed'];
        // Ответ клиенту: разобранные письма клиента решает модель (вопрос или «спасибо»); общее правило «последнее
        // слово за клиентом» остаётся только для писем, пришедших после разбора.
        $lastClient = collect($picture['letters'])->last(fn ($l) => $l['who'] === 'client' && $l['request'] === null);
        if ($lastClient !== null && in_array((string) $lastClient['id'], $analyzed, true)) {
            $owed = array_values(array_filter($owed, fn ($o) => $o['key'] !== 'reply:client'));
        }
        $add = function (string $key, string $who, string $to, string $what, ?string $since, ?string $detail = null) use (&$owed) {
            $owed[] = ['key' => $key, 'who' => $who, 'to' => $to, 'what' => mb_substr($what, 0, 200), 'since' => $since, 'positions' => [], 'detail' => $detail];
        };
        // Просьбу клиента о КП / цене ведут правила по позициям (КП по позициям, ждём цену поставщика, КП отправлено) —
        // второй долг «ответить» из неё не делаем (MZ2026-03287: просили КП, мы спросили размеры — ход у клиента).
        $hasPositions = collect($picture['positions'])->contains('active', true);
        $letterOf = collect($picture['letters'])->keyBy(fn ($l) => (string) $l['id']);
        foreach ($dialog['questions'] as $q) {
            if ($q['answer_letter_id'] !== null) {
                continue;
            }
            if ($hasPositions && $q['from'] === 'клиент' && preg_match('/(?<!\p{L})КП(?!\p{L})|коммерческ|предложени|цен[уыа]?(?!\p{L})|стоимост|расцен|наличи/iu', $q['q'])) {
                continue;
            }
            // Вопрос из письма связанной заявки (родитель, продолжение) — её долг, не этой (MZ2026-03321: «есть ли
            // вопросы по КП» из августовской переписки родителя).
            if (($letterOf[(string) $q['letter_id']]['request'] ?? null) !== null) {
                continue;
            }
            $key = 'ai:q:'.$q['letter_id'];
            match ($q['from'].'>'.$q['to']) {
                'клиент>мы' => $add($key, 'we', 'client', 'ответ на вопрос клиента: '.$q['q'], $q['at']),
                'мы>клиент' => $add($key, 'client', 'we', 'ответ на наш вопрос: '.$q['q'], $q['at']),
                'поставщик>мы' => collect($dialog['chains'])->contains(fn ($ch) => $ch['letter_id'] === $q['letter_id'])
                    ? null : $add($key, 'we', 'supplier', 'ответ поставщику: '.$q['q'], $q['at']),
                'мы>поставщик' => $add($key, 'supplier', 'we', 'ответ на наш вопрос: '.$q['q'], $q['at']),
                default => null,
            };
        }
        foreach ($dialog['chains'] as $ch) {
            if ($ch['asked_client_at'] === null) {
                $add('ai:chain:'.$ch['letter_id'], 'we', 'client', 'передать клиенту вопрос поставщика: '.$ch['q'], $ch['at']);
            } elseif ($ch['client_answered_at'] !== null && $ch['passed_back_at'] === null) {
                $add('ai:chain:'.$ch['letter_id'], 'we', 'supplier', 'передать поставщику ответ клиента на «'.$ch['q'].'»', $ch['client_answered_at']);
            }
        }

        $unpaid = collect($picture['documents'])->filter(fn ($d) => $d['type'] === 'счёт' && ($d['payment']['state'] ?? null) === 'unpaid');
        $paid = collect($picture['documents'])->contains(fn ($d) => in_array($d['payment']['state'] ?? null, ['paid', 'partial'], true));
        $lastKpAt = collect($picture['documents'])->where('type', 'КП')->max('at');
        foreach ($dialog['claims'] as $c) {
            // Оплата, отгрузка, отказ, отклонённое предложение — только слова клиента: «поставщик отказался поставлять»
            // — не отказ от заявки (M-2026-19591).
            if ($c['who'] !== 'клиент') {
                continue;
            }
            $when = RequestPictureBuilder::human($c['at']);
            if ($c['kind'] === 'оплатили' && $unpaid->isNotEmpty()) {
                $picture['discrepancies'][] = 'Клиент '.$when.' пишет «'.$c['text'].'», а счёт '.$unpaid->pluck('number')->implode(', ').' в системе не оплачен';
            } elseif ($c['kind'] === 'просят отгрузить' && ! $paid) {
                $picture['discrepancies'][] = 'Клиент '.$when.' просит отгрузить, оплаты в системе нет';
            } elseif ($c['kind'] === 'отказались') {
                $picture['discrepancies'][] = 'Клиент '.$when.' отказался («'.$c['text'].'»), а заявка не закрыта';
            } elseif ($c['kind'] === 'отклонили предложение' && ($lastKpAt === null || $lastKpAt <= $c['at'])) {
                $add('ai:rejected:'.$c['letter_id'], 'we', 'client', 'новое предложение: клиент отклонил прежнее — '.$c['text'], $c['at']);
            }
        }

        usort($owed, fn ($a, $b) => strcmp((string) $a['since'], (string) $b['since']));
        $picture['owed'] = $owed;
        $picture['discrepancies'] = array_values(array_unique($picture['discrepancies']));

        return $picture;
    }
}
