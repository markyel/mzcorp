<?php

namespace Tests\Unit\AI;

use App\Console\Commands\LlmCompareParsingCommand;
use App\Services\AI\OpenAIChatService;
use App\Services\AI\RouterAiGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** RouterAI основным каналом (16.11.2026): замена модели, переход на прямой OpenAI, сравнение разбора. */
class RouterAiGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.routerai.enabled' => true,
            'services.routerai.api_key' => 'test-key',
            'services.routerai.base_url' => 'https://router.test/api/v1',
            'services.routerai.models' => '{"gpt-4o":"qwen/qwen3.6-27b"}',
            'services.routerai.default_model' => 'google/gemini-3.1-flash-lite',
            'services.routerai.no_fallback' => false,
            'services.openai.api_key' => 'sk-test',
            'services.openai.proxy_key' => null,
            'services.openai.fallback.api_key' => null,
        ]);
    }

    public function test_model_is_mapped_or_default(): void
    {
        $this->assertSame('qwen/qwen3.6-27b', RouterAiGateway::modelFor('gpt-4o'));
        $this->assertSame('google/gemini-3.1-flash-lite', RouterAiGateway::modelFor('gpt-4o-mini'));
    }

    public function test_task_mapping_wins_and_unmapped_models_stay_openai(): void
    {
        config([
            'services.routerai.by_caller' => '{"RequestItemParsingService":"google/gemini-3.1-flash-lite"}',
            'services.routerai.models' => '{}',
            'services.routerai.default_model' => '',
        ]);

        $this->assertSame('google/gemini-3.1-flash-lite', RouterAiGateway::modelFor('gpt-4o', 'RequestItemParsingService'));
        $this->assertSame('openai/gpt-4o', RouterAiGateway::modelFor('gpt-4o', 'SupplierOfferParser'));
        $this->assertSame('openai/gpt-4o-mini', RouterAiGateway::modelFor('gpt-4o-mini', 'MailCategoryClassifier'));
    }

    public function test_media_posts_get_their_own_model_unless_overridden(): void
    {
        config(['services.routerai.caller_defaults' => ['MediaMaterialService' => 'openai/gpt-6.1-sol'], 'services.routerai.by_caller' => '{}']);
        $this->assertSame('openai/gpt-6.1-sol', RouterAiGateway::modelFor('gpt-4o', 'MediaMaterialService'));
        $this->assertSame('qwen/qwen3.6-27b', RouterAiGateway::modelFor('gpt-4o', 'MailCategoryClassifier'));

        config(['services.routerai.by_caller' => '{"MediaMaterialService":"anthropic/claude-sonnet-5.5"}']);
        $this->assertSame('anthropic/claude-sonnet-5.5', RouterAiGateway::modelFor('gpt-4o', 'MediaMaterialService'));
    }

    public function test_embeddings_go_through_router_with_the_same_openai_model(): void
    {
        config(['services.routerai.embeddings' => true]);
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake(['router.test/*' => Http::response(['data' => [
            ['index' => 1, 'embedding' => [0.3, 0.4]],
            ['index' => 0, 'embedding' => [0.1, 0.2]],
        ], 'usage' => []])]);

        $res = app(\App\Services\AI\OpenAIEmbeddingService::class)->embedBatch(['a', 'b'], 'text-embedding-3-small');

        $this->assertSame([[0.1, 0.2], [0.3, 0.4]], $res['embeddings']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/embeddings') && $r['model'] === 'openai/text-embedding-3-small');
        Http::assertSentCount(1);
    }

    public function test_embeddings_fall_back_to_openai_when_router_fails(): void
    {
        config(['services.routerai.embeddings' => true, 'services.openai.base_urls' => '', 'services.openai.base_url' => 'https://openai.test', 'services.openai.direct_proxies' => '']);
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([
            'router.test/*' => Http::response(['error' => ['message' => 'Недостаточно средств']], 402),
            'openai.test/*' => Http::response(['data' => [['index' => 0, 'embedding' => [0.5]]], 'usage' => []]),
        ]);

        $res = app(\App\Services\AI\OpenAIEmbeddingService::class)->embedBatch(['a'], 'text-embedding-3-small');

        $this->assertSame([[0.5]], $res['embeddings']);
    }

    public function test_explicit_router_model_is_used_and_never_reaches_openai(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([
            'router.test/*' => Http::response(['choices' => [['message' => ['content' => '']]]]),
            '*' => Http::response(['model' => 'gpt-4o', 'choices' => [['message' => ['content' => 'от OpenAI']]], 'usage' => []]),
        ]);

        app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o', ['routerai_model' => 'deepseek/deepseek-v4.1-flash']);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'router.test') && $r['model'] === 'deepseek/deepseek-v4.1-flash' && ! isset($r['routerai_model']));
        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'router.test') && $r['model'] === 'gpt-4o' && ! isset($r['routerai_model']));
    }

    public function test_disabled_without_key(): void
    {
        config(['services.routerai.api_key' => '']);
        $this->assertFalse(app(RouterAiGateway::class)->enabled());
    }

    public function test_answer_goes_through_router_with_mapped_model_and_raised_limit(): void
    {
        Http::fake(['router.test/*' => Http::response(['model' => 'qwen/qwen3.6-27b', 'choices' => [['message' => ['content' => 'ок']]], 'usage' => []])]);

        $answer = app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o', ['max_tokens' => 20]);

        $this->assertSame('ок', $answer['content']);
        Http::assertSent(fn ($r) => $r['model'] === 'qwen/qwen3.6-27b' && $r['max_tokens'] === 1500 && $r['reasoning'] === ['enabled' => false]);
    }

    public function test_gpt_models_get_no_reasoning_parameter(): void
    {
        config(['services.routerai.models' => '{"gpt-4o":"openai/gpt-4o"}']);
        Http::fake(['router.test/*' => Http::response(['choices' => [['message' => ['content' => 'ок']]], 'usage' => []])]);

        app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o');

        Http::assertSent(fn ($r) => $r['model'] === 'openai/gpt-4o' && ! isset($r['reasoning']));
    }

    public function test_router_error_or_empty_answer_falls_back_to_openai(): void
    {
        Http::fake([
            'router.test/*' => Http::response(['choices' => [['message' => ['content' => '']]]]),
            '*' => Http::response(['model' => 'gpt-4o', 'choices' => [['message' => ['content' => 'от OpenAI']]], 'usage' => []]),
        ]);

        $answer = app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o');

        $this->assertSame('от OpenAI', $answer['content']);
    }

    public function test_no_connection_trips_the_breaker_and_next_requests_skip_router(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $routerCalls = 0;
        Http::fake([
            'router.test/*' => function () use (&$routerCalls) {
                $routerCalls++;
                throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
            },
            '*' => Http::response(['model' => 'gpt-4o', 'choices' => [['message' => ['content' => 'от OpenAI']]], 'usage' => []]),
        ]);

        $chat = app(OpenAIChatService::class);
        $this->assertSame('от OpenAI', $chat->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o')['content']);
        $this->assertTrue(RouterAiGateway::isDown());

        $this->assertSame('от OpenAI', $chat->chat([['role' => 'user', 'content' => 'ещё?']], 'gpt-4o')['content']);
        $this->assertSame(1, $routerCalls); // второй запрос RouterAI уже не ждал
    }

    public function test_server_errors_trip_the_breaker_only_on_the_second_in_a_row(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([
            'router.test/*' => Http::response('Bad Gateway', 502),
            '*' => Http::response(['model' => 'gpt-4o', 'choices' => [['message' => ['content' => 'ок']]], 'usage' => []]),
        ]);

        RouterAiGateway::recordFailure(Http::get('https://router.test/x'), '502');
        $this->assertFalse(RouterAiGateway::isDown());
        RouterAiGateway::recordFailure(Http::get('https://router.test/x'), '502');
        $this->assertTrue(RouterAiGateway::isDown());
    }

    public function test_no_money_trips_the_breaker_at_once(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake(['router.test/*' => Http::response(['error' => ['message' => 'Недостаточно средств на балансе', 'code' => 402]], 402)]);

        RouterAiGateway::recordFailure(Http::get('https://router.test/x'), '402');

        $this->assertTrue(RouterAiGateway::isDown());
    }

    public function test_without_direct_routes_a_router_failure_goes_to_the_reserve_not_to_the_proxies(): void
    {
        // Решение заказчика 03.12.2026: всё через RouterAI; его отказ — резерв Reg.cloud, в прокси OpenAI не ходим.
        \Illuminate\Support\Facades\Cache::flush();
        config([
            'services.openai.direct' => false,
            'services.openai.base_url' => 'https://proxy.test', 'services.openai.base_urls' => 'https://proxy.test,https://ai3.test',
            'services.openai.fallback.api_key' => 'reserve', 'services.openai.fallback.base_url' => 'https://reserve.test',
            'services.openai.fallback.default_model' => 'deepseek-v4.1-flash',
        ]);
        Http::fake([
            'router.test/*' => Http::response(['error' => ['message' => 'Insufficient balance', 'code' => 402]], 402),
            'reserve.test/*' => Http::response(['model' => 'deepseek-v4.1-flash', 'choices' => [['message' => ['content' => 'из резерва']]], 'usage' => []]),
            '*' => Http::response(['choices' => [['message' => ['content' => 'от прокси']]]]),
        ]);

        $this->assertSame('из резерва', app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o')['content']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'proxy.test') || str_contains($r->url(), 'ai3.test'));
        $this->assertTrue(RouterAiGateway::isDown());

        $this->artisan('llm:probe-routes')->expectsOutputToContain('выключены')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'ai3.test'));
    }

    public function test_slow_answer_does_not_trip_the_breaker_but_no_answer_does(): void
    {
        // 15.12.2026: RouterAI начал отвечать, модель не успела за 120 с — это медленный запрос, а не упавший канал.
        \Illuminate\Support\Facades\Cache::flush();
        $slow = 'cURL error 28: Operation timed out after 120002 milliseconds with 1320 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://routerai.ru/api/v1/chat/completions';
        $this->assertTrue(RouterAiGateway::slowAnswer($slow));
        RouterAiGateway::recordFailure(null, $slow);
        RouterAiGateway::recordFailure(null, $slow);
        $this->assertFalse(RouterAiGateway::isDown());

        $this->assertFalse(RouterAiGateway::slowAnswer('cURL error 28: Operation timed out after 120000 milliseconds with 0 bytes received'));
        $this->assertFalse(RouterAiGateway::slowAnswer('cURL error 28: Resolving timed out after 5000 milliseconds'));
        $this->assertFalse(RouterAiGateway::slowAnswer('cURL error 28: Connection timed out after 10001 milliseconds'));
        RouterAiGateway::recordFailure(null, 'cURL error 28: Operation timed out after 120000 milliseconds with 0 bytes received');
        $this->assertTrue(RouterAiGateway::isDown());
    }

    public function test_request_errors_do_not_trip_the_breaker(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake(['router.test/*' => Http::response(['error' => 'unsupported parameter'], 400)]);

        RouterAiGateway::recordFailure(Http::get('https://router.test/x'), '400');
        RouterAiGateway::recordFailure(Http::get('https://router.test/x'), '400');

        $this->assertFalse(RouterAiGateway::isDown());
    }

    public function test_comparison_mode_does_not_fall_back(): void
    {
        config(['services.routerai.no_fallback' => true]);
        Http::fake(['router.test/*' => Http::response(['error' => 'нет модели'], 400)]);
        OpenAIChatService::$errors = [];

        try {
            app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o');
            $this->fail('ожидалась ошибка');
        } catch (\RuntimeException) {
        }

        $this->assertCount(1, OpenAIChatService::$errors);
        Http::assertSentCount(1);
    }

    public function test_items_are_matched_by_article_then_by_name(): void
    {
        $gold = [
            ['name' => 'Ролик дверной Otis 60 мм', 'article' => 'GAA-123', 'qty' => 4.0],
            ['name' => 'Кнопка вызова латунная', 'article' => null, 'qty' => 2.0],
            ['name' => 'Тросик ограничителя скорости', 'article' => null, 'qty' => 1.0],
        ];
        $items = [
            ['name' => 'Ролик', 'article' => 'gаа 123', 'qty' => 4], // «аа» — кириллица
            ['name' => 'кнопка вызова латунная', 'article' => null, 'qty' => 1],
            ['name' => 'Лишняя позиция', 'article' => null, 'qty' => 1],
        ];

        $m = LlmCompareParsingCommand::match($gold, $items);

        $this->assertSame(2, $m['matched']);
        $this->assertSame(1, $m['qty_ok']);
        $this->assertSame(1, $m['article_ok']);
        $this->assertSame(['Тросик ограничителя скорости'], $m['missed']);
        $this->assertSame(['Лишняя позиция'], $m['extra']);
    }

    public function test_quote_lines_check_price_of_the_matched_line(): void
    {
        $gold = [
            ['name' => 'Ролик направляющий ARO', 'article' => 'M07014', 'qty' => 11.0, 'price' => 9630.31],
            ['name' => 'Башмак кабины', 'article' => null, 'qty' => 2.0, 'price' => 1500.0],
        ];
        $items = [
            ['name' => 'Башмак кабины', 'article' => null, 'qty' => 2, 'price' => 1250.0],
            ['name' => 'Ролик ARO', 'article' => 'M07014', 'qty' => 11, 'price' => 9630.31],
        ];

        $m = \App\Console\Commands\LlmCompareTasksCommand::matchLines($gold, $items);

        $this->assertSame(2, $m['matched']);
        $this->assertSame(1, $m['price_ok']);
        $this->assertCount(1, $m['wrong']);
    }

    public function test_captured_answers_compare_values_not_text_or_order(): void
    {
        $gpt = ['assignments' => [
            ['image_index' => 0, 'slug' => 'nameplate', 'confidence' => 0.9, 'description' => 'шильдик платы крупно'],
            ['image_index' => 1, 'slug' => 'general_view', 'confidence' => 0.7, 'description' => 'общий вид'],
        ]];
        $candidate = ['assignments' => [
            ['image_index' => 1, 'slug' => 'general_view', 'confidence' => 0.5, 'description' => 'вид сбоку'],
            ['image_index' => 0, 'slug' => 'connector', 'confidence' => 0.8, 'description' => 'разъём'],
        ]];

        $a = \App\Console\Commands\LlmCompareCapturedCommand::facts($gpt);
        $b = \App\Console\Commands\LlmCompareCapturedCommand::facts($candidate);

        $this->assertSame(['.assignments[].image_index=0', '.assignments[].slug=nameplate', '.assignments[].image_index=1', '.assignments[].slug=general_view'], $a);
        $this->assertEqualsWithDelta(0.75, \App\Console\Commands\LlmCompareCapturedCommand::f1($a, $b), 0.001);
    }

    public function test_article_lists_match_regardless_of_order(): void
    {
        $gold = [['name' => 'Контакты для привода MRDS', 'article' => 'LF0940, F02215Z907', 'qty' => 3.0]];
        $items = [['name' => 'Контакты MRDS Otis', 'article' => 'F02215Z907, LF0940', 'qty' => 3]];

        $this->assertSame(1, LlmCompareParsingCommand::match($gold, $items)['article_ok']);
    }

    public function test_similar_items_are_told_apart_by_numbers(): void
    {
        $gold = [
            ['name' => 'Реле промежуточное РЭП 34-22-11 110В', 'article' => null, 'qty' => 9.0],
            ['name' => 'Реле промежуточное РЭП 34-31-11 110В', 'article' => null, 'qty' => 2.0],
        ];
        $items = [
            ['name' => 'Реле промежуточное электромагнитное РЭП 34-31-11 110В', 'article' => null, 'qty' => 2],
            ['name' => 'Реле промежуточное электромагнитное РЭП 34-22-11 110В', 'article' => null, 'qty' => 9],
        ];

        $this->assertSame(2, LlmCompareParsingCommand::match($gold, $items)['qty_ok']);
    }
}
