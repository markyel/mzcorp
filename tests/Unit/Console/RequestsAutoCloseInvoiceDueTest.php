<?php

namespace Tests\Unit\Console;

use App\Console\Commands\RequestsAutoCloseInactiveCommand as Cmd;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Invoices\InvoiceService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Срок авто-закрытия по неоплаченному счёту
 * (RequestsAutoCloseInactiveCommand::invoiceUnpaidDueAt).
 *
 * Регресс 16.12.2026: MZ2026-04930/04925/04945/04850 — счета от 09.12 со сроком
 * «до 16.12 23:59» закрыты системой 16.12 в 08:00 с текстом «не оплачен более
 * 5 раб. дн.», хотя прошло четыре полных рабочих дня и счёт ещё действовал.
 * Причина — порог считался от НАЧАЛА пятого рабочего дня, а срок счёта — до его
 * КОНЦА.
 *
 * Pure-функция — БД не нужна (Laravel TestCase ради config: таймзона, календарь).
 */
class RequestsAutoCloseInvoiceDueTest extends TestCase
{
    private function calendar(): RussianWorkingDayService
    {
        return new RussianWorkingDayService();
    }

    private function at(string $dateTime): CarbonImmutable
    {
        return CarbonImmutable::parse($dateTime, config('app.timezone'));
    }

    /** Закрывать можно, только когда now строго позже срока — как в ветке (c) команды. */
    private function closable(CarbonImmutable $now, CarbonImmutable $due): bool
    {
        return ! $now->lessThanOrEqualTo($due);
    }

    public function test_not_closed_on_the_morning_of_the_last_validity_day(): void
    {
        // MZ2026-04945: выставлен ср 09.12 15:51, срок по умолчанию 5 раб. дн.
        $issued = $this->at('2026-12-09 15:51:00');
        [$expires] = InvoiceService::computeExpiry($this->calendar(), $issued, null, 5);
        $this->assertSame('2026-12-16 23:59:59', $expires->format('Y-m-d H:i:s'));

        $due = Cmd::invoiceUnpaidDueAt($this->calendar(), $issued, $expires, 5);

        $this->assertSame('2026-12-16 23:59:59', $due->format('Y-m-d H:i:s'));
        $this->assertFalse($this->closable($this->at('2026-12-16 08:00:08'), $due), 'утро последнего дня действия счёта — закрывать рано');
        $this->assertTrue($this->closable($this->at('2026-12-17 08:00:00'), $due), 'наутро после срока — можно');
    }

    public function test_friday_invoice_is_not_closed_before_its_expiry(): void
    {
        // MZ2026-04239: выставлен пт 04.12 11:23, срок до пт 11.12 23:59, закрыт 11.12 08:00.
        $issued = $this->at('2026-12-04 11:23:00');
        [$expires] = InvoiceService::computeExpiry($this->calendar(), $issued, null, 5);

        $due = Cmd::invoiceUnpaidDueAt($this->calendar(), $issued, $expires, 5);

        $this->assertFalse($this->closable($this->at('2026-12-11 08:00:09'), $due));
        // Суббота и воскресенье — после срока; сам крон в выходные тоже работает.
        $this->assertTrue($this->closable($this->at('2026-12-12 08:00:00'), $due));
    }

    public function test_never_earlier_than_default_expiry_for_any_issue_day(): void
    {
        // Порог закрытия и срок счёта заданы одним числом рабочих дней — закрытие не может
        // опережать expires_at ни для какого дня выставления (выходные, новогодние каникулы).
        $day = $this->at('2026-12-01 10:00:00');
        for ($i = 0; $i < 45; $i++, $day = $day->addDay()) {
            [$expires] = InvoiceService::computeExpiry($this->calendar(), $day, null, 5);
            $due = Cmd::invoiceUnpaidDueAt($this->calendar(), $day, $expires, 5);

            $this->assertTrue($due->greaterThanOrEqualTo($expires), 'выставлен '.$day->toDateString());
        }
    }

    public function test_waits_for_longer_validity_taken_from_the_document(): void
    {
        // В счёте написано «действителен до 25.12» — порог 5 раб. дн. его не укорачивает.
        $issued = $this->at('2026-12-09 15:51:00');
        [$expires] = InvoiceService::computeExpiry($this->calendar(), $issued, $this->at('2026-12-25 00:00:00'), 5);

        $due = Cmd::invoiceUnpaidDueAt($this->calendar(), $issued, $expires, 5);

        $this->assertSame('2026-12-25 23:59:59', $due->format('Y-m-d H:i:s'));
        $this->assertFalse($this->closable($this->at('2026-12-17 08:00:00'), $due));
    }

    public function test_threshold_longer_than_validity_gives_extra_days_after_expiry(): void
    {
        // auto_close.invoice_days = 7 при сроке счёта 5: закрытие через 2 раб. дня после expires_at.
        $issued = $this->at('2026-12-09 15:51:00');
        [$expires] = InvoiceService::computeExpiry($this->calendar(), $issued, null, 5);

        $due = Cmd::invoiceUnpaidDueAt($this->calendar(), $issued, $expires, 7);

        $this->assertSame('2026-12-18 23:59:59', $due->format('Y-m-d H:i:s'));
    }

    public function test_without_expires_at_uses_end_of_nth_business_day(): void
    {
        $issued = $this->at('2026-12-09 15:51:00');

        $due = Cmd::invoiceUnpaidDueAt($this->calendar(), $issued, null, 5);

        $this->assertSame('2026-12-16 23:59:59', $due->format('Y-m-d H:i:s'));
    }
}
