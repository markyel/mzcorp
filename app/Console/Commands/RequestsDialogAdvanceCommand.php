<?php

namespace App\Console\Commands;

use App\Models\Request;
use App\Services\Request\Dialog\RequestDialogService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Пошаговый разбор переписки заявок (RequestDialogService) вручную: заявки по кодам или все открытые в охвате — для
 * первого заполнения и проверки. На письмо три вызова модели (суть дважды, решение).
 *
 *   php artisan requests:dialog-advance MZ2026-01271 --reset
 *   php artisan requests:dialog-advance --open --limit=50
 */
class RequestsDialogAdvanceCommand extends Command
{
    protected $signature = 'requests:dialog-advance
        {codes?* : коды заявок}
        {--open : все открытые заявки в охвате (services.request_dialog.since)}
        {--limit=50 : сколько заявок за запуск}
        {--letters=200 : сколько писем заявки за раз}
        {--reset : разобрать заново с первого письма}';

    protected $description = 'Пошаговый разбор переписки заявок (в тени рядом с картиной)';

    public function handle(RequestDialogService $dialogs): int
    {
        if (! config('services.request_dialog.enabled', false)) {
            $this->warn('Разбор выключен (REQUEST_DIALOG_ENABLED=false) — разбираю всё равно, по запросу.');
        }
        $q = Request::query()->whereNull('merged_into_id');
        if ($codes = (array) $this->argument('codes')) {
            $q->whereIn('internal_code', $codes);
        } elseif ($this->option('open')) {
            $q->whereNull('closed_at')->where('created_at', '>=', Carbon::parse((string) config('services.request_dialog.since', '2026-11-09')))->orderBy('id');
        } else {
            $this->error('Укажите коды заявок или --open.');

            return self::FAILURE;
        }
        foreach ($q->limit((int) $this->option('limit'))->get() as $r) {
            $res = $dialogs->advance($r, (int) $this->option('letters'), (bool) $this->option('reset'));
            $this->line(sprintf('%s: разобрано %d, осталось %d%s', $r->internal_code, $res['done'], $res['left'], $res['error'] ? ' — ошибка: '.$res['error'] : ''));
        }

        return self::SUCCESS;
    }
}
