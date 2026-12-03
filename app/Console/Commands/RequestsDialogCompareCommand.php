<?php

namespace App\Console\Commands;

use App\Models\Request;
use App\Models\RequestDialog;
use App\Services\Request\Dialog\RequestDialogCompare;
use Illuminate\Console\Command;

/**
 * Сверка «чей ход» пошагового разбора переписки с картиной заявки (RequestDialogCompare): по каждой разобранной заявке —
 * кто кому должен по одному и по другому; --diff — только расхождения. Расхождения разбираем глазами: ошибка разбора,
 * картины или обоих.
 *
 *   php artisan requests:dialog-compare --diff
 *   php artisan requests:dialog-compare MZ2026-01271
 */
class RequestsDialogCompareCommand extends Command
{
    protected $signature = 'requests:dialog-compare
        {codes?* : коды заявок}
        {--diff : только заявки с расхождением}
        {--open : только открытые заявки}';

    protected $description = 'Сверка «чей ход»: пошаговый разбор переписки против картины заявки';

    public function handle(RequestDialogCompare $compare): int
    {
        $ids = RequestDialog::query()->where('letters_done', '>', 0)->pluck('request_id');
        $q = Request::query()->whereIn('id', $ids)->orderBy('id');
        if ($codes = (array) $this->argument('codes')) {
            $q->whereIn('internal_code', $codes);
        }
        if ($this->option('open')) {
            $q->whereNull('closed_at');
        }
        $total = 0;
        $differ = 0;
        foreach ($q->get() as $r) {
            $c = $compare->compare($r);
            $total++;
            if ($c['differ'] !== []) {
                $differ++;
            } elseif ($this->option('diff')) {
                continue;
            }
            $this->line(sprintf("\n%s · %s · писем %d%s", $c['code'], $c['status'] ?? '—', $c['letters'], $c['differ'] ? ' · РАСХОДИТСЯ: '.implode(', ', $c['differ']) : ' · совпадает'));
            foreach (RequestDialogCompare::DIRECTIONS as $d) {
                if ($c['dialog'][$d] === [] && $c['picture'][$d] === []) {
                    continue;
                }
                $this->line("  {$d}".(in_array($d, $c['differ'], true) ? '  ≠' : ''));
                $this->line('    разбор:  '.($c['dialog'][$d] ? implode(' | ', $c['dialog'][$d]) : '—'));
                $this->line('    картина: '.($c['picture'][$d] ? implode(' | ', $c['picture'][$d]) : '—'));
            }
        }
        $this->info("\nЗаявок: {$total}, с расхождением «чей ход»: {$differ}");

        return self::SUCCESS;
    }
}
