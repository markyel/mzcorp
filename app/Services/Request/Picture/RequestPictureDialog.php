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

    /**
     * Версия разбора (промпт PictureDialogPrompt): входит в отпечаток — сменили промпт, прежние разборы устарели и
     * разбираются заново (2 — вопросы в письмах с КП, обещание ≠ ответ, разные просьбы порознь; 3 — просьбы клиента
     * порознь, счёт закрывает только счёт; 4 — ответ не только следующим письмом, наше обещание и встречный вопрос,
 * шаблоны и сообщения о своих делах — не вопросы, указание к отгрузке, «снято с производства»; 01.12.2026).
     */
    public const VERSION = 4;

    /** Просьба клиента о КП / цене / поставке — её ведут правила по позициям, отдельным «ответить» не делаем (isQuoteAsk). */
    public const QUOTE_ASK = '/(?<!\p{L})КП(?!\p{L})|коммерческ|предложени|цен[уыа]?(?!\p{L})|стоимост|расцен|наличи|(?:може|сможе|возможн)\p{L}*\s+(?:ли\s+)?(?:вы\s+)?(?:постав|привез)|возможност\p{L}*\s+постав|(?<!\p{L})нуж(?:ен|на|ны)(?!\p{L})|интересу|(?<!\p{L})запрос\s+(?:на|цен)|купит|купить|куплю|приобрест|опозна|подобрат|подберите/iu';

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
        return sha1(self::VERSION.':'.implode(',', array_map(fn ($l) => $l['id'].'×'.$l['copies'], self::humanLetters($picture))));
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
        // Позиции — чтобы вопрос клиенту привязать к ним: «пришлите фото разъёма» держит позицию пульта, а не всю
        // заявку (шаг по этапам позиций, 30.11.2026).
        $positionList = collect($picture['positions'] ?? [])->where('active', true)
            ->map(fn ($p) => $p['n'].'. '.mb_substr((string) $p['name'], 0, 90).($p['article'] ? ' ['.$p['article'].']' : ''))->values()->all();
        $validPositions = collect($picture['positions'] ?? [])->where('active', true)->pluck('n')->map(fn ($n) => (int) $n)->all();
        try {
            $res = $this->chat->chat([
                ['role' => 'system', 'content' => PictureDialogPrompt::system()],
                ['role' => 'user', 'content' => PictureDialogPrompt::user((string) $picture['request']['code'], $listing, $positionList)],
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
                'positions' => array_values(array_intersect(array_map('intval', array_filter((array) ($q['positions'] ?? []), 'is_numeric')), $validPositions)),
                'answer_letter_id' => $id($ans), 'answered_at' => $at($ans), 'answer' => $ans !== null ? mb_substr((string) ($q['answer'] ?? ''), 0, 200) : null,
                // Каким был ответ: по существу, обещанием («уточню у поставщика») или встречным вопросом (версия 4).
                'answer_kind' => $ans !== null && in_array($q['answer_kind'] ?? null, ['ответ', 'обещание', 'встречный вопрос'], true) ? $q['answer_kind'] : null];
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

    /**
     * Просьба клиента только о КП / цене / поставке. Со счётом — нет: «цена на двигатель и счёт» терял просьбу о счёте
     * (корпус переписки 01.12.2026) — она идёт в «Ответить клиенту / Выставить счёт».
     */
    public static function isQuoteAsk(string $q): bool
    {
        return preg_match(self::QUOTE_ASK, $q) === 1 && preg_match('/сч[её]т/iu', $q) !== 1;
    }

    /**
     * Вид утверждения с поправкой: «сейчас оплатим», «оплатим сегодня» модель записывала в «оплатили» — шаг «Сверить
     * оплату» по счёту, который ещё не платили (MZ2026-01201, 01.12.2026). Решает текст письма, без него — текст утверждения.
     */
    public static function claimKind(array $c, string $letter = ''): string
    {
        $kind = (string) ($c['kind'] ?? 'другое');
        // «Согласовали» — только принятие нашего предложения: «КП принято, оставляем», «подтверждает согласование»,
        // «подписанная спецификация», «по счёту всё оставляем». Модель ставила его и на «предложение передано заказчику»,
        // «согласовал запрос у производителя», «ждём согласования», «согласились рассмотреть аналоги» — а по нему шаг
        // «Выставить счёт» (проба по открытым заявкам 01.12.2026: 6 из 11 таких «согласий» — не согласие).
        if ($kind === 'согласовали') {
            $t = (string) ($c['text'] ?? '');
            $not = '/передал|передан|жд[её]м|ожида|рассмотр|для выбора|у производител|аналог|уточня|на согласован/iu';
            $yes = '/принят|приняли|оставляем|подписан|подтвержда\p{L}*\s+(?:согласован|заказ)|согласовал[аи]?\s+(?:КП|предложени|счёт|счет|спецификац|заказ)|согласован[аоы]?(?!\p{L})|согласовал[аи]?(?!\p{L})|берём|берем|устраивает|заказываем/iu';

            return preg_match($not, $t) !== 1 && preg_match($yes, $t) === 1 ? $kind
                : (preg_match('/передал|передан|на согласован|жд[её]м согласован|ожида\p{L}* согласован/iu', $t) === 1 ? 'передали на согласование' : 'другое');
        }
        if ($kind !== 'оплатили') {
            return $kind;
        }
        $text = $letter !== '' ? $letter : (string) ($c['text'] ?? '');
        $done = '/(?<!\p{L})(?:оплатили|оплатил[аи]?|(?<!будет\s)(?<!будут\s)оплачен[оаы]?|плат[её]жк\p{L}*|п\/п|платёжн\p{L}* поручени\p{L}*)(?!\p{L})/iu';
        $promise = '/(?<!\p{L})(?:оплатим|доплатим|оплатят|доплатят|оплачу|оплатит|оплачиваем|будем оплачивать|будет оплат\p{L}*|будет оплачен\p{L}*|будут оплачен\p{L}*|(?:передал|отправил|направил|запустил|поставил)\p{L}* (?:в|на) оплат\p{L}*|в оплате|жд[её]м оплат\p{L}*|жду оплат\p{L}*)(?!\p{L})/iu';

        return preg_match($promise, $text) === 1 && preg_match($done, $text) !== 1 ? 'обещали оплатить' : $kind;
    }

    /**
     * Позиции нашего вопроса клиенту. Модель не назвала позиций (вопрос обо всей заявке — «уточните марку лифта», разбор
     * до 30.11.2026 позиций не знал) — вопрос держит неопознанные позиции, появившиеся до него: спрашиваем обычно о том,
     * что не можем опознать, а в заявке с одной позицией вопрос «обо всей заявке» — о ней.
     *
     * @return list<int>
     */
    private static function askedPositions(array $q, array $picture): array
    {
        if (array_filter((array) ($q['positions'] ?? [])) !== []) {
            return array_map('intval', (array) $q['positions']);
        }

        return collect($picture['positions'] ?? [])->filter(fn ($p) => ($p['active'] ?? false) && ($p['state'] ?? null) === 'unmatched' && (string) ($p['origin']['at'] ?? '') <= (string) $q['at'])
            ->pluck('n')->map(fn ($n) => (int) $n)->values()->all();
    }

    /** Убрать позиции из долгов по ключам (пустой долг — убрать), пересобрав «что» и подробности. */
    private static function withoutPositions(array $owed, array $keys, array $positions, array $picture): array
    {
        $byN = collect($picture['positions'] ?? [])->keyBy('n');
        $out = [];
        foreach ($owed as $o) {
            if (! in_array($o['key'], $keys, true) || array_intersect((array) $o['positions'], $positions) === []) {
                $out[] = $o;

                continue;
            }
            $left = array_values(array_diff((array) $o['positions'], $positions));
            if ($left === []) {
                continue;
            }
            $nums = implode(', ', $left);
            $o['positions'] = $left;
            $o['what'] = ['quote' => 'КП по позициям ', 'identify' => 'опознать позиции ', 'choose' => 'выбрать поставщика и актуализировать цену по позициям ', 'price' => 'запросить цену у поставщиков по позициям ', 'more' => 'дозапросить поставщиков по позициям '][$o['key']].$nums;
            $o['detail'] = implode('; ', array_map(fn ($n) => $n.' — '.($o['key'] === 'identify' ? RequestPictureBuilder::identifyNeed((array) ($byN[$n] ?? [])) : ($byN[$n]['state_label'] ?? '')), $left));
            $out[] = $o;
        }

        return $out;
    }

    /** Разбор → долги, расхождения, суть писем в хронике. */
    public static function apply(array $picture, ?array $dialog): array
    {
        if ($dialog === null) {
            return $picture;
        }
        $stale = $dialog['fingerprint'] !== self::fingerprint($picture);
        $snippets = collect($picture['letters'] ?? [])->mapWithKeys(fn ($l) => [(string) $l['id'] => (string) ($l['snippet'] ?? '')]);
        $dialog['claims'] = array_map(fn ($c) => ['kind' => self::claimKind($c, $snippets[(string) ($c['letter_id'] ?? '')] ?? '')] + $c, (array) ($dialog['claims'] ?? []));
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
        $add = function (string $key, string $who, string $to, string $what, ?string $since, ?string $detail = null, array $positions = []) use (&$owed) {
            $owed[] = ['key' => $key, 'who' => $who, 'to' => $to, 'what' => mb_substr($what, 0, 200), 'since' => $since, 'positions' => $positions, 'detail' => $detail];
        };
        // Позиции, о которых мы спросили клиента и ждём ответа, — ход клиента: из «КП» и «опознать» они уходят.
        $waiting = [];
        // Просьбу клиента о КП / цене ведут правила по позициям (КП по позициям, ждём цену поставщика, КП отправлено) —
        // второй долг «ответить» из неё не делаем (MZ2026-03287: просили КП, мы спросили размеры — ход у клиента).
        $hasPositions = collect($picture['positions'])->contains('active', true);
        $letterOf = collect($picture['letters'])->keyBy(fn ($l) => (string) $l['id']);
        // КП клиент передал на согласование (последнее его слово об этом — «передали», не «согласовали»): просьба о счёте
        // или КП до этого ждёт решения — ход клиента (MZ2026-01336: просили счёт, мы прислали КП, «КП направлено
        // собственнику, ждём ответа» — а шаг был «Выставить счёт»).
        $approval = collect($dialog['claims'] ?? [])->filter(fn ($c) => $c['who'] === 'клиент' && in_array($c['kind'], ['передали на согласование', 'согласовали'], true))->sortBy('at')->last();
        $onApproval = $approval !== null && $approval['kind'] === 'передали на согласование' ? $approval : null;
        $kpAts = collect($picture['documents'] ?? [])->where('type', 'КП')->pluck('at')->filter();
        $held = false;
        // Окончательное решение клиента (согласовали, оплатили, отказались) — его прежние вопросы, к которым
        // он после решения не вернулся, сняты: договорились иначе (по телефону) или вопрос потерял смысл (MZ2026-02043:
        // «пришло ли всё по счёту», «сообщите контакты» 19–20.11, а 30.11 — «по счёту всё оставляем, оплатим» — и шаг
        // «Ответить клиенту» 11 дней первым в плане).
        $decidedAt = collect($dialog['claims'] ?? [])->filter(fn ($c) => $c['who'] === 'клиент'
            && in_array($c['kind'], ['согласовали', 'оплатили', 'отказались'], true))->max('at');
        // «Передали на согласование» — не решение: вопрос, от которого оно зависит, остаётся (MZ2026-02227: «Честный знак»).
        // Наш открытый вопрос клиенту после его вопроса — ход за клиентом, пока он не ответит (MZ2026-02388: просил счёт,
        // мы спросили реквизиты, потом паспорт и ИНН — ждём их, а шаг был «Выставить счёт»).
        $ourOpenAts = collect($dialog['questions'] ?? [])->filter(fn ($q) => $q['from'] === 'мы' && $q['to'] === 'клиент' && $q['answer_letter_id'] === null
            && ($letterOf[(string) $q['letter_id']]['request'] ?? null) === null)->pluck('at')->map(fn ($at) => (string) $at)->all();
        $invoiceAts = collect($picture['documents'] ?? [])->where('type', 'счёт')->pluck('at')->filter()->map(fn ($at) => (string) $at)->all();
        foreach ($dialog['questions'] as $q) {
            if ($q['answer_letter_id'] !== null) {
                // Мы пообещали («уточню у поставщика, напишу», «договор — завтра») — не «ответить клиенту», а выполнить
                // обещание; клиент потом принял решение — обещание снято (разбор 30 шагов плана, 01.12.2026).
                if (($q['answer_kind'] ?? null) === 'обещание' && $q['from'] === 'клиент' && $q['to'] === 'мы'
                    && ($letterOf[(string) $q['letter_id']]['request'] ?? null) === null
                    && ($decidedAt === null || (string) $q['answered_at'] >= (string) $decidedAt)) {
                    $add('promise:'.$q['letter_id'], 'we', 'client', 'выполнить обещание клиенту: «'.($q['answer'] ?: '—').'» на вопрос «'.$q['q'].'»', $q['answered_at']);
                }

                continue;
            }
            if ($onApproval !== null && $q['from'] === 'клиент' && (string) $q['at'] < (string) $onApproval['at']
                && (self::isQuoteAsk($q['q']) || preg_match('/сч[её]т/iu', $q['q']) === 1)
                && $kpAts->contains(fn ($at) => (string) $at > (string) $q['at'] && (string) $at <= (string) $onApproval['at'])) {
                $held = true;

                continue;
            }
            // «Выставьте счёт на …» до нашего первого КП — так просят цену: отвечаем КП, счёт — после согласия клиента.
            // КП после такой просьбы и есть ответ, дальше решение клиента по КП (MZ2026-02734: «Просьба выставить счёт на
            // энкодер» первым письмом, КП в тот же день — а шаг «Выставить счёт»). Просьба о счёте после КП — по-прежнему
            // только счётом; «согласовали» после КП — тоже счёт за нами.
            // КП ещё не было — тоже просьба о цене: её ведут позиции (собираем цены → КП → счёт), а не «ответить клиенту»
            // наверху плана (MZ2026-03749: «выставьте счёт на позицию 1», цену собираем у поставщиков до 03.12).
            $agreed = $approval !== null && $approval['kind'] === 'согласовали' && $kpAts->isNotEmpty() && (string) $approval['at'] > (string) $kpAts->min();
            // «Счёт по КП №351014» — КП уже есть (в другой заявке), это просьба о счёте, а не о цене (MZ2026-03788).
            $byQuote = preg_match('/(?<!\p{L})КП(?!\p{L})|предложени|коммерческ/iu', $q['q']) === 1;
            if ($q['from'] === 'клиент' && preg_match('/сч[её]т/iu', $q['q']) === 1 && ! $agreed
                && ($kpAts->isEmpty() ? $hasPositions && ! $byQuote : $kpAts->every(fn ($at) => (string) $at > (string) $q['at']))) {
                continue;
            }
            // Мы спросили клиента в ответ (реквизиты, фото, уточнение) и он ещё не ответил — ход за ним.
            if ($q['from'] === 'клиент' && collect($ourOpenAts)->contains(fn ($at) => $at > (string) $q['at'])) {
                continue;
            }
            // «Продлите / обновите / перевыставьте / исправьте счёт» — закрыт счётом, отправленным после просьбы
            // (MZ2026-02106: «продлить срок счёта 12209» 26.11, новый счёт 01.12 — а шаг «Ответить клиенту»).
            if ($q['from'] === 'клиент' && preg_match('/сч[её]т/iu', $q['q']) === 1
                && preg_match('/продл|обнов|перевыстав|скоррект|корректир|исправ|поменя|измен|актуализ|передела/iu', $q['q']) === 1
                && collect($invoiceAts)->contains(fn ($at) => $at > (string) $q['at'])) {
                continue;
            }
            // Вопрос клиента до его решения, к которому он не вернулся, — снят ($decidedAt выше).
            if ($decidedAt !== null && $q['from'] === 'клиент' && (string) $q['at'] < (string) $decidedAt) {
                continue;
            }
            // «Можете поставить …?», «есть возможность поставки?» — тоже просьба о поставке (MZ2026-03680): её ведут позиции.
            if ($hasPositions && $q['from'] === 'клиент' && self::isQuoteAsk($q['q'])) {
                continue;
            }
            // Вопрос из письма связанной заявки (родитель, продолжение) — её долг, не этой (MZ2026-03321: «есть ли
            // вопросы по КП» из августовской переписки родителя).
            if (($letterOf[(string) $q['letter_id']]['request'] ?? null) !== null) {
                continue;
            }
            // Поставщик пишет не нам, а мы в скрытой копии (Unisystem — своим поставщикам): его вопрос не к нам
            // (RequestPictureBuilder::letters, 'blind'; MZ2026-04054, сверка 04.12.2026).
            if ($q['from'] === 'поставщик' && ($letterOf[(string) $q['letter_id']]['blind'] ?? false)) {
                continue;
            }
            $key = 'ai:q:'.$q['letter_id'];
            $asked = $q['from'] === 'мы' && $q['to'] === 'клиент' ? self::askedPositions($q, $picture) : [];
            $waiting = array_merge($waiting, $asked);
            match ($q['from'].'>'.$q['to']) {
                'клиент>мы' => $add($key, 'we', 'client', 'ответ на вопрос клиента: '.$q['q'], $q['at']),
                'мы>клиент' => $add($key, 'client', 'we', 'ответ на наш вопрос: '.$q['q'], $q['at'], null, $asked),
                'поставщик>мы' => collect($dialog['chains'])->contains(fn ($ch) => $ch['letter_id'] === $q['letter_id'])
                    ? null : $add($key, 'we', 'supplier', 'ответ поставщику: '.$q['q'], $q['at']),
                'мы>поставщик' => $add($key, 'supplier', 'we', 'ответ на наш вопрос: '.$q['q'], $q['at']),
                default => null,
            };
        }
        $waiting = array_values(array_unique($waiting));
        // Ждём решения по КП с того дня, как клиент передал его на согласование: напомнить, когда пора.
        if ($held && ! collect($owed)->contains(fn ($o) => str_starts_with((string) $o['key'], 'decision:'))) {
            $kp = collect($picture['documents'])->where('type', 'КП')->sortBy('at')->last();
            $add('decision:'.$kp['number'], 'client', 'we', 'решение по КП №'.$kp['number'].' (передали на согласование)', $onApproval['at']);
        }
        // Клиент согласовал КП («по вашему счёту всё оставляем как есть, оплатим в 2–3 дня»), а счёта после КП нет —
        // счёт за нами, решения по КП больше не ждём (MZ2026-02043, 01.12.2026). Счёт уже выставлен — нечего.
        if ($approval !== null && $approval['kind'] === 'согласовали' && $kpAts->isNotEmpty() && (string) $approval['at'] >= (string) $kpAts->min()) {
            $lastKpAt = (string) $kpAts->max();
            $invoiced = collect($picture['documents'] ?? [])->contains(fn ($d) => $d['type'] === 'счёт' && (string) ($d['at'] ?? '') >= min($lastKpAt, (string) $approval['at']));
            if (! $invoiced) {
                $owed = array_values(array_filter($owed, fn ($o) => ! str_starts_with((string) $o['key'], 'decision:')));
                if (! collect($owed)->contains('key', 'invoice')) {
                    $add('invoice', 'we', 'client', 'счёт: клиент '.RequestPictureBuilder::human($approval['at']).' согласовал — «'.$approval['text'].'»', $approval['at']);
                }
            }
        }
        // Есть конкретный открытый вопрос клиенту — общий долг «ответы на наши уточняющие вопросы» (по статусу) лишний:
        // в «Сводке» стоял рядом с ним, а напоминание бралось по нему, без сути вопроса (30.11.2026).
        if (collect($owed)->contains(fn ($o) => str_starts_with((string) $o['key'], 'ai:q:') && $o['who'] === 'client')) {
            $owed = array_values(array_filter($owed, fn ($o) => $o['key'] !== 'clarification'));
        }
        if ($waiting !== []) {
            $owed = self::withoutPositions($owed, ['quote', 'identify', 'choose', 'price', 'more'], $waiting, $picture);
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
            $unpaidBefore = $unpaid->filter(fn ($d) => (string) ($d['at'] ?? '') <= (string) $c['at']); // счёт до слов об оплате
            if ($c['kind'] === 'оплатили' && $unpaidBefore->isNotEmpty()) {
                $picture['discrepancies'][] = 'Клиент '.$when.' пишет «'.$c['text'].'», а счёт '.$unpaidBefore->pluck('number')->implode(', ').' в системе не оплачен';
            } elseif ($c['kind'] === 'просят отгрузить' && ! $paid) {
                $picture['discrepancies'][] = 'Клиент '.$when.' просит отгрузить, оплаты в системе нет';
            } elseif ($c['kind'] === 'отказались') {
                $picture['discrepancies'][] = 'Клиент '.$when.' отказался («'.$c['text'].'»), а заявка не закрыта';
            } elseif ($c['kind'] === 'отклонили предложение' && ($lastKpAt === null || $lastKpAt <= $c['at'])) {
                $add('ai:rejected:'.$c['letter_id'], 'we', 'client', 'новое предложение: клиент отклонил прежнее — '.$c['text'], $c['at']);
            }
        }

        // Долг «счёт» уже есть (статус «ждёт счёт» или клиент согласовал КП) — просьба клиента выставить счёт с ним одно
        // дело: не второй «Ответить клиенту» поверх «Выставить счёт» (MZ2026-03747: «согласовали, вышлите счёт»).
        if (collect($owed)->contains(fn ($o) => $o['key'] === 'invoice')) {
            $byKey = collect($dialog['questions'] ?? [])->keyBy(fn ($q) => 'ai:q:'.$q['letter_id']);
            $owed = array_values(array_filter($owed, function ($o) use ($byKey) {
                $q = $byKey[(string) $o['key']] ?? null;

                return ! ($q !== null && $q['from'] === 'клиент' && preg_match('/сч[её]т/iu', (string) $q['q']) === 1
                    && preg_match('/выстав|вышл|пришл|направ|сдела|подготов|выпиш|оформ|(?<!\p{L})нуж/iu', (string) $q['q']) === 1
                    && preg_match('/оплат|пришл[оа]|получ|статус/iu', (string) $q['q']) !== 1);
            }));
        }

        usort($owed, fn ($a, $b) => strcmp((string) $a['since'], (string) $b['since']));
        $picture['owed'] = $owed;
        $picture['discrepancies'] = array_values(array_unique($picture['discrepancies']));

        return $picture;
    }
}
