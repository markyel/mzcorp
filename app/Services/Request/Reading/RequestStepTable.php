<?php

namespace App\Services\Request\Reading;

/**
 * Таблица шагов v4: твёрдые факты из базы + ответы модели на закрытые вопросы по письмам → шаг менеджеру, «ещё» и «ждём».
 * Решает код, модель только читает (tools/request-model/structure-v4.md, §4). Проверяется сверху вниз: оплата → отказ →
 * наши дела по важности → ожидание и напоминания → закрытие. Перенос tools/request-model/step.mjs, сверен на 174 заявках.
 *
 * Факты — RequestFacts::hard(); ответы — LetterReadingService. Чистый расчёт, без базы: правка строки проверяется прогоном
 * контрольного набора (requests:reading-replay).
 */
class RequestStepTable
{
    /** Лучшее состояние первым: у просьбы, заведённой двумя строками, берём лучшее из двух. */
    private const RANK = ['paid', 'invoiced', 'quoted', 'matched', 'supplier_price', 'chosen', 'waiting_supplier', 'ask_more', 'matched_noprice', 'unmatched'];

    /** Просьба к заказу — отгрузка, комплектация, бонусы, календарь, маркировка: до оплаты хода не даёт, после — постпродажа. */
    private const ORDER_EXTRA = '/комплектаци|отгруз|бонус|календар|честн\S* знак|трек|самовывоз|забор|забер/iu';

    /**
     * @param  array{quote_decision?: float, client_answer?: float, supplier_price?: float, payment_due?: float}  $norms  дни до напоминания
     * @param  array{clarification_days?: int, quote_days?: int, invoice_days?: int, reminder_grace_days?: int}  $close  рабочие дни до закрытия (auto_close.*)
     * @param  ?\Closure(string, int): string  $addBusinessDays  дата + N рабочих дней; null — будни без праздников
     */
    public function __construct(private readonly array $norms = [], private readonly array $close = [], private readonly ?\Closure $addBusinessDays = null) {}

