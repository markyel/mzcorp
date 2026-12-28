<?php

namespace App\Jobs\CalendarGift;

use App\Models\CalendarGiftSurveyScan;
use App\Services\CalendarGift\SurveyScanReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Прочитать скан анкеты. Убрали или уже прочитали, пока задача ждала, — не читаем. */
class ReadSurveyScanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $backoff = 30;

    public int $timeout = 420;

    public function __construct(public int $scanId) {}

    public function handle(SurveyScanReader $reader): void
    {
        $scan = CalendarGiftSurveyScan::query()->find($this->scanId);
        if ($scan?->status === CalendarGiftSurveyScan::STATUS_QUEUED) {
            $reader->read($scan);
        }
    }

    public function failed(?Throwable $e): void
    {
        CalendarGiftSurveyScan::query()->whereKey($this->scanId)->where('status', CalendarGiftSurveyScan::STATUS_QUEUED)
            ->update(['status' => CalendarGiftSurveyScan::STATUS_FAILED, 'updated_at' => now()]);
        Log::error('CalendarGift: survey scan not read', ['scan_id' => $this->scanId, 'error' => mb_substr((string) $e?->getMessage(), 0, 300)]);
    }
}
