<?php

namespace Tests\Unit\QuoteParts;

use App\Models\QuotePartsRfq;
use App\Services\QuoteParts\QuotePartsClient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Двойники запросов (10.11–03.12.2026): QuoteParts рассылал письма дольше 30 с, клиент повторял POST /rfqs — второй
 * запрос, второе письмо поставщикам, а MyLift знал только второй (MZ2026-03813: вопрос OTI по QP-THANZ5 не виден).
 */
class QuotePartsRfqDuplicatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.quoteparts.url' => 'https://qp.test', 'services.quoteparts.token' => 'qp-token',
            'database.connections.qp_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'qp_test',
        ]);
    }

    public function test_creating_a_request_is_never_repeated_by_the_client(): void
    {
        $posts = 0;
        Http::fake(['qp.test/api/v1/rfqs' => function () use (&$posts) {
            $posts++;
            throw new ConnectionException('Operation timed out after 30000 milliseconds');
        }]);

        try {
            app(QuotePartsClient::class)->createRfq(['items' => [], 'suppliers' => []]);
        } catch (\Throwable) {
        }

        $this->assertSame(1, $posts);
    }

    public function test_an_unknown_request_is_adopted_by_its_twin(): void
    {
        Schema::create('quoteparts_rfqs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('remote_id');
            $t->string('tag')->nullable();
            $t->unsignedBigInteger('request_id')->nullable();
            $t->unsignedBigInteger('created_by_user_id')->nullable();
            $t->string('reply_by')->nullable();
            $t->string('status')->nullable();
            $t->text('snapshot')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamp('ready_notified_at')->nullable();
            $t->timestamps();
        });
        Schema::create('requests', function (Blueprint $t) {
            $t->id();
            $t->string('internal_code');
        });
        QuotePartsRfq::query()->create(['remote_id' => 1456, 'tag' => '[QP-TQQWWM]', 'request_id' => 22459, 'created_by_user_id' => 3, 'status' => 'open',
            'snapshot' => ['id' => 1456, 'sent_at' => '2026-12-02T05:46:18+00:00']]);
        Http::fake(['qp.test/api/v1/rfqs/1455' => Http::response(['id' => 1455, 'tag' => '[QP-THANZ5]', 'status' => 'open', 'sent_at' => '2026-12-02T05:46:16+00:00'])]);

        $this->artisan('quoteparts:adopt-rfqs', ['ids' => [1455, 1456]])->expectsOutputToContain('К привязке')->assertSuccessful();
        $this->assertSame(1, QuotePartsRfq::query()->count());

        $this->artisan('quoteparts:adopt-rfqs', ['ids' => [1455], '--apply' => true])->assertSuccessful();
        $adopted = QuotePartsRfq::query()->where('remote_id', 1455)->sole();
        $this->assertSame([22459, 3, '[QP-THANZ5]'], [$adopted->request_id, $adopted->created_by_user_id, $adopted->tag]);
        $this->assertNotNull($adopted->ready_notified_at);
        $this->assertSame('2026-12-02 05:46:16', $adopted->created_at->utc()->format('Y-m-d H:i:s'));
    }
}
