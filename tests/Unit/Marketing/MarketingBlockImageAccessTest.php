<?php

namespace Tests\Unit\Marketing;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Картинку рекламного блока в письмах видят все сотрудники, сами блоки — директорат и админ. */
class MarketingBlockImageAccessTest extends TestCase
{
    public function test_image_needs_only_a_login_while_blocks_stay_restricted(): void
    {
        $image = Route::getRoutes()->getByName('marketing-blocks.image')->gatherMiddleware();
        $this->assertContains('auth', $image);
        $this->assertSame([], array_values(array_filter($image, fn ($m) => is_string($m) && str_starts_with($m, 'role:'))));

        $this->assertContains('role:director,admin', Route::getRoutes()->getByName('marketing-blocks.index')->gatherMiddleware());
    }
}
