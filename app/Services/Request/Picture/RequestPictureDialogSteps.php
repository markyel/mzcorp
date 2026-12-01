<?php

namespace App\Services\Request\Picture;

use App\Prompts\Request\PictureDialogStepPrompt;
use App\Services\AI\OpenAIChatService;
use Illuminate\Support\Facades\Log;

/**
 * Пошаговый разбор переписки заявки — параллельный полному (RequestPictureDialog::analyze), 01.12.2026.
 *
 * Полный разбор на каждое новое письмо заново читает всю цепочку и заново решает про каждый вопрос: закрытый месяц
 * назад вопрос мог «открыться» от другого прочтения. Здесь картина — текущее состояние, а разбирается событие: модели
 * дают открытые пункты, суть прежних писем и ОДНО новое письмо; закрытое она больше не видит.
 *
 * Состояние — того же вида, что полный разбор (gists, questions, claims, chains), его берёт RequestPictureDialog::apply.
 * Стороны вопроса задаёт письмо (наше письмо клиенту — «мы → клиент»), не модель. Правила поверх модели:
 *  - на вопрос отвечает тот, кого спросили (поставщик — тот же адрес);
 *  - обещание клиента («фото сделаем завтра») — не ответ на наш вопрос;
 *  - просьбу о счёте после нашего КП закрывает только счёт;
 *  - клиент ответил на наш встречный вопрос — его вопрос снова открыт (ход за нами).
 */
class RequestPictureDialogSteps
{
    /** Версия пошагового разбора (промпт PictureDialogStepPrompt): другая — состояние строится с начала. */
    public const VERSION = 3;

    /** Сколько прежних писем (сутью) показывать модели для связности. */
    private const HISTORY = 10;

    /** Попыток на письмо: сбой посреди цепочки останавливает разбор до следующего вызова. */
    private const TRIES = 3;

    private const KINDS = ['ответ', 'обещание', 'встречный вопрос'];

    private const STAGES = ['спросили клиента' => 'asked_client_at', 'клиент ответил' => 'client_answered_at', 'передали поставщику' => 'passed_back_at'];

    /** Обещание вместо ответа: «уточню», «фото смогут завтра сделать, вышлю». */
    private const PROMISE = '/(?<!\p{L})(?:уточню|уточним|запросил[аи]?|запросим|спрошу|спросим|узнаю|узнаем|ответ дам|отпишусь|сообщу|сообщим|перезвоню|проверю|проверим|вышлю|пришлю|отправлю|скину|сфотографирую)(?!\p{L})|смогут (?:сделать|прислать|сфотографировать)|надеюсь,? скоро|чуть позже|позже напишу|напишу позже/iu';

    private const WHO = ['client' => 'клиент', 'we_client' => 'мы → клиенту', 'we_supplier' => 'мы → поставщику', 'supplier' => 'поставщик', 'other' => 'другой адрес'];

    public function __construct(private readonly OpenAIChatService $chat)
    {
    }

    public static function mode(): string
    {
        return 'steps:'.self::VERSION;
    }

    /**
     * Догнать состояние до последнего письма: новые письма — по одному, по порядку. Состояние другой версии или письма
     * легли не в конец (слияние, перепривязка, письмо задним числом) — с начала. null — писем нет или первый же шаг не
     * удался; модель не ответила посреди — состояние до этого письма (остальное догонит следующий вызов).
     */
    public function advance(array $picture, ?array $state = null): ?array
    {
        $letters = RequestPictureDialog::humanLetters($picture);
        if ($letters === []) {
            return null;
        }
        $ids = array_map(fn ($l) => (string) $l['id'], $letters);
        $done = array_map('strval', (array) ($state['letter_ids'] ?? []));
        if (($state['mode'] ?? null) !== self::mode() || array_slice($ids, 0, count($done)) !== $done) {
            $state = null;
            $done = [];
        }
        $state ??= ['mode' => self::mode(), 'letter_ids' => [], 'gists' => [], 'questions' => [], 'claims' => [], 'chains' => []];
        for ($i = count($done); $i < count($letters); $i++) {
            $next = $this->step($picture, $letters, $i, $state);
            if ($next === null) {
                break;
            }
            $state = $next;
        }
        if ($state['letter_ids'] === []) {
            return null;
        }
        $complete = count($state['letter_ids']) === count($letters);

        return array_merge($state, [
            // Все письма разобраны — отпечаток как у полного разбора: apply() не помечает его устаревшим.
            'fingerprint' => $complete ? RequestPictureDialog::fingerprint($picture) : '',
            'analyzed_until' => $letters[count($state['letter_ids']) - 1]['at'],
            'at' => RequestPictureBuilder::at(now()),
        ]);
    }

