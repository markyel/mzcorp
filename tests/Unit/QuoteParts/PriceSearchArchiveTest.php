<?php

namespace Tests\Unit\QuoteParts;

use App\Livewire\QuoteParts\PriceOffers;
use App\Models\PricePosition;
use App\Models\QuotePartsItemDecline;
use App\Models\QuotePartsOffer;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 24.12.2026, заказчик: при поиске по M-артикулу показывать и архивные позиции. M09562 не находилась: сбор завершён, а
 * цена ПромСнаба осталась под кодом T-GOJXDC. База — SQLite в памяти.
 */
class PriceSearchArchiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // ilike есть только в PostgreSQL.
        DB::extend('archive_test', fn () => new class(new \PDO('sqlite::memory:'), ':memory:', '', ['name' => 'archive_test']) extends SQLiteConnection
        {
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                return parent::select(str_replace(' ilike ', ' like ', $query), $bindings, $useReadPdo, $fetchUsing);
            }
        });
        config(['database.connections.archive_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'archive_test',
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
        if (! Schema::hasTable('quoteparts_item_declines')) {
            Schema::create('quoteparts_item_declines', function (Blueprint $t) {
                $t->id();
                foreach ((new QuotePartsItemDecline)->getFillable() as $c) {
                    $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        DB::table('users')->insert(['id' => 11, 'name' => 'Снабженец', 'email' => 's@example.test']);
        $this->actingAs(User::query()->findOrFail(11));
        foreach ([[1, 'M10001', 'Подшипник'], [2, 'M10002', 'Ролик']] as [$id, $sku, $name]) {
            DB::table('catalog_items')->insert(['id' => $id, 'sku' => $sku, 'name' => $name, 'is_price_actual' => 1, 'is_active' => 1]);
        }
    }

    private function offer(int $id, string $sku, ?int $cid, string $supplier, string $at, array $extra = []): void
    {
        (new QuotePartsOffer)->forceFill($extra + ['id' => $id, 'remote_id' => $id, 'sku' => $sku, 'catalog_item_id' => $cid, 'supplier_key' => 'k'.$id, 'supplier_name' => $supplier,
            'price' => 2800, 'currency' => 'RUB', 'kind' => 'original', 'status' => 'active', 'superseded' => 0, 'remote_updated_at' => $at, 'created_at' => $at])->save();
    }

    /** @return list<array{string, list<string>, list<string>}> позиция, поставщики с ценой, отказавшие */
    private function archive(string $q, string $author = 'all'): array
    {
        $c = app(PriceOffers::class);
        $c->author = $author;
        $c->q = $q;

        return $c->closedItems->map(fn ($it) => [$it['sku'], $it['offers']->pluck('supplier')->all(), $it['declines']->pluck('supplier')->all()])->all();
    }

    public function test_a_closed_position_is_found_though_its_price_is_under_the_draft_code(): void
    {
        $this->offer(1, 'T-AAAAAA', 1, 'ПромСнаб', now()->subDays(8)->toDateTimeString());
        PricePosition::query()->create(['sku' => 'M10001', 'catalog_item_id' => 1, 'closed_at' => now()->subHour()]);

        $this->assertSame([['M10001', ['ПромСнаб'], []]], $this->archive('M10001'));
        $this->assertSame([['M10001', ['ПромСнаб'], []]], $this->archive(' м10001 '), 'русская «м»');
        $this->assertSame([], $this->archive('M10002'));
        $this->assertSame([], $this->archive(''));
    }

    public function test_expired_replaced_and_very_old_answers_are_in_the_archive(): void
    {
        $this->offer(1, 'M10001', 1, 'Давний', now()->subDays(200)->toDateTimeString());
        $this->offer(2, 'M10001', 1, 'Заменённый', now()->subDays(100)->toDateTimeString(), ['superseded' => 1]);
        QuotePartsItemDecline::query()->create(['remote_id' => 5, 'sku' => 'M10001', 'supplier_key' => 'k9', 'supplier_name' => 'Отказавший', 'declined_at' => now()->subDays(150)]);

        $got = $this->archive('M10001');
        $this->assertCount(1, $got, 'сбор не завершали, но в разделах её нет');
        $this->assertEqualsCanonicalizing(['Давний', 'Заменённый'], $got[0][1]);
        $this->assertSame(['Отказавший'], $got[0][2]);
    }

    public function test_a_closed_position_without_any_answer_is_found(): void
    {
        PricePosition::query()->create(['sku' => 'M10002', 'catalog_item_id' => 2, 'closed_at' => now()->subHour()]);
        $this->assertSame([['M10002', [], []]], $this->archive('M10002'));
    }

    public function test_a_position_in_work_is_not_an_archive(): void
    {
        $this->offer(1, 'M10001', 1, 'Свежий', now()->subDay()->toDateTimeString());
        $this->offer(2, 'T-BBBBBB', 2, 'Под T-кодом', now()->subDay()->toDateTimeString());
        $this->assertSame([], $this->archive('M10001'));
        $this->assertSame([], $this->archive('M10002'));

        $c = app(PriceOffers::class);
        $c->author = 'all';
        $c->q = 'M10002';
        $this->assertSame(['M10002'], $c->waitItems->pluck('sku')->all(), 'и в своём разделе находится по M-артикулу');
    }
}
