<?php

namespace Tests\Unit\Mail;

use App\Services\Request\CitedInvoiceChildService;
use Tests\TestCase;

/** Дочерняя «на счёт по КП»: свой текст клиента сверх КП разбирается (MZ2026-02597, 01270, 00776). */
class CitedInvoiceChildOwnTextTest extends TestCase
{
    public function test_own_items_are_recognised(): void
    {
        $this->assertTrue(CitedInvoiceChildService::ownTextNamesItems('прошу выставить счёт на редукторное масло 12л VG460'));
        $this->assertTrue(CitedInvoiceChildService::ownTextNamesItems('счёт на фрикционное колесо 2 шт'));
        $this->assertTrue(CitedInvoiceChildService::ownTextNamesItems('M02014 — 124 шт'));
        $this->assertTrue(CitedInvoiceChildService::ownTextNamesItems('И дополнительно нужно по 2 ролика к счетам'));
        $this->assertTrue(CitedInvoiceChildService::ownTextNamesItems('Примите заявку на 2(ремня) и 2(две) огибные роликовые'));
        $this->assertFalse(CitedInvoiceChildService::ownTextNamesItems('Прошу выставить счет на компанию ООО Лифт'));
    }

    public function test_plain_invoice_requests_are_not(): void
    {
        $this->assertFalse(CitedInvoiceChildService::ownTextNamesItems('Прошу выставить счёт по этому КП на компанию ООО «Лифт»'));
        $this->assertFalse(CitedInvoiceChildService::ownTextNamesItems('Выставите, пожалуйста, счёт на оплату'));
    }
}
