<?php

namespace Tests\Unit\Mail;

use App\Services\AI\OpenAIChatService;
use App\Services\RequestItemParsingService;
use Tests\TestCase;

/** Все фото письма пачками по 8 (MZ2026-05923, 17.12.2026: смотрели только первые восемь, с логотипом в их числе). */
class PhotoBatchMergeTest extends TestCase
{
    private function item(string $name, ?string $article, ?int $photo, array $more = []): array
    {
        return $more + ['name' => $name, 'article' => $article, 'brand' => null, 'qty' => 1.0, 'unit' => 'шт.', 'note' => null,
            'invoice_index' => 1, 'email_attachment_id' => $photo, 'email_attachment_ids' => $photo ? [$photo] : []];
    }

    public function test_another_view_of_a_known_part_adds_photos_and_the_article(): void
    {
        $items = app(RequestItemParsingService::class)->mergePhotoBatch(
            [$this->item('Роликовая цепь', null, 1), $this->item('Выключатель OTIS', 'GAA 177 FW1', 2)],
            [
                $this->item('Цепь с роликами', 'DAA402NQC1', 9, ['__known' => 0, 'qty' => 2.0, 'note' => 'на фото замеры']),
                $this->item('Выключатель', 'GAA177FW1', 10),
                $this->item('Колесо эскалатора', null, 11),
            ],
        );

        $this->assertSame(['Роликовая цепь', 'Выключатель OTIS', 'Колесо эскалатора'], array_column($items, 'name'));
        $this->assertSame(['DAA402NQC1', [1, 9], 2.0, 'на фото замеры'], [$items[0]['article'], $items[0]['email_attachment_ids'], $items[0]['qty'], $items[0]['note']]);
        $this->assertSame([[2, 10], 1.0], [$items[1]['email_attachment_ids'], $items[1]['qty']]);
        $this->assertArrayNotHasKey('__known', $items[0]);
    }

    public function test_different_articles_are_different_parts_whatever_the_model_says(): void
    {
        $items = app(RequestItemParsingService::class)->mergePhotoBatch(
            [$this->item('Гребёнка', 'GAA453BM1', 1)],
            [$this->item('Гребёнка', 'GAA453BM2', 9, ['__known' => 0]), $this->item('Гребёнка', 'X1', 10, ['__known' => 7])],
        );

        $this->assertCount(3, $items);
    }

    public function test_every_photo_reaches_the_model_and_later_batches_know_the_items(): void
    {
        config(['services.routerai.enabled' => false]);
        $chat = new class extends OpenAIChatService
        {
            /** @var list<array{photos:int, text:string}> */
            public array $calls = [];

            public function chat(array $messages, string $model = 'gpt-4o', array $options = []): array
            {
                $content = $messages[0]['content'];
                $this->calls[] = ['photos' => count($content) - 1, 'text' => $content[0]['text']];
                if (count($this->calls) === 2) {
                    throw new \RuntimeException('сбой пачки');
                }
                $n = count($this->calls);

                return ['content' => json_encode(['items' => [['name' => "Деталь $n", 'article' => null, 'qty' => 1, 'image_index' => 0]]]), 'usage' => [], 'raw' => []];
            }
        };
        $service = new RequestItemParsingService($chat);
        $images = array_fill(0, 19, 'data:image/jpeg;base64,AA==');

        $items = (new \ReflectionMethod($service, 'parseItemsFromAllPhotos'))->invoke($service, $images, null, range(101, 119), 'test');

        $this->assertSame([8, 8, 3], array_column($chat->calls, 'photos'));
        $this->assertSame([['Деталь 1', 101], ['Деталь 3', 117]], array_map(fn ($i) => [$i['name'], $i['email_attachment_id']], $items));
        $this->assertStringNotContainsString('ЭТО ПРОДОЛЖЕНИЕ', $chat->calls[0]['text']);
        $this->assertStringContainsString('[0] Деталь 1 | артикул не прочитан', $chat->calls[2]['text']);
    }
}
