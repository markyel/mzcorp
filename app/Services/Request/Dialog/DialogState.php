<?php

namespace App\Services\Request\Dialog;

/**
 * Состояние пошагового разбора переписки заявки и правила кода поверх ответа решающей модели.
 *
 * Заявка — сессия писем; письмо — цели сторон (приобрести ↔ продать, опознать ↔ раскрыть, оплатить ↔ получить_оплату,
 * получить_товар ↔ поставить …) над предметами. Позиции (P1…) заводит и меняет модель по тексту писем — не парсер:
 * модель видит только то, что было известно к моменту письма. Открытые цели (G1…) — кто чего ждёт; ответ закрывает
 * цель другой стороны той же пары (клиент или конкретный поставщик).
 *
 * Правила кода — там, где модель путается, а смысл однозначен; каждое найдено разбором расхождений на 30 заявках
 * корпуса (02.12.2026, пошаговые прогоны v9 → v14: ошибок, меняющих картину, 25 → 5). Без БД — тесты в
 * tests/Unit/Request/DialogStateTest.php.
 */
final class DialogState
{
    /** Версия правил: другая — состояние пересобирается с первого письма. */
    public const VERSION = 1;

    /** Цели, которые ждут ответа другой стороны. */
    public const OPENING = ['приобрести', 'опознать', 'оплатить', 'получить_оплату', 'получить_товар', 'оформить', 'продать', 'изменить_предмет'];

    /** Как ответ закрывает цель: эти — закрыта. */
    public const CLOSING = ['полностью', 'отказ', 'отложено'];

    public const WHO = ['client' => 'клиент', 'other' => 'клиент (коллега)', 'we_client' => 'мы → клиенту', 'we_supplier' => 'мы → поставщику', 'supplier' => 'поставщик'];

    /** @var array<string, array{name: string, qty: string, details: string, history: list<string>, gone: bool}> */
    public array $positions = [];

    public int $pn = 0;

    /** @var array<string, array{msg: int, sender: string, goal: string, op: ?string, subjects: list<string>, details: list<string>, how: string, missing: ?string, by: ?int, closed: bool, party: string}> */
    public array $goals = [];

    public int $gn = 0;

    /** @var array<string, string> «КП 373699» => строки документа */
    public array $docs = [];

    /** @var array<int, array{sender: string, who: string, letter: string, party: string}> суть прежних писем по номеру */
    public array $seen = [];

    /** @var list<string> что сделал код по текущему письму */
    private array $log = [];

    public static function fromArray(?array $a): self
    {
        $s = new self();
        if ($a === null || (int) ($a['version'] ?? 0) !== self::VERSION) {
            return $s;
        }
        $s->positions = (array) ($a['positions'] ?? []);
        $s->pn = (int) ($a['pn'] ?? 0);
        $s->goals = (array) ($a['goals'] ?? []);
        $s->gn = (int) ($a['gn'] ?? 0);
        $s->docs = (array) ($a['docs'] ?? []);
        $s->seen = [];
        foreach ((array) ($a['seen'] ?? []) as $no => $x) {
            $s->seen[(int) $no] = $x;
        }

        return $s;
    }

    public function toArray(): array
    {
        return ['version' => self::VERSION, 'positions' => $this->positions, 'pn' => $this->pn, 'goals' => $this->goals,
            'gn' => $this->gn, 'docs' => $this->docs, 'seen' => $this->seen];
    }

    // ── Стороны ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Кто пишет: клиент (и его коллеги), мы, поставщик. */
    public static function sender(string $who): string
    {
        return in_array($who, ['client', 'other'], true) ? 'клиент' : ($who === 'supplier' ? 'поставщик' : 'мы');
    }

    /**
     * Пара сторон: «клиент» или «поставщик <домен>». Письмо отвечает только целям своей пары: счёт одного поставщика не
     * закрывает запрос другому, письмо поставщика — не ответ на просьбу клиента.
     *
     * @param  list<string>  $toExternal  внешние адресаты нашего письма
     */
    public static function party(string $who, string $from, array $toExternal): string
    {
        if (in_array($who, ['client', 'other', 'we_client'], true)) {
            return 'клиент';
        }
        $addr = $who === 'supplier' ? $from : ($toExternal[0] ?? '?');

        return 'поставщик '.strtolower(substr((string) strrchr(trim($addr), '@'), 1));
    }

    public static function isOpen(array $g): bool
    {
        return ! in_array($g['how'], self::CLOSING, true) && ! $g['closed'];
    }

    /** @return list<string> позиции среди предметов */
    public static function pOf(array $subjects): array
    {
        return array_values(array_filter($subjects, fn ($s) => preg_match('/^P\d+$/', (string) $s) === 1));
    }

    // ── Вход решающей модели ─────────────────────────────────────────────────────────────────────────────────

    /** Последнее письмо другой стороны той же пары — шагу 0, чтобы понять короткий ответ («220»). */
    public function essenceContext(string $sender, string $party): ?string
    {
        foreach (array_reverse($this->seen, true) as $no => $x) {
            if ($x['sender'] !== $sender && $x['party'] === $party) {
                return "#{$no} · {$x['who']}:\n{$x['letter']}";
            }
        }

        return null;
    }

    /** Документы письма (наши КП / счета строками из системы) — в состояние. */
    public function addDocs(array $docs): void
    {
        foreach ($docs as $d) {
            [$k, $v] = array_pad(explode(': ', (string) $d, 2), 2, '');
            $this->docs[$k] = $v;
        }
    }

    /** Суть письма для модели: текст по делу, вложения по делу, наши документы. */
    public static function letterText(array $essence): string
    {
        return (($essence['text'] ?? '') !== '' ? $essence['text'] : '(текста по делу нет)')
            .(! empty($essence['files']) ? "\n[вложено по делу: ".implode(' | ', array_map(fn ($f) => ($f['name'] ?? '?').': '.($f['what'] ?? ''), $essence['files'])).']' : '')
            .(! empty($essence['docs']) ? "\n[вложен наш документ: ".implode(' | ', $essence['docs']).']' : '');
    }

