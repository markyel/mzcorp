<?php

namespace Tests\Unit\Iqot;

use App\Services\Iqot\MarketSalesChart;
use Tests\TestCase;

/**
 * Вид «Продажи» на странице «Позиция в рынке»: тенденция, диапазон зон и сборка без базы.
 */
class MarketSalesChartTest extends TestCase
{
    public function test_logistic_trend_falls_when_sales_fall_with_price(): void
    {
        $xs = []; $ys = [];
        foreach ([-2 => 0.4, 0 => 0.2, 2 => 0.05] as $x => $rate) {
            for ($i = 0; $i < 100; $i++) {
                $xs[] = (float) $x;
                $ys[] = $i < $rate * 100 ? 1 : 0;
            }
        }
        $f = MarketSalesChart::logistic($xs, $ys);

        $this->assertGreaterThan($f(0), $f(-2));
        $this->assertGreaterThan($f(2), $f(0));
        $this->assertEqualsWithDelta(0.2, $f(0), 0.06);
    }

    public function test_wilson_range_holds_the_share_and_narrows_with_more_data(): void
    {
        [$lo, $hi] = MarketSalesChart::wilson(10, 50);
        [$lo2, $hi2] = MarketSalesChart::wilson(100, 500);

        $this->assertLessThan(0.2, $lo);
        $this->assertGreaterThan(0.2, $hi);
        $this->assertLessThan($hi - $lo, $hi2 - $lo2);
        $this->assertSame(0.0, MarketSalesChart::wilson(0, 30)[0]);
    }

    public function test_build_counts_zones_and_drops_rechecked_positions(): void
    {
        $items = []; $pairs = [];
        for ($id = 1; $id <= 40; $id++) {
            $our = 80 + $id * 2;   // от «сильно ниже» до «сильно выше» при рынке 100…140
            $items[] = ['catalog_item_id' => $id, 'in_stock' => $id % 2 === 0, 'our_net' => $our, 'median' => 120.0, 'min' => 100.0, 'max' => 140.0,
                'zone' => $our < 100 ? 'far_below' : ($our > 140 ? 'far_above' : 'market')];
            $pairs[] = ['cid' => $id, 'p' => -1.0, 'sold' => $id % 3 === 0, 'in' => $id % 2 === 0];
            $pairs[] = ['cid' => $id, 'p' => 4.0, 'sold' => false, 'in' => $id % 2 === 0];
        }
        $chart = new MarketSalesChart;

        $all = $chart->build($items, $pairs);
        $this->assertFalse($all['empty']);
        $this->assertSame(80, $all['pairs']);
        $this->assertSame(13, $all['rows']['market']['all'][1]);   // продано: id кратные 3 из 40
        $this->assertSame(40, $all['rows']['far_above']['all'][0]);
        $this->assertCount(3, $all['overlay']);

        $adj = $chart->build($items, $pairs, [3 => true, 6 => true]);
        $this->assertSame(76, $adj['pairs']);
        $this->assertSame(38, $adj['items']);
        $this->assertSame(11, $adj['rows']['market']['all'][1]);
    }

    public function test_build_is_empty_without_quotes(): void
    {
        $items = [['catalog_item_id' => 1, 'in_stock' => true, 'our_net' => 100.0, 'median' => 100.0, 'min' => 90.0, 'max' => 110.0, 'zone' => 'market'],
            ['catalog_item_id' => 2, 'in_stock' => false, 'our_net' => 100.0, 'median' => 100.0, 'min' => 90.0, 'max' => 110.0, 'zone' => 'market']];

        $this->assertTrue((new MarketSalesChart)->build($items, [])['empty']);
    }
}
