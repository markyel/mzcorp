<?php

namespace Tests\Unit\Catalog;

use App\Models\CatalogMatchQualityWeek;
use App\Services\Catalog\MatchQualityService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Точность автоподбора против КП по неделям («Аудит матчинга», 24.12.2026). */
class MatchQualityServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.quality_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'quality_test']);
        CarbonImmutable::setTestNow('2026-12-24 12:00:00');
        \Illuminate\Support\Carbon::setTestNow('2026-12-24 12:00:00');
        Schema::create('request_items', function (Blueprint $t) {
            $t->id();
            $t->integer('request_id')->default(1);
            $t->string('parsed_name')->nullable();
            $t->string('parsed_article')->nullable();
            $t->string('data_source')->nullable();
            $t->timestamps();
        });
        Schema::create('outbound_quote_items', function (Blueprint $t) {
            $t->id();
            $t->integer('matched_request_item_id')->nullable();
            $t->integer('matched_catalog_item_id')->nullable();
            $t->timestamps();
        });
        Schema::create('request_signals', function (Blueprint $t) {
            $t->id();
            $t->integer('request_id')->default(1);
            $t->string('kind');
            $t->timestamp('at');
            $t->integer('request_item_id')->nullable();
            $t->integer('user_id')->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('catalog_items', function (Blueprint $t) {
            $t->id();
            $t->string('sku');
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_24_200000_create_catalog_match_quality_weeks_table.php'))->up();
        (require database_path('migrations/2026_12_24_210000_add_suggested_to_catalog_match_quality_weeks.php'))->up();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  list<int>  $quoted  @param  list<array{0: string, 1: ?int, 2: int}>  $signals  время, кто, карточка */
    private function item(int $id, string $name, ?string $article, array $quoted, array $signals, string $at = '2026-12-22 10:00:00', string $source = 'inbound_message'): void
    {
        DB::table('request_items')->insert(['id' => $id, 'parsed_name' => $name, 'parsed_article' => $article, 'data_source' => $source, 'created_at' => $at]);
        foreach ($quoted as $card) {
            DB::table('outbound_quote_items')->insert(['matched_request_item_id' => $id, 'matched_catalog_item_id' => $card, 'created_at' => '2026-12-23 09:00:00']);
        }
        foreach ($signals as [$when, $user, $card]) {
            DB::table('request_signals')->insert(['kind' => 'item_matched', 'at' => $when, 'request_item_id' => $id, 'user_id' => $user, 'payload' => json_encode(['catalog_item_id' => $card])]);
        }
    }

    public function test_the_first_automatic_card_before_the_quote_is_compared_with_the_quote(): void
    {
        DB::table('catalog_items')->insert([
            ['id' => 7, 'sku' => 'M00007', 'name' => '(ЗАМЕНЕНО НА M00008) Ролик'], ['id' => 8, 'sku' => 'M00008', 'name' => 'Ролик'],
        ]);
        $auto = fn (int $card, string $at = '2026-12-22 10:01:00') => [$at, null, $card];
        $this->item(1, 'Ролик', 'M00005', [5], [$auto(5)]);                                         // верно
        $this->item(2, 'Реле', 'H3Y-4-C', [5, 6], [$auto(6)]);                                      // верно: одна из строк КП
        $this->item(3, 'Реле', 'H3Y-4', [5], [$auto(4), ['2026-12-22 11:00:00', 3, 5]]);            // другая: менеджер исправил
        $this->item(4, 'Канат 8 мм', null, [5], [['2026-12-22 11:00:00', 3, 5]]);                   // не подобрала: поставил менеджер
        $this->item(5, 'Плата', 'LW-123456', [5], [$auto(5, '2026-12-23 09:00:05')]);               // не подобрала: карточка пришла из КП
        $this->item(6, 'Ролик каретки', null, [8], [$auto(7)]);                                     // верно: снятая карточка и её замена
        $this->item(7, 'Ролик', null, [], [$auto(5)]);                                              // без КП — не считаем
        $this->item(8, 'Ролик', null, [5], [$auto(5)], source: 'cited_quote');                      // не из письма клиента

        // Предложена на подтверждение: менеджер согласился; менеджер выбрал другую.
        $this->item(9, 'Реле', 'H3Y-5', [5], [['2026-12-22 11:00:00', 3, 5]]);
        $this->item(10, 'Реле', 'H3Y-6', [6], [['2026-12-22 11:00:00', 3, 6]]);
        foreach ([9, 10] as $id) {
            DB::table('request_signals')->insert(['kind' => 'item_suggested', 'at' => '2026-12-22 10:01:00', 'request_item_id' => $id, 'payload' => json_encode(['catalog_item_id' => 5])]);
        }

        $n = fn (int $matched, int $other, int $missed, int $suggested = 0, int $right = 0) => ['matched' => $matched, 'other' => $other, 'missed' => $missed, 'suggested' => $suggested, 'suggested_right' => $right];
        $this->assertSame(['sku' => $n(1, 0, 0), 'article' => $n(1, 1, 0, 2, 1), 'name_numbers' => $n(0, 0, 1), 'name' => $n(1, 0, 1)], app(MatchQualityService::class)->count(CarbonImmutable::parse('2026-12-21'), CarbonImmutable::parse('2026-12-28')));
    }

    public function test_recent_weeks_are_recounted_in_place_and_shown_on_the_page(): void
    {
        $this->item(1, 'Реле', 'H3Y-4-C', [5], [['2026-12-22 10:01:00', null, 5]]);
        $this->item(2, 'Реле', 'H3Y-4', [5], []);
        $this->item(3, 'Реле', 'H3Y-2', [5], [['2026-12-15 10:01:00', null, 5]], '2026-12-15 10:00:00');
        $this->item(4, 'Реле', 'H3Y-3', [5], [], '2026-12-08 10:00:00'); // журнала сигналов ещё не было

        $quality = app(MatchQualityService::class);
        $this->assertSame(3, $quality->recount());
        $quality->recount();
        $this->assertSame(3 * 4, CatalogMatchQualityWeek::query()->count(), 'повторный счёт не двоит');

        $table = $quality->table();
        $this->assertSame(['2026-12-07', '2026-12-14', '2026-12-21'], $table['weeks']);
        $this->assertSame(['2026-12-07' => null, '2026-12-14' => 100, '2026-12-21' => 50], $table['kinds']['article']['weeks']);
        $this->assertSame([3, 2, 0, 1], [$table['kinds']['total']['quoted'], $table['kinds']['total']['matched'], $table['kinds']['total']['other'], $table['kinds']['total']['missed']]);

        $html = view('livewire.catalog._quality', ['q' => $table])->render();
        $this->assertStringContainsString('Другой артикул', $html);
        $this->assertStringContainsString('67 %', $html);
    }
}
