<?php

namespace Tests\Unit\Catalog;

use App\Enums\MatchPath;
use App\Models\CatalogItem;
use App\Models\RequestItem;
use App\Services\Catalog\CatalogDesignationMatcher;
use App\Services\Catalog\CatalogTermIndex;
use App\Services\Catalog\PositionDesignations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Подбор по обозначениям (24.12.2026): сначала понять, что просят — деталь, код, надпись кнопки, напряжение, размеры, —
 * потом искать карточку, которая этому не противоречит. Названия — из каталога, запросы придуманы по образцу настоящих.
 */
class DesignationMatchTest extends TestCase
{
    public function test_reads_what_is_asked(): void
    {
        $button = PositionDesignations::of('Кнопка символ 0, белая подсветка 24В');
        $this->assertSame('кнопк', $button->head);
        $this->assertSame(['0'], $button->label);
        $this->assertSame([24], $button->volts);
        $this->assertSame(['0'], PositionDesignations::of('Кнопка лифта BAS231 A4N33841 с нумерацией 0')->label);
        $this->assertSame([], PositionDesignations::of('Кнопка приказа (маркировка 6-41И1)')->label, 'код, не символ');

        $relay = PositionDesignations::of('Реле времени Omron H3Y-4-C 24VDC');
        $this->assertSame(['H3Y4C'], $relay->codes);
        $this->assertSame('реле', $relay->head);

        $this->assertSame('шкив', PositionDesignations::of('Шкив ограничителя скорости Ø200')->head);
        $this->assertSame('канат', PositionDesignations::of('Тяговый канат 6,5 мм')->head);
    }

    public function test_ratings_and_sizes_are_not_codes(): void
    {
        $this->assertSame([], PositionDesignations::of('Электродвигатель 0.09кВт 675об/мин 220/380В S4-40% D=74mm Ш=16мм')->codes);
        $this->assertSame([], PositionDesignations::of('Кнопка лифтовая для лифта')->joined);
    }

    public function test_the_same_code_is_read_however_it_is_spaced(): void
    {
        $codes = fn (string $s) => [...PositionDesignations::of($s)->codes, ...PositionDesignations::of($s)->joined];
        foreach (['Контактор LC1D0910', 'Контактор LC1-D0910', 'Контактор LC1 D09 10'] as $name) {
            $this->assertContains('LC1D0910', $codes($name), $name);
        }
    }

    public function test_contradictions(): void
    {
        $conflicts = fn (string $a, string $b) => PositionDesignations::of($a)->conflicts(PositionDesignations::of($b, null, true));

        $this->assertSame(['label'], $conflicts('Кнопка символ 0', 'Кнопка приказа "2" круглая'));
        $this->assertSame([], $conflicts('Кнопка символ 0', 'Кнопка приказа "0" круглая'));
        $this->assertSame(['volts'], $conflicts('Реле 24В', 'Реле 110В'));
        $this->assertSame([], $conflicts('Реле 220В', 'Реле 230V AC'), '220 и 230 В — одна сеть');
        $this->assertSame(['contacts'], $conflicts('Контакт 2НО+2НЗ', 'Контакт 4NO'));
        $this->assertSame(['direction'], $conflicts('Клапан движения вниз', 'Клапан движения вверх'));
        $this->assertSame([], $conflicts('Кнопка вызова', 'Кнопка приказа "2" 24В'), 'клиент не назвал — не противоречие');
        $this->assertTrue(PositionDesignations::of('Канат 6,5 мм')->sizesDiffer(PositionDesignations::of('Канат d=8,0 мм')));
    }

    public function test_code_in_the_card_name_binds_only_the_same_part(): void
    {
        $this->catalog([
            1 => 'Плата DHG-161 Sigma этажная',
            2 => 'Ограничитель скорости ABC-450 с датчиком',
            3 => 'Клапан движения вверх LRV175-350',
        ]);
        $matcher = self::matcher();

        $plate = $matcher->byNameCode(self::item('Плата DHG-161 SIGMA'));
        $this->assertTrue($plate['sure']);
        $this->assertSame(1, $plate['cards'][0]->id);

        $this->assertFalse($matcher->byNameCode(self::item('Шкив ограничителя скорости ABC-450'))['sure'], 'код есть, но деталь другая');
        $this->assertNull($matcher->byNameCode(self::item('Клапан движения вниз LRV175-350')), 'направление противоречит');
        $this->assertNull($matcher->byNameCode(self::item('Плата этажная')));
    }

