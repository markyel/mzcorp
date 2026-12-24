<?php

namespace Tests\Unit\Catalog;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use App\Models\RequestSignal;
use App\Services\Catalog\CatalogDesignationMatcher;
use App\Services\Catalog\CatalogEmbeddingService;
use App\Services\Catalog\CatalogResolutionService;
use App\Services\Kb\ArticleInsightService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Сомнительную карточку подбор не привязывает, а предлагает менеджеру (24.12.2026): артикул у нескольких карточек или в
 * каталоге есть не менее похожая. Заведомо верную — привязывает, как раньше.
 */
class ConfirmDoubtfulCardTest extends TestCase
{
    private CatalogResolutionService $service;

    /** @var list<int> карточки с артикулом клиента */
    private array $withArticle = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.confirm_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'confirm_test', 'cache.default' => 'array',
            'services.catalog_name_match.designations_enabled' => false]);
        foreach (['request_items' => (new RequestItem)->getFillable(), 'app_settings' => ['key', 'value', 'type'], 'request_signals' => ['request_id', 'kind', 'at', 'request_item_id', 'user_id', 'payload'],
            'catalog_items' => ['sku', 'name', 'brand', 'part_type', 'stock_available', 'is_active']] as $table => $cols) {
            Schema::create($table, function (Blueprint $t) use ($cols) {
                $t->id();
                foreach (array_unique($cols) as $c) {
                    str_ends_with($c, '_id') || $c === 'is_active' ? $t->integer($c)->nullable() : $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        // Точное совпадение названия ищет Postgres — здесь его нет.
        DB::connection()->getPdo()->sqliteCreateFunction('regexp_replace', fn () => '');
        DB::connection()->getPdo()->sqliteCreateFunction('btrim', fn ($s) => trim((string) $s));
        foreach ([1 => 'Преобразователь HD5L 7,5кВт', 2 => 'Преобразователь HD5L 7,5кВт с фильтром', 3 => 'Ролик каретки D=74мм', 4 => 'Преобразователь HD5L 7,5кВт (УЦЕНЕННЫЙ ТОВАР)'] as $id => $name) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => 'M0000'.$id, 'name' => $name, 'is_active' => 1]);
        }
        $this->mock(ArticleInsightService::class)->shouldReceive('resolve')->andReturn(null);
        $this->app->bind(CatalogDesignationMatcher::class, fn ($app) => new class($app->make(\App\Services\Catalog\CatalogTermIndex::class)) extends CatalogDesignationMatcher
        {
            protected function past(RequestItem $item, callable $where): array
            {
                return [];
            }
        });
        $this->service = new class($this->withArticle) extends CatalogResolutionService
        {
            public function __construct(private array &$ids) {}

            protected function cardsWithArticle(string $norm, array $rejected): Collection
            {
                return CatalogItem::query()->whereIn('id', array_diff($this->ids, $rejected))->get();
            }
        };
    }

    /** @param  list<int>  $near  ближайшие по смыслу */
    private function modelPicks(int $card, array $near): void
    {
        $svc = $this->mock(CatalogEmbeddingService::class);
        $svc->shouldReceive('matchByRequestItem')->andReturnUsing(fn () => ['catalog' => CatalogItem::query()->find($card), 'similarity' => 0.9]);
        $svc->shouldReceive('buildQueryText')->andReturn('x');
        $svc->shouldReceive('nearestByMeaning')->andReturn([array_map(fn (int $id) => ['catalog_id' => $id, 'similarity' => 0.8], $near)]);
    }

    private function match(array $attrs, array $edits = []): RequestItem
    {
        DB::table('request_items')->delete();
        DB::table('request_items')->insert(['id' => 10, 'request_id' => 5, 'is_active' => 1, 'quality_assessment_payload' => json_encode(['manual_edits' => $edits])] + $attrs);

        return RequestItem::withoutEvents(function () {
            $this->service->matchOrResolve(RequestItem::query()->find(10));

            return RequestItem::query()->find(10);
        });
    }

    public function test_an_equally_similar_card_leaves_the_choice_to_the_manager(): void
    {
        $this->modelPicks(1, [1, 2, 3]);
        $item = $this->match(['parsed_name' => 'Преобразователь HD5L 7,5кВт']);
        $this->assertNull($item->catalog_item_id);
        $choice = $item->quality_assessment_payload['catalog_choice'];
        $this->assertSame(['likely', 'name', [1, 2], 'M00001'], [$choice['kind'], $choice['by'], $choice['cards'], $choice['sku']]);

        $this->modelPicks(3, [1, 2, 3]);
        $this->assertSame(3, (int) $this->match(['parsed_name' => 'Ролик каретки 74мм'])->catalog_item_id, 'похожих нет — привязывает сам');

        // Менеджер уже ставил эту карточку — не переспрашиваем; снял соседнюю — она не соперница.
        $this->modelPicks(1, [1, 2, 3]);
        $link = ['action' => 'link', 'new' => ['catalog_item_id' => 1], 'by_user_id' => 3];
        $this->assertSame(1, (int) $this->match(['parsed_name' => 'Преобразователь HD5L 7,5кВт'], [$link])->catalog_item_id);
        $unbind = ['action' => 'unbind', 'old' => ['catalog_item_id' => 2], 'by_user_id' => 3];
        $this->assertSame(1, (int) $this->match(['parsed_name' => 'Преобразователь HD5L 7,5кВт'], [$unbind])->catalog_item_id);

        config(['services.catalog_name_match.confirm_doubtful' => false]);
        $this->assertSame(1, (int) $this->match(['parsed_name' => 'Преобразователь HD5L 7,5кВт'])->catalog_item_id, 'выключено — как раньше');
    }

    public function test_one_article_at_several_cards_is_not_guessed_and_the_name_is_not_searched(): void
    {
        $this->mock(CatalogEmbeddingService::class)->shouldNotReceive('matchByRequestItem');
        $this->withArticle = [1, 2];
        $position = ['parsed_name' => 'Преобразователь с фильтром', 'parsed_article' => 'HD5L4T7P5'];
        $item = $this->match($position);
        $this->assertNull($item->catalog_item_id);
        $this->assertSame(['likely', 'article', [2, 1]], [$item->quality_assessment_payload['catalog_choice']['kind'], $item->quality_assessment_payload['catalog_choice']['by'], $item->quality_assessment_payload['catalog_choice']['cards']]);

        $this->withArticle = [1, 4];
        $this->assertSame(1, (int) $this->match($position)->catalog_item_id, 'уценённая основной не соперница');
        $this->withArticle = [1, 2];
        $this->assertSame(1, (int) $this->match(['parsed_article' => 'M00001'] + $position)->catalog_item_id, 'клиент назвал M-артикул');
        $link = ['action' => 'link', 'new' => ['catalog_item_id' => 1], 'by_user_id' => 3];
        $this->assertSame(1, (int) $this->match($position, [$link])->catalog_item_id, 'менеджер уже подтвердил');
    }

    public function test_an_article_added_to_a_card_bound_by_name_still_replaces_it(): void
    {
        $this->withArticle = [1, 2];
        DB::table('request_items')->insert(['id' => 10, 'request_id' => 5, 'is_active' => 1, 'parsed_name' => 'Преобразователь с фильтром', 'parsed_article' => 'HD5L4T7P5', 'catalog_item_id' => 3,
            'quality_assessment_payload' => json_encode(['catalog_match' => ['method' => 'C_name_vector']])]);
        RequestItem::withoutEvents(fn () => $this->assertTrue($this->service->rematchAfterArticleAdded(RequestItem::query()->find(10))));
        $this->assertSame(2, (int) RequestItem::query()->find(10)->catalog_item_id);
        $this->assertSame(0, RequestSignal::query()->count());
    }
}