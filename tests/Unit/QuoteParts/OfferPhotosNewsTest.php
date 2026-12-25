<?php

namespace Tests\Unit\QuoteParts;

use App\Jobs\QuoteParts\HandleQuotePartsPhotosJob;
use App\Livewire\Requests\SupplierNewsWatch;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\User;
use App\Services\Procurement\RequestSupplierNews;
use App\Services\QuoteParts\QuotePartsClient;
use App\Services\QuoteParts\QuotePartsPriceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * MZ2026-06668, 25.12.2026: поставщик добавил фото после цены, а в заявке оно появилось только с плановым синком. Теперь
 * QuoteParts говорит о фото сразу: предложения забираются, автору — «колокольчик», открытая вкладка обновляется сама.
 * База — SQLite в памяти.
 */
class OfferPhotosNewsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.photos_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'photos_test',
            'cache.default' => 'array', 'queue.default' => 'null', 'session.driver' => 'array']);
        $cols = [
            'users' => ['name', 'email', 'password', 'archived_at'],
            'catalog_items' => ['sku', 'name'],
            'price_draft_skus' => ['draft_code', 'catalog_item_id'],
            'quoteparts_rfqs' => ['remote_id', 'tag', 'status', 'request_id', 'snapshot', 'created_by_user_id', 'synced_at'],
            'supplier_inquiry_items' => ['supplier_inquiry_id', 'request_item_id', 'status'],
            'request_items' => ['request_id', 'catalog_item_id', 'quoteparts_code', 'is_active', 'position', 'quality_assessment_payload'],
            'requests' => ['status', 'internal_code'],
            'suppliers' => ['email', 'name', 'supplier_organization_id', 'quoteparts_link_id'],
            'supplier_organizations' => ['name', 'qp_key', 'onec_code', 'onec_name', 'archived_at'],
            'app_settings' => ['key', 'value', 'type'],
        ];
        foreach ($cols as $table => $list) {
            Schema::create($table, function (Blueprint $t) use ($list) {
                $t->id();
                foreach ($list as $c) {
                    str_ends_with($c, '_id') ? $t->unsignedBigInteger($c)->nullable() : $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->text('data');
            $t->timestamp('read_at')->nullable();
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
        DB::table('users')->insert(['id' => 11, 'name' => 'Менеджер', 'email' => 'm@example.test']);
        DB::table('catalog_items')->insert(['id' => 1, 'sku' => 'M10001', 'name' => 'Ролик']);
        DB::table('requests')->insert(['id' => 5, 'status' => 'new', 'internal_code' => 'MZ-TEST']);
        DB::table('request_items')->insert(['id' => 7, 'request_id' => 5, 'catalog_item_id' => 1, 'is_active' => 1, 'position' => 1]);
        QuotePartsRfq::query()->forceCreate(['remote_id' => 42, 'tag' => '[QP-TEST01]', 'status' => 'open', 'request_id' => 5, 'created_by_user_id' => 11, 'snapshot' => ['suppliers' => []]]);
    }

    private function remote(int $photos, string $at): array
    {
        return ['id' => 900, 'item_code' => 'M10001', 'supplier' => '00-000005', 'kind' => 'original', 'currency' => 'USD', 'tiers' => [['min_qty' => 1, 'price' => 1.1]],
            'source_type' => 'form', 'status' => 'active', 'superseded' => false, 'updated_at' => $at, 'photos' => $photos, 'rfq' => ['id' => 42, 'external_ref' => 'MZ-TEST']];
    }

    /** @param list<array<string, mixed>> $offers */
    private function prices(array $offers): QuotePartsPriceService
    {
        $client = \Mockery::mock(QuotePartsClient::class);
        $client->shouldReceive('offers')->andReturn($offers);
        $this->app->instance(QuotePartsClient::class, $client);

        return app()->make(QuotePartsPriceService::class);
    }

    public function test_photos_added_later_come_at_once_and_the_author_is_told_once(): void
    {
        $this->prices([$this->remote(0, '2026-12-25T08:25:31+00:00')])->syncOffers();
        $prices = $this->prices([$this->remote(2, '2026-12-25T08:28:46+00:00')]);

        (new HandleQuotePartsPhotosJob(900, 42, '00-000005', 2))->handle($prices);

        $this->assertSame(2, (int) QuotePartsOffer::query()->where('remote_id', 900)->value('photos'));
        $told = User::query()->findOrFail(11)->notifications()->get();
        $this->assertCount(1, $told);
        $this->assertSame(['quoteparts_photos', 5, 'M10001 Ролик', 900], [$told[0]->data['kind'], $told[0]->data['request_id'], $told[0]->data['preview'], $told[0]->data['offer_id']]);

        // Ещё одно фото, пока первое уведомление не прочитано, — не второе; прочитали — новое.
        (new HandleQuotePartsPhotosJob(900, 42, '00-000005', 1))->handle($prices);
        $this->assertSame(1, DB::table('notifications')->count());
        DB::table('notifications')->update(['read_at' => now()]);
        (new HandleQuotePartsPhotosJob(900, 42, '00-000005', 1))->handle($prices);
        $this->assertSame(2, DB::table('notifications')->count());

        $this->actingAs(User::query()->findOrFail(11));
        Livewire::test(\App\Livewire\Notifications\Bell::class)->set('open', true)
            ->assertSee('Поставщик добавил фото')->assertSee('MZ-TEST')->assertSee('M10001 Ролик')->assertSee('tab=suppliers');
    }

    public function test_photos_sent_with_the_price_removed_or_not_for_our_request_bring_no_bell(): void
    {
        $prices = $this->prices([$this->remote(1, '2026-12-25T08:25:33+00:00')]);

        (new HandleQuotePartsPhotosJob(900, 42, '00-000005', 1, withPrice: true))->handle($prices);
        (new HandleQuotePartsPhotosJob(900, 42, '00-000005', 0))->handle($prices);
        (new HandleQuotePartsPhotosJob(900, null, '00-000005', 1))->handle($prices);
        (new HandleQuotePartsPhotosJob(900, 4242, '00-000005', 1))->handle($prices);

        $this->assertSame(1, (int) QuotePartsOffer::query()->where('remote_id', 900)->value('photos'), 'само фото забрали');
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_a_sync_started_before_the_photo_does_not_wipe_it(): void
    {
        $this->prices([$this->remote(1, '2026-12-25T08:25:33+00:00')])->syncOffers();
        $this->prices([$this->remote(0, '2026-12-25T08:25:31+00:00')])->syncOffers();
        $this->assertSame(1, (int) QuotePartsOffer::query()->value('photos'));

        $this->prices([$this->remote(0, '2026-12-25T08:30:00+00:00')])->syncOffers();
        $this->assertSame(0, (int) QuotePartsOffer::query()->value('photos'), 'поставщик убрал фото');
    }

    public function test_the_open_tab_hears_only_of_real_news(): void
    {
        $this->prices([$this->remote(0, '2026-12-25T08:25:31+00:00')])->syncOffers();
        $watch = Livewire::test(SupplierNewsWatch::class, ['requestId' => 5]);
        $watch->call('check')->assertNotDispatched('supplier-news');

        // Плановый синк переписал запрос тем же снимком — не новость.
        QuotePartsRfq::query()->first()->forceFill(['synced_at' => now()->addMinutes(10), 'updated_at' => now()->addMinutes(10)])->save();
        $watch->call('check')->assertNotDispatched('supplier-news');

        $this->prices([$this->remote(1, '2026-12-25T08:28:46+00:00')])->syncOffers();
        $watch->call('check')->assertDispatched('supplier-news');
        $watch->call('check')->assertNotDispatched('supplier-news');

        QuotePartsRfq::query()->first()->forceFill(['snapshot' => ['suppliers' => [['external_id' => '00-000005', 'status' => 'answered']]]])->save();
        $watch->call('check')->assertDispatched('supplier-news');
        $this->assertNotSame(app(RequestSupplierNews::class)->version(5), app(RequestSupplierNews::class)->version(6));
    }
}
