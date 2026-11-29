<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\RequestPictureBuilder;
use App\Services\Request\Picture\RequestPictureDiff;
use App\Services\Request\Picture\RequestPictureText;
use Tests\TestCase;

class RequestPictureDiffTest extends TestCase
{
    private function position(array $over = []): array
    {
        return array_merge([
            'id' => 10, 'n' => 1, 'name' => 'Ролик башмака', 'article' => null, 'brand' => null, 'qty' => 2.0, 'unit' => 'шт.', 'active' => true,
            'origin' => ['kind' => 'first_letter', 'text' => 'из первого письма', 'at' => '2026-11-20 10:00'], 'added_later' => false,
            'catalog' => null, 'state' => 'unmatched', 'state_label' => 'не подобрана, КП нет', 'in_documents' => [], 'continued_in' => [],
            'asked' => [], 'prices' => [], 'identification' => null, 'flags' => [],
        ], $over);
    }

    private function picture(array $positions, array $owed = [], array $discrepancies = []): array
    {
        return [
            'version' => RequestPictureBuilder::VERSION,
            'request' => ['id' => 1, 'code' => 'MZ2026-00001', 'subject' => 'Ролики', 'status' => 'in_progress', 'status_label' => 'В работе', 'channel' => 'почта',
                'client' => ['email' => 'a@client.ru'], 'manager' => 'Сергей', 'created_at' => '2026-11-20 10:00', 'last_activity_at' => null,
                'attention' => null, 'paused_until' => null, 'closed' => null, 'related' => []],
            'positions' => $positions, 'duplicates' => [], 'documents' => [], 'suppliers' => [],
            'owed' => $owed, 'discrepancies' => $discrepancies, 'letters' => [], 'chronicle' => [],
        ];
    }

    public function test_manager_removing_a_duplicate_and_changing_quantity_become_history(): void
    {
        $old = $this->picture([
            $this->position(),
            $this->position(['id' => 11, 'n' => 2, 'flags' => ['похоже на дубль позиции 1']]),
        ], [['key' => 'quote', 'who' => 'we', 'to' => 'client', 'what' => 'КП по позициям 1, 2', 'since' => '2026-11-20 10:00', 'positions' => [1, 2], 'detail' => null]],
            ['Позиция 2 похожа на дубль позиции 1']);
        $new = $this->picture([
            $this->position(['qty' => 4.0, 'state' => 'quoted', 'state_label' => 'в КП', 'catalog' => ['sku' => 'M04156', 'name' => 'Ролик']]),
            $this->position(['id' => 11, 'n' => 2, 'active' => false]),
        ]);

        $texts = array_column(RequestPictureDiff::events($old, $new), 'text');

        $this->assertContains('поз. 1: количество 2 → 4 шт.', $texts);
        $this->assertContains('поз. 1: подобрана M04156', $texts);
        $this->assertContains('поз. 1: не подобрана, КП нет → в КП', $texts);
        $this->assertContains('убрана позиция 2 «Ролик башмака» (похоже на дубль позиции 1)', $texts);
        $this->assertContains('закрыто — мы должны: КП по позициям 1, 2', $texts);
        $this->assertContains('снято расхождение: Позиция 2 похожа на дубль позиции 1', $texts);
    }

    public function test_first_parse_is_one_event_and_unchanged_picture_gives_none(): void
    {
        $empty = $this->picture([]);
        $parsed = $this->picture([$this->position(), $this->position(['id' => 11, 'n' => 2])]);

        $this->assertSame(['разобраны позиции заявки: 2'], array_column(RequestPictureDiff::events($empty, $parsed), 'text'));
        $this->assertSame([], RequestPictureDiff::events($parsed, $parsed));
    }

    public function test_text_puts_positions_and_debts_before_the_chronicle(): void
    {
        $p = $this->picture([$this->position()], [['key' => 'quote', 'who' => 'we', 'to' => 'client', 'what' => 'КП по позициям 1', 'since' => '2026-11-20 10:00', 'positions' => [1], 'detail' => null]]);
        $p['chronicle'] = [['at' => '2026-11-20 10:00', 'kind' => 'letter', 'text' => 'заявка: клиент: нужны ролики']];

        $text = RequestPictureText::render($p);

        $this->assertStringContainsString('1. Ролик башмака — 2 шт. · не подобрана, КП нет · из первого письма', $text);
        $this->assertStringContainsString('- Мы → клиенту: КП по позициям 1 (с 20.11.26 10:00)', $text);
        $this->assertLessThan(strpos($text, 'ХРОНИКА'), strpos($text, 'КТО КОМУ ЧТО ДОЛЖЕН'));
    }

    public function test_same_item_needs_same_quantity_and_shared_words(): void
    {
        $a = (object) ['catalog_item_id' => null, 'parsed_qty' => 8, 'parsed_name' => 'Демпфер Macpuarsa Matrex шпильки 16 мм'];
        $b = (object) ['catalog_item_id' => null, 'parsed_qty' => 8, 'parsed_name' => 'Демпфер (амортизатор) со шпильками 16 мм Macpuarsa Matrex'];
        $c = (object) ['catalog_item_id' => null, 'parsed_qty' => 8, 'parsed_name' => 'Демпфер Macpuarsa Matrex шпильки 20 мм'];

        $this->assertTrue(RequestPictureBuilder::sameItem($a, $b));
        $this->assertFalse(RequestPictureBuilder::sameItem($a, $c));
        $this->assertFalse(RequestPictureBuilder::sameItem($a, (object) ['catalog_item_id' => null, 'parsed_qty' => 2, 'parsed_name' => $b->parsed_name]));
    }
}
