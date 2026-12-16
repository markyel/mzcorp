<?php

namespace App\Console\Commands;

use App\Models\LossReview;
use App\Services\Analytics\LossReviewService;
use Illuminate\Console\Command;

/**
 * Разбор потерь без КП (Аналитика → «Потери без КП»): пересчитать группы по правилам за период и показать журнал
 * ошибок системы — по нему правим правила (что завело лишнюю заявку, сколько раз, примеры).
 *
 *   php artisan analytics:losses                 пересчёт за 30 дней (расписание, утром)
 *   php artisan analytics:losses --days=7 --journal   плюс журнал ошибок системы с примерами
 */
class AnalyticsLossesCommand extends Command
{
    protected $signature = 'analytics:losses
        {--days=30 : период по дате закрытия}
        {--journal : показать журнал ошибок системы}
        {--examples=5 : примеров на вид ошибки}';

    protected $description = 'Разбор потерь без КП: пересчёт групп и журнал ошибок системы';

    public function handle(LossReviewService $service): int
    {
        $days = max(1, (int) $this->option('days'));
        $from = now()->subDays($days)->startOfDay();
        $n = $service->refresh($from, now());
        $this->info("Разобрано заявок: {$n} (закрыты потерей без КП и 1С за {$days} дн.)");

        $rows = LossReview::query()->with('request:id,internal_code,subject')->where('closed_at', '>=', $from)->get();
        $byGroup = $rows->groupBy(fn (LossReview $r) => $r->group());
        foreach (LossReviewService::GROUPS as $g => $label) {
            $this->line(sprintf('  %-28s %d', $label, $byGroup->get($g)?->count() ?? 0));
        }

        if ($this->option('journal')) {
            $this->newLine();
            $this->info('Журнал ошибок системы:');
            $errors = $rows->filter(fn (LossReview $r) => $r->group() === 'system_error')->groupBy(fn (LossReview $r) => $r->kind() ?? 'other');
            foreach ($errors->sortByDesc(fn ($list) => $list->count()) as $kind => $list) {
                $this->line(sprintf('  %s — %d', LossReviewService::KINDS[$kind] ?? $kind, $list->count()));
                foreach ($list->take((int) $this->option('examples')) as $r) {
                    $this->line(sprintf('     %s · %s%s', $r->request?->internal_code, mb_substr((string) $r->request?->subject, 0, 70),
                        $r->manual_group ? ' · отметил руководитель'.($r->manual_note ? ': '.$r->manual_note : '') : ''));
                }
            }
        }

        return self::SUCCESS;
    }
}
