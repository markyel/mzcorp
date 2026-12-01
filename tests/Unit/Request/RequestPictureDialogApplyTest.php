<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\RequestPictureDialog;
use Tests\TestCase;

class RequestPictureDialogApplyTest extends TestCase
{
    public function test_dialog_becomes_debts_without_duplicating_the_quote_flow(): void
    {
        $letter = fn (int $id, string $who, string $at, ?string $request = null) => ['id' => $id, 'who' => $who, 'at' => $at, 'copies' => 1, 'request' => $request,
            'from' => 'x@y.ru', 'to' => [], 'subject' => '', 'snippet' => 'текст', 'files' => [], 'origin' => $id === 1, 'channel' => 'почта'];
        $picture = [
            'request' => ['id' => 1, 'code' => 'MZ2026-00001', 'status' => 'in_progress'],
            'positions' => [['n' => 1, 'active' => true]],
            'documents' => [['type' => 'счёт', 'number' => '12305', 'at' => '2026-11-23 09:18', 'payment' => ['state' => 'unpaid']]],
            'owed' => [['key' => 'reply:client', 'who' => 'we', 'to' => 'client', 'what' => 'ответ на письмо клиента', 'since' => '2026-11-27 08:16', 'positions' => [], 'detail' => null]],
            'discrepancies' => [],
            'letters' => [$letter(1, 'client', '2026-11-20 10:00'), $letter(2, 'supplier', '2026-11-21 10:00'), $letter(3, 'we_client', '2026-08-17 00:01', 'MZ2026-00000'),
                $letter(4, 'client', '2026-11-27 08:16')],
            'chronicle' => [['at' => '2026-11-27 08:16', 'kind' => 'letter', 'letter_id' => 4, 'head' => 'клиент', 'tail' => '', 'text' => 'клиент: длинный текст']],
        ];
        $dialog = [
            'fingerprint' => RequestPictureDialog::fingerprint($picture), 'letter_ids' => [1, 2, 3, 4], 'analyzed_until' => '2026-11-27 08:16',
            'gists' => ['4' => 'пишет, что 4 шт вчера оплатили'],
            'questions' => [
                ['letter_id' => 1, 'at' => '2026-11-20 10:00', 'from' => 'клиент', 'to' => 'мы', 'q' => 'Прошу КП на ролики', 'answer_letter_id' => null],
                ['letter_id' => 3, 'at' => '2026-08-17 00:01', 'from' => 'мы', 'to' => 'клиент', 'q' => 'Есть ли вопросы по КП', 'answer_letter_id' => null],
                ['letter_id' => 4, 'at' => '2026-11-27 08:16', 'from' => 'клиент', 'to' => 'мы', 'q' => 'Можно привезти 2 шт раньше?', 'answer_letter_id' => null],
            ],
            'claims' => [
                ['letter_id' => 2, 'at' => '2026-11-21 10:00', 'who' => 'поставщик', 'kind' => 'отказались', 'text' => 'не можем поставить'],
                ['letter_id' => 4, 'at' => '2026-11-27 08:16', 'who' => 'клиент', 'kind' => 'оплатили', 'text' => '4 шт вчера оплатили'],
            ],
            'chains' => [['letter_id' => 2, 'at' => '2026-11-21 10:00', 'q' => 'номер лифта', 'asked_client_at' => null, 'client_answered_at' => null, 'passed_back_at' => null]],
        ];

        $p = RequestPictureDialog::apply($picture, $dialog);
        $what = array_column($p['owed'], 'what');

        $this->assertSame(['передать клиенту вопрос поставщика: номер лифта', 'ответ на вопрос клиента: Можно привезти 2 шт раньше?'], $what);
        $this->assertSame(['Клиент 27.11.26 08:16 пишет «4 шт вчера оплатили», а счёт 12305 в системе не оплачен'], $p['discrepancies']);
        $this->assertSame('клиент: пишет, что 4 шт вчера оплатили', $p['chronicle'][0]['text']);
        $this->assertFalse($p['dialog']['stale']);
    }

