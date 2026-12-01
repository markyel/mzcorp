<?php

namespace App\Jobs\Request;

use App\Jobs\Concerns\OnHeavyQueue;
use App\Models\RequestPicture;
use App\Services\Request\Picture\RequestStoryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Рассказ о заявке (RequestStoryService) — ставится, когда карточку открыли, а заявка изменилась после прошлого
 * рассказа. Очередь heavy: вызов модели с резервным путём может идти дольше retry_after общей очереди.
 */
class WriteRequestStoryJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use OnHeavyQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $requestId)
    {
        $this->onHeavyQueue();
    }

    public function uniqueId(): string
    {
        return 'request-story-'.$this->requestId;
    }

    public function uniqueFor(): int
    {
        return 600;
    }

    public static function dispatchFor(int $requestId): void
    {
        try {
            self::dispatch($requestId);
        } catch (\Throwable $e) {
            Log::warning('WriteRequestStoryJob: dispatch failed', ['request_id' => $requestId, 'error' => $e->getMessage()]);
        }
    }

    public function handle(RequestStoryService $stories): void
    {
        $row = RequestPicture::query()->where('request_id', $this->requestId)->first();
        if ($row !== null) {
            $stories->refresh($row);
        }
    }
}
