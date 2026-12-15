<?php

namespace Tests\Unit\Request;

use App\Services\Request\Dialog\ShadowRealityCheck;
use PHPUnit\Framework\TestCase;

/** Сверка «чей ход» тени и боевой картины с реальностью (09.12.2026). */
class ShadowRealityCheckTest extends TestCase
{
    public function test_whose_turn_by_the_shadow_and_by_the_picture(): void
    {
        // Мы должны клиенту — наш ход, даже если и клиент что-то должен.
        $this->assertSame(['turn' => 'мы', 'supplier' => true], ShadowRealityCheck::shadowTurn([
            ['who' => 'клиент', 'to' => 'мы'], ['who' => 'мы', 'to' => 'клиент'], ['who' => 'поставщик', 'to' => 'мы'],
        ]));
        $this->assertSame(['turn' => 'клиент', 'supplier' => false], ShadowRealityCheck::shadowTurn([['who' => 'клиент', 'to' => 'мы'], ['who' => 'мы', 'to' => 'поставщик']]));
        $this->assertSame(['turn' => 'никто', 'supplier' => false], ShadowRealityCheck::shadowTurn([]));
        $this->assertSame(['turn' => 'мы', 'supplier' => false], ShadowRealityCheck::liveTurn([['who' => 'we', 'to' => 'client', 'what' => 'цену']]));
        $this->assertSame(['turn' => 'клиент', 'supplier' => true], ShadowRealityCheck::liveTurn([['who' => 'client', 'to' => 'we'], ['who' => 'supplier', 'to' => 'we']]));
    }

    public function test_reality_is_the_first_move_on_the_client_line(): void
    {
        $real = ShadowRealityCheck::realTurn([
            ['at' => '2026-12-10 12:00', 'actor' => 'мы', 'what' => 'КП'],
            ['at' => '2026-12-10 09:15', 'actor' => 'поставщик', 'what' => 'цена QuoteParts'],
            ['at' => '2026-12-10 11:00', 'actor' => 'клиент', 'what' => 'письмо'],
        ]);
        $this->assertSame('клиент', $real['turn']);
        $this->assertTrue($real['supplier']);
        $this->assertSame('тишина', ShadowRealityCheck::realTurn([['at' => '2026-12-10 09:15', 'actor' => 'поставщик', 'what' => 'цена']])['turn']);
    }

    public function test_both_sides_can_owe_and_each_debt_is_checked_on_its_own(): void
    {
        // Должны оба (15.12.2026): клиент оплатил выданную часть, мы прислали КП на остаток — не в ответ на оплату.
        $d = ShadowRealityCheck::sideDebts([
            ['at' => '2026-12-10 12:00', 'actor' => 'мы', 'what' => 'почта: КП на остальные позиции во вложении', 'answers_new' => false],
            ['at' => '2026-12-10 11:00', 'actor' => 'клиент', 'what' => 'оплата счёта №13016'],
        ]);
        $this->assertTrue($d['we']);
        $this->assertTrue($d['client']);

        // Клиент попросил счёт в окне, мы выставили — это ответ на новое письмо клиента: наш долг на момент снимка не доказан.
        $d = ShadowRealityCheck::sideDebts([
            ['at' => '2026-12-10 11:00', 'actor' => 'клиент', 'what' => 'почта: Выставьте счёт на 5 штук согласно КП', 'answers_new' => false],
            ['at' => '2026-12-10 11:30', 'actor' => 'мы', 'what' => 'почта: Счёт во вложении', 'answers_new' => true],
        ]);
        $this->assertFalse($d['we']);
        $this->assertTrue($d['client']);

        // Клиент торопит — наш долг был; это не его шаг по своему долгу. Наше «напоминаем о КП» — не снятие своего долга.
        $d = ShadowRealityCheck::sideDebts([
            ['at' => '2026-12-10 10:00', 'actor' => 'мы', 'what' => 'почта: Напоминаем о нашем КП, актуально ли ещё?', 'answers_new' => false],
            ['at' => '2026-12-11 10:00', 'actor' => 'клиент', 'what' => 'почта: Добрый день, есть информация по запросу?', 'answers_new' => false],
        ]);
        $this->assertTrue($d['we']);
        $this->assertFalse($d['client']);

        // Без цепочки почты (мессенджер, оплата) — ответ, если раньше в окне ходила другая сторона.
        $d = ShadowRealityCheck::sideDebts([
            ['at' => '2026-12-10 10:00', 'actor' => 'мы', 'what' => 'сообщение: Счёт 13100 во вложении'],
            ['at' => '2026-12-10 15:00', 'actor' => 'клиент', 'what' => 'оплата счёта №13100'],
        ]);
        $this->assertTrue($d['we']);
        $this->assertFalse($d['client']);
        $this->assertFalse(ShadowRealityCheck::sideDebts([['at' => '2026-12-10 09:15', 'actor' => 'поставщик', 'what' => 'цена']])['moved']);
    }

    public function test_predicted_debts_of_both_sides(): void
    {
        $this->assertSame(['we' => true, 'client' => true], ShadowRealityCheck::predictedDebts(['мы→клиент: приобрести [P3] · частично', 'клиент→мы: продать [P1, P2]']));
        $this->assertSame(['we' => false, 'client' => true], ShadowRealityCheck::predictedDebts(['client→we: решение по КП №376275', 'supplier→we: цену']));
        $this->assertSame(['we' => false, 'client' => false], ShadowRealityCheck::predictedDebts([]));
    }
}
