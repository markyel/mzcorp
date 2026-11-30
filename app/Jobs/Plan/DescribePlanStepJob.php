<?php

namespace App\Jobs\Plan;

use App\Jobs\Concerns\OnHeavyQueue;
use App\Models\RequestPicture;
use App\Services\Plan\PlanStepService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Предмет и комментарий модели к шагу «Моего плана» (PlanStepService::describeStored). Очередь heavy: вызов модели с
 * резервным путём может идти дольше retry_after общей очереди. Ставится после фиксации транзакции — блокировка
 * уникальности в database-кэше обрывала транзакцию PostgreSQL (29.11.2026).
 */
class DescribePlanStepJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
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
        return 'plan-step-'.$this->requestId;
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    public static function dispatchFor(int $requestId): void
    {
        DB::afterCommit(function () use ($requestId) {
            try {
                self::dispatch($requestId);
            } catch (\Throwable $e) {
                Log::warning('DescribePlanStepJob: dispatch failed', ['request_id' => $requestId, 'error' => $e->getMessage()]);
            }
        });
    }

    public function handle(PlanStepService $steps): void
    {
        $picture = RequestPicture::query()->where('request_id', $this->requestId)->first();
        if ($picture !== null && $picture->next_step !== null) {
            $steps->describeStored($picture);
        }
    }
}
