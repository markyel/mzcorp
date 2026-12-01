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
        $claim = fn (string $kind, string $at) => ['letter_id' => 3, 'at' => $at, 'who' => 'клиент', 'kind' => $kind, 'text' => 'КП направлено собственнику'];
        $dialog = fn (array $claims) => ['fingerprint' => RequestPictureDialog::fingerprint($picture), 'letter_ids' => [1, 2, 3], 'analyzed_until' => '2026-11-16 06:25', 'gists' => [],
            'questions' => [['letter_id' => 1, 'at' => '2026-11-12 10:44', 'from' => 'клиент', 'to' => 'мы', 'q' => 'Выставьте счет на 2 дисплея с доставкой', 'answer_letter_id' => null]],
            'claims' => $claims, 'chains' => []];

        $p = RequestPictureDialog::apply($picture, $dialog([$claim('передали на согласование', '2026-11-16 06:25')]));
        $this->assertSame([['decision:373504', 'client', '2026-11-16 06:25']], array_map(fn ($o) => [$o['key'], $o['who'], $o['since']], $p['owed']));

        // Потом согласовали — счёт снова за нами.
        $p = RequestPictureDialog::apply($picture, $dialog([$claim('передали на согласование', '2026-11-16 06:25'), $claim('согласовали', '2026-11-20 09:00')]));
        $this->assertSame(['ai:q:1'], array_column($p['owed'], 'key'));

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
}
