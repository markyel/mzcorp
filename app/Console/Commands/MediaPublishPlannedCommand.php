<?php

namespace App\Console\Commands;

use App\Models\MediaPublication;
use App\Services\Marketing\MediaPublisherService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Пост медиаплана на дату: «Согласовано» + дата публикации — выходит в этот день в services.marketing.planned_at
 * (МСК), в свой канал и его зеркала (Telegram → MAX). Объявления вроде «18.12 работаем до 16:00» (10.12.2026):
 * автопилот публикует только посты по темам, у поста, сделанного руками, дата была пометкой. Только сегодняшние —
 * давно забытые «Согласовано» сами не выйдут. Сбой площадки — до следующего запуска (повтор каждый час до вечера).
 */
class MediaPublishPlannedCommand extends Command
{
    protected $signature = 'media:publish-planned {--dry-run : показать, что вышло бы}';

    protected $description = 'Publish approved media posts planned for today';

    public function handle(MediaPublisherService $publisher): int
    {
        $due = MediaPublication::query()->where('status', 'approved')->whereDate('planned_for', now()->toDateString())
            ->whereNotNull('media_channel_id')->orderBy('id')->get();
        foreach ($due as $p) {
            if ($this->option('dry-run')) {
                $this->line("#{$p->id} {$p->title} → канал {$p->media_channel_id}");

                continue;
            }
            $res = $publisher->publish($p);
            $this->line("#{$p->id} {$p->title}: ".($res['ok'] ? 'опубликовано '.($res['url'] ?? '') : $res['message']));
            Log::info('Media: planned post', ['publication_id' => $p->id, 'ok' => $res['ok'], 'message' => $res['message'], 'url' => $res['url'] ?? null]);
        }
        if ($due->isEmpty()) {
            $this->line('На сегодня согласованных постов нет.');
        }

        return self::SUCCESS;
    }
}
