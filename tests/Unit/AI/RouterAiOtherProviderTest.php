<?php

namespace Tests\Unit\AI;

use App\Services\AI\LlmJson;
use App\Services\AI\OpenAIChatService;
use App\Services\AI\RouterAiGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 17.12.2026: провайдер RouterAI завис или ответил не JSON-объектом — та же модель у другого провайдера. */
class RouterAiOtherProviderTest extends TestCase
{
    private const JSON = ['response_format' => ['type' => 'json_object']];

    private const SLOW = 'cURL error 28: Operation timed out after 40002 milliseconds with 440 bytes received';

    /** @var list<array<string, mixed>|null> поле provider каждого запроса к RouterAI */
    private array $providers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.routerai.enabled' => true,
            'services.routerai.api_key' => 'test-key',
            'services.routerai.base_url' => 'https://router.test/api/v1',
            'services.routerai.models' => '{}',
            'services.routerai.by_caller' => '{}',
            'services.routerai.default_model' => 'qwen/qwen3.6-27b',
            'services.routerai.no_fallback' => false,
            'services.routerai.timeout' => 120,
            'services.routerai.timeout_first' => 75,
            'services.routerai.timeouts' => ['other' => 40, 'MailCategoryClassifier' => 40],
            'services.routerai.main_provider' => [],
            'services.routerai.other_provider' => ['qwen/qwen3.6-27b' => ['order' => ['deepinfra'], 'ignore' => ['alibaba']]],
            'services.openai.api_key' => 'sk-test',
            'services.openai.proxy_key' => null,
            'services.openai.fallback.api_key' => null,
        ]);
    }

    /** @param  list<string|\Throwable>  $answers  ответы RouterAI по порядку */
    private function router(array $answers): void
    {
        Http::fake([
            'router.test/*' => function ($request) use (&$answers) {
                $this->providers[] = $request['provider'] ?? null;
                $answer = array_shift($answers);
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return Http::response(['provider' => 'X', 'choices' => [['message' => ['content' => $answer], 'finish_reason' => 'stop']], 'usage' => []]);
            },
            '*' => Http::response(['model' => 'gpt-4o', 'choices' => [['message' => ['content' => '{"from":"reserve"}']]], 'usage' => []]),
        ]);
    }

    private function ask(array $options = self::JSON): string
    {
        return app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => 'да?']], 'gpt-4o', $options)['content'];
    }

    public function test_null_instead_of_an_object_is_asked_again_at_another_provider(): void
    {
        $this->router(['null', '{"best_index":null,"reason":"нет"}']);

        $this->assertSame('{"best_index":null,"reason":"нет"}', $this->ask());
        $this->assertSame([null, ['order' => ['deepinfra'], 'ignore' => ['alibaba']]], $this->providers);
    }

    public function test_plain_text_is_fine_when_json_was_not_asked(): void
    {
        $this->router(['Добрый день']);

        $this->assertSame('Добрый день', $this->ask([]));
        $this->assertCount(1, $this->providers);
    }

    public function test_object_wrapped_in_a_string_is_unwrapped_without_a_second_request(): void
    {
        $this->router([json_encode('{"items":[{"name":"Ролик"}]}', JSON_UNESCAPED_UNICODE)]);

        $this->assertSame('{"items":[{"name":"Ролик"}]}', $this->ask());
        $this->assertCount(1, $this->providers);
    }

    public function test_both_without_an_object_returns_the_first_answer(): void
    {
        $this->router(['null', 'null']);

        $this->assertSame('null', $this->ask());
        $this->assertCount(2, $this->providers);
    }

    public function test_slow_provider_gives_way_to_another_and_then_to_the_reserve(): void
    {
        $this->router([new ConnectionException(self::SLOW), '{"ok":1}']);
        $this->assertSame('{"ok":1}', app(RouterAiGateway::class)->ask($this->payload())[0]->json('choices.0.message.content'));

        $this->assertFalse(RouterAiGateway::isDown());
    }

    public function test_slow_twice_goes_to_the_reserve_and_the_breaker_stays(): void
    {
        $this->router([new ConnectionException(self::SLOW), new ConnectionException(self::SLOW)]);

        $this->assertSame('{"from":"reserve"}', $this->ask());
        $this->assertCount(2, $this->providers);
        $this->assertFalse(RouterAiGateway::isDown());
    }

    public function test_no_connection_is_not_a_slow_provider(): void
    {
        $this->router([new ConnectionException('cURL error 28: Connection timed out after 5000 milliseconds')]);

        $this->assertSame('{"from":"reserve"}', $this->ask());
        $this->assertCount(1, $this->providers);
        $this->assertTrue(RouterAiGateway::isDown());
    }

    public function test_short_wait_only_for_listed_tasks_without_a_pack_of_photos(): void
    {
        $photo = ['type' => 'image_url', 'image_url' => ['url' => 'data:']];

        $this->assertSame(40, RouterAiGateway::firstTimeout('MailCategoryClassifier'));
        $this->assertSame(75, RouterAiGateway::firstTimeout('OutboundQuoteParsingService'));
        $this->assertSame(40, RouterAiGateway::firstTimeout('MailCategoryClassifier', [['content' => [$photo, $photo, $photo]]]));
        $this->assertSame(75, RouterAiGateway::firstTimeout('MailCategoryClassifier', [['content' => [$photo, $photo, $photo, $photo]]]));
    }

    public function test_reserve_gets_photos_in_parts_and_keeps_their_numbers(): void
    {
        config([
            'services.openai.direct' => false,
            'services.openai.fallback.api_key' => 'reserve', 'services.openai.fallback.base_url' => 'https://reserve.test',
            'services.openai.fallback.default_model' => 'm', 'services.openai.fallback.max_images' => 2,
            'services.openai.polza.api_key' => null, 'services.openai.beget.api_key' => null,
        ]);
        $sizes = [];
        Http::fake([
            'router.test/*' => Http::response('нет', 400),
            'reserve.test/*' => function ($request) use (&$sizes) {
                $sizes[] = count(array_filter($request['messages'][0]['content'], fn ($p) => $p['type'] === 'image_url'));

                return Http::response(['model' => 'm', 'choices' => [['message' => ['content' => '{"items":[{"image_index":0}]}']]], 'usage' => []]);
            },
        ]);
        $photo = ['type' => 'image_url', 'image_url' => ['url' => 'data:']];

        $answer = app(OpenAIChatService::class)->chat([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'фото'], $photo, $photo, $photo, $photo, $photo]]], 'gpt-4o', self::JSON);

        $this->assertSame([2, 2, 1], $sizes);
        $this->assertSame([0, 2, 4], array_column(json_decode($answer['content'], true)['items'], 'image_index'));
    }

    public function test_model_without_another_provider_gets_the_full_time(): void
    {
        config(['services.routerai.other_provider' => []]);
        $this->router([new ConnectionException(self::SLOW), '{"never":1}']);

        $this->assertSame('{"from":"reserve"}', $this->ask());
        $this->assertCount(1, $this->providers);
    }

    public function test_main_provider_is_ours_and_the_second_request_goes_elsewhere(): void
    {
        config(['services.routerai.main_provider' => ['qwen/qwen3.6-27b' => 'deepinfra']]);
        $this->router(['null', '{"a":1}']);

        $this->assertSame('{"a":1}', $this->ask());
        $this->assertSame([['order' => ['deepinfra'], 'ignore' => ['chutes']], ['order' => ['deepinfra'], 'ignore' => ['alibaba']]], $this->providers);
        $this->assertArrayNotHasKey('provider', RouterAiGateway::prepare(['model' => 'gpt-4o', 'routerai_model' => 'deepseek/deepseek-v4.1-flash']));
        config(['services.routerai.main_provider' => ['qwen/qwen3.6-27b' => '']]);
        $this->assertArrayNotHasKey('provider', RouterAiGateway::prepare(['model' => 'gpt-4o']));
    }

    public function test_object_is_found_in_any_wrapping(): void
    {
        $this->assertSame('{"a":1}', LlmJson::object(' {"a":1} '));
        $this->assertSame('{"a":1}', LlmJson::object('"{\"a\":1}"'));
        $this->assertSame('{"a":1}', LlmJson::object("```json\n{\"a\":1}\n```"));
        $this->assertSame('{"a":{"b":2}}', LlmJson::object('Вот ответ: {"a":{"b":2}} — готово'));
        $this->assertSame('[]', LlmJson::object('[]'));
        foreach (['null', '""', '', '12', 'Ничего не подходит', '{"a":', '"просто строка"'] as $bad) {
            $this->assertNull(LlmJson::object($bad), $bad);
        }
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'да?']]] + self::JSON;
    }
}
