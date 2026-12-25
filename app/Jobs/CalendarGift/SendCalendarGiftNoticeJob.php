<?php

namespace App\Jobs\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Services\CalendarGift\CalendarHandout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Одно сообщение записавшемуся: календарь готов (самовывоз) или с каким счётом его положить. Уже написали, выдали или
 * отменили, пока задача ждала, — не пишем. Без повторов: второе такое же сообщение хуже, чем пометка «не дошло».
 */
class SendCalendarGiftNoticeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    public function __construct(public int $recipientId) {}

    public function uniqueId(): string
    {
        return (string) $this->recipientId;
    }

    public function handle(CalendarHandout $handout): void
    {
        $r = CalendarGiftRecipient::query()->with('chat')->find($this->recipientId);
        if ($r === null || $r->status !== CalendarGiftRecipient::STATUS_NEW || $r->notified_at !== null || $r->delivery === null) {
            return;
        }
        $handout->notify($r);
    }
}
