<?php

namespace App\Console\Commands;

use App\Models\RequestShadowCheck;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Request\Dialog\ShadowRealityCheck;
use Illuminate\Console\Command;

/**
 * Сверка тени и боевой картины с реальностью (ShadowRealityCheck).
 *
 *   php artisan requests:shadow-check --snapshot     утренний снимок «чей ход» (расписание, рабочие дни)
 *   php artisan requests:shadow-check --resolve      подвести реальность по снимкам с закрытым окном (расписание)
 *   php artisan requests:shadow-check --days=14      итог и разногласия за 14 дней
 */
class RequestsShadowCheckCommand extends Command
{
    protected $signature = 'requests:shadow-check
        {--snapshot : снять «чей ход» по открытым заявкам тени}
        {--resolve : подвести реальность по снимкам с закрытым окном}
        {--days=14 : период итога}
        {--list=30 : сколько ошибок тени показать}';

    protected $description = 'Сверка «чей ход»: тень и боевая картина против того, что случилось на самом деле';

    public function handle(ShadowRealityCheck $check, RussianWorkingDayService $calendar): int
    {
        if ($this->option('snapshot')) {
            if (! $calendar->isBusinessDay(now())) {
                $this->line('Нерабочий день — снимка нет.');

                return self::SUCCESS;
            }
            $this->info('Снято заявок: '.$check->snapshot());

            return self::SUCCESS;
        }
        if ($this->option('resolve')) {
            $this->info('Подведено снимков: '.$check->resolve());

            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        $s = $check->summary($days);
        $this->line("За {$days} дн.: снимков с итогом {$s['checks']}, кто-то сдвинулся — {$s['moved']}, тишина — {$s['silent']} (тишина — только по закрытому окну).");
        $this->line("«Чей ход» на линии с клиентом: тень {$s['shadow']}% · боевая {$s['live']}% · порог {$s['threshold']}%".
            ($s['moved'] > 0 && $s['shadow'] >= $s['threshold'] && $s['shadow'] >= $s['live'] ? ' — тень проходит' : ''));
        $this->line("Поставщик (ждём ↔ ответил): тень {$s['shadow_supplier']}% · боевая {$s['live_supplier']}%");

        $wrong = RequestShadowCheck::query()->with('request:id,internal_code')->whereNotNull('real_turn')->where('taken_at', '>=', now()->subDays($days))
            ->where('real_turn', '!=', 'тишина')->whereColumn('shadow_turn', '!=', 'real_turn')->latest('taken_at')->limit((int) $this->option('list'))->get();
        if ($wrong->isNotEmpty()) {
            $this->line("\nТень ошиблась (последние):");
        }
        foreach ($wrong as $c) {
            $this->line(sprintf("\n%s · %s · тень: %s · боевая: %s · на деле: %s — %s", $c->request?->internal_code, $c->taken_at->format('d.m'), $c->shadow_turn, $c->live_turn,
                $c->real_turn, mb_substr((string) ($c->real_event['what'] ?? ''), 0, 120)));
            $this->line('  тень:    '.(implode(' | ', array_slice((array) $c->shadow_owed, 0, 4)) ?: '—'));
            $this->line('  боевая:  '.(implode(' | ', array_slice((array) $c->live_owed, 0, 4)) ?: '—'));
        }

        return self::SUCCESS;
    }
}
