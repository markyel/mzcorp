<?php

namespace App\Jobs\Request;

use App\Jobs\Concerns\OnHeavyQueue;
use App\Models\Request;
use App\Services\Request\Picture\RequestPictureService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Разбор переписки заявки моделью для картины (RequestPictureDialog) — когда пришли новые письма. В очереди «heavy»:
 * вызов модели с резервным путём может идти дольше retry_after общей очереди (90 с), и задачу подхватил бы второй
 * воркер. Пачка писем подряд — один разбор (уникальна до начала обработки).
 */
class AnalyzeRequestDialogJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use OnHeavyQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $requestId)
    {
        $this->onHeavyQueue();
    }

    public function uniqueId(): string
    {
        return 'request-dialog-'.$this->requestId;
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    public static function dispatchFor(int $requestId): void
    {
        // Новые письма — и пошаговому разбору в тени (сам проверит, включён ли).
        AdvanceRequestDialogJob::dispatchFor($requestId);
        // Новое чтение (v4) встаёт за пошаговым разбором; выключен он — сразу.
        if (! config('services.request_dialog.enabled', false)) {
            ReadRequestLettersJob::dispatchFor($requestId);
        }
        if (! config('services.request_picture.dialog_enabled', true)) {
            return;
        }
        // Только после фиксации транзакции — см. BuildRequestPictureJob::dispatchFor.
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($requestId) {
            try {
                self::dispatch($requestId);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('AnalyzeRequestDialogJob: dispatch failed', ['request_id' => $requestId, 'error' => $e->getMessage()]);
            }
        });
    }

    public function handle(RequestPictureService $pictures): void
    {
        $request = Request::query()->find($this->requestId);
        if ($request !== null && RequestPictureService::covers($request) && ! $request->merged_into_id) {
            $pictures->rebuild($request, analyze: true);
        }
    }
}