    public function test_an_invoice_request_answered_by_a_quote_waits_while_the_client_has_it_on_approval(): void
    {
        // MZ2026-01336: «выставьте счёт» 12.11, мы — КП 12.11, клиент 16.11: «КП направлено собственнику, ждём ответа».
        $letter = fn (int $id, string $who, string $at) => ['id' => $id, 'who' => $who, 'at' => $at, 'copies' => 1, 'request' => null,
            'from' => 'x@y.ru', 'to' => [], 'subject' => '', 'snippet' => 'текст', 'files' => [], 'origin' => $id === 1, 'channel' => 'почта'];
        $picture = [
            'request' => ['id' => 1, 'code' => 'MZ2026-01336', 'status' => 'under_review'],
            'positions' => [['n' => 1, 'active' => true]],
            'documents' => [['type' => 'КП', 'number' => '373504', 'at' => '2026-11-12 13:14', 'payment' => null]],
            'owed' => [], 'discrepancies' => [], 'chronicle' => [],
            'letters' => [$letter(1, 'client', '2026-11-12 10:44'), $letter(2, 'we_client', '2026-11-12 13:14'), $letter(3, 'client', '2026-11-16 06:25')],
        ];
        $claim = fn (string $kind, string $at) => ['letter_id' => 3, 'at' => $at, 'who' => 'клиент', 'kind' => $kind,
            'text' => $kind === 'согласовали' ? 'Собственник согласовал КП, выставляйте счёт' : 'КП направлено собственнику'];
        $dialog = fn (array $claims) => ['fingerprint' => RequestPictureDialog::fingerprint($picture), 'letter_ids' => [1, 2, 3], 'analyzed_until' => '2026-11-16 06:25', 'gists' => [],
            'questions' => [['letter_id' => 1, 'at' => '2026-11-12 10:44', 'from' => 'клиент', 'to' => 'мы', 'q' => 'Выставьте счет на 2 дисплея с доставкой', 'answer_letter_id' => null]],
            'claims' => $claims, 'chains' => []];

        $p = RequestPictureDialog::apply($picture, $dialog([$claim('передали на согласование', '2026-11-16 06:25')]));
        $this->assertSame([['decision:373504', 'client', '2026-11-16 06:25']], array_map(fn ($o) => [$o['key'], $o['who'], $o['since']], $p['owed']));

        // Потом согласовали — счёт за нами (долг «счёт», вопрос до решения снят).
        $p = RequestPictureDialog::apply($picture, $dialog([$claim('передали на согласование', '2026-11-16 06:25'), $claim('согласовали', '2026-11-20 09:00')]));
        $this->assertSame(['invoice'], array_column($p['owed'], 'key'));

        // MZ2026-02043: вопросы клиента «пришло ли всё по счёту», «сообщите контакты», потом «по счёту всё оставляем,
        // оплатим» — вопросы сняты, решения по КП не ждём, счёт за нами; счёт уже есть — долга нет.
        $agreed = $dialog([$claim('согласовали', '2026-11-30 08:31')]);
        $agreed['questions'][] = ['letter_id' => 2, 'at' => '2026-11-20 12:10', 'from' => 'клиент', 'to' => 'мы', 'q' => 'Сообщите ваши контактные данные', 'answer_letter_id' => null];
        $withDecision = array_merge($picture, ['owed' => [['key' => 'decision:373504', 'who' => 'client', 'to' => 'we', 'what' => 'решение по КП №373504', 'since' => '2026-11-12 13:14', 'positions' => [], 'detail' => null]]]);
        $p = RequestPictureDialog::apply($withDecision, $agreed);
        $this->assertSame(['invoice'], array_column($p['owed'], 'key'));
        $this->assertStringContainsString('согласовал', $p['owed'][0]['what']);
        $invoiced = array_merge($withDecision, ['documents' => array_merge($picture['documents'], [['type' => 'счёт', 'number' => '1', 'at' => '2026-11-30 10:00', 'payment' => ['state' => 'unpaid']]])]);
        $this->assertNotContains('invoice', array_column(RequestPictureDialog::apply($invoiced, $agreed)['owed'], 'key'));

        // MZ2026-02734: «выставьте счёт» первым письмом, ответили КП, клиент молчит — счёт не за нами (решение по КП
        // ведёт статус «КП отправлено»).
        $p = RequestPictureDialog::apply($picture, $dialog([]));
        $this->assertSame([], $p['owed']);

        // MZ2026-03749: «выставьте счёт на позицию 1», КП ещё не было — просьба о цене, её ведут позиции (не «ответить»).
        $noQuote = array_merge($picture, ['documents' => []]);
        $this->assertSame([], RequestPictureDialog::apply($noQuote, $dialog([]))['owed']);
        // «Счёт по КП №351014» — КП есть в другой заявке: счёт за нами (MZ2026-03788).
        $byQuote = $dialog([]);
        $byQuote['questions'][0]['q'] = 'Прошу выставить счёт по КП №351014';
        $this->assertSame(['ai:q:1'], array_column(RequestPictureDialog::apply($noQuote, $byQuote)['owed'], 'key'));
        // Позиций нет — отвечать клиенту есть о чём.
        $this->assertSame(['ai:q:1'], array_column(RequestPictureDialog::apply(array_merge($noQuote, ['positions' => []]), $dialog([]))['owed'], 'key'));

        // Просьба о счёте после КП — закрывает только счёт.
        $later = $dialog([]);
        $later['questions'][0]['at'] = '2026-11-16 06:25';
        $this->assertSame(['ai:q:1'], array_column(RequestPictureDialog::apply($picture, $later)['owed'], 'key'));
    }

