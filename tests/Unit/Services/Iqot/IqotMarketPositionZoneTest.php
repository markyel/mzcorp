<?php

namespace Tests\Unit\Services\Iqot;

use App\Services\Iqot\IqotMarketPositionService as S;
use PHPUnit\Framework\TestCase;

/** «Позиция в рынке»: зона нашей цены — медиана ± 10%, границы мониторинга (мин / макс), между ними «скорее». */
class IqotMarketPositionZoneTest extends TestCase
{
    /** Рынок: 80, 100, 130 — медиана 100. */
    private const NETS = [80.0, 100.0, 130.0];

    public function test_zones_by_median_and_monitoring_bounds(): void
    {
        $this->assertSame(S::ZONE_MARKET, S::zone(100, self::NETS, 100, 10));
        $this->assertSame(S::ZONE_MARKET, S::zone(110, self::NETS, 100, 10));
        $this->assertSame(S::ZONE_MARKET, S::zone(90, self::NETS, 100, 10));
        $this->assertSame(S::ZONE_BELOW, S::zone(85, self::NETS, 100, 10));
        $this->assertSame(S::ZONE_ABOVE, S::zone(125, self::NETS, 100, 10));
        $this->assertSame(S::ZONE_FAR_BELOW, S::zone(70, self::NETS, 100, 10));
        $this->assertSame(S::ZONE_FAR_ABOVE, S::zone(140, self::NETS, 100, 10));
    }

    public function test_a_single_market_price_keeps_its_band(): void
    {
        // Одна цена рынка: мин = макс = медиана — в полосе ± 10% это «в рынке», не «за границами».
        $this->assertSame(S::ZONE_MARKET, S::zone(95, [100.0], 100, 10));
        $this->assertSame(S::ZONE_FAR_BELOW, S::zone(80, [100.0], 100, 10));
        $this->assertSame(S::ZONE_FAR_ABOVE, S::zone(120, [100.0], 100, 10));
    }

    public function test_no_market_no_zone(): void
    {
        $this->assertNull(S::zone(100, [], 0, 10));
    }
}
