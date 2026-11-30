<?php

namespace Tests\Unit\Catalog;

use App\Services\Catalog\CatalogPhotoCache;
use Tests\TestCase;

class CatalogPhotoCacheVersionTest extends TestCase
{
    public function test_photo_address_changes_with_the_catalog_link(): void
    {
        $a = CatalogPhotoCache::proxyUrl(25938, 'https://mylift.ru/photo.php?id=e0b9e2b0-a7a7-fa7c-11eb-00155d012440');
        $b = CatalogPhotoCache::proxyUrl(25938, 'https://mylift.ru/photo.php?id=11111111-2222-3333-4444-555555555555');

        $this->assertStringContainsString('/img/catalog/25938?v=', $a);
        $this->assertNotSame($a, $b);
        $this->assertSame($a, CatalogPhotoCache::proxyUrl(25938, 'https://mylift.ru/photo.php?id=e0b9e2b0-a7a7-fa7c-11eb-00155d012440'));
    }

    public function test_max_age_comes_from_config_and_is_at_least_a_day(): void
    {
        config(['services.catalog_photo.max_age_days' => 0]);
        $this->assertSame(1, CatalogPhotoCache::maxAgeDays());
        config(['services.catalog_photo.max_age_days' => 7]);
        $this->assertSame(7, CatalogPhotoCache::maxAgeDays());
    }
}
