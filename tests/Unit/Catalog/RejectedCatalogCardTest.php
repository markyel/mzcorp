<?php

namespace Tests\Unit\Catalog;

use App\Models\RequestItem;
use App\Services\Catalog\CatalogResolutionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * MZ2026-06054 (23.12.2026): менеджер дважды снимал с позиции «Кнопка MT42 IX, белая подсветка, -1» карточку M06844
 * (красная «0», в 1С у неё общий артикул серии), а подбор после ответа клиента дважды ставил её обратно.
 */
class RejectedCatalogCardTest extends TestCase
{
    private static function item(array $edits, array $attrs = []): RequestItem
    {
        return new RequestItem(array_merge([
            'parsed_name' => 'Кнопка MT42 IX, белая подсветка, -1 этаж, с брайлем',
            'parsed_article' => 'MT42 IX',
            'quality_assessment_payload' => ['manual_edits' => $edits],
        ], $attrs));
    }

    public function test_card_unbound_by_a_manager_is_rejected_until_the_manager_links_it_again(): void
    {
        $unbind = ['action' => 'unbind', 'old' => ['catalog_item_id' => 3917], 'by_user_id' => 3];
        $link = ['action' => 'link', 'old' => ['catalog_item_id' => null], 'new' => ['catalog_item_id' => 3917], 'by_user_id' => 3];

        $this->assertSame([3917], CatalogResolutionService::rejectedCards(self::item([$unbind])));
        $this->assertSame([], CatalogResolutionService::rejectedCards(self::item([$unbind, $link])));
        $this->assertSame([3917], CatalogResolutionService::rejectedCards(self::item([$unbind, $link, $unbind])));
    }

    public function test_system_edits_and_empty_payload_reject_nothing(): void
    {
        $system = ['action' => 'rematch_after_article', 'old' => ['catalog_item_id' => 3917], 'new' => ['catalog_item_id' => 12], 'by' => 'system'];
        $noAuthor = ['action' => 'unbind', 'old' => ['catalog_item_id' => 3917]];

        $this->assertSame([], CatalogResolutionService::rejectedCards(self::item([$system, $noAuthor])));
        $this->assertSame([], CatalogResolutionService::rejectedCards(new RequestItem(['parsed_name' => 'Кнопка'])));
    }

    public function test_automatic_match_does_not_bind_a_rejected_card(): void
    {
        config([
            'database.connections.reject_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'reject_test',
        ]);
        Schema::create('catalog_items', function (Blueprint $t) {
            $t->id();
            $t->string('sku');
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        DB::table('catalog_items')->insert(['id' => 3917, 'sku' => 'M06844', 'name' => 'КНОПКА "0" MT42 IX, КРАСНАЯ ПОДСВЕТКА', 'is_active' => true]);

        $item = self::item(
            [['action' => 'unbind', 'old' => ['catalog_item_id' => 3917], 'by_user_id' => 3]],
            ['parsed_article' => 'M06844', 'quality_assessment_status' => 'internal_catalog_pending'],
        );

        $this->assertFalse(app(CatalogResolutionService::class)->resolveItem($item));
        $this->assertNull($item->catalog_item_id);
    }
}
