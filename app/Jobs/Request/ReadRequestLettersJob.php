<?php

namespace App\Jobs\Request;

use App\Jobs\Concerns\OnHeavyQueue;
use App\Models\Request;
use App\Services\Request\Reading\LetterReadingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Новое чтение писем (v4) — рядом с боевой картиной, когда пришли письма. Встаёт после пошагового разбора
 * (AdvanceRequestDialogJob): вход берёт его описания вложений. Модель не ответила — до RETRIES повторов через 15 минут.
 */
class ReadRequestLettersJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use OnHeavyQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    private const RETRIES = 2;

    public function __construct(public readonly int $requestId, public readonly int $retry = 0)
    {
        $this->onHeavyQueue();
    }

    public function uniqueId(): string
    {
        return 'request-reading-'.$this->requestId;
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    public static function dispatchFor(int $requestId): void
    {
        if (! config('services.request_reading.enabled', false)) {
            return;
        }
        DB::afterCommit(function () use ($requestId) {
            try {
                self::dispatch($requestId);
            } catch (\Throwable $e) {
                Log::warning('ReadRequestLettersJob: dispatch failed', ['request_id' => $requestId, 'error' => $e->getMessage()]);
            }
        });
    }

    public function handle(LetterReadingService $reading): void
    {
        $request = Request::query()->find($this->requestId);
        if ($request === null || ! LetterReadingService::covers($request)) {
            return;
        }
        if ($reading->read($request) === null && $this->retry < self::RETRIES) {
            self::dispatch($this->requestId, $this->retry + 1)->delay(now()->addMinutes(15));
        }
    }
}