    public function test_search_puts_the_asked_symbol_first(): void
    {
        $this->catalog([
            1 => 'Кнопка приказа "2" круглая, белая подсветка 24В',
            2 => 'Кнопка приказа "0" круглая, белая подсветка 24В',
            3 => 'Кнопка приказа "10" круглая, белая подсветка 24В',
            4 => 'Ролик каретки D=74мм',
        ]);

        $found = self::matcher()->similar(self::item('Кнопка символ 0 белая 24В'), 5);

        $this->assertSame(2, $found[0]->id);
        $this->assertNotContains(1, array_column($found, 'id'), 'другая надпись — не кандидат');
    }

    public function test_cards_with_one_article_are_ranked_by_words_and_past_quotes(): void
    {
        $this->catalog([
            1 => 'Микровыключатель 6A 250 VAC с кабелем 0,5 м',
            2 => 'Микровыключатель 6A 125-250 VAC тормоза лебедки PMC145',
        ]);
        $cards = CatalogItem::query()->orderBy('id')->get();
        $item = self::item('Микровыключатель 6A 125-250 VAC тормоза лебедки PMC145');

        $ranked = self::matcher()->rank($item, $cards);
        $this->assertSame(2, $ranked[0]['card']->id);

        $this->assertSame(1, self::matcher([1 => 3])->rank(self::item('Микровыключатель', '6124004'), $cards)[0]['card']->id);
    }

    public function test_an_equally_similar_card_makes_the_choice_doubtful(): void
    {
        $this->catalog([
            1 => 'Частотный преобразователь HD5L-4T7P5 7,5кВт',
            2 => 'Частотный преобразователь HD5L-4T7P5 7,5кВт в комплекте с фильтром',
            3 => 'Частотный преобразователь HD5L-4T015 15кВт',
        ]);
        $all = CatalogItem::query()->get();
        $item = self::item('Частотный преобразователь HD5L-4T7P5 7,5кВт');

        $this->assertSame([2], array_map(fn ($c) => $c->id, self::matcher()->rivals($item, $all->find(1), $all, 0.05)));
        $this->assertSame([], self::matcher()->rivals(self::item('Частотный преобразователь HD5L-4T015 15кВт'), $all->find(3), $all, 0.05));
    }

    public function test_a_duplicate_or_marked_down_card_does_not_compete_with_the_main_one(): void
    {
        $cards = fn (string ...$names) => collect($names)->map(fn ($n, $i) => (new CatalogItem)->forceFill(['id' => $i + 1, 'name' => $n]));

        $this->assertTrue(CatalogDesignationMatcher::ambiguous($cards('Ролик (аналог)', 'Ролик (стандартный)')));
        $this->assertFalse(CatalogDesignationMatcher::ambiguous($cards('Конвертер DCSS5-E', 'Конвертер DCSS5-E (УЦЕНЕННЫЙ ТОВАР)')));
        $this->assertFalse(CatalogDesignationMatcher::ambiguous($cards('Ролик')));
        $this->assertFalse(CatalogDesignationMatcher::ambiguous(collect()));
    }

    public function test_past_quotes_need_two_requests_and_a_majority(): void
    {
        $this->catalog([1 => 'Кнопка приказа "2" круглая', 2 => 'Ролик каретки D=74мм']);

        $this->assertSame(2, self::matcher([2 => 2])->byPastQuotes(self::item('Ролик каретки дверей', 'ABC123'))['card']->id);
        $this->assertNull(self::matcher([2 => 1])->byPastQuotes(self::item('Ролик каретки дверей', 'ABC123')));
        $this->assertNull(self::matcher([2 => 2, 1 => 2])->byPastQuotes(self::item('Ролик каретки дверей', 'ABC123')));
        $this->assertNull(self::matcher([1 => 5])->byPastQuotes(self::item('Кнопка символ 0', 'ABC123')), 'надпись противоречит');
    }