    /** Один шаг: письмо $letters[$i] поверх состояния; null — модель не ответила (TRIES попыток). */
    public function step(array $picture, array $letters, int $i, array $state): ?array
    {
        $l = $letters[$i];
        $idx = [];
        foreach ($letters as $j => $x) {
            $idx[(string) $x['id']] = $j;
        }
        $num = fn ($id) => '#'.($idx[(string) $id] ?? '?');

        $open = [];
        foreach ($state['questions'] as $k => $q) {
            if (self::isOpen($q)) {
                $open[] = 'Q'.($k + 1).' · '.$num($q['letter_id']).' '.RequestPictureBuilder::human($q['at']).' · '.$q['from'].' → '.$q['to']
                    .(($q['addr'] ?? '') !== '' && in_array('поставщик', [$q['from'], $q['to']], true) ? ' ('.$q['addr'].')' : '').': '.$q['q']
                    .($q['positions'] ? ' [позиции '.implode(', ', $q['positions']).']' : '')
                    .match ($q['answer_kind'] ?? null) {
                        'обещание' => ' (мы обещали: «'.$q['answer'].'», ответа по существу ещё нет)',
                        'встречный вопрос' => ' (мы спросили в ответ — ждём клиента)',
                        default => '',
                    };
            }
        }
        foreach ($state['chains'] as $k => $c) {
            if ($c['passed_back_at'] === null) {
                $open[] = 'C'.($k + 1).' · '.$num($c['letter_id']).' · поставщик спросил то, что знает клиент: «'.$c['q'].'» — '
                    .($c['asked_client_at'] === null ? 'клиента ещё не спросили' : ($c['client_answered_at'] === null ? 'клиента спросили, ответа нет' : 'клиент ответил, поставщику не передали'));
            }
        }
        $history = [];
        foreach (array_slice($letters, max(0, $i - self::HISTORY), min($i, self::HISTORY), true) as $j => $x) {
            $history[] = '#'.$j.' '.RequestPictureBuilder::human($x['at']).' · '.(self::WHO[$x['who']] ?? $x['who']).': '
                .($state['gists'][(string) $x['id']] ?? mb_substr((string) $x['snippet'], 0, 150) ?: '(без текста)');
        }
        $addr = in_array($l['who'], ['supplier', 'other'], true) ? ' ('.$l['from'].')' : ($l['who'] === 'we_supplier' ? ' ('.implode(', ', (array) $l['to']).')' : '');
        $letter = '#'.$i.' '.RequestPictureBuilder::human($l['at']).($l['request'] ? ' [заявка '.$l['request'].']' : '')
            .($l['channel'] !== 'почта' ? ' ['.$l['channel'].']' : '').' · '.(self::WHO[$l['who']] ?? $l['who']).$addr.': '
            .($l['snippet'] !== '' ? $l['snippet'] : '(без текста)')
            .($l['files'] ? ' [вложено '.count($l['files']).': '.mb_substr(implode(', ', $l['files']), 0, 120).']' : '');
        $positions = collect($picture['positions'] ?? [])->where('active', true)
            ->map(fn ($p) => $p['n'].'. '.mb_substr((string) $p['name'], 0, 90).($p['article'] ? ' ['.$p['article'].']' : ''))->values()->all();

        $a = null;
        for ($try = 0; $try < self::TRIES && ! is_array($a); $try++) {
            $try > 0 && sleep(3 * $try);
            try {
                $res = $this->chat->chat([
                    ['role' => 'system', 'content' => PictureDialogStepPrompt::system()],
                    ['role' => 'user', 'content' => PictureDialogStepPrompt::user((string) $picture['request']['code'], $positions, $open, $history, $letter)],
                ], 'gpt-4o-mini', ['response_format' => ['type' => 'json_object'], 'temperature' => 0, 'max_tokens' => 2000]);
                $a = json_decode((string) ($res['content'] ?? ''), true);
            } catch (\Throwable $e) {
                Log::warning('RequestPictureDialogSteps: model failed', ['request_id' => $picture['request']['id'] ?? null, 'letter_id' => $l['id'], 'error' => $e->getMessage()]);
            }
        }
        if (! is_array($a)) {
            return null;
        }

        return self::merge($state, $a, $l, $letters, $i, (array) ($picture['documents'] ?? []),
            collect($picture['positions'] ?? [])->where('active', true)->pluck('n')->map(fn ($n) => (int) $n)->all());
    }

