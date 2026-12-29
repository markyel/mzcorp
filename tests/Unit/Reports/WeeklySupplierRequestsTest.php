<?php

namespace Tests\Unit\Reports;

use App\Models\WeeklyReport;
use App\Services\QuoteParts\QuotePartsRfqService;
use App\Services\Reports\WeeklySupplierRequests;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 29.12.2026: «Запросов поставщикам — 1» при 105 спрошенных за неделю: отчёт считал только прямые
 * письма, а запросы идут через QuoteParts. База — SQLite в памяти.
 */
class WeeklySupplierRequestsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.weekly_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'weekly_test', 'cache.default' => 'array', 'queue.default' => 'null', 'session.driver' => 'array']);
        $tables = [
            'users' => ['name', 'email'],
            'requests' => ['internal_code', 'status', 'deleted_at'],
            'supplier_inquiries' => ['supplier_email', 'related_request_id', 'created_by_user_id'],
            'supplier_offers' => ['supplier_inquiry_id', 'outcome'],
            'quoteparts_rfqs' => ['remote_id', 'tag', 'request_id', 'created_by_user_id', 'reply_by', 'status', 'snapshot'],
            'quoteparts_offers' => ['rfq_remote_id', 'supplier_key', 'sku', 'kind', 'entered_by_user_id'],
            'weekly_reports' => ['user_id', 'period_start', 'period_end', 'data', 'emailed_at'],
        ];
        foreach ($tables as $name => $cols) {
            Schema::create($name, function (Blueprint $t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    str_ends_with($c, '_id') ? $t->unsignedBigInteger($c)->nullable() : $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        DB::table('users')->insert([['id' => 1, 'name' => 'Менеджер'], ['id' => 2, 'name' => 'Другой']]);
        DB::table('requests')->insert([['id' => 10, 'internal_code' => 'MZ-10', 'status' => 'in_progress'], ['id' => 11, 'internal_code' => 'MZ-11', 'status' => 'closed_lost']]);
        $this->mock(QuotePartsRfqService::class, fn ($m) => $m->shouldReceive('namesByKeys')->andReturn(collect(['org:1' => 'Завод'])));
    }

    /** @param list<array<string, mixed>> $suppliers */
    private function rfq(int $remote, int $user, ?int $request, array $suppliers, string $at = '2026-12-22 10:00:00', ?string $origin = null): void
    {
        DB::table('quoteparts_rfqs')->insert(['remote_id' => $remote, 'tag' => "[QP-$remote]", 'request_id' => $request, 'created_by_user_id' => $user,
            'status' => 'open', 'snapshot' => json_encode(['origin' => $origin, 'suppliers' => $suppliers]), 'created_at' => $at]);
    }

    private function counts(): array
    {
        return app(WeeklySupplierRequests::class)->counts(1, Carbon::parse('2026-12-21 00:00:00'), Carbon::parse('2026-12-27 23:59:59'));
    }

    private function week(): void
    {
        $s = fn (string $k, bool $sent = true) => ['external_id' => $k, 'sent' => $sent];
        $this->rfq(1, 1, 10, [$s('org:1'), $s('org:2')]);
        $this->rfq(2, 1, 10, [$s('org:3'), $s('org:4', false)]);           // org:4 — письмо не ушло
        $this->rfq(3, 1, null, [$s('org:1')]);                             // снабжение, без заявки
        $this->rfq(4, 1, 11, [$s('org:1')], origin: 'supplier_question');  // спросил поставщик, не мы
        $this->rfq(5, 2, 11, [$s('org:1')]);                               // чужой
        $this->rfq(6, 1, 11, [$s('org:1')], '2026-12-28 09:00:00');        // другая неделя
        DB::table('supplier_inquiries')->insert(['id' => 1, 'related_request_id' => 11, 'created_by_user_id' => 1, 'created_at' => '2026-12-23 10:00:00']);
        $offer = ['rfq_remote_id' => 1, 'supplier_key' => 'org:1', 'sku' => 'M1', 'kind' => 'original', 'entered_by_user_id' => null, 'created_at' => '2026-12-23 10:00:00'];
        DB::table('quoteparts_offers')->insert([
            $offer, $offer,                                                // уточнил цену — то же предложение
            ['kind' => 'copy'] + $offer,
            ['sku' => 'M2', 'entered_by_user_id' => 1] + $offer,           // внесли сами
            ['rfq_remote_id' => 5] + $offer,
        ]);
        DB::table('supplier_offers')->insert(['supplier_inquiry_id' => 1, 'outcome' => 'quoted', 'created_at' => '2026-12-24 10:00:00']);
    }

    public function test_counts_every_supplier_asked_directly_and_through_quoteparts(): void
    {
        $this->week();

        $this->assertSame(['rfqs' => 5, 'rfq_requests' => 2, 'offers' => 3], $this->counts());
    }

    public function test_stuck_quoteparts_suppliers_only_where_the_price_is_still_needed(): void
    {
        $silent = ['external_id' => 'org:1', 'sent' => true, 'reminders_sent' => 2, 'lines' => [['status' => 'pending']]];
        $asked = ['external_id' => 'org:2', 'sent' => true, 'last_reply_at' => '2026-12-23', 'lines' => [['status' => 'question']]];
        $this->rfq(1, 1, 10, [$silent, $asked]);
        $this->rfq(2, 1, 11, [$silent]);

        $stuck = app(WeeklySupplierRequests::class)->stuckQuoteParts(1);

        $this->assertSame(2, $stuck['count']);
        $this->assertSame([['MZ-10', 'org:2', true], ['MZ-10', 'Завод', false]], array_map(fn ($r) => [$r['code'], $r['name'], $r['ours']], $stuck['rows']));
    }

    public function test_recount_changes_only_supplier_numbers_of_saved_reports(): void
    {
        $this->week();
        $data = ['activity' => ['assigned' => 7, 'rfqs' => 1, 'offers' => 0, 'kp_count' => 3], 'stuck_rfq' => ['count' => 4, 'examples' => []]];
        $report = WeeklyReport::create(['user_id' => 1, 'period_start' => '2026-12-21', 'period_end' => '2026-12-27', 'data' => $data]);

        $this->artisan('reports:recount-suppliers', ['--from' => '2026-12-21', '--dry-run' => true])->assertSuccessful();
        $this->assertSame($data, $report->fresh()->data);

        $this->artisan('reports:recount-suppliers', ['--from' => '2026-12-21'])->assertSuccessful();
        $this->assertEquals(['activity' => ['assigned' => 7, 'rfqs' => 5, 'offers' => 3, 'kp_count' => 3, 'rfq_requests' => 2], 'stuck_rfq' => $data['stuck_rfq']], $report->fresh()->data);
    }

    public function test_view_renders_new_and_old_reports(): void
    {
        $data = ['manager' => ['name' => 'Менеджер'], 'period' => ['label' => '21–27 декабря', 'week' => 52],
            'activity' => ['assigned' => 1, 'emails_total' => 1, 'emails_system' => 1, 'rfqs' => 106, 'offers' => 119, 'kp_count' => 0, 'kp_sum' => 0, 'kp_system' => 0, 'inv_count' => 0, 'inv_sum' => 0, 'paid_sum' => 0],
            'result' => ['won' => 0, 'won_sum' => 0, 'paid_sum' => 0], 'lost' => ['total' => 0, 'real' => 0, 'noise' => 0, 'stages' => []],
            'attention' => ['overdue' => [], 'waiting' => []], 'warm' => ['price_ready' => [], 'awaiting_invoice' => []], 'stuck_rfq' => ['count' => 0, 'examples' => []]];
        $this->assertStringContainsString('Хвостов нет', view('reports.weekly', ['data' => $data])->render());

        $data['activity']['rfq_requests'] = 63;
        $data['stuck_rfq']['quoteparts'] = ['count' => 1, 'rows' => [['id' => 10, 'code' => 'MZ-10', 'name' => 'Завод', 'state' => 'задал вопрос — ответьте', 'ours' => true, 'url' => 'https://example.test/r']]];
        $html = view('reports.weekly', ['data' => $data])->render();
        $this->assertStringContainsString('по заявкам: 63 · 119 предложений получено', $html);
        $this->assertStringContainsString('задал вопрос — ответьте', $html);
        $this->assertStringNotContainsString('мои запросы', $html);
    }
}
