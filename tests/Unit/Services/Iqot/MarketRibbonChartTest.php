<?php

namespace Tests\Unit\Services\Iqot;

use App\Services\Iqot\IqotMarketPositionService;
use App\Services\Iqot\MarketRibbonChart;
use Tests\TestCase;

/** Лента «Позиция в рынке»: шкала в единицах рынка и зона по ней — те же, что у расчёта страницы. */
class MarketRibbonChartTest extends TestCase
{
    /** Рынок: мин. 80, медиана 100, макс. 130. */
    private function item(float $our, bool $inStock = true): array
    {
        return ['our_net' => $our, 'median' => 100.0, 'min' => 80.0, 'max' => 130.0, 'in_stock' => $inStock];
    }

    public function test_zone_on_the_ribbon_scale_matches_the_page(): void
    {
        foreach ([60, 79, 80, 85, 90, 100, 110, 111, 125, 130, 131, 200, 1000] as $our) {
            $i = $this->item($our);
            $this->assertSame(
                IqotMarketPositionService::zone($our, [80.0, 100.0, 130.0], 100.0, 10),
                MarketRibbonChart::zoneOf(MarketRibbonChart::position($i)),
                "наша цена $our"
            );
        }
    }

    public function test_scale_points(): void
    {
        $this->assertEqualsWithDelta(0.0, MarketRibbonChart::position($this->item(100)), 1e-9);
        $this->assertEqualsWithDelta(1.0, MarketRibbonChart::position($this->item(110)), 1e-9);
        $this->assertEqualsWithDelta(3.0, MarketRibbonChart::position($this->item(130)), 1e-9);
        $this->assertEqualsWithDelta(-3.0, MarketRibbonChart::position($this->item(80)), 1e-9);
        // За границей: +1 на каждые 25% сверх максимума; сжатие начинается только за ±3.
        $this->assertEqualsWithDelta(4.0, MarketRibbonChart::position($this->item(162.5)), 1e-9);
        $this->assertSame(2.5, MarketRibbonChart::display(2.5));
        $this->assertLessThan(5.0, MarketRibbonChart::display(5.0));
    }

    public function test_build_gives_both_views(): void
    {
        $items = [];
        foreach ([70, 85, 95, 100, 105, 120, 140, 200] as $k => $our) {
            $items[] = $this->item($our, $k % 2 === 0);
        }
        $chart = app(MarketRibbonChart::class)->build($items);

        $this->assertFalse($chart['empty']);
        $this->assertNotEmpty($chart['linear']['shapes']);
        $this->assertNotEmpty($chart['radial']['shapes']);
        $this->assertTrue(app(MarketRibbonChart::class)->build([])['empty']);
    }

    public function test_price_ranges_view_counts_ranges_and_cost_above_the_market(): void
    {
        config(['services.iqot.monitoring.price_ranges' => [1000, 4000, 25000, 100000]]);
        $items = [];
        // [цена каталога, закупочная, наша цена к рынку]: рынок в item() — мин. 80, медиана 100, макс. 130 (без НДС),
        // так что закупка (без НДС) у всех дороже медианы; «закупка дороже» засчитывается только тем, кто выше рынка.
        foreach ([[500, 200, 90], [2000, 1000, 100], [30000, 18000, 125], [150000, 150000, 140], [150000, 60000, 140]] as [$price, $purchase, $our]) {
            $items[] = $this->item($our) + ['price' => (float) $price, 'purchase' => (float) $purchase];
        }
        $rows = app(MarketRibbonChart::class)->build($items)['ranges']['rows'];

        $this->assertCount(5, $rows);
        $this->assertSame(['до 1 000 ₽', '1 000 – 4 000 ₽', '4 000 – 25 000 ₽', '25 000 – 100 000 ₽', 'от 100 000 ₽'], array_column($rows, 'label'));
        $this->assertSame([1, 1, 0, 1, 2], array_column($rows, 'n'));
        $this->assertSame(2, $rows[4]['above']);
        $this->assertSame(2, $rows[4]['cost']);
        $this->assertEqualsWithDelta(2.5, $rows[0]['mk'][1], 1e-9);   // 500 / 200, «в рынке»
    }
}
