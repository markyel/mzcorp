<?php

namespace App\Jobs\Request;

use App\Models\Request;
use App\Services\Request\Picture\RequestPictureService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Пересборка картины заявки после события. Ставится с задержкой services.request_picture.debounce_seconds; пока ждёт —
 * новые события той же заявки не ставят вторую (уникальность до начала обработки), так что пачка событий (письмо →
 * разбор позиций → назначение) даёт одну сборку на свежих данных. Событие во время сборки поставит следующую.
 */
class BuildRequestPictureJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public readonly int $requestId)
    {
    }

    public function uniqueId(): string
    {
        return 'request-picture-'.$this->requestId;
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    /** Запуск от события заявки: в охвате и без повторов, пока прошлая не взята в работу. */
    public static function dispatchFor(int $requestId): void
    {
        if (! config('services.request_picture.enabled', true)) {
            return;
        }
        self::dispatch($requestId)->delay(now()->addSeconds((int) config('services.request_picture.debounce_seconds', 120)));
    }

    public function handle(RequestPictureService $pictures): void
    {
        $request = Request::query()->find($this->requestId);
        if ($request === null || ! RequestPictureService::covers($request)) {
            return;
        }
        // Объединённая заявка — часть той, в которую влита: пересобираем ту.
        if ($request->merged_into_id) {
            $target = Request::query()->find($request->merged_into_id);
            if ($target !== null && RequestPictureService::covers($target)) {
                $pictures->rebuild($target);
            }

            return;
        }
        $pictures->rebuild($request);
    }
}
