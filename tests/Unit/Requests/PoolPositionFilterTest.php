<?php

namespace Tests\Unit\Requests;

use App\Livewire\Requests\Pool;
use App\Models\Request;
use App\Models\User;
use App\Services\Requests\PositionOpenRequests;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 25.12.2026: из «Актуализации цен» у позиции открывается список заявок в работе с ней — пул с отбором ?position=…
 * Число у ссылки совпадает со списком, сохранённые фильтры пользователя отбор не трогает. База — SQLite в памяти.
 */
class PoolPositionFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.pool_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'pool_test',
            'cache.default' => 'array', 'queue.default' => 'null', 'session.driver' => 'array']);
        $cols = [
            'users' => ['name', 'email', 'password', 'archived_at', 'avatar_neutral_path', 'avatar_won_path', 'avatar_lost_path'],
            'catalog_items' => ['sku', 'name', 'is_active', 'is_price_actual'],
            'request_items' => ['request_id', 'catalog_item_id', 'quoteparts_code', 'parsed_name', 'parsed_brand', 'position', 'match_path', 'is_active'],
            'requests' => ['status', 'internal_code', 'client_name', 'client_email', 'subject', 'assigned_user_id', 'email_message_id', 'attention_level', 'attention_reason',
                'attention_required_at', 'last_activity_at', 'last_activity_type', 'closed_lost_reason', 'onec_number', 'closed_at', 'closed_by_user_id', 'is_manual'],
            'request_delegations' => ['request_id', 'original_user_id', 'acting_user_id', 'started_at', 'ended_at'],
            'request_assignments' => ['request_id', 'user_id', 'assigned_at'],
            'request_state_changes' => ['request_id', 'from_status', 'to_status', 'comment'],
            'email_messages' => ['from_email', 'from_name', 'mailbox_id', 'related_request_id', 'direction', 'sent_at'],
            'email_attachments' => ['email_message_id', 'filename'],
            'mailboxes' => ['email', 'type', 'owner_user_id'],
            'invoices' => ['request_id', 'status', 'paid_at', 'partially_paid_at'],
            'reseller_emails' => ['email'],
            'roles' => ['name', 'guard_name'], 'app_settings' => ['key', 'value', 'type'],
        ];
        foreach ($cols as $table => $list) {
            Schema::create($table, function (Blueprint $t) use ($list) {
                $t->id();
                foreach ($list as $c) {
                    str_ends_with($c, '_id') || in_array($c, ['position', 'is_active', 'attention_level'], true) ? $t->unsignedBigInteger($c)->nullable() : $t->text($c)->nullable();
                }
                $t->timestamps();
            });
        }
        Schema::create('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
        });
        DB::table('users')->insert([['id' => 11, 'name' => 'Снабженец', 'email' => 's@example.test'], ['id' => 12, 'name' => 'Менеджер', 'email' => 'm@example.test']]);
        DB::table('roles')->insert(array_map(fn ($r) => ['name' => $r->value, 'guard_name' => 'web'], \App\Enums\Role::cases()));
        DB::table('catalog_items')->insert([['id' => 1, 'sku' => 'M10001', 'name' => 'Ролик двери', 'is_active' => 1], ['id' => 2, 'sku' => 'M100011', 'name' => 'Плата', 'is_active' => 1]]);
        foreach ([[1, 'in_progress', 12], [2, 'quoted', 13], [3, 'closed_lost', 12], [4, 'paused', 12], [5, 'in_progress', 12], [6, 'in_progress', 12], [7, 'assigned', 13]] as [$id, $status, $by]) {
            DB::table('requests')->insert(['id' => $id, 'internal_code' => 'MZ-000'.$id, 'subject' => 'Запрос '.$id, 'status' => $status, 'assigned_user_id' => $by, 'created_at' => now(), 'updated_at' => now()]);
        }
        // 1 — позиция дважды; 5 — позиция удалена; 6 — другая карточка с похожим артикулом; 7 — новая позиция T-….
        foreach ([[1, 1, null, 1], [1, 1, null, 1], [2, 1, 'T-AAAAAA', 1], [3, 1, null, 1], [4, 1, null, 1], [5, 1, null, 0], [6, 2, null, 1], [7, null, 'T-AAAAAA', 1]] as $i => [$rid, $cid, $code, $active]) {
            DB::table('request_items')->insert(['request_id' => $rid, 'catalog_item_id' => $cid, 'quoteparts_code' => $code, 'parsed_name' => 'Ролик', 'is_active' => $active, 'position' => $i]);
        }
    }

    private function as(int $id, bool $team): User
    {
        $user = \Mockery::mock(User::query()->findOrFail($id))->makePartial();
        $user->shouldReceive('hasAnyRole')->andReturn($team);
        $user->shouldReceive('hasRole')->andReturn(false);
        $this->actingAs($user);

        return $user;
    }

    public function test_the_count_at_the_link_is_what_the_list_shows(): void
    {
        $items = [['sku' => 'M10001', 'cid' => 1], ['sku' => 'T-AAAAAA', 'cid' => null], ['sku' => 'M99999', 'cid' => 9], ['sku' => null, 'cid' => null]];

        $team = $this->as(11, true);
        $this->assertEquals(['M10001' => 2, 'T-AAAAAA' => 2], app(PositionOpenRequests::class)->counts($items, $team));
        $page = Livewire::withQueryParams(['position' => 'm10001', 'scope' => 'all'])->test(Pool::class);
        $page->assertSee('MZ-0001')->assertSee('MZ-0002')->assertDontSee('MZ-0003')->assertDontSee('MZ-0004')->assertDontSee('MZ-0005')->assertDontSee('MZ-0006')
            ->assertSee('с позицией')->assertSee('Ролик двери')->assertViewHas('total', 2);
        Livewire::withQueryParams(['position' => 'T-AAAAAA', 'scope' => 'all'])->test(Pool::class)->assertViewHas('total', 2)->assertSee('MZ-0002')->assertSee('MZ-0007');

        // Менеджер — только свои, даже по ссылке scope=all.
        $manager = $this->as(12, false);
        $this->assertEquals(['M10001' => 1], app(PositionOpenRequests::class)->counts($items, $manager));
        Livewire::withQueryParams(['position' => 'M10001', 'scope' => 'all'])->test(Pool::class)->assertViewHas('total', 1)->assertSee('MZ-0001')->assertDontSee('MZ-0002');
    }

    public function test_the_position_filter_leaves_the_saved_filters_alone(): void
    {
        $this->as(11, true);
        $saved = ['scope' => 'all', 'status' => '', 'bucket' => 'closed', 'mgr' => null, 'sort' => 'created_asc'];
        session()->put('pool.filters', $saved);

        $page = Livewire::withQueryParams(['position' => 'M10001', 'scope' => 'all'])->test(Pool::class)->assertSet('bucket', 'active')->assertSet('sort', 'attention');
        $this->assertSame($saved, session('pool.filters'), 'обычный список пользователя не подменён');

        $page->call('clearPosition')->assertSet('position', '')->assertSet('bucket', 'closed')->assertSet('sort', 'created_asc')->assertSee('MZ-0003')->assertDontSee('MZ-0001');
    }

    public function test_the_scope_matches_the_article_exactly(): void
    {
        $this->assertSame([1, 2, 3, 4], Request::query()->withPosition('M10001')->orderBy('id')->pluck('id')->all());
    }
}
