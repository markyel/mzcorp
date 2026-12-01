<?php

namespace Tests\Unit\Request;

use App\Services\Request\OwnQuoteRequestItemSeeder;
use PHPUnit\Framework\TestCase;

/** Коды строки для защиты засева из нашего КП: новый запрос клиента не засевается позициями из цитаты (MZ2026-03643). */
class OwnQuoteSeederCodesTest extends TestCase
{
    public function test_codes_are_normalised_tokens_with_a_digit(): void
    {
        $this->assertSame(['LCECPU375', 'KM773390G03'], OwnQuoteRequestItemSeeder::codes('LCECPU375, KM773390G03'));
        $this->assertSame(['M14761', 'T79K'], OwnQuoteRequestItemSeeder::codes('Поручень М14761 тип T79-k (Kone)'));
        $this->assertSame([], OwnQuoteRequestItemSeeder::codes('Плата центрального процессора'));
    }
}