    /**
     * Ответ модели по письму $l — в состояние, с правилами поверх модели (см. класс).
     *
     * @param  array  $a  ответ модели {gist, answers, questions, claims, chains}
     * @param  list<array>  $letters  письма людей (для «было ли КП до вопроса»)
     * @param  list<array>  $documents  документы картины (type, at)
     * @param  list<int>  $validPositions  номера активных позиций
     */
    public static function merge(array $state, array $a, array $l, array $letters, int $i, array $documents, array $validPositions): array
    {
        $files = array_values(array_filter((array) ($l['files'] ?? [])));
        $text = (string) ($l['snippet'] ?? '');
        $state['letter_ids'][] = $l['id'];
        if (trim((string) ($a['gist'] ?? '')) !== '') {
            $state['gists'][(string) $l['id']] = mb_substr(trim((string) $a['gist']), 0, 300);
        }

        // Ответы на открытые пункты.
        foreach ((array) ($a['answers'] ?? []) as $ans) {
            $k = preg_match('/^Q(\d+)$/', (string) ($ans['id'] ?? ''), $m) === 1 ? (int) $m[1] - 1 : -1;
            $q = $state['questions'][$k] ?? null;
            if ($q === null || ! self::isOpen($q) || ! self::fromAddressee($q, $l)) {
                continue;
            }
            $kind = in_array($ans['kind'] ?? null, self::KINDS, true) ? $ans['kind'] : 'ответ';
            if ($q['from'] !== 'клиент') {
                // На наш вопрос (и вопрос поставщика) — только ответ по существу; обещание клиента — не ответ.
                if ($kind !== 'ответ' || ($l['who'] === 'client' && $files === [] && mb_strlen(trim($text)) < 400 && preg_match(self::PROMISE, $text) === 1)) {
                    continue;
                }
            } elseif ($kind === 'ответ' && self::wantsInvoice($q['q']) && self::quotedBefore((string) $q['at'], $letters, $i, $documents)
                && ! self::hasInvoice($l, (string) $q['at'], $documents)) {
                // Просьбу о счёте после нашего КП закрывает только счёт.
                continue;
            }
            $state['questions'][$k] = array_merge($q, ['answer_letter_id' => $l['id'], 'answered_at' => $l['at'],
                'answer' => mb_substr(trim((string) ($ans['answer'] ?? '')), 0, 200), 'answer_kind' => $kind]);
            // Клиент ответил на наш встречный вопрос — его вопрос снова за нами (если мы тогда не прислали запрошенное).
            if ($q['from'] === 'мы' && $q['to'] === 'клиент') {
                foreach ($state['questions'] as $j => $cq) {
                    if ($cq['from'] === 'клиент' && ($cq['answer_kind'] ?? null) === 'встречный вопрос' && (string) $cq['answer_letter_id'] === (string) $q['letter_id']
                        && ! self::letterHasFiles($letters, (string) $q['letter_id'])) {
                        $state['questions'][$j] = array_merge($cq, ['answer_letter_id' => null, 'answered_at' => null, 'answer' => null, 'answer_kind' => null]);
                    }
                }
            }
        }

        // Наше КП клиенту — ответ на его открытые просьбы о КП / цене / наличии (модель на шаге с КП их часто не
        // отмечала: «КП во вложении» без слов о запросе — экзамен s1q, 01.12.2026).
        if ($l['who'] === 'we_client' && collect($files)->contains(fn ($f) => preg_match('/предложени|(?<!\p{L})кп/iu', (string) $f) === 1)) {
            foreach ($state['questions'] as $k => $q) {
                if ($q['from'] === 'клиент' && $q['answer_letter_id'] === null && RequestPictureDialog::isQuoteAsk($q['q'])) {
                    $state['questions'][$k] = array_merge($q, ['answer_letter_id' => $l['id'], 'answered_at' => $l['at'], 'answer' => 'КП', 'answer_kind' => 'ответ']);
                }
            }
        }

        // Новые вопросы: стороны — по письму.
        [$from, $to] = match ($l['who']) {
            'client' => ['клиент', 'мы'],
            'we_client' => ['мы', 'клиент'],
            'we_supplier' => ['мы', 'поставщик'],
            'supplier' => ['поставщик', 'мы'],
            // Другой адрес — обычно коллега клиента (бухгалтерия: «прошу акт сверки», MZ2026-01620).
            'other' => ['клиент', 'мы'],
            default => [null, null],
        };
        foreach ($from !== null ? (array) ($a['questions'] ?? []) : [] as $q) {
            if (trim((string) ($q['q'] ?? '')) === '') {
                continue;
            }
            // «КП на …» в письме поставщика — наш же запрос, пересланный заводу, а не просьба к нам: КП у нас поставщик
            // не просит (экзамен s2q: 15 из 21 лишних вопросов поставщика).
            if ($from === 'поставщик' && RequestPictureDialog::isQuoteAsk((string) $q['q'])) {
                continue;
            }
            // Повтор открытой просьбы той же стороной («перевыставьте счёт» в третий раз) — тот же вопрос, не новый.
            if (collect($state['questions'])->contains(fn ($o) => $o['from'] === $from && $o['to'] === $to && self::isOpen($o) && self::sameAsk((string) $o['q'], (string) $q['q']))) {
                continue;
            }
            $state['questions'][] = ['letter_id' => $l['id'], 'at' => $l['at'], 'from' => $from, 'to' => $to, 'q' => mb_substr(trim((string) $q['q']), 0, 200),
                'positions' => array_values(array_intersect(array_map('intval', array_filter((array) ($q['positions'] ?? []), 'is_numeric')), $validPositions)),
                'answer_letter_id' => null, 'answered_at' => null, 'answer' => null, 'answer_kind' => null,
                'addr' => in_array($l['who'], ['supplier', 'other'], true) ? (string) $l['from'] : ($l['who'] === 'we_supplier' ? implode(', ', (array) $l['to']) : '')];
            if ($from === 'поставщик' && ($q['client_knows'] ?? false) === true) {
                $state['chains'][] = ['letter_id' => $l['id'], 'at' => $l['at'], 'q' => mb_substr(trim((string) $q['q']), 0, 200),
                    'asked_client_at' => null, 'client_answered_at' => null, 'passed_back_at' => null];
            }
        }

        // Утверждения — только от того, кто пишет.
        $who = ['client' => 'клиент', 'other' => 'клиент', 'supplier' => 'поставщик'][$l['who']] ?? null;
        foreach ($who !== null ? (array) ($a['claims'] ?? []) : [] as $c) {
            if (($c['who'] ?? $who) === $who) {
                $state['claims'][] = ['letter_id' => $l['id'], 'at' => $l['at'], 'who' => $who, 'kind' => (string) ($c['kind'] ?? 'другое'), 'text' => mb_substr((string) ($c['text'] ?? ''), 0, 200)];
            }
        }

        // Цепочки «поставщик спросил то, что знает клиент»: этапы по порядку и от нужной стороны.
        foreach ((array) ($a['chains'] ?? []) as $ch) {
            $k = preg_match('/^C(\d+)$/', (string) ($ch['id'] ?? ''), $m) === 1 ? (int) $m[1] - 1 : -1;
            $c = $state['chains'][$k] ?? null;
            $field = self::STAGES[$ch['stage'] ?? ''] ?? null;
            if ($c === null || $field === null || $c[$field] !== null) {
                continue;
            }
            $ok = match ($field) {
                'asked_client_at' => $l['who'] === 'we_client',
                'client_answered_at' => $l['who'] === 'client' && $c['asked_client_at'] !== null,
                'passed_back_at' => $l['who'] === 'we_supplier' && $c['client_answered_at'] !== null,
            };
            if ($ok) {
                $state['chains'][$k][$field] = $l['at'];
            }
        }

        return $state;
    }

