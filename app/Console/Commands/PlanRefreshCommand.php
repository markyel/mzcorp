<?php

namespace App\Console\Commands;

use App\Models\Request;
use App\Services\Plan\PlanStepService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Шаги «Моего плана» по открытым заявкам: пересчёт правилами (напоминания зависят от прошедших дней — «ждать»
 * становится «напомнить» без нового события). Шаг сменился — описание моделью задачей (или сразу с --describe).
 * По расписанию раз в час; разово — заполнить шаги после выкладки.
 *
 *   php artisan plan:refresh
 *   php artisan plan:refresh --describe --limit=300
 */
class PlanRefreshCommand extends Command
{
    protected $signature = 'plan:refresh
        {--describe : описать изменившиеся шаги моделью сразу (иначе — задачей в очереди)}
        {--limit=0 : не больше N заявок (0 — все)}';

    protected $description = '«Мой план»: пересчитать следующий шаг по открытым заявкам';

    public function handle(PlanStepService $steps): int
    {
        $query = Request::query()
            ->whereNull('merged_into_id')
            ->whereNotIn('status', ['closed_won', 'closed_lost'])
            ->where('created_at', '>=', Carbon::parse((string) config('services.request_picture.since', '2026-11-09')))
            ->whereHas('picture')
            ->with('picture')
            ->orderBy('id');
        if ((int) $this->option('limit') > 0) {
            $query->limit((int) $this->option('limit'));
        }
        $n = $changed = 0;
        foreach ($query->cursor() as $r) {
            $before = $r->picture->next_step_key;
            try {
                $steps->refresh($r, $r->picture, (bool) $this->option('describe'));
            } catch (\Throwable $e) {
                $this->warn($r->internal_code.': '.$e->getMessage());

                continue;
            }
            $n++;
            $changed += (int) ($r->picture->next_step_key !== $before);
        }
        $this->info(sprintf('Заявок: %d, шаг сменился: %d.', $n, $changed));

        return self::SUCCESS;
    }
}
