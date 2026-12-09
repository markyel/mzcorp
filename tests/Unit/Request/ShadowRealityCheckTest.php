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
}
