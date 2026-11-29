<?php

namespace Tests\Unit\Request;

use App\Services\Request\ClarificationEntry;
use Tests\TestCase;

class ClarificationEntryTest extends TestCase
{
    private function item(array $over = []): object
    {
        return (object) array_merge([
            'position' => 1, 'is_active' => true, 'parsed_name' => 'Цепь поручня', 'parsed_article' => 'M00398',
            'parsed_brand' => 'Otis', 'parsed_qty' => 2, 'parsed_unit' => 'шт.',
        ], $over);
    }

    public function test_a_repeat_of_the_position_brings_nothing_to_apply(): void
    {
        $this->assertTrue(ClarificationEntry::isNoOp(['additional_article' => 'M00398', 'additional_brand' => 'Otis', 'refined_name' => null], $this->item()));
        $this->assertTrue(ClarificationEntry::isNoOp(['refined_name' => 'цепь  поручня'], $this->item()));
    }

    public function test_name_new_code_empty_brand_and_quantity_are_changes(): void
    {
        $c = ClarificationEntry::changes([
            'refined_name' => 'Цепь поручня Otis 506, 135 звеньев',
            'additional_article' => 'M00398, GO2345AA1',
            'additional_brand' => 'Otis',
            'new_qty' => 4,
        ], $this->item(['parsed_brand' => null]));

        $this->assertSame('Цепь поручня Otis 506, 135 звеньев', $c['name']);
        $this->assertSame('GO2345AA1', $c['article']);
        $this->assertSame('Otis', $c['brand']);
        $this->assertSame(4.0, $c['qty']);
    }

    public function test_repeated_article_with_another_explicit_quantity_becomes_a_quantity_entry(): void
    {
        $existing = collect([$this->item(), $this->item(['position' => 2, 'parsed_article' => 'M07720', 'parsed_qty' => 1])]);
        $entries = ClarificationEntry::qtyChanges([
            ['name' => 'Цепь', 'article' => 'M00398', 'qty' => 4, 'unit' => 'шт'],
            ['name' => 'Энкодер', 'article' => 'M07720', 'qty' => 1, 'unit' => 'шт.'],   // «1» — количества в письме не было
            ['name' => 'Цепь', 'article' => 'M00398', 'qty' => 2, 'unit' => 'шт.'],      // то же количество
            ['name' => 'Цепь', 'article' => 'M00398', 'qty' => 3, 'unit' => 'м'],        // другая единица
        ], $existing, 55);

        $this->assertCount(1, $entries);
        $this->assertSame(1, $entries[0]['target_position']);
        $this->assertSame(4.0, $entries[0]['new_qty']);
        $this->assertSame(55, $entries[0]['source_email_message_id']);
        $this->assertStringContainsString('В письме клиента — 4 шт., в заявке — 2', $entries[0]['reasoning']);
        $this->assertTrue(ClarificationEntry::alreadyPending($entries[0], [$entries[0] + ['id' => 'other']]));
    }

    public function test_article_shared_by_two_positions_is_ambiguous(): void
    {
        $existing = collect([$this->item(), $this->item(['position' => 2, 'parsed_qty' => 5])]);

        $this->assertSame([], ClarificationEntry::qtyChanges([['article' => 'M00398', 'qty' => 4, 'unit' => 'шт.']], $existing, 1));
    }
}
