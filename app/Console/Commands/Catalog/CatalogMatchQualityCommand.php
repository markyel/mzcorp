<?php

namespace App\Console\Commands\Catalog;

use App\Services\Catalog\MatchQualityService;
use Illuminate\Console\Command;

/**
 * Точность автоподбора карточек по неделям — таблица на странице «Аудит матчинга».
 *
 *   php artisan catalog:match-quality              # последние недели (КП приходят с опозданием)
 *   php artisan catalog:match-quality --weeks=10
 */
class CatalogMatchQualityCommand extends Command
{
    protected $signature = 'catalog:match-quality {--weeks= : Сколько последних недель пересчитать}';

    protected $description = 'Точность автоподбора карточек против КП по неделям';

    public function handle(MatchQualityService $quality): int
    {
        $weeks = $quality->recount((int) ($this->option('weeks') ?: MatchQualityService::RECOUNT_WEEKS));
        $table = $quality->table();
        $this->info("Пересчитано недель: {$weeks}.");
        $this->table(['Что прислал клиент', 'С КП', 'Верно', 'Другая', 'Предложена', 'из них верно', 'Не подобрала'], array_map(
            fn (array $k) => [$k['label'], $k['quoted'], $k['matched'], $k['other'], $k['suggested'], $k['suggested_right'], $k['missed']], $table['kinds'],
        ));

        return self::SUCCESS;
    }
}