    /**
     * @param  array<string, mixed>  $hard  факты на момент T
     * @param  array<string, mixed>  $soft  ответы модели
     * @return array{verb: string, about: string, turn: string, also: list<string>, waits: list<string>, check: list<string>, hints: list<string>, postsale: list<string>}
     */
    public function decide(array $hard, array $soft): array
    {
        $T = (string) $hard['T'];
        $letterAt = [];
        foreach ($hard['letters'] as $l) {
            $letterAt[(string) $l['id']] = (string) $l['at'];
        }
        $said = [];
        foreach ((array) ($soft['positions'] ?? []) as $p) {
            $said[(int) ($p['n'] ?? 0)] = $p;
        }
        $check = $hints = $ours = [];
        $add = function (int $order, string $verb, ?string $about) use (&$ours): void {
            $ours[] = ['order' => $order, 'verb' => $verb, 'about' => (string) $about];
        };

        // Нити: чужой заявки хода не дают; просьбы к заказу до оплаты — тоже. Вопрос клиента ждёт ответа всегда, и о
        // самовывозе тоже («а офис по юр. адресу?», MZ2026-06107, разбор 18.12.2026).
        $open = array_values(array_filter((array) ($soft['threads'] ?? []), fn ($t) => empty($t['closed']) && empty($t['from_request']) && empty($t['foreign'])));
        $isExtra = fn (array $t) => ($t['kind'] ?? '') === 'просьба к заказу' || (($t['doc'] ?? null) === 'отгрузка' && ($t['kind'] ?? '') !== 'вопрос клиента')
            || (($t['kind'] ?? '') === 'просьба о документе' && ! in_array($t['doc'] ?? null, ['счёт', 'КП'], true)
                && preg_match(self::ORDER_EXTRA, (string) ($t['about'] ?? '')) === 1);
        $extra = array_values(array_filter($open, $isExtra));
        $kind = fn (string $k) => array_values(array_filter($open, fn ($t) => ($t['kind'] ?? '') === $k && ! $isExtra($t)));
        $blocking = array_filter($kind('наш вопрос'), fn ($t) => ! empty($t['blocks_price']));
        $waitsClient = function (array $p) use ($blocking): bool {
            foreach ($blocking as $t) {
                $ns = array_map('intval', (array) ($t['positions'] ?? []));
                if ($ns === [] || in_array((int) $p['n'], $ns, true)) {
                    return true;
                }
            }

            return false;
        };

        // Просимая позиция: клиент её просил, словами просьба не прекращена.
        $asked = [];
        foreach ($hard['positions'] as $p) {
            $s = $said[(int) $p['n']] ?? null;
            $no = ($s['asked'] ?? null) === 'нет';
            // Дубль разбора клиенту ничего не должен, но висит в базе и портит статус — попутный совет убрать.
            if ($no && ($s['why_not'] ?? null) === 'дубль' && $p['active'] && ! in_array($p['state'], ['quoted', 'invoiced', 'paid'], true)) {
                $hints[] = 'позиция '.$p['n'].': дубль'.(! empty($s['dup_of']) ? ' позиции '.$s['dup_of'] : '').' — убрать';
            }
            if ($no || ! empty($s['ended']) || $p['state'] === 'resolved') {
                continue;
            }
            if (! $p['active']) {
                // Клиент просил, а позиция ждёт решения менеджера или убрана без слова клиенту.
                if (($s['asked'] ?? null) === 'да') {
                    $add(6, 'Проверить позиции и подбор', 'позиция '.$p['n'].': клиент просил, в базе '.($p['state'] === 'suggested' ? 'ждёт решения менеджера' : 'убрана'));
                }

                continue;
            }
            if ($s === null || ($s['asked'] ?? null) === 'не видно') {
                $check[] = 'просил ли клиент позицию '.$p['n'];
            }
            // Просьба заведена двумя строками, а карточка и КП висят на дубле — состояние берём лучшее из двух.
            $states = [$this->stateAt($p, $T)];
            foreach ($hard['positions'] as $x) {
                if ((int) $x['n'] !== (int) $p['n'] && ((int) ($said[(int) $x['n']]['dup_of'] ?? 0) === (int) $p['n'] || (int) ($x['dup_of'] ?? 0) === (int) $p['n'])) {
                    $states[] = $this->stateAt($x, $T);
                }
            }
            usort($states, fn ($a, $b) => self::rank($a) <=> self::rank($b));
            $asked[] = ['state' => $states[0]] + $p;
        }
        $refusedByUs = count(array_filter((array) ($soft['positions'] ?? []), fn ($p) => ($p['ended']['how'] ?? null) === 'мы отказали'));
        $docs = array_values(array_filter($hard['documents'], fn ($d) => (string) $d['at'] <= $T));
        $anyInvoice = array_filter($docs, fn ($d) => $d['type'] === 'счёт') !== [];
        $anyQuote = array_filter($docs, fn ($d) => $d['type'] === 'КП') !== [];
        // Цена клиенту известна или готова — счёт выставить можно.
        $priced = fn () => $docs !== [] || array_filter($asked, fn ($p) => in_array($p['state'], ['quoted', 'invoiced'], true) || ($p['state'] === 'matched' && ! $waitsClient($p))) !== [];

        $pending = array_values(array_filter($hard['suppliers'], fn ($s) => empty($s['replied']) && ! empty($s['asked_at']) && $s['asked_at'] <= $T));
        $waitSupplier = [];
        $waits = fn () => $this->waiting($hard, $soft, $open, $asked, $kind, $letterAt, $waitSupplier, $pending);
        $out = function (string $verb, ?string $about, string $turn, array $also = []) use (&$check, &$hints, $extra, $waits): array {
            // Не видно решающего факта — шаг не угадываем.
            $blind = $check !== [] && (in_array($turn, ['клиент', 'поставщик'], true) || $verb === 'Закрыть: не заявка');

            return ['verb' => $blind ? 'Проверить: не видно' : $verb, 'about' => $blind ? implode('; ', $check).' (иначе: '.$verb.')' : (string) $about, 'turn' => $blind ? 'не видно' : $turn,
                'also' => $also, 'waits' => str_starts_with($verb, 'Закрыть') ? [] : array_values(array_filter(array_column($waits(), 'verb'), fn ($v) => $v !== $verb)),
                'check' => $check, 'hints' => $hints, 'postsale' => array_values(array_map(fn ($t) => (string) ($t['about'] ?? ''), $extra))];
        };

        // 1. Оплата — граница заявки (первая).
        if (! empty($hard['paid_at']) && $hard['paid_at'] <= $T) {
            $rest = array_filter($asked, fn ($p) => ! in_array($p['state'], ['paid', 'invoiced'], true) && ($p['in_invoice'] ?? []) === []);
            $tail = $rest !== [] ? ['не покрыто счётом: позиции '.implode(', ', array_column($rest, 'n'))] : [];
            foreach ($docs as $d) {
                if ($d['type'] === 'счёт' && empty($d['paid'])) {
                    $tail[] = 'счёт №'.$d['number'].' не оплачен';
                }
            }

            return $out('Закрыть: оплачено', $tail !== [] ? implode('; ', $tail).' — предложить заявку-остаток' : 'оплата получена', 'никто');
        }
        // 2. Клиент отказался словами.
        $decision = $soft['decision']['value'] ?? null;
        if ($decision === 'отказался') {
            return $out('Закрыть: клиент отказался', $soft['decision']['quote'] ?? '', 'никто');
        }
        if ($decision === 'не видно' && ! $anyInvoice) {
            $check[] = 'решение клиента по предложению';
        }

        // 3. Наши дела по важности.
        foreach (array_merge($kind('вопрос клиента'), $kind('возражение')) as $t) {
            $add(1, 'Ответить клиенту', $t['about'] ?? '');
        }
        foreach ($kind('просьба о документе') as $t) {
            match (self::docOf($t)) {
                // Счёт можно выставить, когда цена есть: иначе просьба о счёте — это просьба о цене, её ведут позиции ниже.
                'счёт' => $priced() ? $add(5, 'Выставить счёт', $t['about'] ?? '') : null,
                'исправить документ' => $add(5, 'Исправить документ', $t['about'] ?? ''),
                // Просьба о КП, пока КП не было, — та же первая просьба о цене: что делать, знают позиции (подобрана ли, есть ли цена).
                'КП' => $anyQuote || $asked === [] ? $add(6, 'Подготовить КП', $t['about'] ?? '') : null,
                default => $add(1, 'Ответить клиенту', $t['about'] ?? ''),
            };
        }
        if ($decision === 'принял' && ! $anyInvoice && $priced() && ! in_array('Выставить счёт', array_column($ours, 'verb'), true)) {
            $add(5, 'Выставить счёт', 'клиент принял предложение: '.($soft['decision']['quote'] ?? ''));
        }
        foreach ($asked as $p) {
            $n = 'позиция '.$p['n'].': ';
            if (in_array($p['state'], ['quoted', 'invoiced', 'paid'], true)) {
                continue;
            }
            // Менеджер спросил клиента по позиции — ждём ответа, даже если система уже подобрала карточку.
            if ($waitsClient($p)) {
                if ($p['state'] === 'matched') {
                    $hints[] = $n.'карточка и цена есть — КП можно дать, не дожидаясь ответа';
                }

                continue;
            }
            match ($p['state']) {
                'matched' => $add(6, 'Подготовить КП', $n.'карточка и цена есть'),
                'supplier_price', 'chosen' => $add(7, 'Выбрать поставщика', $n.'цены собраны'),
                'matched_noprice' => $add(8, 'Запросить цену у поставщиков', $n.'карточка есть, цены нет'),
                'ask_more' => ! empty($p['no_offer'])
                    ? $add(11, 'Закрыть: не можем предложить', $n.'отказали все, других подходящих поставщиков нет')
                    : $add(8, 'Дозапросить поставщиков', $n.$p['state_label'].(preg_match('/отказали все/u', (string) $p['state_label']) && ! array_key_exists('no_offer', $p) ? ' (если спрашивать больше некого — закрыть: не можем предложить)' : '')),
                'waiting_supplier' => $waitSupplier[] = $p,
                'unmatched' => empty($p['article']) && ($p['missing'] ?? []) !== []
                    ? $add(9, 'Запросить данные у клиента', $n.'не хватает — '.implode(', ', $p['missing']))
                    : $add(9, 'Опознать позицию', 'позиция '.$p['n']),
                default => null,
            };
        }
        // Обещание «вернусь, когда ответит поставщик» исполнимо после ответа: пока запрос висит — ход поставщика.
        foreach ($kind('наше обещание') as $t) {
            if (! ($pending !== [] && preg_match('/поставщик|завод|производител|китай/iu', (string) ($t['about'] ?? '')))) {
                $add(9, 'Выполнить обещание клиенту', $t['about'] ?? '');
            }
        }
        foreach ($kind('вопрос поставщика') as $t) {
            $add(10, 'Ответить поставщику', $t['about'] ?? '');
        }
        foreach ((array) ($soft['missing'] ?? []) as $m) {
            $add(6, 'Проверить позиции и подбор', 'клиент просил, в базе нет: '.($m['what'] ?? ''));
        }
        if ($ours !== []) {
            usort($ours, fn ($a, $b) => $a['order'] <=> $b['order']);
            $also = array_values(array_filter(array_unique(array_column(array_slice($ours, 1), 'verb')), fn ($v) => $v !== $ours[0]['verb']));

            return $out($ours[0]['verb'], $ours[0]['about'], 'мы', $also);
        }

        // 4. Ход не наш: ждать или напомнить. Молчание дольше порога из настроек — закрыть, с пометкой, напоминали ли.
        $w = $waits();
        foreach ($w as $x) {
            if ($x['close'] !== null) {
                return $out('Закрыть: клиент молчит', $x['about'].' — '.$x['close'], 'никто');
            }
        }
        if ($w !== []) {
            return $out($w[0]['verb'], $w[0]['about'], $w[0]['turn']);
        }

        // 5. Ничего открытого.
        return match (true) {
            array_filter($docs, fn ($d) => $d['type'] === 'КП') !== [] => $out('Ждать клиента', 'КП выдано, позиций в ожидании нет', 'клиент'),
            $asked === [] && $refusedByUs > 0 => $out('Закрыть: не можем предложить', 'по всем позициям мы отказали', 'никто'),
            $asked === [] && $hard['documents'] === [] => $out('Закрыть: не заявка', 'клиент ничего не просил', 'никто'),
            default => $out('Проверить: не видно', 'открытых дел и документов нет', 'не видно'),
        };
    }

