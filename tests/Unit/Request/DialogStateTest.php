<?php

namespace Tests\Unit\Request;

use App\Services\Request\Dialog\DialogState;
use App\Services\Request\Dialog\LetterEssenceService;
use PHPUnit\Framework\TestCase;

/**
 * Правила кода пошагового разбора переписки (DialogState) — на случаях из разбора 30 заявок корпуса (02.12.2026).
 * Ответ модели задан руками: проверяется только то, что делает код.
 */
class DialogStateTest extends TestCase
{
    /** Письмо: [кто, суть, ответ модели, документы]. */
    private function step(DialogState $s, int $no, string $who, string $text, array $a, array $docs = [], string $from = 'client@x.ru'): array
    {
        $sender = DialogState::sender($who);
        $party = DialogState::party($who, $from, $who === 'we_supplier' ? ['sales@sup.ru'] : ['client@x.ru']);
        $essence = ['text' => $text, 'files' => [], 'docs' => $docs];
        $s->addDocs($docs);
        $letter = DialogState::letterText($essence);
        $s->prompt('MZ-T', $no, '2026-12-01 10:00', $who, $from, $sender, $party, $letter);

        return $s->apply($no, $who, $sender, $party, $essence, $letter, $a);
    }

    private function buy(DialogState $s, array $names): void
    {
        $this->step($s, 0, 'client', 'Прошу цену', [
            'events' => [['goal' => 'приобрести', 'subjects' => array_map(fn ($i) => 'P'.($i + 1), array_keys($names))]],
            'positions_ops' => array_map(fn ($n) => ['op' => 'добавить', 'name' => $n, 'qty' => '1 шт'], $names),
        ]);
    }

    public function test_split_moves_goals_to_new_positions_and_reopens_purchase(): void
    {
        $s = new DialogState();
        $this->buy($s, ['пускатель ПМ-12 — 6 шт']);
        $this->step($s, 1, 'we_client', 'У вас на фото 2 контактора, какой нужен?', [
            'events' => [['goal' => 'опознать', 'subjects' => ['P1'], 'purpose' => 'выбрать контактор']], 'answers' => ['G1' => ['how' => 'встречная_цель']],
        ]);
        $this->step($s, 2, 'client', 'Нужно 4 шт как на фото, а 2 — спарка', [
            'events' => [['goal' => 'раскрыть', 'subjects' => ['P1']]], 'answers' => ['G2' => ['how' => 'частично']],
            'positions_ops' => [['op' => 'разделить', 'id' => 'P1', 'into' => [['name' => 'обычный', 'qty' => '4 шт'], ['name' => 'спарка', 'qty' => '2 шт']]]],
        ]);

        $this->assertSame(['P2', 'P3'], $s->goals['G1']['subjects']);
        $this->assertSame('вновь открыта', $s->goals['G1']['how']);
        $this->assertTrue($s->positions['P1']['gone']);
    }

    public function test_answer_to_our_question_returns_the_turn_on_the_purchase_to_us(): void
    {
        // MZ2026-05496: «прошу его фото» → клиент прислал фото — ход по его покупке снова наш.
        $s = new DialogState();
        $this->buy($s, ['Пост вызова ПЛВ13-К1В0105 — 3 шт']);
        $this->step($s, 1, 'we_client', 'прошу его фото', [
            'events' => [['goal' => 'опознать', 'subjects' => ['P1'], 'purpose' => 'уточнить модель']], 'answers' => ['G1' => ['how' => 'встречная_цель']],
        ]);
        $this->assertSame([['клиент', 'мы'], ['клиент', 'мы']], array_map(fn ($o) => [$o['who'], $o['to']], $s->owed()));

        $this->step($s, 2, 'client', 'Фото', [
            'events' => [['goal' => 'раскрыть', 'subjects' => ['P1']]], 'answers' => ['G2' => ['how' => 'полностью']],
        ]);

        $this->assertSame('вновь открыта', $s->goals['G1']['how']);
        $this->assertSame([['мы', 'клиент', 'G1']], array_map(fn ($o) => [$o['who'], $o['to'], $o['goal_id']], $s->owed()));
    }

