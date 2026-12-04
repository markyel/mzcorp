<?php

namespace Tests\Unit\Services\AI;

use App\Services\AI\OpenAIChatService;
use App\Services\AI\OpenAIFallbackGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Основной канал OpenAI недоступен — тот же запрос через резервный шлюз; ошибка запроса — нет. */
class OpenAIFallbackGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openai.api_key' => 'primary', 'services.openai.base_url' => 'https://primary.test', 'services.openai.proxy_key' => '',
            'services.openai.fallback.api_key' => 'reserve', 'services.openai.fallback.base_url' => 'https://reserve.test',
            'services.openai.fallback.model_prefix' => 'openai/', 'services.openai.fallback.models' => '{"gpt-4.1":"openai/gpt-4.1-2025"}',
            'services.openai.beget.api_key' => '', 'services.openai.polza.api_key' => '',
        ]);
    }

    /** Первый резерв — шлюз Beget (04.12.2026). */
    private function withBeget(): void
    {
        config([
            'services.openai.beget.api_key' => 'beget', 'services.openai.beget.base_url' => 'https://beget.test',
            'services.openai.beget.default_model' => 'beget-fast', 'services.openai.beget.model_prefix' => '', 'services.openai.beget.models' => '{}',
        ]);
    }

    public function test_beget_is_the_first_reserve_and_reg_cloud_stays_unused(): void
    {
        $this->withBeget();
        Http::fake([
            'primary.test/*' => Http::response(['error' => ['code' => 'insufficient_quota']], 429),
            'beget.test/*' => Http::response(['choices' => [['message' => ['content' => 'Beget']]], 'usage' => []]),
            'reserve.test/*' => Http::response(['choices' => [['message' => ['content' => 'Reg.cloud']]], 'usage' => []]),
        ]);

        $this->assertSame('Beget', app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'hi']], 'gpt-4o-mini')['content']);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://beget.test/v1/chat/completions')
            && $r->hasHeader('Authorization', 'Bearer beget') && $r['model'] === 'beget-fast');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'reserve.test'));
    }

    public function test_polza_goes_before_beget_and_its_model_names_are_its_own(): void
    {
        // 04.12.2026: polza.ai — первый резерв (у Beget пока нет ключа); адрес без /v1 — путь дописывает шлюз.
        $this->withBeget();
        config(['services.openai.polza.api_key' => 'polza', 'services.openai.polza.base_url' => 'https://polza.test/api', 'services.openai.polza.reasoning_off' => true,
            'services.openai.polza.default_model' => 'qwen/qwen3.6-27b', 'services.openai.polza.model_prefix' => '', 'services.openai.polza.models' => '{}']);
        Http::fake([
            'primary.test/*' => Http::response(['error' => ['code' => 'insufficient_quota']], 429),
            'polza.test/*' => Http::response(['choices' => [['message' => ['content' => 'Polza']]], 'usage' => []]),
            'beget.test/*' => Http::response(['choices' => [['message' => ['content' => 'Beget']]], 'usage' => []]),
        ]);

        $this->assertSame('Polza', app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'hi']], 'gpt-4o-mini')['content']);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://polza.test/api/v1/chat/completions' && $r['model'] === 'qwen/qwen3.6-27b'
            && $r->hasHeader('Authorization', 'Bearer polza') && $r['reasoning'] === ['enabled' => false]);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'beget.test'));
    }

    public function test_beget_down_or_over_its_limit_goes_on_to_reg_cloud(): void
    {
        $this->withBeget();
        Http::fake([
            'primary.test/*' => Http::response(['error' => ['code' => 'insufficient_quota']], 429),
            'beget.test/*' => Http::response(['error' => 'busy'], 503),
            'reserve.test/*' => Http::response(['choices' => [['message' => ['content' => 'Reg.cloud']]], 'usage' => []]),
        ]);

        $this->assertSame('Reg.cloud', app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'hi']], 'gpt-4o-mini')['content']);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://reserve.test/v1/chat/completions') && $r['model'] === 'openai/gpt-4o-mini');
    }

    public function test_embeddings_go_only_to_a_reserve_with_the_same_embedding_model(): void
    {
        $this->withBeget();
        config(['services.openai.fallback.embeddings' => false, 'services.openai.beget.embeddings' => false]);
        $this->assertFalse(app(OpenAIFallbackGateway::class)->enabled('/v1/embeddings'));
        $this->assertTrue(app(OpenAIFallbackGateway::class)->enabled());

        config(['services.openai.beget.embeddings' => true]);
        $this->assertSame(['services.openai.beget'], OpenAIFallbackGateway::gateways('/v1/embeddings'));
    }

    public function test_no_money_on_the_primary_goes_through_the_reserve(): void
    {
        Http::fake([
            'primary.test/*' => Http::response(['error' => ['code' => 'insufficient_quota']], 429),
            'reserve.test/*' => Http::response(['choices' => [['message' => ['content' => 'OK']]], 'usage' => []]),
        ]);

        $this->assertSame('OK', app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'hi']], 'gpt-4o-mini')['content']);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://reserve.test/v1/chat/completions')
            && $r->hasHeader('Authorization', 'Bearer reserve') && $r['model'] === 'openai/gpt-4o-mini' && $r['max_tokens'] === 4096);
    }

    public function test_a_bad_request_is_not_retried_in_the_reserve(): void
    {
        Http::fake(['primary.test/*' => Http::response(['error' => ['message' => 'bad']], 400), 'reserve.test/*' => Http::response([], 200)]);

        try {
            app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'hi']], 'gpt-4o-mini', ['max_tokens' => 5]);
            $this->fail('the 400 should come through');
        } catch (\RuntimeException) {
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'reserve.test'));
    }

    public function test_without_a_reserve_key_nothing_changes(): void
    {
        config(['services.openai.fallback.api_key' => '']);
        Http::fake(['primary.test/*' => Http::response(['error' => ['code' => 'insufficient_quota']], 429)]);

        $this->expectException(\RuntimeException::class);
        app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'hi']], 'gpt-4o-mini');
    }

    public function test_model_names(): void
    {
        $this->assertSame('openai/gpt-4.1-2025', OpenAIFallbackGateway::modelFor('gpt-4.1'));
        $this->assertSame('openai/gpt-4o', OpenAIFallbackGateway::modelFor('gpt-4o'));
        // Без префикса — модель по умолчанию: шлюз не знает наших старых названий.
        config(['services.openai.fallback.model_prefix' => '', 'services.openai.fallback.default_model' => 'gpt-6.1-sol']);
        $this->assertSame('gpt-6.1-sol', OpenAIFallbackGateway::modelFor('gpt-4o'));
        $this->assertSame('openai/gpt-4.1-2025', OpenAIFallbackGateway::modelFor('gpt-4.1'));
    }
}
