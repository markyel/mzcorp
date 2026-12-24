<?php

namespace App\Console\Commands\Catalog;

use App\Services\Catalog\CatalogTermIndex;
use Illuminate\Console\Command;

/**
 * Обозначения карточек каталога (catalog_item_terms) для подбора по коду, надписи, напряжению, размерам. После
 * загрузки каталога изменившиеся карточки обновляет ResolvePendingFromCatalogJob; команда — первый запуск и
 * пересборка после правки разбора (PositionDesignations).
 *
 *   php artisan catalog:terms-sync
 */
class CatalogTermsSyncCommand extends Command
{
    protected $signature = 'catalog:terms-sync';

    protected $description = 'Обозначения из названий карточек каталога для подбора позиций';

    public function handle(CatalogTermIndex $index): int
    {
        $r = $index->sync();
        $this->info(sprintf('Карточек: %d, обозначений добавлено: %d, убрано: %d.', $r['cards'], $r['added'], $r['removed']));

        return self::SUCCESS;
    }
}
