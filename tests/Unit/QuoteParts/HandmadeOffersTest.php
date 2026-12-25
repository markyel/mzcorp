<?php

namespace Tests\Unit\QuoteParts;

use App\Livewire\QuoteParts\OfferDialog;
use App\Livewire\QuoteParts\PriceOffers;
use App\Models\CatalogItem;
use App\Models\CatalogItemSupplierChoice;
use App\Models\PricePosition;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\User;
use App\Services\Procurement\PriceExportService;
use App\Services\QuoteParts\HandmadeOfferService;
use App\Services\QuoteParts\PriceActualizationService;
use App\Services\QuoteParts\QuotePartsPriceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 24.12.2026: предложение поставщика переносится на другую позицию каталога (предложил аналог, а он у нас под своим
 * M-артикулом), и цена поставщика вносится вручную без запроса через QuoteParts — обе доходят до «Закупаем здесь» и
 * выгрузки 1С. База — SQLite в памяти.
 */
class HandmadeOffersTest extends TestCase
{
    private User $by;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.hand_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'hand_test',
            'cache.default' => 'array', 'queue.default' => 'null', 'session.driver' => 'array']);
        $cols = [
            'users' => ['name', 'email', 'password', 'archived_at'],
            'catalog_items' => ['sku', 'name', 'brand', 'brand_article', 'articles', 'price', 'purchase_price', 'is_price_actual', 'is_active'],
            'price_positions' => ['sku', 'catalog_item_id', 'in_export_at', 'in_export_by_user_id', 'exported_at', 'price_export_id', 'closed_at', 'closed_by_user_id', 'closed_offer'],
            'catalog_item_supplier_choices' => ['catalog_item_id', 'draft_code', 'supplier_key', 'supplier_name', 'source', 'offer_ref', 'price', 'currency', 'chosen_by_user_id', 'chosen_at'],
            'price_draft_skus' => ['draft_code', 'sku', 'catalog_item_id', 'set_by_user_id', 'linked_at'],
            'quoteparts_rfqs' => ['remote_id', 'tag', 'status', 'request_id', 'snapshot', 'created_by_user_id', 'synced_at'],
            'supplier_inquiries' => ['supplier_email', 'supplier_name', 'related_request_id'],
            'supplier_inquiry_items' => ['supplier_inquiry_id', 'request_item_id', 'catalog_item_id'],
            'request_items' => ['request_id', 'catalog_item_id', 'quoteparts_code', 'parsed_name', 'is_active', 'position'],
            'requests' => ['status', 'internal_code', 'client_name', 'subject', 'assigned_user_id', 'closed_at', 'merged_into_id'],
            'suppliers' => ['email', 'name', 'supplier_organization_id', 'contact_position', 'quoteparts_link_id'],
            'supplier_organizations' => ['name', 'qp_key', 'onec_code', 'onec_name', 'archived_at'],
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
        DB::table('users')->insert(['id' => 11, 'name' => 'Снабженец', 'email' => 's@example.test']);
        $this->by = User::query()->findOrFail(11);
        foreach ([[1, 'M10001', 'Ролик оригинал'], [2, 'M10002', 'Ролик аналог'], [3, 'M10003', 'Плата']] as [$id, $sku, $name]) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => $sku, 'name' => $name, 'is_price_actual' => 0, 'is_active' => 1]);
        }
        DB::table('supplier_organizations')->insert(['id' => 5, 'name' => 'YuanQi', 'qp_key' => '00-000005', 'onec_code' => '00-000005']);
        DB::table('supplier_organizations')->insert(['id' => 6, 'name' => 'OSS', 'qp_key' => '00-000006', 'onec_code' => '00-000006']);
    }

    private function remote(array $o = []): array
    {
        return array_replace_recursive(['id' => 900, 'item_code' => 'M10001', 'supplier' => '00-000005', 'kind' => 'analog', 'currency' => 'USD',
            'tiers' => [['min_qty' => 1, 'price' => 7.5]], 'source_type' => 'email', 'status' => 'active', 'superseded' => false,
            'updated_at' => now()->subDays(3)->toIso8601String(), 'product' => ['name' => 'Roller', 'brand' => 'KSD', 'part_number' => 'KC-0229']], $o);
    }

    private function sync(array $o): QuotePartsOffer
    {
        $service = app(QuotePartsPriceService::class);
        (new \ReflectionMethod($service, 'storeOffer'))->invoke($service, $o, QuotePartsPriceService::offerTexts($o), [],
            CatalogItem::query()->pluck('id', 'sku'), collect(['00-000005' => 'YuanQi']), collect(), collect());

        return QuotePartsOffer::query()->where('remote_id', $o['id'])->sole();
    }

    private function rfq(string $sku, string $supplier, string $status): void
    {
        QuotePartsRfq::query()->forceCreate(['remote_id' => 70, 'tag' => 'QP-TEST', 'status' => 'open', 'created_by_user_id' => 11, 'snapshot' => ['suppliers' => [[
            'external_id' => $supplier, 'sent' => true, 'sent_at' => now()->subHour()->toIso8601String(),
            'lines' => [['code' => $sku, 'name' => 'x', 'status' => $status]]]]]]);
    }

    private function screen(): \Livewire\Features\SupportTesting\Testable
    {
        $user = \Mockery::mock($this->by)->makePartial();
        $user->shouldReceive('hasAnyRole')->andReturn(true);
        $user->shouldReceive('hasRole')->andReturn(false);
        $this->actingAs($user);

        return Livewire::test(PriceOffers::class);
    }

    public function test_a_moved_offer_belongs_to_the_other_position_and_the_sync_keeps_it_there(): void
    {
        $offer = $this->sync($this->remote());
        app(PriceActualizationService::class)->choose($offer, $this->by);
        PricePosition::query()->create(['sku' => 'M10001', 'catalog_item_id' => 1, 'in_export_at' => now(), 'in_export_by_user_id' => 11]);

        app(HandmadeOfferService::class)->move($offer->fresh(), CatalogItem::query()->findOrFail(2), 'original', $this->by);

        $this->assertSame(0, CatalogItemSupplierChoice::query()->count(), 'выбор у прежней позиции снят');
        $this->assertNull(PricePosition::query()->where('sku', 'M10001')->value('in_export_at'), 'и из выгрузки она вышла');

        $offer = $this->sync($this->remote(['valid_until' => now()->addMonth()->toDateString()]));
        $this->assertSame(['M10002', 2, 'original', 'M10001', 1, 'analog'], [$offer->sku, (int) $offer->catalog_item_id, $offer->kind,
            $offer->moved_from_sku, (int) $offer->moved_from_catalog_item_id, $offer->moved_from_kind]);
        $this->assertTrue($offer->countsAsItemPrice());
        $this->assertStringContainsString('предложено как аналог на запрос по M10001, бренд KSD, артикул KC-0229', (string) PriceExportService::offerComment($offer));

        // Новая цена на тот же аналог приходит на тот же запрос — к той же новой позиции.
        $this->sync($this->remote(['superseded' => true]));
        $newer = $this->sync($this->remote(['id' => 901, 'tiers' => [['min_qty' => 1, 'price' => 8]]]));
        $this->assertSame('M10002', $newer->sku);
        // Другой товар этого поставщика — у исходной позиции.
        $this->assertSame('M10001', $this->sync($this->remote(['id' => 902, 'product' => ['part_number' => 'ZZ-1']]))->sku);

        app(HandmadeOfferService::class)->moveBack($newer, $this->by);
        $newer->refresh();
        $this->assertSame(['M10001', 1, 'analog', null], [$newer->sku, (int) $newer->catalog_item_id, $newer->kind, $newer->moved_at]);
        $this->assertSame('M10001', $this->sync($this->remote(['id' => 903]))->sku, 'перенос отменили — следующая цена не переезжает');
    }

    public function test_a_price_entered_by_hand_is_an_ordinary_offer_and_does_not_shift_the_sync_border(): void
    {
        $service = app(HandmadeOfferService::class);
        $first = $service->enter('M10003', 3, '00-000006', ['source' => 'site', 'price' => 10, 'currency' => 'usd'], $this->by);
        $second = $service->enter('M10003', 3, '00-000006', ['source' => 'earlier', 'price' => 12.5, 'currency' => 'USD', 'price_date' => now()->subDays(20)->toDateString(), 'note' => 'из переписки'], $this->by);

        $this->assertTrue((bool) $first->fresh()->superseded, 'прежняя внесённая цена того же поставщика заменена');
        $this->assertTrue($second->isUsable());
        $this->assertSame(now()->subDays(20)->toDateString(), $second->remote_updated_at->toDateString());
        $this->assertSame('OSS', $second->supplier_name);
        $this->assertSame('цена дана ранее; из переписки', PriceExportService::offerComment($second));

        $client = \Mockery::mock(\App\Services\QuoteParts\QuotePartsClient::class);
        $client->shouldReceive('offers')->once()->with(null)->andReturn([]);
        (new QuotePartsPriceService($client, app(\App\Services\QuoteParts\QuotePartsPoolService::class)))->syncOffers();

        $service->withdraw($second, $this->by);
        $this->assertFalse($second->fresh()->isUsable());
    }

    public function test_wrong_input_is_refused(): void
    {
        $service = app(HandmadeOfferService::class);
        $ok = ['source' => 'site', 'price' => 10, 'currency' => 'USD'];
        foreach ([['00-000006', ['price' => 0] + $ok], ['00-000006', ['source' => 'x'] + $ok], ['00-999999', $ok], ['00-000006', $ok + ['price_date' => now()->addDay()->toDateString()]],
            ['00-000006', $ok + ['valid_until' => now()->subDay()->toDateString()]]] as $i => [$key, $data]) {
            try {
                $service->enter('M10003', 3, $key, $data, $this->by);
                $this->fail('не отказано: '.$i);
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, QuotePartsOffer::query()->count());
    }

    public function test_an_entered_price_of_a_position_nobody_was_asked_about_can_be_bought_and_exported(): void
    {
        $o = app(HandmadeOfferService::class)->enter('M10003', 3, '00-000006', ['source' => 'site', 'price' => 10, 'currency' => 'RUB'], $this->by);
        DB::table('catalog_items')->where('id', 3)->update(['is_price_actual' => 1]);

        $page = $this->screen();
        $this->assertSame(['M10003'], $page->instance()->readyList->pluck('sku')->all(), 'в «Готово», даже если цена в 1С ещё актуальна');
        $page->assertSee('с сайта поставщика')->call('choose', $o->id)->call('addToExport', 'M10003');

        $this->assertSame(11, (int) PricePosition::query()->where('sku', 'M10003')->value('in_export_by_user_id'));
        $this->assertSame((int) $o->id, (int) CatalogItemSupplierChoice::query()->where('catalog_item_id', 3)->value('offer_ref'));
    }

    public function test_while_other_suppliers_are_awaited_the_entered_price_can_already_be_exported(): void
    {
        $this->rfq('M10003', '00-000005', 'pending');
        $o = app(HandmadeOfferService::class)->enter('M10003', 3, '00-000006', ['source' => 'earlier', 'price' => 10, 'currency' => 'RUB'], $this->by);

        $page = $this->screen();
        $this->assertSame(['M10003'], $page->instance()->waitItems->pluck('sku')->all());
        $page->assertDontSee("addToExport('M10003')", false)->call('choose', $o->id)->assertSee("addToExport('M10003')", false)->call('addToExport', 'M10003');
        $this->assertNotNull(PricePosition::query()->where('sku', 'M10003')->value('in_export_at'));
    }

    public function test_the_screen_shows_the_moved_offer_at_the_new_position_and_a_trace_at_the_old_one(): void
    {
        $this->rfq('M10001', '00-000005', 'offered');
        $offer = $this->sync($this->remote(['rfq' => ['id' => 70, 'tag' => 'QP-TEST', 'external_ref' => null]]));
        QuotePartsOffer::query()->update(['created_at' => now()->subDays(3)]);
        // Сбор цен по новой позиции был завершён позже, чем пришло предложение, — перенос всё равно виден как новое.
        PricePosition::query()->create(['sku' => 'M10002', 'catalog_item_id' => 2, 'closed_at' => now()->subDay(), 'closed_by_user_id' => 11]);

        app(HandmadeOfferService::class)->move($offer, CatalogItem::query()->findOrFail(2), 'original', $this->by);

        $page = $this->screen();
        $this->assertSame(['M10002'], $page->instance()->newItems->pluck('sku')->all());
        $this->assertSame(['M10001'], $page->instance()->waitItems->pluck('sku')->all(), 'исходная позиция не пропала');
        $this->assertCount(0, $page->instance()->refusedItems());
        $page->assertSee('перенесено')->assertSee('вернуть сюда')->call('moveOfferBack', $offer->id);
        $this->assertSame(['M10001'], $page->instance()->readyList->pluck('sku')->all());
        $this->assertSame([], $page->instance()->newItems->pluck('sku')->all());
    }

    /** 24.12.2026: «убрать, где отказали все» убирала и позиции, где один отказал, а другой ещё не ответил. */
    public function test_a_position_still_waiting_for_a_supplier_is_not_removed_as_refused_by_all(): void
    {
        $ask = fn (int $id, array $byCode) => QuotePartsRfq::query()->forceCreate(['remote_id' => $id, 'tag' => 'QP-'.$id, 'status' => 'open', 'created_by_user_id' => 11,
            'snapshot' => ['suppliers' => array_map(fn ($key) => ['external_id' => $key, 'sent' => true, 'sent_at' => now()->subHour()->toIso8601String(), 'last_reply_at' => now()->toIso8601String(),
                'lines' => array_map(fn ($code) => ['code' => $code, 'name' => 'x', 'status' => $byCode[$code][$key]], array_keys(array_filter($byCode, fn ($s) => isset($s[$key]))))], ['00-000005', '00-000006'])]]);
        $ask(70, ['M10001' => ['00-000005' => 'declined', '00-000006' => 'declined'], 'M10003' => ['00-000005' => 'declined', '00-000006' => 'pending']]);

        $page = $this->screen();
        $this->assertSame(['M10001'], $page->instance()->refusedItems()->pluck('sku')->all());
        $page->call('closeRefused', 'M10003')->call('closeAllRefused');
        $this->assertSame(['M10001'], PricePosition::query()->whereNotNull('closed_at')->pluck('sku')->all());
        $this->assertSame(['M10003'], $page->instance()->waitItems->pluck('sku')->all(), 'та, где ещё ждём, осталась');

        // Убранную запросили снова — вернулась в «Ждём».
        $ask(71, ['M10001' => ['00-000006' => 'pending']]);
        DB::table('supplier_organizations')->insert(['id' => 7, 'name' => 'EVE', 'qp_key' => '00-000007']);
        QuotePartsRfq::query()->forceCreate(['remote_id' => 72, 'tag' => 'QP-72', 'status' => 'open', 'created_by_user_id' => 11, 'snapshot' => ['suppliers' => [['external_id' => '00-000007',
            'sent' => true, 'sent_at' => now()->toIso8601String(), 'lines' => [['code' => 'M10001', 'name' => 'x', 'status' => 'pending']]]]]]);
        $this->assertEqualsCanonicalizing(['M10001', 'M10003'], $this->screen()->instance()->waitItems->pluck('sku')->all());
    }

    /** 24.12.2026, T-N8ZXP4 → M35157: сбор прекратили под T-кодом уже привязанной позиции — раздел падал с 500. */
    public function test_a_position_stopped_under_its_former_code_does_not_break_the_page(): void
    {
        $offer = $this->sync($this->remote(['item_code' => 'T-AAAAAA', 'kind' => 'original']));
        $offer->forceFill(['catalog_item_id' => 3, 'created_at' => now()->subHours(3)])->save();
        PricePosition::query()->create(['sku' => 'T-AAAAAA', 'closed_at' => now()->subHour(), 'closed_by_user_id' => 11, 'closed_offer' => ['reason' => 'x']]);

        $page = $this->screen()->assertOk();
        $this->assertSame([], $page->instance()->screenItems()->pluck('sku')->all(), 'сбор прекращён — с экрана ушла и под M-артикулом');

        // Новое предложение после — вернулась; «Вернуть в работу» открывает прежнюю строку.
        $offer->forceFill(['created_at' => now()])->save();
        $page = $this->screen()->assertOk();
        $this->assertSame(['M10003'], $page->instance()->newItems->pluck('sku')->all());
        $page->call('reopen', 'M10003');
        $this->assertNull(PricePosition::query()->where('sku', 'T-AAAAAA')->value('closed_at'));
    }

    /** @return list<array<int, mixed>> строки файла для 1С: артикул, код поставщика, цена, дата, валюта, выбор, комментарий */
    private function sheet(string $path): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hx').'.xlsx';
        file_put_contents($tmp, \Illuminate\Support\Facades\Storage::disk('local')->get($path));
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getSheet(0)->toArray(null, false, false);
        @unlink($tmp);

        return array_map(function (array $r) {
            $r[3] = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($r[3])->format('Y-m-d');

            return array_slice($r, 0, 7);
        }, array_slice($rows, 1));
    }

    private function prepareExport(): array
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['procurement.price_export.disk' => 'local']);
        $service = app(HandmadeOfferService::class);
        // M10002: ответ OSS через QuoteParts и предложение YuanQi, перенесённое с M10001.
        $this->sync($this->remote(['id' => 910, 'item_code' => 'M10002', 'supplier' => '00-000006', 'kind' => 'original', 'tiers' => [['price' => 9]], 'product' => ['brand' => null, 'part_number' => null]]));
        $moved = $service->move($this->sync($this->remote()), CatalogItem::query()->findOrFail(2), 'original', $this->by);
        // M10003: не спрашивали никого, цена дана раньше.
        $entered = $service->enter('M10003', 3, '00-000006', ['source' => 'earlier', 'price' => 12.5, 'currency' => 'USD', 'price_date' => now()->subDays(20)->toDateString()], $this->by);

        return [$moved, $entered];
    }

    /** Предложения завершённых позиций грузим, только если после завершения что-то пришло (память страницы, 24.12.2026). */
    public function test_only_finished_positions_with_a_later_offer_come_back(): void
    {
        $this->sync($this->remote(['id' => 901, 'item_code' => 'M10001']));
        $this->sync($this->remote(['id' => 902, 'item_code' => 'M10002']));
        $this->sync($this->remote(['id' => 903, 'item_code' => 'M10003', 'tiers' => [['min_qty' => 1, 'price' => 9]]]));
        // M10003: предложение под кодом новой позиции, а завершена она под M-артикулом.
        DB::table('quoteparts_offers')->where('remote_id', 903)->update(['sku' => 'T-ABC123']);
        DB::table('quoteparts_offers')->where('remote_id', 901)->update(['created_at' => now()->subDays(5)]);
        DB::table('quoteparts_offers')->whereIn('remote_id', [902, 903])->update(['created_at' => now()->subHour()]);
        foreach (['M10001' => 1, 'M10002' => 2, 'M10003' => 3, 'T-ABC123' => 3] as $sku => $cid) {
            PricePosition::query()->create(['sku' => $sku, 'catalog_item_id' => $cid, 'closed_at' => now()->subDay(), 'closed_by_user_id' => 11]);
        }

        $page = $this->screen()->instance();

        $this->assertEqualsCanonicalizing(['M10002', 'M10003'], $page->newItems->pluck('sku')->all());
        $this->assertEqualsCanonicalizing(['M10002', 'M10003', 'T-ABC123'], $page->skusWithNewOffer);
    }

    /** Сводки запросов хранятся готовыми: изменился снимок — страница видит новое, прежние не перечитываются. */
    public function test_the_page_reads_only_the_changed_request_snapshots(): void
    {
        $this->rfq('M10001', '00-000005', 'pending');
        $rfq = QuotePartsRfq::query()->sole();
        DB::table('quoteparts_rfqs')->update(['updated_at' => '2026-12-24 10:00:00']);

        $page = $this->screen()->instance();
        $this->assertSame(['M10001'], $page->allPending->pluck('sku')->all());
        $this->assertSame('YuanQi', $page->pendingOf('M10001', 'YuanQi')['supplier']);
        $this->assertNull($page->pendingOf('M10001', 'OSS'));

        // Версия строки та же — сводка из хранилища, база не читается.
        $store = app(\App\Services\QuoteParts\RfqDigestStore::class);
        DB::enableQueryLog();
        $this->assertSame('pending', $store->forWindow([$rfq->id => '2026-12-24 10:00:00'])[$rfq->id]['suppliers'][0]['lines'][0]['status']);
        $this->assertSame([], DB::getQueryLog());

        $snapshot = $rfq->snapshot;
        $snapshot['suppliers'][0]['lines'][0]['status'] = 'declined';
        DB::table('quoteparts_rfqs')->update(['snapshot' => json_encode($snapshot), 'updated_at' => '2026-12-24 10:05:00']);

        $page = $this->screen()->instance();
        $this->assertCount(0, $page->allPending);
        $this->assertSame(['M10001'], $page->allDeclines->pluck('sku')->all());
    }

    /** Запрос закрылся по сроку, а поставщик писал — переписка остаётся на экране (M33034, YuanQi, 24.12.2026). */
    public function test_the_thread_of_a_lapsed_request_stays_on_the_page_and_opens_in_a_window(): void
    {
        $this->sync($this->remote(['id' => 901, 'item_code' => 'M10001', 'supplier' => '00-000006']));
        QuotePartsRfq::query()->forceCreate(['remote_id' => 71, 'tag' => 'QP-OLD', 'status' => 'closed', 'created_by_user_id' => 11, 'synced_at' => now(), 'snapshot' => ['suppliers' => [
            ['external_id' => '00-000005', 'sent' => true, 'sent_at' => now()->subDays(6)->toIso8601String(), 'letters' => [['text' => 'Request', 'at' => now()->subDays(6)->toIso8601String()]],
                'thread' => [['direction' => 'in', 'at' => now()->subDays(4)->toIso8601String(), 'text' => 'About 546-665 USD, please send the nameplate photo']],
                'lines' => [['code' => 'M10001', 'name' => 'x', 'status' => 'no_answer']]],
            ['external_id' => '00-000006', 'sent' => true, 'sent_at' => now()->subDays(6)->toIso8601String(), 'lines' => [['code' => 'M10001', 'name' => 'x', 'status' => 'offered']]],
        ]]]);

        $screen = $this->screen();
        $row = $screen->instance()->pendingOf('M10001', 'YuanQi');
        $this->assertTrue($row['lapsed'] && $row['wrote']);
        $this->assertSame(2, $row['letters']);
        $this->assertCount(0, $screen->instance()->allPending);
        $screen->assertSee('писал, цены нет — срок вышел')->assertSee('qp-thread-rfq')->assertDontSee('please send the nameplate');

        Livewire::test(\App\Livewire\QuoteParts\SupplierThread::class)->assertDontSee('Переписка с поставщиком')
            ->dispatch('qp-thread-rfq', rfqRemoteId: 71, supplierKey: '00-000005', sku: 'M10001')
            ->assertSet('mode', 'rfq')->assertSee('please send the nameplate')->assertSee('Срок запроса вышел')
            ->call('close')->assertSet('mode', null)->assertDontSee('please send the nameplate');
    }

    /** Запрос закрылся по сроку: позиция остаётся, если поставщик писал, цены нет, а заявка в работе или её не было. */
    public function test_a_position_of_a_lapsed_request_stays_while_it_still_needs_a_price(): void
    {
        DB::table('requests')->insert([['id' => 1, 'internal_code' => 'M-1', 'status' => 'in_progress'], ['id' => 2, 'internal_code' => 'M-2', 'status' => 'closed_lost']]);
        foreach ([[4, 'M10004', 1], [5, 'M10005', 0]] as [$id, $sku, $actual]) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => $sku, 'name' => $sku, 'is_price_actual' => $actual, 'is_active' => 1]);
        }
        $wrote = [['direction' => 'in', 'at' => now()->subDays(19)->toIso8601String(), 'text' => 'Please send a photo']];
        // M10001 — заявка в работе; M10002 — закрыта; M10003 — без заявки; M10004 — цена уже актуальна; M10005 — молчал.
        foreach ([['M10001', 1, $wrote], ['M10002', 2, $wrote], ['M10003', null, $wrote], ['M10004', 1, $wrote], ['M10005', 1, []]] as $i => [$sku, $request, $thread]) {
            QuotePartsRfq::query()->forceCreate(['remote_id' => 80 + $i, 'tag' => 'QP-'.$i, 'status' => 'closed', 'request_id' => $request, 'created_by_user_id' => 11, 'synced_at' => now(),
                'snapshot' => ['suppliers' => [['external_id' => '00-000005', 'sent' => true, 'sent_at' => now()->subDays(20)->toIso8601String(), 'thread' => $thread,
                    'lines' => [['code' => $sku, 'name' => 'x', 'status' => 'no_answer']]]]]]);
        }

        $screen = $this->screen();
        $this->assertSame(['M10001', 'M10003'], $screen->instance()->waitItems->pluck('sku')->sort()->values()->all());
        $screen->assertSee('писал, цены нет — срок вышел')->call('stopCollection', 'M10001');
        $this->assertSame(['M10003'], $screen->instance()->waitItems->pluck('sku')->all());
    }

    /** Страница открыта до выкладки окна: прежняя кнопка обновляет её, а не роняет. */
    public function test_the_former_thread_buttons_of_a_page_left_open_reload_it(): void
    {
        $screen = $this->screen();
        foreach ([['openDialog', 5], ['openDeclineDialog', 'd70-00-000005-M10001'], ['openMailDialog', 7]] as [$method, $id]) {
            $screen->call($method, $id);
            $this->assertStringContainsString('location.reload', json_encode($screen->effects['xjs'] ?? []));
        }
    }

    /** Написали поставщику из окна — предложение ждёт ответа, страница узнаёт об этом событием. */
    public function test_an_answer_from_the_window_marks_the_offer_as_asked(): void
    {
        $offer = $this->sync($this->remote());
        $this->rfq('M10001', '00-000005', 'offered');
        DB::table('quoteparts_offers')->update(['rfq_remote_id' => 70]);
        $this->screen();
        $this->mock(\App\Services\QuoteParts\QuotePartsClient::class, fn ($m) => $m->shouldReceive('isConfigured')->andReturn(true));
        $this->mock(\App\Services\QuoteParts\QuotePartsRfqService::class, function ($m) {
            $m->shouldReceive('answer')->once()->andReturn(new QuotePartsRfq);
            $m->shouldReceive('supplierNames')->andReturn(collect(['00-000005' => 'YuanQi']));
            $m->shouldReceive('supplierLanguages')->andReturn(['00-000005' => 'en']);
        });

        Livewire::test(\App\Livewire\QuoteParts\SupplierThread::class)->dispatch('qp-thread-offer', offerId: $offer->id)->assertSet('mode', 'rfq')
            ->set('qpAnswers.1.0', 'Photo attached')->call('answerQuotePartsSupplier', 1, 0)->assertDispatched('qp-thread-answered');
        $this->assertNotNull($offer->fresh()->clarify_asked_at);
    }

    public function test_the_file_for_1c_carries_the_moved_and_the_entered_price_with_the_choice(): void
    {
        [$moved, $entered] = $this->prepareExport();
        $page = $this->screen();
        foreach ([[$moved, 'M10002'], [$entered, 'M10003']] as [$o, $sku]) {
            $page->call('choose', $o->id)->call('addToExport', $sku);
        }
        $export = app(PriceActualizationService::class)->export(PricePosition::query()->whereNotNull('in_export_at')->get(), true, $this->by);

        $old = now()->subDays(3)->toDateString();
        $rows = $this->sheet($export->file_path);
        $this->assertSame([
            ['M10002', '00-000006', 9.0, $old, 'USD', null],
            ['M10002', '00-000005', 7.5, $old, 'USD', 1],
            ['M10003', '00-000006', 12.5, now()->subDays(20)->toDateString(), 'USD', 1],
        ], array_map(fn ($r) => array_slice($r, 0, 6), $rows));
        $this->assertStringContainsString('предложено как аналог на запрос по M10001', (string) $rows[1][6]);
        $this->assertSame('цена дана ранее', $rows[2][6]);

        $tmp = tempnam(sys_get_temp_dir(), 'hc').'.xlsx';
        file_put_contents($tmp, \Illuminate\Support\Facades\Storage::disk('local')->get($export->companion_path));
        $companion = array_slice(\PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray(null, false, false), 1, 2);
        @unlink($tmp);
        $this->assertSame([['M10002', 7.5, 'YuanQi'], ['M10003', 12.5, 'OSS']], array_map(fn ($r) => [$r[0], $r[2], $r[4]], $companion), '«Покупаем здесь»');
        $this->assertSame(2, PricePosition::query()->whereNotNull('closed_at')->count(), 'сбор цен завершён');
    }

    public function test_the_period_export_takes_a_backdated_entry_and_leaves_out_a_withdrawn_one(): void
    {
        [, $entered] = $this->prepareExport();
        $bad = app(HandmadeOfferService::class)->enter('M10001', 1, '00-000006', ['source' => 'site', 'price' => 99, 'currency' => 'USD', 'kind' => 'copy'], $this->by);
        app(HandmadeOfferService::class)->withdraw($bad, $this->by);
        $this->assertNull($bad->fresh()->review_status, 'на разборе не висит');

        [$prices] = app(PriceExportService::class)->collect(now()->subHour(), now()->addMinute());

        // OSS по M10002 пришла три дня назад — не в периоде; перенос и ввод — сегодня.
        $this->assertSame([['M10002', 7.5], ['M10003', 12.5]], $prices->sortBy('sku')->map(fn ($p) => [$p['sku'], $p['price']])->values()->all());
        $this->assertSame((int) $entered->id, $prices->firstWhere('sku', 'M10003')['ref'][1]);
    }

    public function test_a_request_nobody_was_asked_about_shows_and_exports_the_entered_price(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['procurement.price_export.disk' => 'local']);
        DB::table('requests')->insert(['id' => 50, 'internal_code' => 'MZ-TEST', 'created_at' => now()]);
        DB::table('request_items')->insert(['id' => 500, 'request_id' => 50, 'catalog_item_id' => 3, 'parsed_name' => 'Плата', 'is_active' => 1, 'position' => 1]);
        $panel = new \App\Livewire\Requests\SupplierDispatchPanel;
        $panel->requestId = 50;
        $this->assertSame(['skus' => ['M10003'], 'any' => false], $panel->handmadePrices());

        $o = app(HandmadeOfferService::class)->enter('M10003', 3, '00-000006', ['source' => 'offline', 'price' => 12.5, 'currency' => 'USD'], $this->by, 50);
        $this->assertTrue($panel->handmadePrices()['any']);

        $this->screen();
        // Запросы карточки ищутся по snapshot::text — PostgreSQL; запросов здесь и нет.
        $cardClass = new class extends PriceOffers
        {
            #[\Livewire\Attributes\Computed]
            public function windowRfqs(): \Illuminate\Support\Collection
            {
                return new \Illuminate\Database\Eloquent\Collection;
            }
        };
        $card = Livewire::test($cardClass::class, ['requestId' => 50, 'canExport' => true])->assertSee('из запроса вне QuoteParts')->call('choose', $o->id);
        $this->assertSame(['M10003'], $card->instance()->cardBar['chosen']->pluck('sku')->all());
        $card->call('exportCard', false);
        $this->assertSame(['M10003', '00-000006', 12.5], array_slice($this->sheet((string) \App\Models\PriceExport::query()->sole()->file_path)[0], 0, 3));

        Livewire::test(OfferDialog::class)->dispatch('qp-price-enter', sku: null, requestId: 50)->assertSee('M10003')->assertSee('Плата');
    }

    public function test_the_request_card_stops_asking_to_export_what_is_exported(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['procurement.price_export.disk' => 'local']);
        Schema::create('price_purchase_decisions', function (Blueprint $t) {
            $t->id();
            foreach (['catalog_item_id', 'sku', 'supplier_key', 'supplier_name', 'price', 'currency', 'source', 'offer_ref', 'price_export_id', 'decided_by_user_id', 'decided_at'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamps();
        });
        DB::table('requests')->insert(['id' => 50, 'internal_code' => 'MZ-TEST', 'created_at' => now()]);
        foreach ([2, 3] as $i => $cid) {
            DB::table('request_items')->insert(['id' => 500 + $i, 'request_id' => 50, 'catalog_item_id' => $cid, 'parsed_name' => 'x', 'is_active' => 1, 'position' => $i + 1]);
        }
        $enter = fn (string $sku, int $cid, float $price) => app(HandmadeOfferService::class)->enter($sku, $cid, '00-000006', ['source' => 'offline', 'price' => $price, 'currency' => 'USD'], $this->by, 50);
        $o = $enter('M10003', 3, 12.5);
        $this->screen();
        $cardClass = new class extends PriceOffers
        {
            #[\Livewire\Attributes\Computed]
            public function windowRfqs(): \Illuminate\Support\Collection
            {
                return new \Illuminate\Database\Eloquent\Collection;
            }
        };
        $open = fn () => Livewire::test($cardClass::class, ['requestId' => 50, 'canExport' => true]);
        $decisions = fn () => DB::table('price_purchase_decisions')->count();
        $both = 'Выгрузить и завершить сбор цен';

        // Выгрузили без завершения — осталось завершить; закупочное решение — с той выгрузкой.
        $open()->call('choose', $o->id)->assertSee($both.' · 1')->call('exportCard', false);
        $open()->assertDontSee($both)->assertSee('Завершить сбор цен · 1')->assertSee('Выгрузить ещё раз');
        $this->assertSame(0, $decisions());
        $open()->call('finishCard');
        $this->assertSame(1, $decisions());

        // Всё сделано: кнопок нет; устаревшая страница второй раз не выгружает.
        $open()->assertDontSee('Завершить сбор цен')->assertDontSee($both)->assertSee('сбор цен завершён')->assertSee('в 1С выгружено: OSS')
            ->call('exportCard', true)->assertDispatched('toast');
        $this->assertSame([1, 1], [\App\Models\PriceExport::query()->count(), $decisions()]);
        // Итог и «Вернуть в работу» — внутри раскрытой позиции, в шапке свёрнутой — пометка.
        $html = $open()->html();
        [$head, $inside] = explode('class="pa-fold"', $html, 2);
        $this->assertStringContainsString('>сбор завершён</span>', $head);
        $this->assertStringNotContainsString('Вернуть в работу', $head);
        $this->assertStringContainsString('Вернуть в работу', $inside);
        $open()->call('exportCard', false);
        $this->assertSame([2, 1], [\App\Models\PriceExport::query()->count(), $decisions()], 'файл ещё раз — решение то же');

        // Выбрали поставщика по второй позиции — кнопки про неё одну.
        $this->travel(1)->minutes();
        $second = $enter('M10002', 2, 7);
        $open()->call('choose', $second->id)->assertSee($both.' · 1')->call('exportCard', true);
        $this->assertSame(['M10002'], array_values(array_unique(array_column($this->sheet((string) \App\Models\PriceExport::query()->latest('id')->first()->file_path), 0))));

        // Сменили выбор после выгрузки — цена в 1С прежняя: её снова выгружают.
        app(PriceActualizationService::class)->choose($o->fresh(), $this->by);
        $open()->assertSee('после выгрузки в 1С выбор изменили')->assertSee('Выгрузить в 1С · 1')->assertDontSee($both);

        // Выбор сняли, а сбор по всем позициям завершён — неактивных кнопок нет.
        $kept = DB::table('catalog_item_supplier_choices')->get()->map(fn ($r) => (array) $r)->all();
        DB::table('catalog_item_supplier_choices')->delete();
        $open()->assertSee('Сбор цен завершён')->assertDontSee('Завершить сбор цен')->assertDontSee($both);
        DB::table('catalog_item_supplier_choices')->insert($kept);

        // Новое предложение после завершения — снова в работе.
        $this->travel(1)->minutes();
        app(HandmadeOfferService::class)->enter('M10002', 2, '00-000005', ['source' => 'offline', 'price' => 6, 'currency' => 'USD'], $this->by, 50);
        $open()->assertSee($both.' · 2');
    }

    public function test_the_request_card_folds_every_position_and_says_the_main_thing_in_its_head(): void
    {
        DB::table('requests')->insert(['id' => 50, 'internal_code' => 'MZ-TEST', 'created_at' => now()]);
        foreach ([1, 2, 3] as $cid) {
            DB::table('request_items')->insert(['id' => 500 + $cid, 'request_id' => 50, 'catalog_item_id' => $cid, 'parsed_name' => 'x', 'is_active' => 1, 'position' => $cid]);
        }
        // M10001 — только аналог с фото; M10002 — оригинал дороже копии; M10003 — выбран не самый дешёвый.
        $this->sync($this->remote(['photos' => 1]));
        $this->sync($this->remote(['id' => 901, 'item_code' => 'M10002', 'kind' => 'copy', 'tiers' => [['min_qty' => 1, 'price' => 5]]]));
        $this->sync($this->remote(['id' => 902, 'item_code' => 'M10002', 'kind' => 'original', 'tiers' => [['min_qty' => 1, 'price' => 9]]]));
        $cheap = app(HandmadeOfferService::class)->enter('M10003', 3, '00-000006', ['source' => 'site', 'price' => 3, 'currency' => 'USD'], $this->by, 50);
        $dear = app(HandmadeOfferService::class)->enter('M10003', 3, '00-000005', ['source' => 'site', 'price' => 4, 'currency' => 'USD'], $this->by, 50);
        $this->screen();
        $cardClass = new class extends PriceOffers
        {
            #[\Livewire\Attributes\Computed]
            public function windowRfqs(): \Illuminate\Support\Collection
            {
                return new \Illuminate\Database\Eloquent\Collection;
            }
        };
        $card = Livewire::test($cardClass::class, ['requestId' => 50, 'canExport' => true])->call('choose', $dear->id);

        $this->assertSame(3, substr_count($card->html(), 'class="pa-fold"'), 'свёрнуты все, не только выгруженные');
        $card->assertSee('Развернуть все');
        $sum = $card->instance()->cardItems->mapWithKeys(fn ($it) => [$it['sku'] => $card->instance()->cardSummary($it, $card->instance()->stateOf($it)['chosen'])]);
        $this->assertSame([false, 7.5, 'аналог', true], [$sum['M10001']['chosen'], $sum['M10001']['price']['price'], $sum['M10001']['price']['kind'], $sum['M10001']['photos']]);
        $this->assertSame([false, 9.0, null, false], [$sum['M10002']['chosen'], $sum['M10002']['price']['price'], $sum['M10002']['price']['kind'], $sum['M10002']['photos']]);
        $this->assertSame([null, 5.0, 'копия', null], [$sum['M10001']['cheaper'], $sum['M10002']['cheaper']['price'], $sum['M10002']['cheaper']['kind'], $sum['M10003']['cheaper']]);
        $card->assertSee('Оригинал от')->assertSee('Дешевле всего')->assertSee('Закупаем');
        $this->assertSame([true, 4.0, 'YuanQi'], [$sum['M10003']['chosen'], $sum['M10003']['price']['price'], $sum['M10003']['price']['supplier']]);
        $this->assertTrue($cheap->isUsable());

        // Предложения старше периода раздела (7 дней): выбор и уточнение в карточке видны так же (M04177, 25.12.2026).
        $this->assertSame(3, substr_count($card->html(), ' can-fold"'), 'свёрнутая — белая, раскрытая — с фоном');
        $old = QuotePartsOffer::query()->where('remote_id', 902)->sole();
        $old->forceFill(['remote_updated_at' => now()->subDays(40), 'created_at' => now()->subDays(40)])->save();
        app(PriceActualizationService::class)->choose($old, $this->by);
        $old->forceFill(['clarify_asked_at' => now()->subDay()])->save();
        $late = Livewire::test($cardClass::class, ['requestId' => 50, 'canExport' => true])->instance();
        $this->assertSame($old->id, $late->stateOf($late->cardItems->firstWhere('sku', 'M10002'))['chosen']);
        $this->assertArrayHasKey($old->id, $late->clarifications);

        // Ссылка на заявки с позицией — только в «Актуализации цен»: в карточке заявки она лишняя.
        $card->assertDontSee('position=M10001');
        DB::table('requests')->where('id', 50)->update(['status' => 'in_progress']);

        // В «Актуализации цен» позиции раскрыты, как прежде.
        $this->screen()->assertDontSee('Показать предложения')
            ->assertSee(route('requests.index', ['position' => 'M10001', 'scope' => 'all']))->assertSee('Заявки в работе · 1');
    }

    public function test_the_dialog_enters_a_price_and_moves_an_offer(): void
    {
        $this->screen();
        $dialog = Livewire::test(OfferDialog::class)->dispatch('qp-price-enter', sku: 'M10003')->assertSee('M10003')->assertSee('Внести цену поставщика')
            ->set('price', '0')->call('save')->assertHasErrors(['price', 'supplierKey']);
        $this->assertSame('enter', $dialog->get('mode'), 'с ошибками окно не закрывается');

        // Поиск каталога — ILIKE PostgreSQL, в SQLite его нет.
        $this->mock(\App\Services\Catalog\CatalogSearchService::class)->shouldReceive('search')->andReturn(CatalogItem::query()->get());
        $offer = $this->sync($this->remote());
        Livewire::test(OfferDialog::class)->dispatch('qp-offer-move', offerId: $offer->id)->assertSet('positionSearch', 'KC-0229')->assertSee('Перенести предложение')
            ->call('pickPosition', 'M10002')->call('save')->assertHasNoErrors()->assertDispatched('qp-offers-changed')->assertSet('mode', null);
        $this->assertSame('M10002', $offer->fresh()->sku);
    }
}
