<?php

namespace Tests\Unit\QuoteParts;

use App\Livewire\Requests\CatalogSimilar;
use App\Models\CatalogItem;
use App\Models\PricePosition;
use App\Models\QuotePartsItemDecline;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\RequestItem;
use App\Services\Catalog\CatalogEmbeddingService;
use App\Services\Catalog\CatalogHintService;
use App\Services\Catalog\SupplyGroupService;
use App\Services\QuoteParts\PriceDraftSkuService;
use App\Services\QuoteParts\QuotePartsClient;
use App\Services\QuoteParts\QuotePartsDraftService;
use App\Services\QuoteParts\QuotePartsPoolService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 24.12.2026: позиции, ушедшие поставщикам текстом. (1) Привязанная потом к каталогу становится в QuoteParts постоянной
 * — с 11.11 не переводилась ни одна: два T-кода одной карточки в пачке отклоняли её всю; завершённый сбор переезжает
 * вместе с кодом. (2) До отправки — подсказка карточки. База — SQLite в памяти.
 */
class DraftPositionsAndHintsTest extends TestCase
{
    /** @var list<list<string>> какие пачки ушли в QuoteParts */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.draft_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'draft_test',
            'cache.default' => 'array', 'queue.default' => 'null', 'session.driver' => 'array']);
        $cols = [
            'users' => ['name', 'email', 'password', 'archived_at'],
            'catalog_items' => ['sku', 'name', 'brand', 'brand_article', 'articles', 'brands', 'name_en', 'brand_article_normalized', 'articles_search', 'photo_url', 'price', 'purchase_price', 'is_price_actual', 'is_active'],
            'price_positions' => ['sku', 'catalog_item_id', 'in_export_at', 'in_export_by_user_id', 'exported_at', 'price_export_id', 'closed_at', 'closed_by_user_id', 'closed_offer'],
            'catalog_item_supplier_choices' => ['catalog_item_id', 'draft_code', 'supplier_key', 'supplier_name', 'source', 'offer_ref', 'price', 'currency', 'chosen_by_user_id', 'chosen_at'],
            'price_draft_skus' => ['draft_code', 'sku', 'catalog_item_id', 'set_by_user_id', 'linked_at'],
            'quoteparts_rfqs' => ['remote_id', 'tag', 'status', 'request_id', 'snapshot', 'created_by_user_id', 'synced_at'],
            'supplier_inquiries' => ['supplier_email', 'supplier_name', 'related_request_id'],
            'supplier_inquiry_items' => ['supplier_inquiry_id', 'request_item_id', 'catalog_item_id'],
            'request_items' => ['request_id', 'catalog_item_id', 'quoteparts_code', 'quoteparts_promoted_at', 'parsed_name', 'parsed_article', 'parsed_brand', 'quality_assessment_payload', 'match_path', 'manufacturer_brand_id', 'identification_category_id', 'is_active', 'position'],
            'requests' => ['status', 'internal_code', 'client_name', 'subject', 'assigned_user_id', 'closed_at', 'merged_into_id'],
            'suppliers' => ['email', 'name', 'supplier_organization_id', 'contact_position', 'quoteparts_link_id', 'quoteparts_agent'],
            'supplier_organizations' => ['name', 'qp_key', 'onec_code', 'onec_name', 'archived_at', 'vat_on_export'],
            'supplier_groups' => ['name'], 'catalog_supplier_prices' => ['catalog_item_id', 'kind', 'supplier_name_1c', 'priced_at', 'price', 'currency'],
            'app_settings' => ['key', 'value', 'type'],
            'price_exports' => ['from_at', 'to_at', 'rows_count', 'suppliers_count', 'skipped_count', 'file_path', 'companion_path', 'kind', 'created_by_user_id'],
            'supplier_onec_codes' => ['supplier_key', 'code', 'set_by_user_id'], 'onec_counterparties' => ['code', 'name'],
            'supplier_offers' => ['supplier_inquiry_id', 'supplier_inquiry_item_id', 'email_message_id', 'outcome', 'price', 'currency', 'raw_quote', 'valid_until_text'],
            'email_messages' => ['sent_at'],
        ];
        foreach ($cols as $table => $list) {
            Schema::create($table, function (Blueprint $t) use ($list) {
                $t->id();
                foreach ($list as $c) {
                    str_ends_with($c, '_id') || in_array($c, ['position', 'offer_ref'], true) ? $t->unsignedBigInteger($c)->nullable() : $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        Schema::create('supplier_group_members', function (Blueprint $t) {
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('supplier_group_id');
            $t->timestamps();
        });
        Schema::create('quoteparts_offers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('remote_id')->nullable()->unique();
            foreach ((new QuotePartsOffer)->getFillable() as $c) {
                if ($c !== 'remote_id') {
                    str_ends_with($c, '_id') || in_array($c, ['superseded', 'photos'], true) ? $t->integer($c)->nullable() : $t->text($c)->nullable();
                }
            }
            $t->timestamps();
        });
        if (! Schema::hasTable('quoteparts_item_declines')) {
            Schema::create('quoteparts_item_declines', function (Blueprint $t) {
                $t->id();
                foreach ((new QuotePartsItemDecline)->getFillable() as $c) {
                    $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        foreach ([[1, 'M10001', 'Отводной блок D330', null, ''], [2, 'M10002', 'Кнопка круглая тип A4N58353', 'A4N58353', 'A4N58353|A4J58352'], [3, 'M10003', 'Вентилятор RG 125-19/56', 'RG1251956', 'RG1251956']] as [$id, $sku, $name, $ba, $as]) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => $sku, 'name' => $name, 'brand_article_normalized' => $ba, 'articles_search' => $as, 'is_active' => 1]);
        }
        DB::table('requests')->insert(['id' => 5, 'internal_code' => 'MZ2026-00005']);
    }

    private function item(int $id, ?string $code, ?int $cid, string $name = 'Деталь', string $article = ''): RequestItem
    {
        DB::table('request_items')->insert(['id' => $id, 'request_id' => 5, 'quoteparts_code' => $code, 'catalog_item_id' => $cid, 'parsed_name' => $name, 'parsed_article' => $article, 'is_active' => 1, 'position' => $id]);

        return RequestItem::query()->findOrFail($id);
    }

    private function promote(?callable $answer = null): int
    {
        $this->mock(SupplyGroupService::class)->shouldReceive('groupsFor')->andReturn([]);
        $pool = \Mockery::mock(QuotePartsPoolService::class);
        $pool->shouldReceive('payloadFor')->andReturnUsing(fn (CatalogItem $c) => ['code' => $c->sku]);
        $pool->shouldReceive('ensureInPool')->andReturn([]);
        $client = $this->mock(QuotePartsClient::class);
        $client->shouldReceive('promoteDrafts')->andReturnUsing(function (array $items) use ($answer) {
            $this->sent[] = array_column($items, 'draft_code');
            $codes = array_column($items, 'code');
            if (count($codes) !== count(array_unique($codes))) {
                throw new \RuntimeException('В поле «items.1.code» есть повторяющиеся значения.', 422);
            }

            return $answer ? $answer($items) : array_map(fn ($i) => ['draft_code' => $i['draft_code'], 'code' => $i['code'], 'result' => 'promoted'], $items);
        });

        return app(QuotePartsDraftService::class)->promoteMatched($pool);
    }

    public function test_two_drafts_of_one_card_do_not_block_the_batch(): void
    {
        $this->item(1, 'T-AAAAAA', 1);
        $this->item(2, 'T-BBBBBB', 1);
        $this->item(3, 'T-CCCCCC', 2);

        $this->assertSame(2, $this->promote());
        $this->assertSame([['T-AAAAAA', 'T-CCCCCC']], $this->sent);
        $this->assertSame(1, $this->promote(), 'второй код той же карточки — следующим прогоном');
        $this->assertSame(['T-BBBBBB'], $this->sent[1]);
        $this->assertSame(0, RequestItem::query()->whereNull('quoteparts_promoted_at')->count());
        $this->assertSame(0, $this->promote());
    }

    public function test_one_refused_position_does_not_hold_the_others(): void
    {
        $this->item(1, 'T-AAAAAA', 1);
        $this->item(2, 'T-BBBBBB', 2);
        $n = $this->promote(function (array $items) {
            if (in_array('T-BBBBBB', array_column($items, 'draft_code'), true)) {
                throw new \RuntimeException('Название обязательно.', 422);
            }

            return [['draft_code' => 'T-AAAAAA', 'code' => 'M10001', 'result' => 'promoted']];
        });
        $this->assertSame(1, $n);
        $this->assertNotNull(RequestItem::query()->find(1)->quoteparts_promoted_at);
        $this->assertNull(RequestItem::query()->find(2)->quoteparts_promoted_at);
    }

    public function test_a_broken_connection_is_not_retried_one_by_one(): void
    {
        $this->item(1, 'T-AAAAAA', 1);
        $this->item(2, 'T-BBBBBB', 2);
        try {
            $this->promote(fn () => throw new \RuntimeException('QuoteParts items/promote: HTTP 502'));
            $this->fail('сбой связи — наружу');
        } catch (\RuntimeException) {
            $this->assertCount(1, $this->sent);
        }
    }

    public function test_the_code_changes_everywhere_and_a_closed_collection_stays_closed(): void
    {
        $this->item(1, 'T-AAAAAA', 1);
        (new QuotePartsOffer)->forceFill(['remote_id' => 7, 'sku' => 'T-AAAAAA', 'catalog_item_id' => 1, 'supplier_key' => 'x', 'status' => 'active', 'superseded' => 0, 'rfq_remote_id' => 70])->save();
        QuotePartsItemDecline::query()->create(['remote_id' => 8, 'sku' => 'T-AAAAAA', 'supplier_key' => 'y']);
        $snapshot = fn (string $code) => ['suppliers' => [['lines' => [['code' => $code, 'status' => 'pending'], ['code' => 'T-ZZZZZZ']], 'letters' => [['text' => 'T-AAAAAA']]]], 'question_groups' => [['item_code' => $code]]];
        (new QuotePartsRfq)->forceFill(['remote_id' => 70, 'request_id' => 5, 'status' => 'open', 'snapshot' => $snapshot('T-AAAAAA')])->save();
        PricePosition::query()->create(['sku' => 'T-AAAAAA', 'closed_at' => '2026-12-20 10:00:00', 'closed_offer' => ['reason' => 'сбор прекращён без выгрузки']]);

        $this->promote();

        $this->assertSame(['M10001'], QuotePartsOffer::query()->pluck('sku')->all());
        $this->assertSame(['M10001'], QuotePartsItemDecline::query()->pluck('sku')->all());
        $this->assertEquals($snapshot('M10001'), QuotePartsRfq::query()->sole()->snapshot, 'коды строк — новые, текст письма и чужие коды — прежние');
        $pos = PricePosition::query()->sole();
        $this->assertSame(['M10001', '2026-12-20 10:00:00'], [$pos->sku, $pos->closed_at->toDateTimeString()], 'на экран снабжения позиция не вернётся');
    }

    public function test_both_codes_closed_keep_the_later_date_and_an_open_card_stays_open(): void
    {
        $cards = CatalogItem::query()->findMany([1, 2])->keyBy('id');
        PricePosition::query()->create(['sku' => 'T-AAAAAA', 'closed_at' => '2026-12-20 10:00:00']);
        PricePosition::query()->create(['sku' => 'M10001', 'catalog_item_id' => 1, 'closed_at' => '2026-12-10 10:00:00']);
        PricePosition::query()->create(['sku' => 'T-BBBBBB', 'closed_at' => '2026-12-20 10:00:00']);
        PricePosition::query()->create(['sku' => 'M10002', 'catalog_item_id' => 2, 'in_export_at' => now()]);
        app(PriceDraftSkuService::class)->becamePermanent('T-AAAAAA', $cards[1]);
        app(PriceDraftSkuService::class)->becamePermanent('T-BBBBBB', $cards[2]);

        $this->assertSame('2026-12-20 10:00:00', PricePosition::query()->where('sku', 'M10001')->sole()->closed_at->toDateTimeString());
        $this->assertNull(PricePosition::query()->where('sku', 'M10002')->sole()->closed_at);
        $this->assertSame(2, PricePosition::query()->count());
    }

    public function test_an_unknown_draft_is_only_marked(): void
    {
        $this->item(1, 'T-AAAAAA', 1);
        PricePosition::query()->create(['sku' => 'T-AAAAAA', 'closed_at' => now()]);
        $this->promote(fn (array $items) => [['draft_code' => 'T-AAAAAA', 'code' => null, 'result' => 'unknown']]);
        $this->assertNotNull(RequestItem::query()->find(1)->quoteparts_promoted_at);
        $this->assertSame('T-AAAAAA', PricePosition::query()->sole()->sku);
    }

    public function test_codes_named_in_a_position(): void
    {
        $this->assertSame(['skus' => ['M07033'], 'articles' => ['KM50547G02']], CatalogHintService::codes('Отводной блок D330, 6 канатов 8мм', 'KM50547G02, м07033'), 'кириллическая м');
        $this->assertSame(['skus' => ['M24973'], 'articles' => []], CatalogHintService::codes('и ещё нужно как М24973, но на другую сторону', ''));
        $this->assertSame(['skus' => [], 'articles' => []], CatalogHintService::codes('Ступень эскалатора 1000x400 мм, КВШ 550х4х12, 220В', ''), 'размеры — не артикулы');
        $this->assertSame([], CatalogHintService::codes('Подшипник', 'LW-0011836')['articles'], 'код поставщика — не артикул');
        $this->assertContains('04716212100', CatalogHintService::codes('Катушка ЭМС-05/09 0471.62.12.100', '')['articles']);
    }

    public function test_exact_hints_name_the_card_and_skip_the_rejected_one(): void
    {
        $this->item(1, null, null, 'Отводной блок, М10001');
        $this->item(2, null, null, 'Цифра "4" для панели вызова', 'A4J58352');
        $this->item(3, null, null, 'Вентилятор', 'RG 125-19 / 56');
        $this->item(4, null, null, 'Пульт ревизии приямка');
        $this->item(5, null, 1, 'Уже с карточкой M10001');
        $this->item(6, null, null, 'Похожий код', 'A4N5835');
        DB::table('request_items')->where('id', 3)->update(['quality_assessment_payload' => json_encode(['manual_edits' => [['action' => 'unbind', 'by_user_id' => 1, 'old' => ['catalog_item_id' => 3]]]])]);

        $hints = app(CatalogHintService::class)->exact(RequestItem::query()->get());
        $this->assertSame([1, 2], array_keys($hints), 'снятую менеджером карточку и часть артикула не предлагаем');
        $this->assertSame(['sku', 'M10001'], [$hints[1][0]['by'], $hints[1][0]['card']->sku]);
        $this->assertSame(['article', 'M10002', 'A4J58352'], [$hints[2][0]['by'], $hints[2][0]['card']->sku, $hints[2][0]['code']]);
    }

    public function test_similar_cards_are_listed_once_and_remembered(): void
    {
        config(['cache.default' => 'array']);
        $this->item(1, null, null, 'Блок отводной');
        $this->item(2, null, 1, 'Привязана');
        $this->mock(CatalogEmbeddingService::class, function ($m) {
            $m->shouldReceive('buildQueryText')->andReturnUsing(fn (RequestItem $i) => (string) $i->parsed_name);
            $m->shouldReceive('nearestByMeaning')->once()->with([1 => 'Блок отводной'], 6)->andReturn([1 => [['catalog_id' => 1, 'similarity' => .8], ['catalog_id' => 3, 'similarity' => .7]]]);
        });
        foreach ([1, 2] as $i) {
            Livewire::test(CatalogSimilar::class, ['requestId' => 5, 'itemIds' => [1, 2]])
                ->assertSee('Блок отводной')->assertSee('M10001')->assertSee('M10003')->assertDontSee('Привязана')
                ->assertSeeHtml('supplier-link-card');
        }
    }
}