    /**
     * Ввод решающей модели по письму. Запоминает суть письма (после построения контекста — своё письмо в контекст не идёт).
     *
     * @return string user-сообщение
     */
    public function prompt(string $code, int $no, string $at, string $who, string $from, string $sender, string $party, string $letter): string
    {
        $alive = array_filter($this->positions, fn ($p) => ! $p['gone']);
        $posTxt = $alive ? implode("\n", array_map(fn ($id, $p) => "{$id} — {$p['name']}".($p['qty'] ? " — {$p['qty']}" : '').($p['details'] ? " ({$p['details']})" : '').' · история: '.implode('; ', $p['history']), array_keys($alive), $alive))
            : '— позиций ещё нет';
        $other = [];
        $openTxt = [];
        foreach ($this->goals as $id => $g) {
            if (! self::isOpen($g)) {
                continue;
            }
            $openTxt[] = "{$id} · письмо #{$g['msg']} · {$g['sender']}".($g['party'] !== 'клиент' ? " ({$g['party']})" : '').": {$g['goal']}".($g['op'] ? ":{$g['op']}" : '')
                .' ['.implode(', ', $g['subjects']).']'.($g['details'] ? ' · '.implode('; ', $g['details']) : '')
                .($g['how'] !== '' ? " · сейчас: {$g['how']}".($g['missing'] ? " (не хватает: {$g['missing']})" : '')." (#{$g['by']})" : '');
            if ($g['sender'] !== $sender && $g['party'] === $party) {
                $other[] = $id;
            }
        }
        $docTxt = $this->docs ? implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($this->docs), $this->docs)) : '— нет';
        // Все письма другой стороны после нашего последнего (не больше трёх) — то, на что отвечают.
        $prevs = [];
        foreach (array_reverse($this->seen, true) as $pi => $px) {
            if ($px['sender'] === $sender && $prevs !== []) {
                break;
            }
            if ($px['sender'] !== $sender && $px['party'] === $party) {
                array_unshift($prevs, "#{$pi} · {$px['who']}:\n{$px['letter']}");
            }
            if (count($prevs) >= 3) {
                break;
            }
        }
        $this->seen[$no] = ['sender' => $sender, 'who' => self::WHO[$who] ?? $who, 'letter' => $letter, 'party' => $party];

        return "Заявка {$code}.\nПОЗИЦИИ:\n{$posTxt}\nДОКУМЕНТЫ:\n{$docTxt}\nОТКРЫТЫЕ ЦЕЛИ:\n".($openTxt ? implode("\n", $openTxt) : '— нет')
            ."\nОТВЕТЬ В answers ПО ЦЕЛЯМ: ".($other ? implode(', ', $other) : '— нет')
            .($prevs !== [] ? "\n\nПОСЛЕДНИЕ письма другой стороны (суть, для контекста):\n".implode("\n\n", $prevs) : '')
            ."\n\nНОВОЕ письмо #{$no} {$at} · ".(self::WHO[$who] ?? $who).($who === 'supplier' ? " ({$from})" : '').":\n{$letter}";
    }

    /** Письмо поставщика своему заводу (мы в копии): в модель не идёт, картину не меняет. */
    public function internal(int $no, string $who, string $sender, string $party): array
    {
        $this->seen[$no] = ['sender' => $sender, 'who' => self::WHO[$who] ?? $who, 'letter' => '(переписка поставщика со своим заводом)', 'party' => $party];

        return ['log' => ['поставщик → своему заводу, мы в копии: внутреннее'], 'events' => [['goal' => 'внутреннее', 'op' => null, 'subjects' => [], 'fulfills' => []]]];
    }

    // ── Ответ модели → состояние ─────────────────────────────────────────────────────────────────────────────

    /**
     * Применить ответ модели по письму: позиции, ответы на открытые цели, новые цели — и правила кода поверх.
     *
     * @param  array{text: string, docs: list<string>}  $essence  суть письма (шаг 0)
     * @param  string  $letter  суть одной строкой — то, что видела модель (цена поставщика бывает в описании картинки)
     * @param  array  $a  ответ модели (events, answers, positions_ops, kp_map)
     * @return array{log: list<string>, events: list<array>}
     */
    public function apply(int $no, string $who, string $sender, string $party, array $essence, string $letter, array $a): array
    {
        $this->log = [];
        $text = (string) ($essence['text'] ?? '');
        $docs = (array) ($essence['docs'] ?? []);
        $goals = &$this->goals;
        $P = &$this->positions;

        // Отказ / убрать от клиента — только при словах отказа в тексте. «Жаль, что не можете предложить мотор» — не
        // отказ: клиент неверно понял нас, позиция остаётся, наш вопрос — открыт.
        if ($sender === 'клиент' && ! preg_match('/не\s+нужн|не\s+надо|убер|убрать|исключ|откаж|отказ|неактуальн|не\s+актуальн|купили|приобрели|не\s+будем|не\s+интересн|отмен|(?<!\p{L})отбой(?!\p{L})/iu', $text)) {
            $nOps = count((array) ($a['positions_ops'] ?? []));
            $a['positions_ops'] = array_values(array_filter((array) ($a['positions_ops'] ?? []), fn ($op) => ($op['op'] ?? '') !== 'убрать'));
            $a['events'] = array_values(array_filter((array) ($a['events'] ?? []), fn ($e) => ! (($e['goal'] ?? '') === 'изменить_предмет' && ($e['op'] ?? '') === 'убрать')
                && ! (($e['goal'] ?? '') === 'решить_о_покупке' && ($e['op'] ?? '') === 'отказ')));
            foreach ((array) ($a['answers'] ?? []) as $gid => $x) {
                // Только отказ от нашего предложения; «нет фото» на наш вопрос — законный отказ и без таких слов.
                if (is_array($x) && ($x['how'] ?? '') === 'отказ' && ($goals[$gid]['goal'] ?? '') === 'продать') {
                    $a['answers'][$gid]['how'] = 'не_касается';
                    $this->log[] = "{$gid}: «отказ» без слов отказа в тексте — не засчитан";
                }
            }
            if (count($a['positions_ops']) < $nOps) {
                $this->log[] = '«убрать» без слов отказа в тексте — позиция остаётся';
            }
        }

        // Позиции.
        $moved = [];    // старый id => новые id (цели переезжают); '+' — заведённые
        $changedP = []; // уточнённые позиции
        $dupIds = [];   // позиции, которые модель завела повторно
        foreach ((array) ($a['positions_ops'] ?? []) as $op) {
            if (! is_array($op)) {
                continue;
            }
            $o = (string) ($op['op'] ?? '');
            $id = (string) ($op['id'] ?? '');
            if ($o === 'добавить') {
                // Повтор той же позиции (клиент «повторно обращается» тем же списком) — не новая позиция. Сравниваем с
                // позициями прежних писем (в одном письме одинаковых не бывает), знак «-» значим: «-1» ≠ «1».
                $nm = self::norm((string) ($op['name'] ?? ''));
                $dup = $nm === '' ? null : array_key_first(array_filter($P, fn ($p) => ! $p['gone'] && ! in_array("#{$no} заведена", $p['history'], true) && self::norm($p['name']) === $nm));
                if ($dup !== null) {
                    $this->log[] = "повтор позиции {$dup} «{$P[$dup]['name']}» — не заводим заново";
                    $dupIds[] = $dup;

                    continue;
                }
                $nid = 'P'.(++$this->pn);
                $P[$nid] = ['name' => (string) ($op['name'] ?? ''), 'qty' => (string) ($op['qty'] ?? ''), 'details' => self::str($op['details'] ?? ''), 'history' => ["#{$no} заведена"], 'gone' => false];
                $moved['+'][] = $nid;
                $this->log[] = "+ {$nid} {$P[$nid]['name']} — {$P[$nid]['qty']}";
            } elseif ($o === 'разделить' && isset($P[$id])) {
                foreach ((array) ($op['into'] ?? []) as $x) {
                    $nid = 'P'.(++$this->pn);
                    $P[$nid] = ['name' => (string) ($x['name'] ?? ''), 'qty' => (string) ($x['qty'] ?? ''), 'details' => self::str($x['details'] ?? ''), 'history' => ["#{$no} выделена из {$id}"], 'gone' => false];
                    $moved[$id][] = $nid;
                }
                $P[$id]['gone'] = true;
                $this->log[] = "{$id} разделена → ".implode(', ', $moved[$id] ?? []);
            } elseif (in_array($o, ['изменить', 'заменить'], true) && isset($P[$id])) {
                foreach (['name', 'qty', 'details'] as $k) {
                    if (! empty($op[$k])) {
                        $P[$id][$k] = self::str($op[$k]);
                    }
                }
                $P[$id]['history'][] = "#{$no} уточнена";
                $changedP[] = $id;
                $this->log[] = "{$id} уточнена: {$P[$id]['name']} — {$P[$id]['qty']}";
            } elseif ($o === 'объединить' && isset($P[$id])) {
                $P[$id]['gone'] = true;
                $into = (string) ($op['into_id'] ?? '');
                if (isset($P[$into])) {
                    $P[$into]['history'][] = "#{$no} вобрала {$id}";
                    $moved[$id] = [$into];
                }
                $this->log[] = "{$id} объединена с {$into}";
            } elseif (in_array($o, ['убрать', 'отложить'], true) && isset($P[$id])) {
                $P[$id]['gone'] = true;
                $P[$id]['history'][] = "#{$no} ".($o === 'убрать' ? 'убрана' : 'отложена');
                $this->log[] = "{$id} ".($o === 'убрать' ? 'убрана' : 'отложена');
            }
        }
        // Цели переезжают на новые позиции.
        foreach ($goals as &$g) {
            $subj = [];
            foreach ($g['subjects'] as $s) {
                array_push($subj, ...($moved[$s] ?? [$s]));
            }
            $g['subjects'] = array_values(array_unique($subj));
        }
        unset($g);

        // Ответы на открытые цели другой стороны своей пары.
        $answered = [];
        $defers = array_filter((array) ($a['events'] ?? []), fn ($e) => ($e['goal'] ?? '') === 'изменить_предмет' && ($e['op'] ?? '') === 'отложить') !== [];
        foreach ((array) ($a['answers'] ?? []) as $gid => $x) {
            $how = is_array($x) ? (string) ($x['how'] ?? '') : '';
            if (! isset($goals[$gid]) || $how === '' || $how === 'не_касается' || $goals[$gid]['sender'] === $sender || $goals[$gid]['party'] !== $party) {
                continue;
            }
            // Письмо откладывает — «отказ» на наше предложение в нём же значит «отложено», а не проигрыш.
            if ($how === 'отказ' && $defers) {
                $this->log[] = "{$gid}: «отказ» при «отложить» в том же письме → отложено";
                $how = 'отложено';
            }
            $goals[$gid]['how'] = $how;
            $goals[$gid]['missing'] = is_array($x['missing'] ?? null) ? implode('; ', $x['missing']) : (isset($x['missing']) ? (string) $x['missing'] : null);
            $goals[$gid]['by'] = $no;
            $answered[] = $gid;
            $this->log[] = "{$gid} ← {$how}".($goals[$gid]['missing'] ? " (не хватает: {$goals[$gid]['missing']})" : '');
        }

        // Покрытие КП считает код: позиции закрываемой покупки, которых нет в документе, — «частично».
        $covered = self::covered($a);
        if ($docs && ! empty($a['kp_map'])) {
            $this->log[] = 'КП покрывает: '.implode(', ', $covered);
            foreach ($goals as &$g) {
                if ($g['goal'] === 'приобрести' && $g['by'] === $no && $g['how'] === 'полностью') {
                    $miss = array_values(array_filter($g['subjects'], fn ($s) => isset($P[$s]) && ! $P[$s]['gone'] && ! in_array($s, $covered, true)));
                    if ($miss) {
                        $g['how'] = 'частично';
                        $g['missing'] = 'нет в КП: '.implode(', ', array_map(fn ($s) => "{$s} {$P[$s]['name']}", $miss));
                        $this->log[] = "покупка → частично ({$g['missing']})";
                    }
                }
            }
            unset($g);
        }

        $events = $this->normalizeEvents($no, $who, $sender, $party, $text, $docs, $letter, $a, $answered, $covered);
        $this->counterAnswered($no);

        // Новые цели. Изменение состава по позициям уже применено — цели не открывает (кроме заявки, документа, условия).
        $newBuy = false;
        $buyP = [];
        foreach ($events as $e) {
            if (in_array($e['goal'] ?? '', ['приобрести', 'изменить_предмет'], true)) {
                // Покупка или изменение состава в том же письме: «опознать» клиента рядом — деталь этой просьбы.
                $buyP = array_merge($buyP, self::pOf((array) ($e['subjects'] ?? [])), in_array('request', (array) ($e['subjects'] ?? []), true) ? array_keys($P) : []);
            }
        }
        $out = [];
        foreach ($events as $e) {
            $goal = (string) ($e['goal'] ?? '');
            $subjects = array_values(array_map(fn ($s) => is_string($s) ? $s : json_encode($s, JSON_UNESCAPED_UNICODE), (array) ($e['subjects'] ?? [])));
            // Отложил / убрал — никто никому ничего не должен: цель не открывается, а открытые цели по этим позициям
            // (его покупка, наше КП) — «отложено» и из «чей ход» выпадают.
            if ($goal === 'изменить_предмет' && in_array($e['op'] ?? '', ['отложить', 'убрать'], true) && $sender === 'клиент') {
                $hit = in_array('request', $subjects, true) ? null : self::pOf($subjects);
                foreach ($goals as $gid => &$g) {
                    if (self::isOpen($g) && $g['party'] === $party && in_array($g['goal'], ['приобрести', 'продать'], true)
                        && ($hit === null || (self::pOf($g['subjects']) !== [] && array_diff(self::pOf($g['subjects']), $hit) === []))) {
                        $g['how'] = 'отложено';
                        $g['by'] = $no;
                        $answered[] = $gid;
                        $this->log[] = "{$gid} отложено клиентом";
                    }
                }
                unset($g);
                $out[] = ['goal' => $goal, 'op' => $e['op'], 'subjects' => $subjects];

                continue;
            }
            if (! in_array($goal, self::OPENING, true) || ($goal === 'продать' && $sender !== 'мы')
                || ($goal === 'изменить_предмет' && array_diff($subjects, self::pOf($subjects)) === [])) {
                $out[] = ['goal' => $goal, 'op' => $e['op'] ?? null, 'subjects' => $subjects];

                continue;
            }
            // «Опознать» клиента рядом с его же «приобрести» по тем же позициям — деталь покупки.
            if ($goal === 'опознать' && $sender === 'клиент' && array_intersect(self::pOf($subjects), $buyP) !== []) {
                $this->log[] = 'снято «опознать» клиента: деталь его покупки';

                continue;
            }
            // Счёт выставлен и ждёт оплаты — «оплатить» клиента по нему новой цели не открывает: мяч и так у него.
            if ($goal === 'оплатить' && $sender === 'клиент') {
                $wait = array_filter($goals, fn ($g) => self::isOpen($g) && $g['goal'] === 'получить_оплату' && $g['sender'] === 'мы'
                    && (self::pOf($subjects) === [] || self::pOf($g['subjects']) === [] || array_intersect(self::pOf($subjects), self::pOf($g['subjects'])) !== []));
                if ($wait !== []) {
                    $this->log[] = '«оплатить» клиента при открытом нашем счёте — новой цели нет';
                    $out[] = ['goal' => 'пустое', 'op' => 'в_работе', 'subjects' => $subjects];

                    continue;
                }
            }
            // Та же сторона повторяет открытую цель по тому же предмету — напоминание / уточнение, новую не открываем.
            $same = $this->repeatOf($goal, $sender, $subjects, $dupIds);
            if ($same !== null) {
                $goals[$same]['details'] = array_values(array_unique(array_merge($goals[$same]['details'], array_map([self::class, 'str'], (array) ($e['details'] ?? [])))));
                $this->log[] = "повтор {$same} ({$goal}) — напоминание, новая цель не открыта";
                $out[] = ['goal' => 'пустое', 'op' => 'напоминание', 'subjects' => $subjects];

                continue;
            }
            $nid = 'G'.(++$this->gn);
            $newBuy = $newBuy || $goal === 'приобрести';
            // Новое КП / счёт заменяет прежнее открытое того же автора по тем же позициям.
            if (in_array($goal, ['продать', 'получить_оплату'], true)) {
                foreach ($goals as $gid => &$g) {
                    if (self::isOpen($g) && $g['sender'] === $sender && $g['goal'] === $goal
                        && (self::pOf($g['subjects']) === [] || self::pOf($subjects) === [] || array_intersect(self::pOf($g['subjects']), self::pOf($subjects)) !== [])) {
                        $g['closed'] = true;
                        $this->log[] = "{$gid} заменено новым ({$goal})";
                    }
                }
                unset($g);
            }
            $goals[$nid] = ['msg' => $no, 'sender' => $sender, 'goal' => $goal, 'op' => $e['op'] ?? null, 'subjects' => $subjects,
                'details' => array_merge(array_map([self::class, 'str'], (array) ($e['details'] ?? [])), ($goal === 'опознать' && ! empty($e['purpose'])) ? ['ЦЕЛЬ ВОПРОСА: '.self::str($e['purpose'])] : []),
                'how' => '', 'missing' => null, 'by' => null, 'closed' => false, 'party' => $party];
            $this->log[] = "открыта {$nid}: {$sender} {$goal} [".implode(', ', $subjects).']';
            $out[] = ['goal' => $goal, 'op' => $e['op'] ?? null, 'subjects' => $subjects];
        }

        $this->linkRules($no, $sender, $party, $text, $docs, $events, $answered);

        if (! $newBuy && ! empty($moved['+']) && $sender === 'клиент') {
            foreach (array_reverse($goals, true) as $gid => $g) {
                if ($g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && self::isOpen($g)) {
                    $goals[$gid]['subjects'] = array_values(array_unique(array_merge($g['subjects'], $moved['+'])));
                    $this->log[] = "в {$gid} добавлены ".implode(', ', $moved['+']);

                    break;
                }
            }
        }
        if ($sender === 'клиент') {
            $touched = array_values(array_unique(array_merge($changedP, ...array_values($moved))));
            if ($newBuy) {
                // Новое «приобрести» клиента заменяет его прежнее открытое — только если покрывает все его живые позиции.
                $last = array_key_last($goals);
                foreach ($goals as $gid => &$g) {
                    if ($gid !== $last && $g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && self::isOpen($g) && $g['msg'] !== $no
                        && self::pOf($g['subjects']) !== [] && array_diff(array_filter(self::pOf($g['subjects']), fn ($s) => isset($P[$s]) && ! $P[$s]['gone']), self::pOf($goals[$last]['subjects'])) === []) {
                        $g['closed'] = true;
                        $this->log[] = "{$gid} заменена новой покупкой {$last}";
                    }
                }
                unset($g);
            } elseif ($touched !== []) {
                // Клиент изменил состав — его покупка снова открыта.
                foreach (array_reverse(array_keys($goals)) as $gid) {
                    $g = $goals[$gid];
                    if ($g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && ! $g['closed'] && $g['how'] !== 'отказ'
                        && array_intersect(self::pOf($g['subjects']), $touched) !== []) {
                        $goals[$gid]['how'] = 'вновь открыта';
                        $goals[$gid]['missing'] = "состав изменён в #{$no}";
                        $goals[$gid]['by'] = $no;
                        $this->log[] = "{$gid} вновь открыта: состав изменён";

                        break;
                    }
                }
            }
        }

        // Ответы письма — к первому событию (для выгрузки и сверки).
        $ful = array_map(fn ($gid) => ['goal_id' => $gid, 'msg' => $goals[$gid]['msg'], 'goal' => $goals[$gid]['goal'], 'how' => $goals[$gid]['how'], 'missing' => $goals[$gid]['missing']], array_values(array_unique($answered)));
        if ($out === [] && $ful !== []) {
            $out[] = ['goal' => 'раскрыть', 'op' => null, 'subjects' => []];
        }
        foreach ($out as $i => &$x) {
            $x['fulfills'] = $i === 0 ? $ful : [];
        }
        unset($x);

        // Цель, все позиции которой ушли, закрыта сама.
        foreach ($goals as $gid => &$g) {
            $ps = self::pOf($g['subjects']);
            if ($ps && self::isOpen($g) && ! array_filter($ps, fn ($s) => isset($P[$s]) && ! $P[$s]['gone'])) {
                $g['closed'] = true;
                $this->log[] = "{$gid} снята: все её позиции ушли";
            }
        }
        unset($g);

        return ['log' => $this->log, 'events' => $out];
    }

    /**
     * События письма после правок кода: парные цели по стороне, «опознать» в ответе без вопроса, наш документ,
     * цена поставщика, просьба счёта, наш вопрос внутри письма с КП, предмет нашего КП, «получить_оплату» без счёта,
     * «оплатить» без слов о счёте.
     */
    private function normalizeEvents(int $no, string $who, string $sender, string $party, string $text, array $docs, string $letter, array $a, array $answered, array $covered): array
    {
        $goals = $this->goals;
        $events = array_values(array_filter((array) ($a['events'] ?? []), 'is_array'));
        // Парные цели — по стороне: покупатель «оплатить / получить_товар», продавец «получить_оплату / поставить».
        $buyer = $sender === 'клиент' || $who === 'we_supplier';
        $pair = $buyer ? ['получить_оплату' => 'оплатить', 'поставить' => 'получить_товар'] : ['оплатить' => 'получить_оплату', 'получить_товар' => 'поставить'];
        $plain = (string) preg_replace('~https?://\S+~u', '', $text);   // «?» в ссылке — не вопрос
        $asks = preg_match('/\?|прошу|просьба|просим|пришлите|направьте|вышлите|уточните|подскажите|сообщите|укажите|напишите|пожалуйста|нужн[аоы]? ли/iu', $plain) === 1;
        // «Адрес верно», «фото — лишь пример» в ответ на наш вопрос — не вопрос. Свои просьбы без знака вопроса
        // («необходимо фото», «хорошо бы зав. номер») — настоящие «опознать», их не трогаем.
        $answersQuestion = array_filter($answered, fn ($gid) => $goals[$gid]['goal'] === 'опознать' && in_array($goals[$gid]['how'], ['полностью', 'частично'], true)) !== [];
        foreach ($events as &$e) {
            $g0 = (string) ($e['goal'] ?? '');
            if (isset($pair[$g0])) {
                $this->log[] = "{$g0} → {$pair[$g0]} (сторона: ".($buyer ? 'покупатель' : 'продавец').')';
                $e['goal'] = $pair[$g0];
            }
            if (($e['goal'] ?? '') === 'опознать' && ! $asks && $answersQuestion) {
                $this->log[] = '«опознать» в ответе на вопрос, без вопроса в тексте → раскрыть';
                $e['goal'] = 'раскрыть';
            }
        }
        unset($e);
        $has = fn (string $goal) => array_filter($events, fn ($e) => ($e['goal'] ?? '') === $goal) !== [];
        $positionsOf = function () use (&$events): array {
            $ps = [];
            foreach ($events as $e) {
                $ps = array_merge($ps, self::pOf((array) ($e['subjects'] ?? [])));
            }

            return array_values(array_unique($ps));
        };
        // Наше письмо с КП / счётом — это «продать» / «получить_оплату», даже если модель назвала иначе; сам документ и
        // есть изменение, отдельное «изменить_предмет» от нас не открываем.
        if ($sender === 'мы' && $docs) {
            $events = array_values(array_filter($events, fn ($e) => ($e['goal'] ?? '') !== 'изменить_предмет'));
            foreach ($docs as $d) {
                [$dk] = explode(': ', (string) $d, 2);
                $need = str_starts_with($dk, 'счёт') ? 'получить_оплату' : 'продать';
                if (! $has($need)) {
                    $this->log[] = "наш документ «{$dk}» → добавлено «{$need}»";
                    $events[] = ['goal' => $need, 'op' => null, 'subjects' => array_merge($covered, ["doc:{$dk}"]), 'details' => []];
                }
            }
        }
        // Поставщик назвал цену («622,20 евро», «22.20 USD» — и в описании картинки КП) — это его предложение.
        if ($sender === 'поставщик' && ! $has('продать') && preg_match('/\d[\d\s]*(?:[.,]\d+)?\s*(?:евро|eur\b|€|usd\b|\$|руб|₽|cny|юан)/iu', $letter)) {
            $this->log[] = 'цена поставщика в тексте → добавлено «продать»';
            $events[] = ['goal' => 'продать', 'op' => null, 'subjects' => $positionsOf(), 'details' => ['цена в письме']];
        }
        // Клиент прямо просит счёт («выставить счёт», «пришлите счёт», «счёт на оплату»), а модель видит только покупку.
        if ($sender === 'клиент' && ! $has('оплатить')
            && preg_match('/(выстав\p{L}*|пришлите|направьте|вышлите|прошу)[\s,]+(\p{L}+[\s,]+){0,2}сч[её]т|сч[её]т\p{L}*\s+(на\s+оплату|пришлите|выставьте|выставите)/iu', $text)) {
            $this->log[] = 'просьба счёта в тексте → добавлено «оплатить»';
            $events[] = ['goal' => 'оплатить', 'op' => null, 'subjects' => $positionsOf() ?: ['request'], 'details' => ['просит счёт']];
        }
        // Наш вопрос клиенту внутри письма с КП («Необходимо снять допник и прислать фото с маркировкой») модель часто не
        // видит за «продать»: «?» или просьба + слово о данных (фото, маркировка, табличка, номер, размер) — «опознать».
        if ($sender === 'мы' && $party === 'клиент' && ! $has('опознать')
            && (str_contains($plain, '?') || (preg_match('/пришл|прислать|присылайте|нужн|необходим|просьба|прошу|уточните|пожалуйста/iu', $plain)
                && preg_match('/фото|маркировк|табличк|шильд|паспорт|номер|размер/iu', $plain)))) {
            $this->log[] = 'наш вопрос клиенту в тексте → добавлено «опознать»';
            $events[] = ['goal' => 'опознать', 'op' => null, 'subjects' => ['request'], 'details' => [mb_substr($plain, 0, 200)], 'purpose' => 'получить данные, о которых спросили в письме'];
        }
        // Предмет нашего «продать» с документом — все позиции, которые закрывают его строки, а не только новые: иначе
        // новая версия КП не заменит прежнюю.
        if ($sender === 'мы' && $docs && $covered !== []) {
            foreach ($events as &$e) {
                if (in_array($e['goal'] ?? '', ['продать', 'получить_оплату'], true)) {
                    $e['subjects'] = array_values(array_unique(array_merge($covered, array_diff((array) ($e['subjects'] ?? []), self::pOf((array) ($e['subjects'] ?? []))))));
                }
            }
            unset($e);
        }
        // «Получить_оплату» от нас — только когда в письме есть наш счёт: КП не счёт.
        if ($sender === 'мы' && ! array_filter($docs, fn ($d) => str_starts_with((string) $d, 'счёт'))) {
            $before = count($events);
            $events = array_values(array_filter($events, fn ($e) => ($e['goal'] ?? '') !== 'получить_оплату'));
            if (count($events) < $before) {
                $this->log[] = 'снято «получить_оплату»: счёта в письме нет';
            }
        }
        // «Оплатить» клиента — только когда он говорит о счёте / оплате / реквизитах; «пришлите КП» — это «приобрести».
        if ($sender === 'клиент' && ! preg_match('/сч[её]т|оплат|реквизит|платёж|платеж|п\/п/iu', $text)) {
            foreach ($events as &$e) {
                if (($e['goal'] ?? '') === 'оплатить') {
                    $this->log[] = '«оплатить» без слов о счёте и оплате → приобрести';
                    $e['goal'] = 'приобрести';
                }
            }
            unset($e);
        }

        return $events;
    }

    /** Та же сторона повторяет открытую цель по тому же предмету: id прежней цели или null. */
    private function repeatOf(string $goal, string $sender, array $subjects, array $dupIds): ?string
    {
        $same = null;
        foreach ($this->goals as $gid => $g) {
            if (! self::isOpen($g) || $g['sender'] !== $sender || $g['goal'] !== $goal || in_array($goal, ['продать', 'получить_оплату'], true)) {
                continue;
            }
            $a1 = self::pOf($g['subjects']);
            // Позиции, которые модель завела повторно, — те же, что уже есть.
            $b1 = $goal === 'приобрести' && $dupIds !== [] && array_filter(self::pOf($subjects), fn ($s) => ! isset($this->positions[$s])) !== [] ? $dupIds : self::pOf($subjects);
            if ($goal === 'приобрести' && ($a1 === [] || array_diff($b1, $a1) !== [])) {
                continue;   // новая покупка, а не повтор
            }
            sort($a1);
            sort($b1);
            $other = fn ($x) => mb_strtolower(mb_substr(implode(' ', array_diff($x, self::pOf($x))), 0, 12));
            if ($a1 === $b1 && ($a1 !== [] || $other($g['subjects']) === $other($subjects))) {
                $same = $gid;
            }
        }

        return $same;
    }

    /**
     * Встречную цель исполнили — ход по цели, на которую ответили встречной, снова у её адресата:
     * мы попросили фото, клиент прислал — снова наш ход по его покупке (MZ2026-05496: после фото тень держала ход
     * за клиентом). Встречная — цель, открытая тем же письмом, которым родительской ответили «встречная_цель».
     */
    private function counterAnswered(int $no): void
    {
        foreach ($this->goals as $cid => $c) {
            // Только исполненную: «отказ» на наш вопрос — то «фото нет», то отбой по позиции (MZ2026-04273, слов отказа
            // нет) — по нему не понять, чей ход; остаётся как было.
            if ($c['by'] !== $no || $c['how'] !== 'полностью') {
                continue;
            }
            // Спрашивали про позиции, от которых клиент в ответ отказался (MZ2026-04273: заводской номер для панели —
            // «панель сделаем сами»), — вопрос снят вместе с ними, по остальному ход не меняется.
            $asked = self::pOf($c['subjects']);
            if ($asked !== [] && array_filter($asked, fn ($s) => isset($this->positions[$s]) && ! $this->positions[$s]['gone']) === []) {
                continue;
            }
            foreach ($this->goals as $pid => $p) {
                // Позиции цели убраны (MZ2026-04064: на наш вопрос клиент ответил «отбой») — возвращать нечего.
                $live = array_filter(self::pOf($p['subjects']), fn ($s) => isset($this->positions[$s]) && ! $this->positions[$s]['gone']);
                if ($pid !== $cid && ! $p['closed'] && $p['how'] === 'встречная_цель' && $p['by'] === $c['msg']
                    && $p['sender'] !== $c['sender'] && $p['party'] === $c['party'] && ($live !== [] || self::pOf($p['subjects']) === [])) {
                    // Встречной было наше предложение («КП с аналогом — проверьте, подойдёт ли»), и клиент его принял —
                    // покупка исполнена, а не снова наш ход (MZ2026-04922). Просьба счёта на принятое КП — наоборот,
                    // снова наш ход: счёт.
                    if ($c['goal'] === 'продать' && $p['goal'] === 'приобрести') {
                        [$this->goals[$pid]['how'], $this->goals[$pid]['missing'], $this->goals[$pid]['by']] = ['полностью', null, $no];
                        $this->log[] = "{$pid} исполнена: клиент принял наше предложение {$cid}";

                        continue;
                    }
                    [$this->goals[$pid]['how'], $this->goals[$pid]['missing'], $this->goals[$pid]['by']] = ['вновь открыта', "ответ на встречную {$cid} в #{$no}", $no];
                    $this->log[] = "{$pid} вновь открыта: ответ на встречную {$cid}";
                }
            }
        }
    }

    /** Связи, которые модель пропускает, а по смыслу они однозначны (разбор расхождений v13–v14). */
    private function linkRules(int $no, string $sender, string $party, string $text, array $docs, array $events, array &$answered): void
    {
        $goals = &$this->goals;
        $has = fn (string $goal) => array_filter($events, fn ($e) => ($e['goal'] ?? '') === $goal) !== [];
        $unanswered = fn ($g, $gid) => self::isOpen($g) && $g['party'] === $party && ! in_array($gid, $answered, true);
        $link = function (string $gid, string $how, string $why) use (&$goals, &$answered, $no) {
            $goals[$gid]['how'] = $how;
            $goals[$gid]['missing'] = $how === 'полностью' ? null : ($goals[$gid]['missing'] ?? null);
            $goals[$gid]['by'] = $no;
            $answered[] = $gid;
            $this->log[] = "{$gid} ← {$how} ({$why})";
        };
        $hasInvoice = array_filter($docs, fn ($d) => str_starts_with((string) $d, 'счёт')) !== [];

        if ($sender === 'мы') {
            foreach ($goals as $gid => $g) {
                if ($g['goal'] !== 'оплатить' || $g['sender'] !== 'клиент' || ! $unanswered($g, $gid)) {
                    continue;
                }
                if ($hasInvoice) {
                    // Наш счёт исполняет просьбу клиента о счёте.
                    $link($gid, 'полностью', 'наш счёт на просьбу счёта');
                } elseif ($has('продать')) {
                    // Клиент просил счёт, а мы прислали КП («вы выбрали неправильную позицию»): счёт после согласия.
                    $goals[$gid]['missing'] = 'сначала согласовать КП';
                    $link($gid, 'встречная_цель', 'на просьбу счёта — КП на согласование');
                }
            }
            // Наш счёт — ответ и на саму покупку: «сделайте счёт и подскажите сроки» закрывало «оплатить», а «приобрести»
            // оставалось нашим долгом (MZ2026-04069, сверка 04.12.2026).
            if ($hasInvoice) {
                foreach ($goals as $gid => $g) {
                    if ($g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && $unanswered($g, $gid)) {
                        $link($gid, 'полностью', 'наш счёт на покупку');
                    }
                }
            }
            // Просьба счёта исполнена — дальше ждём оплату, даже если счёт ещё не распознан как наш документ и модель
            // не открыла «получить_оплату» (MZ2026-04177: счёт был только вложенным файлом).
            $paid = array_filter($goals, fn ($g) => $g['goal'] === 'оплатить' && $g['sender'] === 'клиент' && $g['party'] === $party
                && $g['by'] === $no && $g['how'] === 'полностью');
            // Счёт на просьбу счёта — ответ и на покупку, даже если файл счёта не распознан документом (MZ2026-04079,
            // 04971: «купить M09522 и выставить счёт» — счёт выставлен, а «приобрести» висело нашим долгом).
            if (! $hasInvoice && $paid !== []) {
                foreach ($goals as $gid => $g) {
                    if ($g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && $unanswered($g, $gid) && in_array($g['how'], ['', 'вновь открыта'], true)) {
                        $link($gid, 'полностью', 'счёт на просьбу счёта — ответ и на покупку');
                    }
                }
            }
            $awaiting = array_filter($goals, fn ($g) => $g['goal'] === 'получить_оплату' && $g['sender'] === 'мы' && $g['party'] === $party && self::isOpen($g));
            if ($paid !== [] && $awaiting === []) {
                $subjects = array_values(array_unique(array_merge(...array_map(fn ($g) => $g['subjects'], array_values($paid)))));
                $nid = 'G'.(++$this->gn);
                $goals[$nid] = ['msg' => $no, 'sender' => 'мы', 'goal' => 'получить_оплату', 'op' => null, 'subjects' => $subjects,
                    'details' => [], 'how' => '', 'missing' => null, 'by' => null, 'closed' => false, 'party' => $party];
                $this->log[] = "открыта {$nid}: мы получить_оплату [".implode(', ', $subjects).'] (просьба счёта исполнена — ждём оплату)';
            }
            foreach ($goals as $gid => $g) {
                // «КП в силе, вы просите то же самое» без нового документа — встречная к вновь открытой покупке.
                if ($g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && $unanswered($g, $gid) && ! $docs && $has('продать')) {
                    $link($gid, 'встречная_цель', 'наше предложение в силе — решать клиенту');
                }
            }
            // Частичное КП + наш вопрос по остальным позициям — встречная к покупке (ход клиента), а не «частично».
            if ($docs && $has('опознать')) {
                foreach ($goals as $gid => $g) {
                    if ($g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && $g['party'] === $party && $g['by'] === $no && $g['how'] === 'частично') {
                        $goals[$gid]['how'] = 'встречная_цель';
                        $this->log[] = "{$gid}: частичное КП + наш вопрос по остальному → встречная_цель";
                    }
                }
            }
        }
        // Цена или счёт поставщика отвечают на наш запрос именно ему.
        if ($sender === 'поставщик' && ($has('продать') || $has('получить_оплату'))) {
            foreach ($goals as $gid => $g) {
                if ($g['goal'] === 'приобрести' && $g['sender'] === 'мы' && $unanswered($g, $gid)) {
                    $link($gid, 'полностью', 'предложение / счёт поставщика на наш запрос');
                }
            }
        }
        // Короткое «нет» / «к сожалению, нет» без связи — отказ на наш последний открытый вопрос этой паре.
        if ($sender === 'клиент' && mb_strlen($text) < 80 && $answered === []
            && preg_match('/^\W*(к\s+сожалению,?\s*)?нет\b|^\W*(такой\s+возможности\s+)?нет\b/iu', $text)) {
            foreach (array_reverse(array_keys($goals)) as $gid) {
                if ($goals[$gid]['goal'] === 'опознать' && $goals[$gid]['sender'] === 'мы' && $unanswered($goals[$gid], $gid)) {
                    $link($gid, 'отказ', 'короткое «нет» на наш вопрос');

                    break;
                }
            }
        }
        // «Выставите счёт по КП» — это и согласие с нашим предложением: наше «продать» исполнено.
        if ($sender === 'клиент' && $has('оплатить')) {
            foreach ($goals as $gid => $g) {
                if ($g['goal'] === 'продать' && $g['sender'] === 'мы' && $unanswered($g, $gid)) {
                    $link($gid, 'полностью', 'просьба счёта = согласие с предложением');
                }
            }
        }
    }

    // ── Сигналы системы (RequestSignalRecorder) — правила, без модели ───────────────────────────────────────

    /**
     * Позиция тени для позиции заявки: уже связана — она; иначе по артикулу / коду каталога в названии, иначе по словам
     * названия (одна подходящая; две равные — не угадываем). Позиции тени заводит модель по письмам, сигналы приходят
     * по позициям заявки (09.12.2026).
     */
    public function positionFor(int $itemId, string $name, ?string $article = null, ?string $sku = null): ?string
    {
        foreach ($this->positions as $pid => $p) {
            if (in_array($itemId, (array) ($p['items'] ?? []), true)) {
                return $pid;
            }
        }
        // Артикул, наш код и коды M… в самом названии («Запасная часть (артикул M12001)»).
        preg_match_all('/(?<![\p{L}\p{N}])[MМ]\d{4,6}(?!\p{N})/u', $name, $m);
        $codes = array_values(array_unique(array_filter(array_map([self::class, 'norm'], [(string) $article, (string) $sku, ...$m[0]]), fn ($c) => mb_strlen($c) >= 4)));
        $words = self::stems($name);
        $best = null;
        $bestScore = 0;
        $tie = false;
        foreach ($this->positions as $pid => $p) {
            if ($p['gone'] || ($p['items'] ?? []) !== []) {
                continue;
            }
            $hay = self::norm($p['name'].' '.$p['details']);
            if ($codes !== [] && array_filter($codes, fn ($c) => str_contains($hay, $c))) {
                $score = 100;
            } else {
                // Что за деталь — первое слово: «Отводной блок …, подшипник 6312» — блок, а не подшипник. Дальше — сколько
                // слов общих (исправленное название бывает короче и длиннее исходного), не меньше двух.
                $theirs = self::stems($p['name']);
                $common = count(array_intersect($words, $theirs));
                $score = $words && $theirs && $words[0] === $theirs[0] && ($common >= 2 || min(count($words), count($theirs)) === 1)
                    && ! self::opposite($name, $p['name']) ? $common : 0;
            }
            if ($score > $bestScore) {
                [$best, $bestScore, $tie] = [$pid, $score, false];
            } elseif ($score === $bestScore && $score > 0) {
                $tie = true;
            }
        }

        return $best !== null && ! $tie ? $best : null;
    }

    /**
     * Сигнал системы (событие вне переписки) → состояние. Позиции: менеджер добавил / убрал / переименовал позицию,
     * перематчил её — значит, опознал (владелец продукта, 09.12.2026). Деньги и документы: оплата из 1С, счёт и КП без
     * письма, просрочка счёта. Заявка: закрыта, отложена, объединена, «ход за клиентом». Поставщики: запрос и цена
     * QuoteParts. Остальное (номер 1С, выбор поставщика, проверка позиций) — запись в журнал шага.
     *
     * @param  array<string, mixed>  $p  payload сигнала
     * @return array{log: list<string>, events: list<array>}
     */
    public function applySignal(int $no, string $kind, array $p, ?int $itemId, bool $byManager): array
    {
        $this->log = [];
        $P = &$this->positions;
        $goals = &$this->goals;
        $by = $byManager ? 'менеджер' : 'система';
        $subjects = [];

        $pid = null;
        if ($itemId !== null && str_starts_with($kind, 'item_')) {
            $pid = $this->positionFor($itemId, (string) ($p['name'] ?? ''), $p['article'] ?? null, $p['sku'] ?? null);
            if ($pid !== null && ! in_array($itemId, (array) ($P[$pid]['items'] ?? []), true)) {
                $P[$pid]['items'][] = $itemId;
                $this->log[] = "позиция заявки #{$itemId} — это {$pid}";
            }
            if ($pid === null && ! in_array($kind, ['item_added', 'item_restored'], true)) {
                $this->log[] = "позиция заявки #{$itemId} «".mb_substr((string) ($p['name'] ?? ''), 0, 60).'» не связана с позицией разбора';
            }
            $subjects = $pid !== null ? [$pid] : [];
        }

        switch ($kind) {
            case 'item_added':
            case 'item_restored':
                if ($kind === 'item_added' && (! empty($p['pending']) || array_key_exists('active', $p) && ! $p['active'])) {
                    $this->log[] = 'позиция предложена разбором — ждёт решения менеджера';

                    break;
                }
                // Позицию завёл разбор письма, которое тень уже прочла сама: не связалась — значит, тень назвала её иначе;
                // новую не заводим (дубль: MZ2026-04921 «Кнопка KONE (артикул 301)» = P2 «… 51399290/301Y»). Менеджер — заводим.
                if ($pid === null && ! $byManager && array_filter($P, fn ($x) => ! $x['gone']) !== []) {
                    $this->log[] = "позиция заявки #{$itemId} «".mb_substr((string) ($p['name'] ?? ''), 0, 60).'» (разбор письма) не связана с позицией тени';

                    break;
                }
                if ($pid === null) {
                    do {
                        $pid = 'P'.(++$this->pn);
                    } while (isset($P[$pid]));
                    $P[$pid] = ['name' => (string) ($p['name'] ?? ''), 'qty' => (string) ($p['qty'] ?? ''), 'details' => '', 'history' => ["#{$no} добавлена ({$by})"],
                        'gone' => false, 'items' => [$itemId], 'catalog' => $p['catalog_item_id'] ?? null];
                    $subjects = [$pid];
                    $this->log[] = "+ {$pid} {$P[$pid]['name']} ({$by})";
                    $this->addToPurchase($no, [$pid]);
                } else {
                    $P[$pid]['catalog'] ??= $p['catalog_item_id'] ?? null;
                    if ($P[$pid]['gone']) {
                        $P[$pid]['gone'] = false;
                        $P[$pid]['history'][] = "#{$no} возвращена ({$by})";
                        $this->log[] = "{$pid} возвращена";
                        $this->addToPurchase($no, [$pid]);
                    }
                }
                break;

            case 'item_matched':
                if ($pid !== null) {
                    $P[$pid]['catalog'] = $p['catalog_item_id'] ?? null;
                    $P[$pid]['history'][] = "#{$no} опознана: ".($p['sku'] ?? 'позиция каталога')." ({$by})";
                    $this->log[] = "{$pid} опознана: ".($p['sku'] ?? 'позиция каталога');
                    // Позиция опознана — вопросы «что это за деталь» по ней сняты, с чьей бы стороны ни были.
                    foreach ($goals as $gid => &$g) {
                        if (self::isOpen($g) && $g['goal'] === 'опознать' && in_array($pid, $g['subjects'], true)) {
                            [$g['how'], $g['by'], $g['missing']] = ['полностью', $no, null];
                            $this->log[] = "{$gid} ← полностью (позиция опознана)";
                        }
                    }
                    unset($g);
                }
                break;

            case 'item_unmatched':
                if ($pid !== null) {
                    $P[$pid]['catalog'] = null;
                    $P[$pid]['history'][] = "#{$no} сопоставление с каталогом снято ({$by})";
                }
                break;

            case 'item_renamed':
                if ($pid !== null) {
                    $P[$pid]['name'] = (string) ($p['name'] ?? $P[$pid]['name']);
                    $P[$pid]['history'][] = "#{$no} уточнена ({$by})";
                    $this->log[] = "{$pid} уточнена: {$P[$pid]['name']}";
                }
                break;

            case 'item_qty':
                if ($pid !== null) {
                    $P[$pid]['qty'] = (string) ($p['qty'] ?? $P[$pid]['qty']);
                    $this->log[] = "{$pid} количество: {$P[$pid]['qty']}";
                }
                break;

            case 'item_removed':
            case 'item_deleted':
                if ($pid !== null && ! $P[$pid]['gone']) {
                    $P[$pid]['gone'] = true;
                    $P[$pid]['history'][] = "#{$no} убрана ({$by})";
                    $this->log[] = "{$pid} убрана";
                    $this->closeGoalsWithoutPositions();
                }
                break;

            case 'payment':
                $partial = ($p['event'] ?? '') === 'invoice_partially_paid';
                $this->answer($no, fn ($g) => $g['goal'] === 'получить_оплату' && $g['sender'] === 'мы' && $g['party'] === 'клиент', $partial ? 'частично' : 'полностью',
                    'оплата'.(isset($p['invoice']) ? ' счёта №'.$p['invoice'] : ''));
                $this->answer($no, fn ($g) => $g['goal'] === 'оплатить' && $g['sender'] === 'клиент', 'полностью', 'оплачено');
                if (! $partial && ! $this->hasOpen(fn ($g) => $g['goal'] === 'получить_товар' && $g['sender'] === 'клиент')) {
                    $this->open($no, 'клиент', 'получить_товар', ['request'], 'клиент', ['оплачено — ждёт отгрузку']);
                }
                break;

            case 'invoice':
                $this->answer($no, fn ($g) => $g['goal'] === 'оплатить' && $g['sender'] === 'клиент', 'полностью', 'счёт выставлен');
                // Счёт — ответ и на покупку клиента, на которую ещё не ответили (MZ2026-04849: счёт после смены количества).
                $this->answer($no, fn ($g) => $g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && $g['party'] === 'клиент'
                    && in_array($g['how'], ['', 'вновь открыта'], true), 'полностью', 'счёт выставлен — ответ на покупку');
                if (! $this->hasOpen(fn ($g) => $g['goal'] === 'получить_оплату' && $g['sender'] === 'мы' && $g['party'] === 'клиент')) {
                    $this->open($no, 'мы', 'получить_оплату', ['request'], 'клиент', array_filter(['счёт'.(isset($p['invoice']) ? ' №'.$p['invoice'] : '')]));
                } else {
                    $this->log[] = 'счёт'.(isset($p['invoice']) ? ' №'.$p['invoice'] : '').' — оплата уже ожидается (счёт из письма)';
                }
                break;

            case 'invoice_expired':
                foreach ($goals as $gid => &$g) {
                    if (self::isOpen($g) && $g['goal'] === 'получить_оплату' && $g['sender'] === 'мы' && $g['party'] === 'клиент') {
                        $g['closed'] = true;
                        $this->log[] = "{$gid} снята: счёт просрочен";
                    }
                }
                unset($g);
                break;

            case 'quote':
                $this->answer($no, fn ($g) => $g['goal'] === 'приобрести' && $g['sender'] === 'клиент', 'полностью', 'КП отправлено');
                if (! $this->hasOpen(fn ($g) => $g['goal'] === 'продать' && $g['sender'] === 'мы' && $g['party'] === 'клиент')) {
                    $this->open($no, 'мы', 'продать', ['request'], 'клиент', ['КП (отмечено менеджером)']);
                }
                break;

            case 'ball_client':
                foreach ($goals as $gid => &$g) {
                    if (self::isOpen($g) && $g['sender'] === 'клиент' && $g['how'] !== 'встречная_цель') {
                        [$g['how'], $g['by'], $g['missing']] = ['встречная_цель', $no, 'менеджер: ход за клиентом'];
                        $this->log[] = "{$gid}: ход за клиентом (менеджер)";
                    }
                }
                unset($g);
                break;

            case 'status':
                $to = (string) ($p['to'] ?? '');
                if (in_array($to, ['closed_won', 'closed_lost'], true)) {
                    $this->closeAll($to === 'closed_won' ? 'заявка выполнена' : 'заявка закрыта');
                } elseif (in_array($to, ['paused', 'postponed_until'], true)) {
                    $this->answer($no, fn ($g) => in_array($g['goal'], ['приобрести', 'продать'], true) && $g['party'] === 'клиент', 'отложено', 'заявка отложена');
                } else {
                    $this->log[] = 'статус: '.($p['from'] ?? '?').' → '.$to.' ('.($p['event'] ?? '').')';
                }
                break;

            case 'structure':
                if (($p['event'] ?? '') === 'merged_into') {
                    $this->closeAll('заявка объединена в другую');
                } else {
                    $this->log[] = 'структура: '.($p['event'] ?? '').(isset($p['related']) ? ' '.$p['related'] : '');
                }
                break;

            case 'qp_rfq':
                $this->open($no, 'мы', 'приобрести', ['request'], 'поставщик quoteparts', ['запрос QuoteParts '.($p['tag'] ?? '').': '.implode(', ', array_slice((array) ($p['codes'] ?? []), 0, 10))]);
                break;

            case 'qp_offer':
                $this->answer($no, fn ($g) => $g['goal'] === 'приобрести' && $g['sender'] === 'мы' && $g['party'] === 'поставщик quoteparts', 'полностью',
                    'цена QuoteParts'.(isset($p['supplier']) ? ' от '.$p['supplier'] : ''));
                break;

            default:
                $this->log[] = $kind.(isset($p['supplier']) ? ': '.$p['supplier'] : '').(isset($p['event']) ? ' ('.$p['event'].')' : '');
        }

        return ['log' => $this->log, 'events' => [['goal' => 'сигнал', 'op' => $kind, 'subjects' => $subjects, 'fulfills' => []]]];
    }

    private function hasOpen(\Closure $match): bool
    {
        return array_filter($this->goals, fn ($g) => self::isOpen($g) && $match($g)) !== [];
    }

    /** Открытые цели под условие — ответить ($how) от имени сигнала. */
    private function answer(int $no, \Closure $match, string $how, string $why): void
    {
        foreach ($this->goals as $gid => &$g) {
            if (self::isOpen($g) && $match($g)) {
                [$g['how'], $g['by'], $g['missing']] = [$how, $no, null];
                $this->log[] = "{$gid} ← {$how} ({$why})";
            }
        }
        unset($g);
    }

    private function open(int $no, string $sender, string $goal, array $subjects, string $party, array $details = []): void
    {
        $nid = 'G'.(++$this->gn);
        $this->goals[$nid] = ['msg' => $no, 'sender' => $sender, 'goal' => $goal, 'op' => null, 'subjects' => $subjects, 'details' => array_values($details),
            'how' => '', 'missing' => null, 'by' => null, 'closed' => false, 'party' => $party];
        $this->log[] = "открыта {$nid}: {$sender} {$goal} [".implode(', ', $subjects).']';
    }

    private function closeAll(string $why): void
    {
        foreach ($this->goals as $gid => &$g) {
            if (self::isOpen($g)) {
                $g['closed'] = true;
                $this->log[] = "{$gid} снята: {$why}";
            }
        }
        unset($g);
    }

    /** Новая позиция — в открытую покупку клиента (выполненная покупка снова открыта: состав изменён); нет — новая покупка. */
    private function addToPurchase(int $no, array $pids): void
    {
        foreach (array_reverse(array_keys($this->goals)) as $gid) {
            $g = $this->goals[$gid];
            if ($g['goal'] === 'приобрести' && $g['sender'] === 'клиент' && ! $g['closed'] && ! in_array($g['how'], ['отказ', 'отложено'], true)) {
                $this->goals[$gid]['subjects'] = array_values(array_unique(array_merge($g['subjects'], $pids)));
                if ($g['how'] === 'полностью') {
                    [$this->goals[$gid]['how'], $this->goals[$gid]['missing'], $this->goals[$gid]['by']] = ['вновь открыта', "состав изменён в #{$no}", $no];
                }
                $this->log[] = "в {$gid} добавлены ".implode(', ', $pids);

                return;
            }
        }
        $this->open($no, 'клиент', 'приобрести', $pids, 'клиент', ['позиция добавлена в заявку']);
    }

    /** Цель, все позиции которой ушли, закрыта сама. */
    private function closeGoalsWithoutPositions(): void
    {
        foreach ($this->goals as $gid => &$g) {
            $ps = self::pOf($g['subjects']);
            if ($ps && self::isOpen($g) && ! array_filter($ps, fn ($s) => isset($this->positions[$s]) && ! $this->positions[$s]['gone'])) {
                $g['closed'] = true;
                $this->log[] = "{$gid} снята: все её позиции ушли";
            }
        }
        unset($g);
    }

    /** Противоположные признаки — разные детали: «Сегмент радиусный левый» ≠ «Сегмент прямой» (сверка 09.12.2026). */
    private static function opposite(string $a, string $b): bool
    {
        foreach ([['лев', 'прав'], ['прям', 'радиус'], ['верх', 'ниж'], ['вверх', 'вниз'], ['вход', 'выход']] as [$x, $y]) {
            $has = fn (string $s, string $w) => preg_match('/(?<!\p{L})'.$w.'/iu', $s) === 1;
            if (($has($a, $x) && ! $has($a, $y) && $has($b, $y) && ! $has($b, $x)) || ($has($a, $y) && ! $has($a, $x) && $has($b, $x) && ! $has($b, $y))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Основы слов названия — для связи позиции заявки с позицией разбора: слова от 3 букв (первые 5 букв) и числа от 3
     * цифр; буквы и цифры разделяются («1390х90» → 1390, 90: «Порог 1390х90» = «Порог 90/1390», MZ2026-04941).
     *
     * @return list<string>
     */
    private static function stems(string $name): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $keep = array_filter($parts, fn ($w) => preg_match('/^\p{N}+$/u', $w) ? mb_strlen($w) >= 3 : mb_strlen($w) >= 3);

        return array_values(array_unique(array_map(fn ($w) => preg_match('/^\p{N}+$/u', $w) ? $w : mb_substr($w, 0, 5), $keep)));
    }

    // ── Итог ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Чей ход по открытым целям: кто кому должен ответ. Цель клиента без ответа (или ответ «частично», «вновь открыта»)
     * — наш долг клиенту; наш вопрос / КП / счёт без ответа — долг клиента; цель клиента со встречной — тоже долг
     * клиента (мы ответили своим вопросом); встречная на нашу цель — наш долг. С поставщиком — так же по паре.
     *
     * @return list<array{who: string, to: string, goal_id: string, goal: string, what: string, since: int}>
     */
    public function owed(): array
    {
        $out = [];
        foreach ($this->goals as $gid => $g) {
            if (! self::isOpen($g)) {
                continue;
            }
            $counter = $g['how'] === 'встречная_цель';
            $author = $g['sender'];
            $other = $author === 'мы' ? ($g['party'] === 'клиент' ? 'клиент' : 'поставщик') : 'мы';
            // Отвечать должен адресат цели; на встречную — снова автор.
            [$who, $to] = $counter ? [$author, $other] : [$other, $author];
            $out[] = ['who' => $who, 'to' => $to, 'goal_id' => $gid, 'goal' => $g['goal'], 'since' => $g['msg'],
                'what' => $g['goal'].' ['.implode(', ', $g['subjects']).']'.($g['how'] !== '' ? ' · '.$g['how'].($g['missing'] ? ' ('.$g['missing'].')' : '') : '')];
        }

        return $out;
    }

    private static function norm(string $name): string
    {
        // Кириллическая «М» нашего кода — та же, что латинская: «М12001» = «M12001».
        return mb_strtolower((string) preg_replace(['/[^\p{L}\p{N}\-]+/u', '/[мМ](?=\d)/u'], ['', 'm'], $name));
    }

    /** Строка из того, что модель вернула строкой или списком. */
    public static function str(mixed $v): string
    {
        return is_array($v) ? implode('; ', array_map(fn ($x) => is_scalar($x) ? (string) $x : json_encode($x, JSON_UNESCAPED_UNICODE), $v)) : (string) $v;
    }

    /** @return list<string> позиции, которые закрывают строки нашего документа (kp_map) */
    private static function covered(array $a): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($m) => is_array($m) && preg_match('/^P\d+$/', (string) ($m['to'] ?? '')) ? (string) $m['to'] : null, (array) ($a['kp_map'] ?? [])))));
    }
}
