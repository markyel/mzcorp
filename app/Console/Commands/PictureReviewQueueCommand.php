<?php

namespace App\Console\Commands;

use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Request\Picture\PictureReviewQueue;
use Illuminate\Console\Command;

/** Очередь кураторов на день (PictureReviewQueue) — утром рабочего дня, после итогов по советам (plan:step-outcomes). */
class PictureReviewQueueCommand extends Command
{
    protected $signature = 'picture:review-queue {--force : и в выходной}';

    protected $description = 'Разбор шагов: набрать случаи кураторам на день';

    public function handle(PictureReviewQueue $queue, RussianWorkingDayService $calendar): int
    {
        if (! $this->option('force') && ! $calendar->isBusinessDay(now())) {
            return self::SUCCESS;
        }
        $this->info('Добавлено случаев: '.$queue->fill());

        return self::SUCCESS;
    }
}
