<?php

namespace Tests\Unit\QuoteParts;

use App\Models\PricePosition;
use App\Models\User;
use App\Services\QuoteParts\PriceActualizationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * «Прекратить сбор» (23.12.2026): поставщики ответили или все отказали, а в 1С переносить нечего — позиция
 * отработана без выгрузки и без закупочного решения, уходит и из чужого списка выгрузки.
 */
class PriceCollectionStopTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.stop_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'stop_test',
        ]);
        Schema::create('price_positions', function (Blueprint $t) {
            $t->id();
            $t->string('sku')->unique();
            $t->unsignedBigInteger('catalog_item_id')->nullable();
            $t->dateTime('in_export_at')->nullable();
            $t->unsignedBigInteger('in_export_by_user_id')->nullable();
            $t->dateTime('exported_at')->nullable();
            $t->unsignedBigInteger('price_export_id')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by_user_id')->nullable();
            $t->text('closed_offer')->nullable();
            $t->timestamps();
        });
    }

    public function test_stopping_closes_the_position_without_export_and_takes_it_off_an_export_list(): void
    {
        PricePosition::query()->create(['sku' => 'M30982', 'catalog_item_id' => 30982, 'in_export_at' => now()->subHour(), 'in_export_by_user_id' => 5]);
        $by = (new User())->forceFill(['id' => 11]);

        app(PriceActualizationService::class)->stop('M30982', 30982, $by);

        $pos = PricePosition::query()->where('sku', 'M30982')->sole();
        $this->assertNotNull($pos->closed_at);
        $this->assertSame(11, (int) $pos->closed_by_user_id);
        $this->assertSame(['reason' => PriceActualizationService::STOPPED], $pos->closed_offer);
        $this->assertNull($pos->in_export_at);
        $this->assertNull($pos->in_export_by_user_id);
        $this->assertNull($pos->exported_at, 'в 1С ничего не выгружалось');
    }

    public function test_a_new_position_without_a_catalog_card_can_be_stopped_too(): void
    {
        app(PriceActualizationService::class)->stop('T-000123', null, (new User())->forceFill(['id' => 11]));

        $this->assertNotNull(PricePosition::query()->where('sku', 'T-000123')->value('closed_at'));
    }
}