    public function test_client_questions_closed_by_our_counter_question_a_new_invoice_or_the_invoice_debt(): void
    {
        $letter = fn (int $id, string $who, string $at) => ['id' => $id, 'who' => $who, 'at' => $at, 'copies' => 1, 'request' => null,
            'from' => 'x@y.ru', 'to' => [], 'subject' => '', 'snippet' => 'текст', 'files' => [], 'origin' => $id === 1, 'channel' => 'почта'];
        $base = [
            'request' => ['id' => 1, 'code' => 'MZ2026-00001', 'status' => 'quoted'],
            'positions' => [['n' => 1, 'active' => true]],
            'documents' => [['type' => 'КП', 'number' => '374000', 'at' => '2026-11-20 10:00', 'payment' => null]],
            'owed' => [], 'discrepancies' => [], 'chronicle' => [],
            'letters' => [$letter(1, 'client', '2026-11-20 09:00'), $letter(2, 'client', '2026-11-23 14:00'), $letter(3, 'we_client', '2026-11-23 14:27')],
        ];
        $q = fn (int $id, string $at, string $from, string $text, ?int $answer = null) => ['letter_id' => $id, 'at' => $at, 'from' => $from, 'to' => $from === 'клиент' ? 'мы' : 'клиент',
            'q' => $text, 'answer_letter_id' => $answer, 'answered_at' => null, 'answer' => null, 'positions' => []];
        $dialog = fn (array $questions, array $claims = []) => ['fingerprint' => RequestPictureDialog::fingerprint($base), 'letter_ids' => [1, 2, 3], 'analyzed_until' => '2026-11-23 14:27',
            'gists' => [], 'questions' => $questions, 'claims' => $claims, 'chains' => []];

        // MZ2026-02388: просил счёт, мы спросили паспорт и ИНН — ждём клиента, «Выставить счёт» не наш ход.
        $p = RequestPictureDialog::apply($base, $dialog([$q(2, '2026-11-23 14:00', 'клиент', 'Выставьте счёт на трос'), $q(3, '2026-11-23 14:27', 'мы', 'Пришлите скан паспорта и ИНН')]));
        $this->assertSame(['ai:q:3'], array_column($p['owed'], 'key'));

        // MZ2026-02106: «продлите срок счёта» — закрыт новым счётом после просьбы.
        $renewed = array_merge($base, ['documents' => array_merge($base['documents'], [['type' => 'счёт', 'number' => '12209', 'at' => '2026-11-24 10:08', 'payment' => ['state' => 'unpaid']]])]);
        $this->assertSame([], RequestPictureDialog::apply($renewed, $dialog([$q(2, '2026-11-23 14:00', 'клиент', 'Продлите срок действия счёта 12209')]))['owed']);

        // MZ2026-03747: долг «счёт» есть — «вышлите счёт» с ним одно дело, не второй «Ответить клиенту».
        $owesInvoice = array_merge($base, ['owed' => [['key' => 'invoice', 'who' => 'we', 'to' => 'client', 'what' => 'счёт', 'since' => '2026-11-23 14:00', 'positions' => [], 'detail' => null]]]);
        $this->assertSame(['invoice'], array_column(RequestPictureDialog::apply($owesInvoice, $dialog([$q(2, '2026-11-23 14:00', 'клиент', 'Согласовали, вышлите счёт')]))['owed'], 'key'));
        // Но вопрос «пришла ли оплата по счёту» — отдельный.
        $this->assertContains('ai:q:2', array_column(RequestPictureDialog::apply($owesInvoice, $dialog([$q(2, '2026-11-23 14:00', 'клиент', 'Пришла ли оплата по счёту?')]))['owed'], 'key'));

        // MZ2026-02227: «передали на согласование» не снимает вопрос клиента о маркировке.
        $p = RequestPictureDialog::apply($base, $dialog([$q(1, '2026-11-20 09:00', 'клиент', 'Есть ли маркировка «Честный знак»?')],
            [['letter_id' => 2, 'at' => '2026-11-23 14:00', 'who' => 'клиент', 'kind' => 'передали на согласование', 'text' => 'на согласовании']]));
        $this->assertContains('ai:q:1', array_column($p['owed'], 'key'));

        // MZ2026-01451: «уточню у поставщика, напишу» — не «Ответить клиенту», а выполнить обещание.
        $promised = $q(2, '2026-11-23 14:00', 'клиент', 'Какой год выпуска ограничителя?', 3);
        $promised['answer_kind'] = 'обещание';
        $promised['answered_at'] = '2026-11-23 14:27';
        $promised['answer'] = 'Уточню у поставщика, напишу';
        $p = RequestPictureDialog::apply($base, $dialog([$promised]));
        $this->assertSame(['promise:2'], array_column($p['owed'], 'key'));
        $this->assertStringContainsString('Уточню у поставщика', $p['owed'][0]['what']);
        // Ответ по существу — долга нет.
        $promised['answer_kind'] = 'ответ';
        $this->assertSame([], RequestPictureDialog::apply($base, $dialog([$promised]))['owed']);

        // MZ2026-02622: «можно ли купить кнопки» — просьба о поставке, её ведут позиции.
        $this->assertTrue(RequestPictureDialog::isQuoteAsk('Можно ли купить кнопки ELEX?'));
        $this->assertTrue(RequestPictureDialog::isQuoteAsk('Помогите опознать плату в пульт ревизии'));
    }

