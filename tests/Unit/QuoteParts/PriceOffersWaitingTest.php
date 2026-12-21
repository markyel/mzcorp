<?php

namespace Tests\Unit\QuoteParts;

use App\Livewire\QuoteParts\PriceOffers;
use PHPUnit\Framework\TestCase;

/** EVE, QP-Z4G52J, 21.12.2026: на прежний запрос отвечал, новая цена «на проверке» — её строка должна быть видна. */
class PriceOffersWaitingTest extends TestCase
{
    public function test_a_price_to_check_is_shown_for_a_supplier_who_answered_before(): void
    {
        $pending = [
            ['supplier' => 'EVE', 'candidates' => [['id' => 115]]],
            ['supplier' => 'OSS', 'candidates' => []],
            ['supplier' => 'YuanQi', 'candidates' => [['id' => 7]]],
        ];

        $this->assertSame(['YuanQi', 'EVE'], PriceOffers::waitingSuppliers(['YuanQi'], $pending));
        $this->assertSame([], PriceOffers::waitingSuppliers([], [['supplier' => 'OSS', 'candidates' => []]]));
    }
}