    public function test_accepted_offer_with_our_question_fulfils_the_purchase_instead_of_returning_the_turn(): void
    {
        // MZ2026-04922: КП с аналогом и «проверьте, подходит ли» — клиент согласился и просит счёт.
        $s = new DialogState();
        $this->buy($s, ['ремень привода — 3 м']);
        $this->step($s, 1, 'we_client', 'КП с ремнём шаг 8 мм, проверьте, подойдёт ли', [
            'events' => [['goal' => 'продать', 'subjects' => ['P1']]], 'answers' => ['G1' => ['how' => 'встречная_цель']],
            'kp_map' => [['line' => 1, 'to' => 'P1']],
        ], ['КП 376500: 1) M00342 Ремень — 3 м']);
        $this->step($s, 2, 'client', 'Подходит, выставьте счёт', [
            'events' => [['goal' => 'оплатить', 'subjects' => ['request']]], 'answers' => ['G2' => ['how' => 'полностью']],
        ]);

        $this->assertSame('полностью', $s->goals['G1']['how']);
        $this->assertSame([['мы', 'клиент', 'G3']], array_map(fn ($o) => [$o['who'], $o['to'], $o['goal_id']], $s->owed()));
    }

    public function test_invoice_on_a_request_for_invoice_answers_the_purchase_too(): void
    {
        // MZ2026-04079: «купить M09522 2 шт и выставить счёт» — счёт выставлен, файл не распознан документом.
        $s = new DialogState();
        $this->step($s, 0, 'client', 'Прошу выставить счёт на M09522 — 2 шт', [
            'events' => [['goal' => 'приобрести', 'subjects' => ['P1']], ['goal' => 'оплатить', 'subjects' => ['P1']]],
            'positions_ops' => [['op' => 'добавить', 'name' => 'M09522', 'qty' => '2 шт']],
        ]);
        $this->step($s, 1, 'we_client', 'Счёт во вложении', ['events' => [['goal' => 'получить_оплату', 'subjects' => ['P1']]], 'answers' => ['G2' => ['how' => 'полностью']]]);

        $this->assertSame('полностью', $s->goals['G1']['how']);
        $this->assertSame(['клиент'], array_values(array_unique(array_column($s->owed(), 'who'))));
    }

    public function test_cancel_instead_of_an_answer_to_our_question_does_not_return_the_turn(): void
    {
        // MZ2026-04064: уточнили артикул кнопки — клиент ответил «отбой».
        $s = new DialogState();
        $this->buy($s, ['кнопка вызова диспетчера']);
        $this->step($s, 1, 'we_client', 'Артикул на фото не виден полностью, уточните', [
            'events' => [['goal' => 'опознать', 'subjects' => ['P1'], 'purpose' => 'уточнить артикул']], 'answers' => ['G1' => ['how' => 'встречная_цель']],
        ]);
        $this->step($s, 2, 'client', 'Добрый день! По этой заявке отбой', [
            'events' => [['goal' => 'изменить_предмет', 'op' => 'убрать', 'subjects' => ['P1']]], 'answers' => ['G2' => ['how' => 'отказ']],
            'positions_ops' => [['op' => 'убрать', 'id' => 'P1']],
        ]);

        $this->assertTrue($s->positions['P1']['gone'], '«отбой» — слово отказа');
        $this->assertNotSame('вновь открыта', $s->goals['G1']['how']);
        $this->assertSame([], $s->owed());
    }

    public function test_partial_answer_to_our_question_keeps_the_turn_with_the_client(): void
    {
        $s = new DialogState();
        $this->buy($s, ['катушка']);
        $this->step($s, 1, 'we_client', 'Какое напряжение и род тока?', [
            'events' => [['goal' => 'опознать', 'subjects' => ['P1'], 'purpose' => 'подобрать катушку']], 'answers' => ['G1' => ['how' => 'встречная_цель']],
        ]);
        $this->step($s, 2, 'client', '220', [
            'events' => [['goal' => 'раскрыть', 'subjects' => ['P1']]], 'answers' => ['G2' => ['how' => 'частично', 'missing' => 'род тока']],
        ]);

        $this->assertSame('встречная_цель', $s->goals['G1']['how']);
    }