    public function test_weak_codes_and_different_sizes_are_left_to_the_model(): void
    {
        $this->catalog([1 => 'Ролик каретки с подшипником 6002RS', 2 => 'Канат PDC 250T d=8,0 мм']);

        $this->assertFalse(self::matcher()->byNameCode(self::item('Ролик с подшипником 6002RS'))['sure'], 'подшипник стоит в разных роликах');
        $this->assertNull(self::matcher([2 => 4])->byPastQuotes(self::item('Канат тяговый 6,5 мм', 'PDC250T')), 'диаметр другой');
    }

    public function test_match_path_of_the_new_methods(): void
    {
        $path = fn (string $method, ?string $article) => MatchPath::detect(['catalog_match' => ['method' => $method]], 1, null, $article, 'Плата этажная');

        $this->assertSame(MatchPath::BrandArticle, $path('E_name_code', null));
        $this->assertSame(MatchPath::BrandArticle, $path('F_past_quotes', 'DHG-161'));
        $this->assertSame(MatchPath::NameMatch, $path('F_past_quotes', null));

        // Предложенная на подтверждение — той же сложности, что найденная; подтвердили — не «ручная».
        $likely = ['catalog_choice' => ['kind' => 'likely', 'by' => 'name']];
        $this->assertSame(MatchPath::NameMatch, MatchPath::detect($likely, null, null, null, 'Плата этажная'));
        $this->assertSame(MatchPath::NameMatch, MatchPath::detect($likely + ['catalog_match' => ['method' => 'manual_link']], 1, null, null, 'Плата этажная'));
    }

    public function test_index_follows_the_catalog(): void
    {
        $this->catalog([1 => 'Плата DHG-161 Sigma']);
        $index = app(CatalogTermIndex::class);
        $this->assertSame(['cards' => 1, 'added' => 0, 'removed' => 0], $index->sync());

        DB::table('catalog_items')->where('id', 1)->update(['name' => 'Плата DHG-162 Sigma']);
        $index->sync(['M00001']);
        $this->assertSame([], $index->cards(['DHG161']));
        $this->assertSame(['DHG162' => [1]], $index->cards(['DHG162']));

        DB::table('catalog_items')->where('id', 1)->update(['is_active' => false]);
        $index->sync();
        $this->assertSame(0, DB::table('catalog_item_terms')->count());
    }

    private static function item(string $name, ?string $article = null): RequestItem
    {
        return new RequestItem(['parsed_name' => $name, 'parsed_article' => $article]);
    }

    /** @param  array<int, int>  $past  карточка => в скольких заявках её выдали */
    private static function matcher(array $past = []): CatalogDesignationMatcher
    {
        return new class(app(CatalogTermIndex::class), $past) extends CatalogDesignationMatcher
        {
            public function __construct(CatalogTermIndex $index, private readonly array $fake)
            {
                parent::__construct($index);
            }

            protected function past(RequestItem $item, callable $where): array // запрос истории — только PostgreSQL
            {
                return $this->fake;
            }
        };
    }

    /** @param  array<int, string>  $names */
    private function catalog(array $names): void
    {
        config([
            'database.connections.designations_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'designations_test',
        ]);
        DB::purge('designations_test');
        Schema::create('catalog_items', function (Blueprint $t) {
            $t->id();
            $t->string('sku');
            $t->string('name');
            foreach (['part_type', 'brand_article', 'brand_article_normalized', 'articles_search'] as $column) {
                $t->string($column)->nullable();
            }
            $t->integer('stock_available')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        (require base_path('database/migrations/2026_12_24_190000_create_catalog_item_terms_table.php'))->up();
        foreach ($names as $id => $name) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => sprintf('M%05d', $id), 'name' => $name]);
        }
        app(CatalogTermIndex::class)->sync();
    }
}
