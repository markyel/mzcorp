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
}