    /**
     * Чего ждём от клиента и поставщика, по порядку: оплата, ответ на наш вопрос, решение по КП, цена поставщика.
     *
     * @return list<array{verb: string, turn: string, about: string, close: ?string}>
     */
    private function waiting(array $hard, array $soft, array $open, array $asked, \Closure $kind, array $letterAt, array $waitSupplier, array $pending): array
    {
        $T = (string) $hard['T'];
        $norm = fn (string $k, float $d) => (float) ($this->norms[$k] ?? $d);
        $close = fn (string $k, int $d) => (int) ($this->close[$k] ?? $d);
        $max = function (?string ...$xs): ?string {
            $xs = array_filter($xs);

            return $xs === [] ? null : max($xs);
        };
        $reminded = fn (string $about) => $max(...array_map(fn ($r) => str_starts_with((string) ($r['about'] ?? ''), $about) ? ($letterAt[(string) ($r['letter'] ?? '')] ?? null) : null, array_values((array) ($soft['reminders'] ?? []))));
        $lastClient = $max(...array_map(fn ($l) => in_array($l['who'], ['client', 'other'], true) && empty($l['foreign']) ? (string) $l['at'] : null, array_values($hard['letters'])));
        // Порог вышел, клиент в это окно не писал, после нашего напоминания прошла пауза.
        $closeDue = fn (?string $since, int $n, ?string $remindedAt, string $what): ?string => $this->due($since, $n, $T)
            && ! ($lastClient !== null && $lastClient > $since && ! $this->due($lastClient, $n, $T))
            && ! ($remindedAt !== null && ! $this->due($remindedAt, $close('reminder_grace_days', 3), $T))
            ? $what.' более '.$n.' раб. дн.; '.($remindedAt !== null ? 'напоминали '.$remindedAt : 'напоминаний не было') : null;
        $latest = function (array $docs): ?array {
            usort($docs, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

            return $docs === [] ? null : end($docs);
        };
        $res = [];
        $promise = null;
        foreach ($open as $t) {
            if (($t['kind'] ?? '') === 'обещание клиента' && (empty($t['due']) || (string) $t['due'] >= mb_substr($T, 0, 10))) {
                $promise = $t;
                break;
            }
        }
        $promised = $promise !== null ? ' — клиент обещал: '.($promise['about'] ?? '') : '';
        $unpaid = $latest(array_filter($hard['documents'], fn ($d) => $d['type'] === 'счёт' && empty($d['paid']) && (string) $d['at'] <= $T));
        if ($unpaid !== null) {
            $rem = $reminded('счёт');
            $due = $promise === null && ! empty($unpaid['expires']) && self::days($T, (string) $unpaid['expires']) <= $norm('payment_due', 1) && ! ($rem !== null && $rem > $unpaid['at']);
            $res[] = ['verb' => $due ? 'Напомнить об оплате' : 'Ждать клиента', 'turn' => 'клиент', 'close' => $closeDue((string) $unpaid['at'], $close('invoice_days', 5), $rem, 'счёт не оплачен'),
                'about' => 'оплата счёта №'.$unpaid['number'].(! empty($unpaid['expires']) ? ' до '.$unpaid['expires'] : '').$promised];
        }
        foreach ($kind('наш вопрос') as $q) {
            $openedAt = $letterAt[(string) ($q['opened'] ?? '')] ?? null;
            $since = $max($openedAt, $reminded('вопрос'));
            $res[] = ['verb' => $since !== null && self::days($since, $T) >= $norm('client_answer', 2) ? 'Напомнить про уточнение' : 'Ждать клиента', 'turn' => 'клиент',
                'close' => $closeDue($openedAt, $close('clarification_days', 4), $reminded('вопрос'), 'нет ответа на уточнение'),
                'about' => ($q['about'] ?? '').($since !== null ? ' — ждём с '.$since : '')];
        }
        $kp = $latest(array_filter($hard['documents'], fn ($d) => $d['type'] === 'КП' && (string) $d['at'] <= $T));
        if ($kp !== null && $unpaid === null && in_array('quoted', array_column($asked, 'state'), true)) {
            $since = (string) $max((string) $kp['at'], $reminded('КП'));
            $res[] = ['verb' => $promise === null && self::days($since, $T) >= $norm('quote_decision', 3) ? 'Напомнить клиенту о КП' : 'Ждать клиента', 'turn' => 'клиент',
                'close' => $promise !== null ? null : $closeDue((string) $kp['at'], $close('quote_days', 5), $reminded('КП'), 'нет решения по КП'),
                'about' => 'решение по КП №'.$kp['number'].' — ждём с '.$since.$promised];
        }
        if ($waitSupplier !== [] || $pending !== []) {
            usort($pending, fn ($a, $b) => strcmp((string) $a['asked_at'], (string) $b['asked_at']));
            $s = $pending[0] ?? null;
            $late = $s !== null && ! str_contains((string) $s['who'], 'QuoteParts') && self::days((string) $s['asked_at'], $T) >= $norm('supplier_price', 2);
            $res[] = ['verb' => $late ? 'Напомнить поставщику' : 'Ждать поставщика', 'turn' => 'поставщик', 'close' => null, 'about' => $s !== null ? $s['who'].' — ждём с '.$s['asked_at'] : 'сбор цен'];
        }

        return $res;
    }

    /** Состояние позиции на момент T: сроки поставщиков и цены приходят позже, чем снят факт. */
    private function stateAt(array $p, string $T): string
    {
        $asked = array_filter($p['asked'] ?? [], fn ($a) => (string) $a['at'] <= $T) !== [];
        $priced = array_filter($p['prices'] ?? [], fn ($x) => empty($x['refused']) && (string) $x['at'] <= $T) !== [];
        $state = (string) $p['state'];
        if ($state === 'supplier_price' && ! $priced) {
            return $asked ? 'waiting_supplier' : 'matched_noprice';
        }
        if ($state === 'ask_more') {
            if (! $asked) {
                return 'matched_noprice';
            }
            if (preg_match('/срок вышел (\d\d)\.(\d\d)/u', (string) $p['state_label'], $m) && mb_substr($T, 5, 5) < $m[2].'-'.$m[1]) {
                return 'waiting_supplier';
            }
        }

        return $state === 'waiting_supplier' && ! $asked ? 'matched_noprice' : $state;
    }

    /** Какой документ просят. Модель иногда не называет его — тогда по словам просьбы. */
    private static function docOf(array $t): ?string
    {
        $text = ($t['about'] ?? '').' '.($t['quote'] ?? '');

        return ($t['doc'] ?? null) ?: match (true) {
            preg_match('/исправ|переделать|заменить в (?:счёт|счет|кп)/iu', $text) === 1 => 'исправить документ',
            preg_match('/сч[её]т(?!чик)/iu', $text) === 1 => 'счёт',
            preg_match('/\bКП\b|коммерческ|\bцен|стоимост|\bprice/iu', $text) === 1 => 'КП',
            default => null,
        };
    }

    private static function rank(string $state): int
    {
        $i = array_search($state, self::RANK, true);

        return $i === false ? 99 : $i;
    }

    private function due(?string $since, int $n, string $T): bool
    {
        if ($since === null || $since === '' || $n <= 0) {
            return false;
        }

        return mb_substr($T, 0, 10) >= ($this->addBusinessDays !== null ? ($this->addBusinessDays)($since, $n) : self::weekdays($since, $n));
    }

    private static function weekdays(string $at, int $n): string
    {
        $d = new \DateTimeImmutable(mb_substr($at, 0, 10));
        while ($n > 0) {
            $d = $d->modify('+1 day');
            $n -= (int) $d->format('N') < 6 ? 1 : 0;
        }

        return $d->format('Y-m-d');
    }

    private static function days(string $a, string $b): float
    {
        return ((new \DateTimeImmutable($b))->getTimestamp() - (new \DateTimeImmutable($a))->getTimestamp()) / 86400;
    }
}
