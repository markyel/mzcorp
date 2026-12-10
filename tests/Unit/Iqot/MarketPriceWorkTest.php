<?php

namespace Tests\Unit\Iqot;

use App\Services\Iqot\MarketPriceWork;
use Tests\TestCase;

/**
 * «Работа с ценами»: в работу — только позиции, которые страдают из-за цены выше рынка (без базы).
 */
class MarketPriceWorkTest extends TestCase
{
    private const MARKET = ['median' => 100.0, 'min' => 80.0, 'max' => 140.0, 'offers' => 5, 'zone' => 'above'];

    private function item(int $id, float $our, bool $in = true, ?float $purchase = null): array
    {
        return self::MARKET + ['catalog_item_id' => $id, 'sku' => 'M'.$id, 'name' => 'Позиция '.$id, 'in_stock' => $in, 'our_net' => $our, 'purchase' => $purchase];
    }

    /** Чем дороже КП, тем реже продажа: 30% ниже рынка, 5% выше. */
    private function pairs(int $cid, float $p, int $n, int $sold, bool $in = true): array
    {
        return array_map(fn ($k) => ['cid' => $cid, 'p' => $p, 'sold' => $k < $sold, 'in' => $in], range(0, $n - 1));
    }

    public function test_only_items_above_market_in_catalog_and_quotes_with_low_trend(): void
    {
        config(['services.iqot.monitoring.doubtful_ratio' => 3, 'services.tax.vat_percent' => 22]);
        $items = [$this->item(1, 130, purchase: 150), $this->item(2, 60), $this->item(3, 130), $this->item(4, 400)];
        $pairs = array_merge(
            $this->pairs(1, 2.5, 20, 1),     // выше рынка и в каталоге, и в КП — в работу
            $this->pairs(2, -2.5, 20, 6),    // дешевле рынка — не причина цены
            $this->pairs(3, 0.0, 20, 4),     // каталог выше, а в КП дают медиану — не в работу
            $this->pairs(4, 2.8, 10, 0),     // в 4 раза выше медианы — «проверьте рынок»
            $this->pairs(9, -1.5, 40, 12),
        );

        $calc = (new MarketPriceWork)->build($items, $pairs);
        $rows = collect($calc['rows'])->keyBy('cid');

        $this->assertSame([1, 4], $rows->keys()->sort()->values()->all());
        $this->assertSame(1, $calc['discounted']);
        $this->assertGreaterThan(0, $rows[1]['lost']);
        $this->assertTrue($rows[1]['purchase_above']);      // 150 с НДС = 123 без — дороже медианы 100
        $this->assertFalse($rows[1]['check_market']);
        $this->assertTrue($rows[4]['check_market']);
        $this->assertSame('above', $rows[1]['kp_zone']);
    }

    public function test_rechecked_items_are_left_out(): void
    {
        $items = [$this->item(1, 130), $this->item(4, 130)];
        $pairs = array_merge($this->pairs(1, 2.5, 20, 1), $this->pairs(4, 2.5, 20, 1), $this->pairs(9, -1.5, 40, 12));

        $calc = (new MarketPriceWork)->build($items, $pairs, [4 => true]);

        $this->assertSame([1], array_column($calc['rows'], 'cid'));
    }
}
