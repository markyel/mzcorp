<?php

namespace Tests\Unit\Services;

use App\Services\AI\OpenAIChatService;
use App\Services\RequestItemParsingService;
use Tests\TestCase;

/** Артикул с фото — только при совпадении двух моделей (MZ2026-03100, 25.11.2026). */
class PhotoArticleCrossCheckTest extends TestCase
{
    public function test_an_article_both_models_read_is_kept(): void
    {
        $items = RequestItemParsingService::keepAgreedArticles(
            [['name' => 'Фотозавеса', 'article' => 'FCU0735FI10', 'image_index' => 0]],
            [['name' => 'Фотозавеса KONE', 'article' => 'fcu 0735-fi10', 'image_index' => 0]],
        );

        $this->assertSame('FCU0735FI10', $items[0]['article']);
        $this->assertArrayNotHasKey('note', $items[0]);
    }

    public function test_a_made_up_code_is_dropped_and_both_readings_go_to_the_note(): void
    {
        $items = RequestItemParsingService::keepAgreedArticles(
            [['name' => 'Фотозавеса', 'article' => 'FCU0735FT10', 'image_index' => 0]],
            [['name' => 'Фотозавеса', 'article' => 'KM8534910', 'image_index' => 0]],
            'Подскажите наличие фотозавес с блоком питания',
        );

        $this->assertNull($items[0]['article']);
        $this->assertStringContainsString('«FCU0735FT10»', $items[0]['note']);
        $this->assertStringContainsString('«KM8534910»', $items[0]['note']);
    }

    public function test_a_code_from_the_letter_needs_no_second_reading(): void
    {
        $items = RequestItemParsingService::keepAgreedArticles(
            [['name' => 'Поручень', 'article' => 'KM50094097H01, M14761', 'image_index' => null]],
            [],
            "## ТЕКСТ\nПрошу счёт на поручень арт. KM50094097H01 (M14761)",
        );

        $this->assertSame('KM50094097H01, M14761', $items[0]['article']);
    }

    public function test_only_the_confirmed_part_of_several_codes_stays(): void
    {
        $items = RequestItemParsingService::keepAgreedArticles(
            [['name' => 'Плата', 'article' => 'KM713700G11, KM999999', 'image_index' => 1]],
            [['name' => 'Плата', 'article' => 'КМ713700G11', 'image_index' => 1]],
        );

        $this->assertSame('KM713700G11', $items[0]['article']);
        $this->assertStringContainsString('«KM999999»', $items[0]['note']);
    }

    public function test_a_longer_reading_of_the_same_code_counts_as_agreement(): void
    {
        $items = RequestItemParsingService::keepAgreedArticles(
            [['name' => 'Плата', 'article' => 'GBA21310', 'image_index' => 0]],
            [['name' => 'Плата', 'article' => 'GBA21310LF1', 'image_index' => 0]],
        );

        $this->assertSame('GBA21310', $items[0]['article']);
    }

    public function test_without_a_second_check_the_article_stays_with_a_note(): void
    {
        $items = RequestItemParsingService::keepAgreedArticles([
            ['name' => 'Фотозавеса', 'article' => 'FCU0735FT10', 'note' => '24 В', 'image_index' => 0],
            ['name' => 'Поручень', 'article' => 'KM50094097H01', 'image_index' => 1],
            ['name' => 'Ролик', 'article' => null, 'image_index' => 2],
        ], null, 'Прошу счёт на поручень KM50094097H01');

        $this->assertSame(['FCU0735FT10', 'KM50094097H01', null], array_column($items, 'article'));
        $this->assertSame('24 В Маркировка «FCU0735FT10» прочитана с фото без второй проверки — сверьте с фото.', $items[0]['note']);
        $this->assertArrayNotHasKey('note', $items[1]); // артикул есть в письме — проверять нечего
        $this->assertArrayNotHasKey('note', $items[2]);
    }

    public function test_two_answers_of_one_model_are_not_a_cross_check(): void
    {
        config(['services.routerai.enabled' => true, 'services.routerai.api_key' => 'test-key',
            'services.routerai.vision_cross_check' => 'qwen/qwen3.6-27b,deepseek/deepseek-v4.1-flash']);
        // Кто ответил на первый и второй запрос; null — вторая не ответила.
        $read = function (array $answered): array {
            $chat = new class($answered) extends OpenAIChatService
            {
                public function __construct(private array $answered) {}

                public function chat(array $messages, string $model = 'gpt-4o', array $options = []): array
                {
                    $by = array_shift($this->answered) ?? throw new \RuntimeException('нет связи');

                    return ['content' => json_encode(['items' => [['name' => 'Плата', 'article' => 'KM713700G11', 'qty' => 1, 'image_index' => 0]]]),
                        'usage' => [], 'raw' => ['model' => $by]];
                }
            };
            $service = new RequestItemParsingService($chat);

            return (new \ReflectionMethod($service, 'parseItemsFromPhotoMarkings'))->invoke($service, ['data:image/jpeg;base64,AA=='], null, [101])[0];
        };

        $checked = $read(['qwen/qwen3.6-27b', 'deepseek/deepseek-v4.1-flash']);
        $this->assertSame(['KM713700G11', null], [$checked['article'], $checked['note']]);
        foreach ([['qwen/qwen3.6-27b', 'qwen/qwen3.6-27b'], ['deepseek-v4.1-flash', 'deepseek/deepseek-v4.1-flash'], ['qwen/qwen3.6-27b', null]] as $answered) {
            $item = $read($answered);
            $this->assertSame('KM713700G11', $item['article']);
            $this->assertStringContainsString('без второй проверки', (string) $item['note']);
        }

        config(['services.routerai.vision_cross_check' => 'qwen/qwen3.6-27b']); // сверка выключена настройкой
        $this->assertNull($read(['qwen/qwen3.6-27b'])['note']);
    }
}
