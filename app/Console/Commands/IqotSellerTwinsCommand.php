<?php

namespace App\Console\Commands;

use App\Models\MarketSellerTwinHint;
use App\Services\Iqot\IqotMarket;
use App\Services\Iqot\SellerTwins;
use Illuminate\Console\Command;

/**
 * Сайты-близнецы в ценах рынка IQOT (SellerTwins): найти пары сайтов с совпадающими ценами — в подсказки на странице
 * «Сайты-близнецы». Ничего не объединяет: объединяют по подтверждению.
 *
 *   php artisan iqot:seller-twins          найти и показать подсказки (расписание — раз в сутки)
 */
class IqotSellerTwinsCommand extends Command
{
    protected $signature = 'iqot:seller-twins';

    protected $description = 'Подсказки «сайты-близнецы»: пары сайтов с одинаковыми ценами в мониторинге IQOT';

    public function handle(SellerTwins $twins): int
    {
        $n = $twins->scanHints();
        $this->info('Подсказок ждут решения: '.$n);
        foreach (MarketSellerTwinHint::query()->where('status', MarketSellerTwinHint::PENDING)->orderByDesc('shared')->limit(30)->get() as $h) {
            $this->line(sprintf('  %-28s %-28s общих %3d, цена совпадает %3d (%d%%)', IqotMarket::readableDomain($h->domain_a),
                IqotMarket::readableDomain($h->domain_b), $h->shared, $h->equal, round(100 * $h->equal / max(1, $h->shared))));
        }

        return self::SUCCESS;
    }
}
