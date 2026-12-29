<?php

namespace App\Console\Commands\Reports;

use App\Models\WeeklyReport;
use App\Services\Reports\WeeklySupplierRequests;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Пересчитать «Запросов поставщикам» в уже сохранённых отчётах: до 29.12.2026 запросы через
 * QuoteParts в них не попадали. Меняются только эти числа — остальное в отчёте снимок на момент
 * генерации (просрочки, ожидания), пересчитывать его задним числом нельзя.
 *
 *   php artisan reports:recount-suppliers --from=2026-11-02 --dry-run
 */
class RecountSupplierRequestsCommand extends Command
{
    protected $signature = 'reports:recount-suppliers
        {--from= : Недели начиная с этой даты (понедельник), ГГГГ-ММ-ДД}
        {--dry-run : Показать, ничего не менять}';

    protected $description = 'Пересчитать запросы поставщикам в сохранённых еженедельных отчётах';

    public function handle(WeeklySupplierRequests $suppliers): int
    {
        if (! $this->option('from')) {
            $this->error('Укажите --from=ГГГГ-ММ-ДД.');

            return self::FAILURE;
        }

        $changed = 0;
        $reports = WeeklyReport::query()->with('user:id,name')
            ->where('period_start', '>=', Carbon::parse($this->option('from'))->toDateString())
            ->orderBy('period_start')->orderBy('user_id')->get();
        foreach ($reports as $report) {
            $data = $report->data;
            $was = $data['activity'];
            $new = $suppliers->counts($report->user_id, $report->period_start->copy()->startOfDay(), $report->period_end->copy()->endOfDay());
            if ($was === array_merge($was, $new)) {
                continue;
            }
            $changed++;
            $this->line(sprintf('%s  %s: запросов %d → %d (заявок %d), предложений %d → %d', $report->period_start->format('d.m.Y'),
                $report->user?->name, $was['rfqs'], $new['rfqs'], $new['rfq_requests'], $was['offers'], $new['offers']));
            if (! $this->option('dry-run')) {
                $data['activity'] = array_merge($was, $new);
                $report->update(['data' => $data]);
            }
        }
        $this->info(($this->option('dry-run') ? 'Изменилось бы' : 'Исправлено').' отчётов: '.$changed);

        return self::SUCCESS;
    }
}
