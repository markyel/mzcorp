<?php

namespace Tests\Unit\Request;

use App\Models\RequestSignal;
use App\Services\Request\Dialog\RequestSignalRecorder;
use PHPUnit\Framework\TestCase;

/** Сигналы теневого разбора из журнала статусов: только события не из переписки (09.12.2026). */
class RequestSignalKindTest extends TestCase
{
    public function test_events_outside_the_letters_become_signals(): void
    {
        $this->assertSame(RequestSignal::PAYMENT, RequestSignalRecorder::kindFor('invoice_paid', 'invoiced', 'paid'));
        $this->assertSame(RequestSignal::PAYMENT, RequestSignalRecorder::kindFor('invoice_partially_paid', 'invoiced', 'invoiced'));
        $this->assertSame(RequestSignal::INVOICE_EXPIRED, RequestSignalRecorder::kindFor('invoice_expired', 'invoiced', 'quoted'));
        $this->assertSame(RequestSignal::BALL_CLIENT, RequestSignalRecorder::kindFor('manual_ball_client', 'in_progress', 'in_progress'));
        $this->assertSame(RequestSignal::STRUCTURE, RequestSignalRecorder::kindFor('created_partial_quote_remainder', null, 'in_progress'));
        $this->assertSame(RequestSignal::ITEMS_REVIEWED, RequestSignalRecorder::kindFor('suggestion_rejected', 'quoted', 'quoted'));
        $this->assertSame(RequestSignal::ONEC_NUMBER, RequestSignalRecorder::kindFor('onec_number_set', 'in_progress', 'in_progress'));
        // Закрытие, реанимация, пауза и ручная смена статуса — status.
        $this->assertSame(RequestSignal::STATUS, RequestSignalRecorder::kindFor('system_close_lost', 'quoted', 'closed_lost'));
        $this->assertSame(RequestSignal::STATUS, RequestSignalRecorder::kindFor('manual_reanimate', 'closed_lost', 'in_progress'));
        $this->assertSame(RequestSignal::STATUS, RequestSignalRecorder::kindFor('manual', 'in_progress', 'quoted'));
    }

    public function test_decisions_from_the_letters_are_not_signals(): void
    {
        // Тень читает письма сама: решения ИИ по ответам клиента, разбор позиций из ответа — не сигналы.
        $this->assertNull(RequestSignalRecorder::kindFor('ai_auto_apply', 'quoted', 'awaiting_invoice'));
        $this->assertNull(RequestSignalRecorder::kindFor('items_parsed_from_reply', 'quoted', 'quoted'));
        $this->assertNull(RequestSignalRecorder::kindFor('auto_first_open', 'assigned', 'in_progress'));
        $this->assertNull(RequestSignalRecorder::kindFor('llm_whatever', 'quoted', 'quoted'));
    }
}