    public function test_positions_we_asked_the_client_about_wait_for_the_client_and_the_rest_go_on(): void
    {
        // MZ2026-03621: пульт SJEC подобран, шкив не опознан, про пульт управления спросили фото разъёма.
        $pos = fn (int $n, string $state, array $missing = []) => ['n' => $n, 'active' => true, 'state' => $state, 'state_label' => $state, 'article' => null,
            'name' => "поз $n", 'origin' => ['at' => '2026-11-30 16:18'], 'identification' => $missing ? ['missing' => $missing] : null];
        $picture = [
            'request' => ['id' => 1, 'code' => 'MZ2026-03621', 'status' => 'awaiting_client_clarification'],
            'positions' => [$pos(1, 'matched'), $pos(2, 'unmatched', ['Диаметр и ручьи']), $pos(3, 'unmatched')],
            'documents' => [],
            'owed' => [
                ['key' => 'quote', 'who' => 'we', 'to' => 'client', 'what' => 'КП по позициям 1', 'since' => '2026-11-30 16:18', 'positions' => [1], 'detail' => null],
                ['key' => 'identify', 'who' => 'we', 'to' => 'client', 'what' => 'опознать позиции 2, 3', 'since' => '2026-11-30 16:18', 'positions' => [2, 3], 'detail' => null],
            ],
            'discrepancies' => [],
            'letters' => [['id' => 9, 'who' => 'we_client', 'at' => '2026-11-30 17:00', 'copies' => 1, 'request' => null, 'from' => 'x@y.ru', 'to' => [], 'subject' => '', 'snippet' => '', 'files' => [], 'origin' => false, 'channel' => 'почта']],
            'chronicle' => [],
        ];
        $dialog = ['fingerprint' => RequestPictureDialog::fingerprint($picture), 'letter_ids' => [9], 'analyzed_until' => '2026-11-30 17:00', 'gists' => [], 'claims' => [], 'chains' => [],
            'questions' => [['letter_id' => 9, 'at' => '2026-11-30 17:00', 'from' => 'мы', 'to' => 'клиент', 'q' => 'Пришлите фото ответного разъёма', 'positions' => [3], 'answer_letter_id' => null]]];

        $owed = collect(RequestPictureDialog::apply($picture, $dialog)['owed'])->keyBy('key');

        $this->assertSame([1], $owed['quote']['positions']);
        $this->assertSame([2], $owed['identify']['positions']);
        $this->assertSame('опознать позиции 2', $owed['identify']['what']);
        $this->assertSame([3], $owed['ai:q:9']['positions']);
        $this->assertSame('client', $owed['ai:q:9']['who']);
    }
    public function test_a_supplier_letter_we_only_got_a_blind_copy_of_asks_us_nothing(): void
    {
        // Сверка 04.12.2026, MZ2026-04054: Unisystem шлёт наш запрос своим поставщикам с нами в скрытой копии —
        // «Предоставить цену на мотор» стало «ответ поставщику».
        $letter = fn (int $id, string $who, bool $blind) => ['id' => $id, 'who' => $who, 'at' => '2026-12-03 13:0'.$id, 'copies' => 1, 'request' => null,
            'from' => 'info@unisystem.si', 'to' => [], 'subject' => '', 'snippet' => 'текст', 'files' => [], 'origin' => false, 'channel' => 'почта', 'blind' => $blind];
        $picture = [
            'request' => ['id' => 1, 'code' => 'MZ2026-04054', 'status' => 'in_progress'],
            'positions' => [['n' => 1, 'active' => true]], 'documents' => [], 'owed' => [], 'discrepancies' => [], 'chronicle' => [],
            'letters' => [$letter(1, 'supplier', true), $letter(2, 'supplier', false)],
        ];
        $dialog = [
            'fingerprint' => RequestPictureDialog::fingerprint($picture), 'letter_ids' => [1, 2], 'analyzed_until' => '2026-12-03 13:02', 'gists' => [],
            'questions' => [
                ['letter_id' => 1, 'at' => '2026-12-03 13:01', 'from' => 'поставщик', 'to' => 'мы', 'q' => 'Предоставить цену на мотор MOT2252', 'answer_letter_id' => null],
                ['letter_id' => 2, 'at' => '2026-12-03 13:02', 'from' => 'поставщик', 'to' => 'мы', 'q' => 'Какое напряжение?', 'answer_letter_id' => null],
            ],
            'claims' => [], 'chains' => [],
        ];

        $this->assertSame(['ответ поставщику: Какое напряжение?'], array_column(RequestPictureDialog::apply($picture, $dialog)['owed'], 'what'));
    }
}
