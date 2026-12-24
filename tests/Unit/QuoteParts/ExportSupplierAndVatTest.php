<?php

namespace Tests\Unit\QuoteParts;

use App\Livewire\QuoteParts\ExportSuppliers;
use App\Livewire\QuoteParts\PriceOffers;
use App\Models\CatalogItem;
use App\Models\CatalogItemSupplierChoice;
use App\Models\PriceExport;
use App\Models\PricePosition;
use App\Models\QuotePartsOffer;
use App\Models\SupplierOrganization;
use App\Models\User;
use App\Services\Procurement\PriceExportService;
use App\Services\QuoteParts\AgentSupplierService;
use App\Services\QuoteParts\PriceActualizationService;
use App\Services\QuoteParts\QuotePartsPriceService;
use App\Services\QuoteParts\SupplierVatService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 24.12.2026, заказчик: цена агента (UniSystem → Sicor Italy) уходит в 1С под конкретным поставщиком, которого человек
 * подтвердил перед выгрузкой; к ценам российского поставщика без НДС при выгрузке прибавляется НДС, если он работает с
 * НДС. База — SQLite в памяти.
 */
class ExportSupplierAndVatTest extends TestCase
{
    private User $by;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.agent_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'agent_test',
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
        DB::table('users')->insert(['id' => 11, 'name' => 'Снабженец', 'email' => 's@example.test']);
        $this->by = User::query()->findOrFail(11);
        foreach ([[1, 'M10001', 'Манжета'], [2, 'M10002', 'Ролик'], [3, 'M10003', 'Плата']] as [$id, $sku, $name]) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => $sku, 'name' => $name, 'is_price_actual' => 0, 'is_active' => 1]);
        }
        foreach ([[6, 'UniSystem', 'mz:6', null], [7, 'SICOR S.p.A', '00-000725', '00-000725'], [8, 'DONATI SRL (Italy) через UniSystem', '00-002349', '00-002349'],
            [9, 'ООО «Пример»', '00-008622', '00-008622'], [10, 'ELZA LIFT SrL', '00-010782', '00-010782']] as [$id, $name, $key, $code]) {
            DB::table('supplier_organizations')->insert(['id' => $id, 'name' => $name, 'qp_key' => $key, 'onec_code' => $code, 'onec_name' => $code ? $name : null, 'vat_on_export' => 0]);
        }
        DB::table('suppliers')->insert(['id' => 60, 'email' => 'agent@example.test', 'name' => 'UniSystem', 'supplier_organization_id' => 6, 'quoteparts_agent' => 1]);
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['procurement.price_export.disk' => 'local', 'services.tax.vat_percent' => 22]);
        $user = \Mockery::mock($this->by)->makePartial();
        $user->shouldReceive('hasAnyRole')->andReturn(true);
        $user->shouldReceive('hasRole')->andReturn(false);
        $this->actingAs($user);
    }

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
    /** Предложение приходит из QuoteParts. */
    private function sync(array $o = []): QuotePartsOffer
    {
        $o = array_replace_recursive(['id' => 900, 'item_code' => 'M10001', 'supplier' => 'mz:6', 'kind' => 'original', 'currency' => 'EUR', 'origin_supplier' => 'Sicor Italy',
            'tiers' => [['min_qty' => 1, 'price' => 1130]], 'source_type' => 'email', 'status' => 'active', 'superseded' => false, 'note' => '+ packaging €40; цена без НДС',
            'updated_at' => now()->subHour()->toIso8601String()], $o);
        $service = app(QuotePartsPriceService::class);
        (new \ReflectionMethod($service, 'storeOffer'))->invoke($service, $o, QuotePartsPriceService::offerTexts($o), [],
            CatalogItem::query()->pluck('id', 'sku'), collect(['mz:6' => 'UniSystem', '00-000725' => 'SICOR S.p.A', '00-008622' => 'ООО «Пример»']), collect(), collect());

        return QuotePartsOffer::query()->with('catalogItem')->where('remote_id', $o['id'])->sole();
    }

    /** Выбрать «Закупаем здесь» и положить позицию в свою выгрузку. */
    private function toExport(QuotePartsOffer $o): void
    {
        app(PriceActualizationService::class)->choose($o, $this->by);
        PricePosition::query()->updateOrCreate(['sku' => $o->sku], ['catalog_item_id' => $o->catalog_item_id, 'in_export_at' => now(), 'in_export_by_user_id' => 11]);
    }

    public function test_the_export_asks_for_the_supplier_behind_an_agent_and_exports_under_it(): void
    {
        $o = $this->sync();
        $this->toExport($o);

        $page = Livewire::test(PriceOffers::class)->assertSee('указать поставщика')->call('exportList', true, true)
            ->assertDispatched('qp-export-suppliers', offerIds: [$o->id], finish: true);
        $this->assertSame(0, PriceExport::query()->count(), 'сначала вопрос, файла ещё нет');

        $dialog = Livewire::test(ExportSuppliers::class)->dispatch('qp-export-suppliers', offerIds: [$o->id], finish: true)
            ->assertSee('Sicor Italy')->assertSee('00-000725')->assertSee('Оставить агента — UniSystem')->assertSee('M10001');
        $this->assertSame(['00-000725'], array_values($dialog->get('picked')), 'найденный в справочнике отмечен');
        $dialog->call('save')->assertDispatched('qp-export-go', finish: true)->assertSet('groups', []);

        $page->call('exportList', true);
        $row = $this->sheet((string) PriceExport::query()->sole()->file_path)[0];
        $this->assertSame(['M10001', '00-000725', 1130.0], [$row[0], $row[1], (float) $row[2]]);
        $this->assertSame(1, (int) $row[5], 'отметка «Выбор» — у выбранной цены агента');
        $this->assertStringContainsString('через агента UniSystem; поставщик Sicor Italy', (string) $row[6]);
        $this->assertSame('SICOR S.p.A (через UniSystem)', PricePosition::query()->where('sku', 'M10001')->sole()->closed_offer['supplier']);
        $offers = QuotePartsOffer::query()->with('catalogItem')->get();
        $this->assertSame('SICOR Italy (заказ через UniSystem)', $offers[0]->exportSupplierLabel('SICOR Italy (заказ через UniSystem)'), 'агент уже в названии 1С');
        $choices = app(\App\Services\Procurement\SupplierChoiceService::class)->forKeys([1]);
        $this->assertSame('SICOR S.p.A (через UniSystem)', PriceExportService::companionRows($offers, $choices, ['00-000725' => 'SICOR S.p.A'])[0]['supplier']);
    }

    public function test_a_confirmed_supplier_is_not_asked_again_and_is_offered_for_the_same_name(): void
    {
        $agents = app(AgentSupplierService::class);
        $first = $this->sync();
        $agents->assign(collect([$first]), '00-010782', $this->by);
        $first->refresh();
        $this->assertSame([], $agents->pending(collect([$first])));
        $this->assertSame('ELZA LIFT SrL', $first->export_supplier_name);

        // Тот же поставщик в другой позиции, написан иначе, — спросим, но отмечен уже подтверждённый.
        $second = $this->sync(['id' => 901, 'item_code' => 'M10002', 'origin_supplier' => 'SICOR ITALY']);
        $this->assertSame([$second->id], $agents->pending(collect([$first, $second])));
        $this->assertSame('00-010782', $agents->groups(collect([$second]))[0]['picked']);

        // Повторная синхронизация указанного не стирает.
        $this->assertSame('00-010782', $this->sync()->export_supplier_key);
    }

    public function test_the_agent_itself_may_stay_and_an_unknown_name_must_be_answered(): void
    {
        $unknown = $this->sync(['origin_supplier' => 'Bunse-Aufzüge GmbH']);
        $unnamed = $this->sync(['id' => 901, 'item_code' => 'M10002', 'origin_supplier' => null]);
        $dialog = Livewire::test(ExportSuppliers::class)->dispatch('qp-export-suppliers', offerIds: [$unknown->id, $unnamed->id], finish: false)->assertSee('поставщика агент не назвал');
        $this->assertCount(2, $dialog->get('groups'));
        $this->assertSame([], $dialog->get('picked'));
        $dialog->call('save')->assertHasErrors()->assertNotDispatched('qp-export-go');
        foreach ($dialog->get('groups') as $g) {
            $dialog->call('pick', $g['id'], 'mz:6');
        }
        // Ключ не из предложенных и не найденный поиском не принимается.
        $dialog->call('pick', $dialog->get('groups')[0]['id'], '00-008622');
        $this->assertSame(['mz:6', 'mz:6'], array_values($dialog->get('picked')));
        $dialog->call('save')->assertDispatched('qp-export-go', finish: false);

        $unknown->refresh();
        $this->assertFalse($unknown->hasConcreteSupplier());
        $this->assertSame([], app(AgentSupplierService::class)->pending(QuotePartsOffer::query()->get()));
        $this->assertStringNotContainsString('через агента', (string) PriceExportService::offerComment($unknown));
        $this->assertStringContainsString('поставщик Bunse-Aufzüge GmbH', (string) PriceExportService::offerComment($unknown));
    }

    public function test_two_suppliers_of_one_agent_and_a_direct_price_are_separate_rows(): void
    {
        $sicor = $this->sync();
        $donati = $this->sync(['id' => 901, 'origin_supplier' => 'Donati', 'tiers' => [['min_qty' => 1, 'price' => 990]]]);
        $this->sync(['id' => 902, 'supplier' => '00-000725', 'origin_supplier' => null, 'tiers' => [['min_qty' => 1, 'price' => 1200]]]);
        $agents = app(AgentSupplierService::class);
        $agents->assign(collect([$sicor]), '00-000725', $this->by);
        $agents->assign(collect([$donati]), '00-002349', $this->by);
        $this->toExport($sicor);

        app(PriceActualizationService::class)->export(PricePosition::query()->get(), false, $this->by);
        $rows = collect($this->sheet((string) PriceExport::query()->sole()->file_path))->filter(fn ($r) => $r[0] === 'M10001')
            ->map(fn ($r) => $r[1].' '.(int) $r[2].($r[5] ? ' выбор' : ''))->sort()->values()->all();
        $this->assertSame(['00-000725 1130 выбор', '00-000725 1200', '00-002349 990'], $rows);
    }

    public function test_a_supplier_that_is_not_an_agent_is_never_asked(): void
    {
        $o = $this->sync(['supplier' => '00-008622', 'origin_supplier' => null, 'currency' => 'RUB', 'tiers' => [['min_qty' => 1, 'price' => 720]]]);
        $this->toExport($o);
        Livewire::test(PriceOffers::class)->assertDontSee('указать поставщика')->call('exportList', false, true)->assertNotDispatched('qp-export-suppliers');
        $this->assertSame(1, PriceExport::query()->count());
    }

    public function test_vat_is_added_to_every_net_price_of_the_supplier_and_only_to_them(): void
    {
        $ru = ['supplier' => '00-008622', 'origin_supplier' => null, 'currency' => 'RUB'];
        $net = $this->sync($ru + ['id' => 900, 'tiers' => [['min_qty' => 1, 'price' => 720], ['min_qty' => 100, 'price' => 700]], 'note' => 'под заказ; цена без НДС']);
        $gross = $this->sync($ru + ['id' => 901, 'item_code' => 'M10002', 'tiers' => [['min_qty' => 1, 'price' => 500]], 'note' => 'цена с НДС 22%']);
        $silent = $this->sync($ru + ['id' => 902, 'item_code' => 'M10003', 'tiers' => [['min_qty' => 1, 'price' => 300]], 'note' => null]);
        $this->toExport($net);
        PricePosition::query()->where('sku', 'M10001')->update(['exported_at' => now()]);

        $page = Livewire::test(PriceOffers::class)->assertSee('+ НДС 22%')->call('setVatOnExport', $net->id, true)->assertDispatched('toast')->assertSee('878,40')->assertSee('без НДС: 720,00');
        $this->assertSame([878.4, 500.0, 300.0], [$net->refresh()->exportPrice(), $gross->refresh()->exportPrice(), $silent->refresh()->exportPrice()]);
        $this->assertSame(878.4, (float) CatalogItemSupplierChoice::query()->sole()->price, 'цена выбранного — новая');
        $this->assertNull(PricePosition::query()->where('sku', 'M10001')->value('exported_at'), 'в 1С ушла прежняя цена — снова ждёт выгрузки');

        $page->call('exportList', false, true);
        $row = $this->sheet((string) PriceExport::query()->sole()->file_path)[0];
        $this->assertSame(878.4, (float) $row[2]);
        $this->assertStringStartsWith('цена с НДС 22% (поставщик назвал 720 RUB без НДС)', (string) $row[6]);
        $this->assertStringContainsString('от 100 — 854', (string) $row[6]);
        $this->assertStringContainsString('под заказ', (string) $row[6]);
        $this->assertStringNotContainsString('цена без НДС', (string) $row[6]);

        // Следующая цена этого поставщика — сразу с НДС; ставка, названная им самим, главнее.
        $this->app->forgetScopedInstances();
        $this->assertSame(122.0, $this->sync($ru + ['id' => 903, 'tiers' => [['min_qty' => 1, 'price' => 100]], 'note' => 'цена без НДС'])->exportPrice());
        $this->assertSame(105.0, $this->sync($ru + ['id' => 904, 'tiers' => [['min_qty' => 1, 'price' => 100]], 'note' => 'цена без НДС, НДС 5%'])->exportPrice());

        $page->call('setVatOnExport', $net->id, false);
        $this->assertSame(720.0, $net->refresh()->exportPrice());
        $this->assertFalse((bool) SupplierOrganization::query()->findOrFail(9)->vat_on_export);
    }

    public function test_vat_never_touches_a_foreign_or_a_hand_set_price(): void
    {
        $eur = $this->sync();
        app(SupplierVatService::class)->set('mz:6', true, $this->by);
        $this->assertSame(1130.0, $eur->refresh()->exportPrice(), 'цена в евро — без НДС, как и была');

        $rub = $this->sync(['id' => 901, 'supplier' => '00-008622', 'origin_supplier' => null, 'currency' => 'RUB', 'tiers' => [['min_qty' => 1, 'price' => 720]]]);
        app(PriceActualizationService::class)->setManualPrice($rub, 800.0, $this->by);
        app(SupplierVatService::class)->set('00-008622', true, $this->by);
        $this->assertSame(800.0, $rub->refresh()->exportPrice());
        $this->assertNull($rub->vatNote());
    }
}