    public function test_postponed_purchase_postpones_our_offer_instead_of_refusal(): void
    {
        $s = new DialogState();
        $this->buy($s, ['плата']);
        $this->step($s, 1, 'we_client', 'КП во вложении', ['events' => [['goal' => 'продать', 'subjects' => ['P1']]], 'answers' => ['G1' => ['how' => 'полностью']],
            'kp_map' => [['line' => 1, 'to' => 'P1']]], ['КП 373059: 1) M31914 Плата — 1 шт']);
        $res = $this->step($s, 2, 'client', 'Закупка пойдёт через аукцион в бюджете 2027 года, сообщу о размещении', [
            'events' => [['goal' => 'изменить_предмет', 'op' => 'отложить', 'subjects' => ['request']], ['goal' => 'пустое', 'op' => 'обещание']],
            'answers' => ['G2' => ['how' => 'отказ']],
        ]);

        $this->assertSame('отложено', $s->goals['G2']['how']);
        $this->assertSame([], $s->owed(), 'отложено — никто никому не должен');
        $this->assertNotEmpty($res['events'][0]['fulfills']);
    }

    public function test_supplier_letter_does_not_answer_client_goal(): void
    {
        $s = new DialogState();
        $this->buy($s, ['контроллер']);
        $this->step($s, 1, 'supplier', 'КП RLS: два варианта по 622,20 евро', [
            'events' => [['goal' => 'опознать', 'subjects' => ['P1'], 'purpose' => 'выбрать вариант']], 'answers' => ['G1' => ['how' => 'встречная_цель']],
        ], [], 'info@sup.si');

        $this->assertSame('', $s->goals['G1']['how'], 'письмо поставщика — не ответ на просьбу клиента');
        $this->assertSame('поставщик sup.si', $s->goals['G2']['party']);
    }

    public function test_supplier_price_is_an_offer_and_answers_our_request_to_him(): void
    {
        $s = new DialogState();
        $this->buy($s, ['индикатор']);
        $this->step($s, 1, 'we_supplier', 'Please quote PCB ENDIKAL', ['events' => [['goal' => 'приобрести', 'subjects' => ['P1']]]], [], 'we@myzip.ru');
        $res = $this->step($s, 2, 'supplier', 'ENDIKAL XCODE-F 1 € 43,50', ['events' => [['goal' => 'раскрыть', 'subjects' => ['P1']]]], [], 'aydin@sup.ru');

        $this->assertContains('продать', array_column($res['events'], 'goal'));
        $this->assertSame('полностью', $s->goals['G2']['how']);
    }

    public function test_invoice_request_kp_counter_and_invoice_closes_it(): void
    {
        $s = new DialogState();
        $this->step($s, 0, 'client', 'прошу выставить счет на приобретение 1шт.', [
            'events' => [['goal' => 'приобрести', 'subjects' => ['P1']]], 'positions_ops' => [['op' => 'добавить', 'name' => 'отводка', 'qty' => '1 шт']],
        ]);
        $this->assertSame('оплатить', $s->goals['G2']['goal'], 'просьба счёта в тексте — «оплатить»');

        $this->step($s, 1, 'we_client', 'вы выбрали неправильную позицию', ['events' => [['goal' => 'продать', 'subjects' => ['P1']]], 'answers' => ['G1' => ['how' => 'полностью']],
            'kp_map' => [['line' => 1, 'to' => 'P1']]], ['КП 374812: 1) M03109 Отводка — 1 шт']);
        $this->assertSame('встречная_цель', $s->goals['G2']['how'], 'на просьбу счёта — КП на согласование');

        $this->step($s, 2, 'client', 'Согласовано, выставите счёт', ['events' => [['goal' => 'оплатить', 'subjects' => ['P1']]]]);
        $this->assertSame('полностью', $s->goals['G3']['how'], 'просьба счёта = согласие с КП');

        $this->step($s, 3, 'we_client', 'Счёт во вложении', ['events' => [['goal' => 'получить_оплату', 'subjects' => ['P1']]]], ['счёт 12590: 1) M03109 Отводка — 1 шт']);
        $this->assertSame('полностью', $s->goals['G2']['how']);
        $owed = $s->owed();
        $this->assertSame([['клиент', 'мы', 'получить_оплату']], array_map(fn ($o) => [$o['who'], $o['to'], $o['goal']], $owed), 'ждём оплату');
    }

