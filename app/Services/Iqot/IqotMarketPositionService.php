<?php

namespace App\Services\Iqot;

use App\Models\CatalogItem;
use App\Models\IqotMonitoringItem;
use App\Models\IqotPosition;

/**
 * «Позиция в рынке» (08.12.2026): где наш прайс относительно цен мониторинга IQOT — доли позиций по зонам, отдельно
 * товар в наличии и под заказ. Цены без НДС, как в IqotMarket (наша — цена каталога / (1 + НДС)).
 *
 * Зоны: «в рынке» — медиана ± market_band_pct; «скорее ниже / выше» — дальше, но в границах мониторинга (между
 * минимальной и максимальной ценой); «сильно ниже / выше» — за ними.
 */
class IqotMarketPositionService
{
    public const ZONE_FAR_BELOW = 'far_below';

    public const ZONE_BELOW = 'below';

    public const ZONE_MARKET = 'market';

    public const ZONE_ABOVE = 'above';

    public const ZONE_FAR_ABOVE = 'far_above';

    /** Слева направо: от «дешевле рынка» к «дороже». */
    public const ZONES = [
        self::ZONE_FAR_BELOW => 'сильно ниже рынка',
        self::ZONE_BELOW => 'скорее ниже',
        self::ZONE_MARKET => 'в рынке',
        self::ZONE_ABOVE => 'скорее выше',
        self::ZONE_FAR_ABOVE => 'сильно выше рынка',
    ];

    public const STOCK_ALL = 'all';

    public const STOCK_IN = 'in_stock';

    public const STOCK_ORDER = 'to_order';

    public const STOCKS = [
        self::STOCK_ALL => 'Весь прайс в мониторинге',
        self::STOCK_IN => 'В наличии',
        self::STOCK_ORDER => 'Под заказ',
    ];

    /**
     * Зона нашей цены. Сначала «в рынке» (при одном-двух источниках граница мониторинга бывает внутри полосы
     * медианы), затем за границами мониторинга, иначе «скорее».
     *
     * @param  list<float>  $nets  цены рынка без НДС
     */
    public static function zone(float $ourNet, array $nets, float $median, float $bandPct): ?string
    {
        if ($nets === [] || $median <= 0 || $ourNet <= 0) {
            return null;
        }
        $ratio = $ourNet / $median;

        return match (true) {
            // Округление: ровно +10% (110 / 100 − 1 = 0,10000000000000009) — ещё «в рынке».
            abs(round($ratio - 1, 6)) <= $bandPct / 100 => self::ZONE_MARKET,
            $ourNet < min($nets) => self::ZONE_FAR_BELOW,
            $ourNet > max($nets) => self::ZONE_FAR_ABOVE,
            $ratio < 1 => self::ZONE_BELOW,
            default => self::ZONE_ABOVE,
        };
    }

    /**
     * @return array{
     *   band_pct: float, price_list: int, monitored: int, with_market: int, synced_at: ?string,
     *   counts: array<string, array<string, int>>, totals: array<string, int>,
     *   items: list<array{zone: string, in_stock: bool, catalog_item_id: int, sku: ?string, name: ?string, our_net: float,
     *     median: float, min: float, max: float, offers: int, delta_pct: float, price: float, purchase: ?float}>
     * }
     */
    public function summary(): array
    {
        $band = (float) config('services.iqot.monitoring.market_band_pct', 10);
        $monitoring = IqotMonitoringItem::query()
            ->where('active', true)
            ->with('catalogItem:id,sku,name,price,purchase_price,stock_available,is_active')
            ->get();
        $positions = IqotPosition::query()->whereIn('catalog_item_id', $monitoring->pluck('catalog_item_id'))->get()->keyBy('catalog_item_id');

        $counts = [];
        foreach (array_keys(self::STOCKS) as $stock) {
            $counts[$stock] = array_fill_keys(array_keys(self::ZONES), 0);
        }
        $items = [];
        foreach ($monitoring as $mon) {
            $cat = $mon->catalogItem;
            if ($cat === null || ! $cat->is_active) {
                continue;
            }
            $market = IqotMarket::for($cat, $positions->get($cat->id), $mon);
            $nets = array_values(array_map('floatval', array_column(array_filter($market['rows'], fn ($r) => empty($r['doubtful']) && empty($r['twin_of'])), 'net')));
            if ($market['our_net'] === null || $market['median_net'] === null) {
                continue;
            }
            $zone = self::zone((float) $market['our_net'], $nets, (float) $market['median_net'], $band);
            if ($zone === null) {
                continue;
            }
            $inStock = (int) $cat->stock_available > 0;
            $counts[self::STOCK_ALL][$zone]++;
            $counts[$inStock ? self::STOCK_IN : self::STOCK_ORDER][$zone]++;
            $items[] = [
                'zone' => $zone, 'in_stock' => $inStock, 'catalog_item_id' => (int) $cat->id, 'sku' => $cat->sku, 'name' => $cat->name,
                'our_net' => (float) $market['our_net'], 'median' => (float) $market['median_net'], 'min' => min($nets), 'max' => max($nets),
                'offers' => count($nets), 'delta_pct' => round(((float) $market['our_net'] / (float) $market['median_net'] - 1) * 100, 1),
                // Для ленты по ценовым диапазонам (MarketRibbonChart): цена каталога и закупочная — с НДС, как в каталоге.
                'price' => (float) $cat->price, 'purchase' => $cat->purchase_price !== null ? (float) $cat->purchase_price : null,
            ];
        }

        return [
            'band_pct' => $band,
            'price_list' => CatalogItem::query()->where('is_active', true)->where('price', '>', 0)->count(),
            'monitored' => $monitoring->count(),
            'with_market' => count($items),
            'synced_at' => $monitoring->max('prices_synced_at')?->format('d.m.Y H:i'),
            'counts' => $counts,
            'totals' => array_map('array_sum', $counts),
            'items' => $items,
        ];
    }
}