    /** Открыт: ответа нет, или вместо ответа — наше обещание / встречный вопрос (настоящий ответ ещё впереди). */
    public static function isOpen(array $q): bool
    {
        return $q['answer_letter_id'] === null || in_array($q['answer_kind'] ?? null, ['обещание', 'встречный вопрос'], true);
    }

    /**
     * Та же просьба другими словами: слова нового вопроса почти все есть в прежнем, а коды (артикулы, номера) нового —
     * среди кодов прежнего («нужен M02545» и «нужен M02546» — разные).
     */
    public static function sameAsk(string $old, string $new): bool
    {
        $split = function (string $s): array {
            $words = [];
            $codes = [];
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(str_replace('ё', 'е', $s))) as $t) {
                if (preg_match('/\p{N}/u', $t) === 1) {
                    $codes[$t] = true;
                } elseif (mb_strlen($t) >= 3) {
                    $words[mb_substr($t, 0, 5)] = true;
                }
            }

            return [array_keys($words), array_keys($codes)];
        };
        [$ow, $oc] = $split($old);
        [$nw, $nc] = $split($new);
        if (array_diff($nc, $oc) !== [] || count($nw) < 2 || count($ow) < 2) {
            return false;
        }

        return count(array_intersect($nw, $ow)) / min(count($nw), count($ow)) >= 0.6;
    }

    /** Письмо — от того, кого спросили: клиента — клиент, нас — мы той же стороне, поставщика — тот же адрес. */
    private static function fromAddressee(array $q, array $l): bool
    {
        return match ($q['from'].'>'.$q['to']) {
            'мы>клиент' => $l['who'] === 'client',
            // Вопрос с другого адреса клиента — наше письмо на этот адрес (оно считается письмом «поставщику»).
            'клиент>мы' => $l['who'] === 'we_client' || ($l['who'] === 'we_supplier' && ($q['addr'] ?? '') !== '' && in_array($q['addr'], (array) $l['to'], true)),
            'поставщик>мы' => $l['who'] === 'we_supplier',
            'мы>поставщик' => in_array($l['who'], ['supplier', 'other'], true) && (($q['addr'] ?? '') === '' || str_contains((string) $q['addr'], (string) $l['from'])),
            default => false,
        };
    }

    private static function wantsInvoice(string $q): bool
    {
        return preg_match('/сч[её]т/iu', $q) === 1 && preg_match('/выстав|вышл|пришл(?!о)|направ|сдела|подготов|выпиш|(?<!\p{L})нуж/iu', $q) === 1
            && preg_match('/оплат|пришл[оа](?!\p{L})|получ|статус/iu', $q) !== 1;
    }

    /** До вопроса клиент уже получал наше КП: «выставьте счёт» до первого КП — запрос цены, его закрывает и КП. */
    private static function quotedBefore(string $at, array $letters, int $i, array $documents): bool
    {
        foreach (array_slice($letters, 0, $i) as $x) {
            if ($x['who'] === 'we_client' && (string) $x['at'] < $at && collect((array) ($x['files'] ?? []))->contains(fn ($f) => preg_match('/предложени|(?<!\p{L})кп/iu', (string) $f) === 1)) {
                return true;
            }
        }

        return collect($documents)->contains(fn ($d) => ($d['type'] ?? '') === 'КП' && (string) ($d['at'] ?? '') < $at);
    }

    private static function hasInvoice(array $l, string $since, array $documents): bool
    {
        return collect((array) ($l['files'] ?? []))->contains(fn ($f) => preg_match('/сч[её]т/iu', (string) $f) === 1)
            || preg_match('/сч[её]т\s*(?:№|мз)/iu', (string) ($l['snippet'] ?? '')) === 1
            || collect($documents)->contains(fn ($d) => ($d['type'] ?? '') === 'счёт' && (string) ($d['at'] ?? '') >= $since && (string) ($d['at'] ?? '') <= (string) $l['at']);
    }

    private static function letterHasFiles(array $letters, string $id): bool
    {
        $l = collect($letters)->first(fn ($x) => (string) $x['id'] === $id);

        return $l !== null && array_filter((array) ($l['files'] ?? [])) !== [];
    }
}