    public function test_short_no_refuses_our_last_question(): void
    {
        $s = new DialogState();
        $this->buy($s, ['отводка']);
        $this->step($s, 1, 'we_client', 'А живого фото нет?', ['events' => [['goal' => 'опознать', 'subjects' => ['P1']]], 'answers' => ['G1' => ['how' => 'встречная_цель']]]);
        $this->step($s, 2, 'client', 'К сожалению, нет', ['events' => [['goal' => 'раскрыть', 'subjects' => ['P1']]]]);

        $this->assertSame('отказ', $s->goals['G2']['how']);
    }

    public function test_our_request_without_question_mark_opens_question(): void
    {
        $s = new DialogState();
        $this->buy($s, ['пускатель']);
        $res = $this->step($s, 1, 'we_client', "три контакта силовых — подписанное фото\nпожалуйста.", ['events' => [['goal' => 'раскрыть', 'subjects' => ['P1']]]]);

        $this->assertContains('опознать', array_column($res['events'], 'goal'), 'просьба «подписанное фото, пожалуйста» — наш вопрос клиенту');
    }

    public function test_partial_kp_with_question_is_counter_to_purchase(): void
    {
        $s = new DialogState();
        $this->buy($s, ['контроллер', 'мотор']);
        $this->step($s, 1, 'we_client', 'КП во вложении. Мотор — на каком лифте используется?', [
            'events' => [['goal' => 'продать', 'subjects' => ['P1']], ['goal' => 'опознать', 'subjects' => ['P2']]],
            'answers' => ['G1' => ['how' => 'полностью']], 'kp_map' => [['line' => 1, 'to' => 'P1']],
        ], ['КП 375283: 1) M26489 Контроллер — 1 шт']);

        $this->assertSame('встречная_цель', $s->goals['G1']['how']);
        $this->assertSame(['клиент→мы'], array_values(array_unique(array_map(fn ($o) => $o['who'].'→'.$o['to'], array_filter($s->owed(), fn ($o) => $o['goal_id'] !== 'G2')))));
    }

    public function test_misunderstanding_is_not_refusal(): void
    {
        $s = new DialogState();
        $this->buy($s, ['контроллер', 'мотор']);
        $this->step($s, 1, 'we_client', 'Мотор — на каком лифте?', ['events' => [['goal' => 'опознать', 'subjects' => ['P2']]], 'answers' => ['G1' => ['how' => 'встречная_цель']]]);
        $this->step($s, 2, 'client', 'спасибо большое! жаль что мотор не можете предложить', [
            'events' => [['goal' => 'изменить_предмет', 'op' => 'убрать', 'subjects' => ['P2']]], 'positions_ops' => [['op' => 'убрать', 'id' => 'P2']],
            'answers' => ['G2' => ['how' => 'полностью']],
        ]);

        $this->assertFalse($s->positions['P2']['gone'], 'позиция остаётся: слов отказа нет');
    }

    public function test_repeated_request_with_same_positions_is_reminder(): void
    {
        $s = new DialogState();
        $this->buy($s, ['плата ENDIKAL']);
        $res = $this->step($s, 1, 'client', 'Повторно обращаюсь: стоимость платы ENDIKAL', [
            'events' => [['goal' => 'приобрести', 'subjects' => ['P2']]], 'positions_ops' => [['op' => 'добавить', 'name' => 'плата ENDIKAL', 'qty' => '1 шт']],
        ]);

        $this->assertCount(1, $s->positions);
        $this->assertSame('пустое', $res['events'][0]['goal']);
        $this->assertCount(1, $s->goals);
    }

    public function test_new_kp_version_replaces_previous_offer(): void
    {
        $s = new DialogState();
        $this->buy($s, ['ключевина', 'направляющая']);
        $this->step($s, 1, 'we_client', 'частичное КП', ['events' => [['goal' => 'продать', 'subjects' => ['P1']]], 'answers' => ['G1' => ['how' => 'частично']],
            'kp_map' => [['line' => 1, 'to' => 'P1']]], ['КП 373362: 1) M28009 Ключевина — 1 шт']);
        $this->step($s, 2, 'we_client', 'КП во вложении', ['events' => [['goal' => 'продать', 'subjects' => ['P2']]], 'answers' => ['G1' => ['how' => 'полностью']],
            'kp_map' => [['line' => 1, 'to' => 'P1'], ['line' => 2, 'to' => 'P2']]], ['КП 373362: 1) M28009 Ключевина — 1 шт; 2) M16861 Направляющая — 1 шт']);

        $this->assertTrue($s->goals['G2']['closed'], 'прежняя версия КП заменена');
        $this->assertSame(['P1', 'P2'], DialogState::pOf($s->goals['G3']['subjects']), 'предмет КП — все покрытые позиции, не только новая');
    }

