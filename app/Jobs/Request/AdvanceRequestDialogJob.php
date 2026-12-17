<?php

namespace App\Jobs\Request;

use App\Jobs\Concerns\OnHeavyQueue;
use App\Models\Request;
use App\Services\Request\Dialog\RequestDialogService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Пошаговый разбор новых писем заявки (RequestDialogService) — в тени рядом с картиной, когда пришли письма. Очередь
 * «heavy»: на письмо три вызова модели (суть дважды, решение). За раз — services.request_dialog.letters_per_run писем;
 * остались — задача ставит себя снова.
 *
 * 04.12.2026: уникальность держится только в очереди — пока шёл разбор, задача по следующему письму запускалась на
 * втором обработчике и падала на request_dialogs_request_id_unique (и модель считала дважды). Теперь разбор заявки
 * идёт под блокировкой, вторая задача встаёт через минуту. Модель не ответила — до RETRIES повторов через 15 минут,
 * а не до следующего письма заявки.
 */
class AdvanceRequestDialogJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use OnHeavyQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /** Сколько раз повторить разбор, если модель не ответила. */
    private const RETRIES = 3;

    public function __construct(public readonly int $requestId, public readonly int $retry = 0)
    {
        $this->onHeavyQueue();
    }

    public function uniqueId(): string
    {
        return 'request-dialog-steps-'.$this->requestId;
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    public static function dispatchFor(int $requestId): void
    {
        if (! config('services.request_dialog.enabled', false)) {
            return;
        }
        DB::afterCommit(function () use ($requestId) {
            try {
                self::dispatch($requestId);
            } catch (\Throwable $e) {
                Log::warning('AdvanceRequestDialogJob: dispatch failed', ['request_id' => $requestId, 'error' => $e->getMessage()]);
            }
        });
    }

    public function handle(RequestDialogService $dialogs): void
    {
        $request = Request::query()->find($this->requestId);
        if ($request === null || ! RequestDialogService::covers($request)) {
            return;
        }
        // Разбор этой заявки уже идёт на другом обработчике — встаём следом, а не параллельно.
        $lock = Cache::lock('request-dialog-run:'.$this->requestId, $this->timeout + 60);
        if (! $lock->get()) {
            self::dispatch($this->requestId, $this->retry)->delay(now()->addMinute());

            return;
        }
        try {
            $res = $dialogs->advance($request, max(1, (int) config('services.request_dialog.letters_per_run', 6)));
        } finally {
            $lock->release();
        }
        if ($res['left'] > 0 && $res['error'] === null) {
            self::dispatch($this->requestId)->delay(now()->addSeconds(5));
        } elseif ($res['error'] !== null && $this->retry < self::RETRIES) {
            self::dispatch($this->requestId, $this->retry + 1)->delay(now()->addMinutes(15));
        } else {
            // Разобрано всё (или повторы кончились) — описания вложений готовы, очередь нового чтения (v4).
            ReadRequestLettersJob::dispatchFor($this->requestId);
        }
    }
}
