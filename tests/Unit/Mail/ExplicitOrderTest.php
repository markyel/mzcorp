<?php

namespace Tests\Unit\Mail;

use App\Services\Mail\Routing\Handlers\ClosedWonThreadHandler;
use Tests\TestCase;

/** Новый заказ в треде выигранной сделки своими словами (MZ2026-02115: «счёт на данное реле 2 шт» ушёл в постпродажу). */
class ExplicitOrderTest extends TestCase
{
    public function test_order_with_quantity_is_recognised(): void
    {
        $this->assertTrue(ClosedWonThreadHandler::isExplicitOrder('Добрый день прошу выставить счет на данное реле в кол-ве 2 шт с учетом доставки'));
        $this->assertTrue(ClosedWonThreadHandler::isExplicitOrder('Сделайте КП на 70 метров'));
    }

    public function test_status_questions_are_not_orders(): void
    {
        $this->assertFalse(ClosedWonThreadHandler::isExplicitOrder('Когда получим по счёту 6272? Там 2 шт'));
        $this->assertFalse(ClosedWonThreadHandler::isExplicitOrder('Спасибо, счёт получили'));
    }
}
