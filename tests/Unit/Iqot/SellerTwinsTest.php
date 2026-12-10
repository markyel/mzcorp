<?php

namespace Tests\Unit\Iqot;

use App\Services\Iqot\SellerTwins;
use PHPUnit\Framework\TestCase;

/**
 * Сайты-близнецы: домен в одном виде и пары сайтов с одинаковыми ценами (без базы).
 */
class SellerTwinsTest extends TestCase
{
    public function test_domain_is_normalized_from_any_form(): void
    {
        $this->assertSame('lift-on.ru', SellerTwins::norm('https://lift-on.ru/'));
        $this->assertSame('thyssen.su', SellerTwins::norm('  WWW.Thyssen.su/catalog?id=5 '));
        $this->assertSame('xn--80aa2afqmbm7g.xn--p1acf', SellerTwins::norm('эскалатор.рус'));
        $this->assertSame('xn--80aa2afqmbm7g.xn--p1acf', SellerTwins::norm('xn--80aa2afqmbm7g.xn--p1acf'));
        $this->assertNull(SellerTwins::norm('+7(909) 655-11-44'));
        $this->assertNull(SellerTwins::norm(''));
    }

    public function test_pairs_count_shared_items_and_equal_prices(): void
    {
        $pairs = SellerTwins::pairs([
            1 => ['sematic.su' => 1000.0, 'kone.su' => 1000.2, 'revator.ru' => 1500.0],
            2 => ['sematic.su' => 200.0, 'kone.su' => 200.0],
            3 => ['sematic.su' => 50.0, 'kone.su' => 70.0],
        ]);

        $this->assertSame([3, 2], $pairs['kone.su|sematic.su']);
        $this->assertSame([1, 0], $pairs['revator.ru|sematic.su']);
    }
}
