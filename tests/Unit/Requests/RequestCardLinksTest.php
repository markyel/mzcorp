<?php

namespace Tests\Unit\Requests;

use App\Enums\RequestStatus;
use App\Models\Request;
use App\Services\Request\RequestCardLinks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Строка связанных заявок в шапке: пустых групп нет, каждая связь названа своим словом. */
class RequestCardLinksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        Schema::create('requests', function (Blueprint $t) {
            $t->id();
            foreach (['internal_code', 'status', 'subject', 'client_name', 'client_email', 'inheritance_role'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['merged_into_id', 'inheritance_parent_id'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            $t->timestamp('merged_at')->nullable();
            $t->timestamps();
        });
    }

    private function req(int $id, array $x = []): Request
    {
        return Request::withoutEvents(fn () => tap((new Request)->forceFill($x + ['id' => $id, 'internal_code' => 'M-'.$id, 'status' => RequestStatus::InProgress]))->save());
    }

    private function line(Request $r, array $sticky = [], array $connections = [], array $twins = []): array
    {
        return collect((new RequestCardLinks)->groups($r, $sticky, collect($connections), $twins + ['of' => null, 'ground' => null, 'similarity' => null, 'twins' => collect()]))
            ->mapWithKeys(fn ($g) => [$g['label'] => array_map(fn ($l) => $l['request']->internal_code, $g['links'])])->all();
    }

    public function test_a_request_without_relatives_has_no_line(): void
    {
        $this->assertSame([], $this->line($this->req(1)));
    }

    public function test_each_relation_is_named(): void
    {
        $main = $this->req(1);
        $this->req(2, ['merged_into_id' => 1, 'merged_at' => now()]);
        $child = $this->req(3, ['inheritance_role' => 'child', 'inheritance_parent_id' => 1]);
        $twin = $this->req(4);
        $link = ['request' => $twin, 'forward' => true, 'reverse' => false];

        $this->assertSame(['Sticky: тот же клиент' => ['M-4'], 'Повторы' => ['M-4'], 'Объединены с этой' => ['M-2']],
            $this->line($main, ['kind' => 'client'], [$link], ['twins' => collect([$twin])]));
        $this->assertSame(['Объединена с' => ['M-1']], $this->line(Request::find(2)));
        $this->assertSame(['Продолжение архивной' => ['M-1']], $this->line($child));
        $main->forceFill(['inheritance_role' => 'parent']);
        $this->assertSame(['Продолжена в' => ['M-3'], 'Объединены с этой' => ['M-2']], $this->line($main));
        $this->assertSame(['Близнец' => ['M-1']], $this->line($twin, [], [], ['of' => $main]));

        $g = (new RequestCardLinks)->groups($twin, [], collect(), ['of' => $main, 'ground' => \App\Enums\TwinGround::Similar, 'similarity' => 73, 'twins' => collect()]);
        $this->assertSame('похожие названия (эксперимент), 73%', $g[0]['note'], 'основание видно без наведения');
    }

    public function test_a_letter_to_the_manager_is_told_beside_the_name(): void
    {
        $links = new RequestCardLinks;
        $this->assertSame('письмо пришло в личный ящик менеджера', $links->managerHint(['kind' => 'direct_mailbox']));
        $this->assertNull($links->managerHint(['kind' => 'client']));
        $this->assertSame('тот же товар', $links->managerHint(['kind' => 'catalog', 'legacy' => true]));
        $other = ['request' => $this->req(5), 'forward' => false, 'reverse' => true];
        $this->assertSame(['Sticky: у того же менеджера' => ['M-5']], $this->line($this->req(6), ['kind' => 'direct_mailbox'], [$other]));
    }
}