    public function test_state_round_trip(): void
    {
        $s = new DialogState();
        $this->buy($s, ['плата']);
        $copy = DialogState::fromArray(json_decode(json_encode($s->toArray(), JSON_UNESCAPED_UNICODE), true));

        $this->assertSame($s->toArray(), $copy->toArray());
        $this->assertSame([], DialogState::fromArray(['version' => DialogState::VERSION + 1])->goals, 'другая версия правил — с нуля');
    }

    public function test_essence_keeps_business_after_greeting_and_short_answers(): void
    {
        $lines = ['Добрый день! Есть ли в наличии Пульт ревизии эскалатора SJEC', 'Добрый день,', 'три контакта — подписанное фото', 'пожалуйста.'];
        $text = LetterEssenceService::assemble($lines, [0, 1, 3]);

        $this->assertStringContainsString('Пульт ревизии', $text);
        $this->assertStringContainsString('пожалуйста', $text);
        $this->assertStringNotContainsString("Добрый день,\n", $text."\n");
        $this->assertSame('220', LetterEssenceService::assemble(['220'], [0]), 'короткий ответ не выбрасывается');
        $this->assertSame([1], LetterEssenceService::dropped(['drop' => [['n' => 3, 'starts' => 'Добрый день,']]], $lines), 'номер со сдвигом — по первым словам');
    }
    public function test_our_invoice_closes_the_purchase_and_payment_is_awaited(): void
    {
        // Сверка 04.12.2026, MZ2026-04069: «сделайте счёт и подскажите сроки» — после нашего счёта «приобрести» висело.
        $s = new DialogState();
        $this->step($s, 0, 'client', 'Сделайте счёт и подскажите сроки поставки: датчик M21391', [
            'events' => [['goal' => 'приобрести', 'subjects' => ['P1']], ['goal' => 'оплатить', 'subjects' => ['P1']]],
            'positions_ops' => [['op' => 'добавить', 'name' => 'датчик M21391', 'qty' => '1 шт']],
        ]);
        $this->step($s, 1, 'we_client', 'Счёт 12769 во вложении, датчик в наличии', [
            'events' => [['goal' => 'получить_оплату', 'subjects' => ['P1']]], 'answers' => ['G2' => ['how' => 'полностью']],
        ], ['счёт 12769: 1) M21391 Датчик — 1 шт']);

        $owed = $s->owed();
        $this->assertSame([['клиент', 'получить_оплату']], array_map(fn ($o) => [$o['who'], $o['goal']], $owed), 'наш ход закрыт, ждём оплату');
    }

    public function test_invoice_as_a_mere_file_still_opens_awaiting_payment(): void
    {
        // MZ2026-04177: счёт ещё не распознан как наш документ — модель закрыла просьбу счёта, «ждём оплату» не открыла.
        $s = new DialogState();
        $this->buy($s, ['аккумулятор']);
        $this->step($s, 1, 'we_client', 'КП во вложении', ['events' => [['goal' => 'продать', 'subjects' => ['P1']]], 'answers' => ['G1' => ['how' => 'полностью']],
            'kp_map' => [['line' => 1, 'to' => 'P1']]], ['КП 375981: 1) M05857 Аккумулятор — 1 шт']);
        $this->step($s, 2, 'client', 'Прошу выставить счёт', ['events' => [['goal' => 'оплатить', 'subjects' => ['P1']]], 'answers' => ['G2' => ['how' => 'полностью']]]);
        $this->step($s, 3, 'we_client', 'Счёт 12822 во вложении', ['events' => [['goal' => 'раскрыть', 'subjects' => []]], 'answers' => ['G3' => ['how' => 'полностью']]]);

        $this->assertSame([['клиент', 'получить_оплату']], array_map(fn ($o) => [$o['who'], $o['goal']], $s->owed()));
    }
}
