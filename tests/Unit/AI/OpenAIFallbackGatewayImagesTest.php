<?php

namespace Tests\Unit\AI;

use App\Services\AI\OpenAIFallbackGateway;
use PHPUnit\Framework\TestCase;

class OpenAIFallbackGatewayImagesTest extends TestCase
{
    public function test_answers_per_image_merge_their_lists_and_keep_first_scalars(): void
    {
        $merged = json_decode(OpenAIFallbackGateway::mergeJsonAnswers([
            '{"items":[{"article":"KM601001G01","qty":4}],"language":"ru"}',
            "```json\n{\"items\":[{\"article\":\"M14140\",\"qty\":1}],\"language\":\"en\"}\n```",
            '{"items":[]}',
        ]), true);

        $this->assertSame(['KM601001G01', 'M14140'], array_column($merged['items'], 'article'));
        $this->assertSame('ru', $merged['language']);
    }

    public function test_photo_numbers_of_a_part_become_numbers_of_the_letter(): void
    {
        // 17.12.2026: каждая часть считала фото с нуля, и все позиции письма получали первое фото.
        $answer = '{"photo_descriptions":[{"index":0,"main_subject":"ролик"},{"index":1}],"items":[{"name":"Ролик","image_index":1,"image_indexes":[0,1,7],"qty":2},{"name":"Без фото","image_index":null}]}';

        $shifted = json_decode(OpenAIFallbackGateway::shiftImageNumbers($answer, 4, 2), true);

        $this->assertSame([4, 5], array_column($shifted['photo_descriptions'], 'index'));
        $this->assertSame([5, null], array_column($shifted['items'], 'image_index'));
        $this->assertSame([4, 5], $shifted['items'][0]['image_indexes']);
        $this->assertSame(2, $shifted['items'][0]['qty']);
        $this->assertSame(7, json_decode(OpenAIFallbackGateway::shiftImageNumbers('{"offers":[{"index":7}]}', 4, 1), true)['offers'][0]['index']);
        $this->assertSame('просто текст', OpenAIFallbackGateway::shiftImageNumbers('просто текст', 3, 1));
    }

    public function test_plain_text_answers_are_joined(): void
    {
        $this->assertSame("первая\n\nвторая", OpenAIFallbackGateway::mergeJsonAnswers(['первая', ' вторая ']));
    }

    public function test_images_are_counted_across_messages(): void
    {
        $image = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AAA']];
        $payload = ['messages' => [
            ['role' => 'system', 'content' => 'Разбери позиции'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'скан'], $image, $image]],
            ['role' => 'user', 'content' => [$image]],
        ]];

        $this->assertSame(3, OpenAIFallbackGateway::imageCount($payload));
    }
}
