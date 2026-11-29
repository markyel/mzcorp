<?php

namespace Tests\Unit\Quotes;

use App\Models\OutboundQuoteItem;
use App\Models\RequestItem;
use App\Services\Catalog\LearnedAliasService;
use App\Services\Quotes\OutboundQuoteItemMatcher;
use Tests\TestCase;

class QuoteVariantsAndAliasesTest extends TestCase
{
    private function line(int $id, string $name, ?int $item = null): OutboundQuoteItem
    {
        $l = new OutboundQuoteItem;
        $l->forceFill(['id' => $id, 'raw_name' => $name, 'matched_request_item_id' => $item]);

        return $l;
    }

    private function item(int $id, string $name): RequestItem
    {
        $i = new RequestItem;
        $i->forceFill(['id' => $id, 'parsed_name' => $name, 'is_active' => true]);

        return $i;
    }

    public function test_several_variants_link_to_the_only_free_position(): void
    {
        $same = fn ($qi, $ri) => OutboundQuoteItemMatcher::nameSimilarity((string) $qi->raw_name, (string) $ri->parsed_name) > 0;
        $lines = collect([
            $this->line(1, 'Поручень резиновый тип 1879-o (OTIS-800, Thyssen) черный Slimline 76mm слайдер SF (Semperit)'),
            $this->line(2, 'Поручень резиновый тип C879 (Otis-800, Thyssen) черный Slimline 76mm слайдер SF (SKG)'),
            $this->line(3, 'Поручень резиновый Otis-800, Thyssen черный 76mm слайдер SF (HDZ Китай)'),
            $this->line(4, 'Доставка Деловые Линии по адресу'),
        ]);
        $items = collect([$this->item(10, 'Поручень эскалатора XO-508, профиль OTIS-800 (76 х 28 х 39 мм), цвет чёрный, L=22 м')]);

        $found = OutboundQuoteItemMatcher::variantsOfSingleItem($lines, $items, $same);

        $this->assertNotNull($found);
        $this->assertSame([1, 2, 3], $found[0]->pluck('id')->all());
        $this->assertSame(10, $found[1]->id);

        // Две свободные позиции или строка про другое — не варианты.
        $this->assertNull(OutboundQuoteItemMatcher::variantsOfSingleItem($lines, $items->push($this->item(11, 'Ролик башмака')), $same));
        $other = collect([$lines[0], $this->line(5, 'Датчик индуктивный наличия ступеней')]);
        $this->assertNull(OutboundQuoteItemMatcher::variantsOfSingleItem($other, collect([$this->item(10, 'Поручень эскалатора OTIS-800 чёрный')]), $same));
    }

    public function test_alias_needs_a_shared_word_besides_the_code_and_lift_words(): void
    {
        $handrail = LearnedAliasService::wordStems('Поручень эскалатора XO-508, профиль OTIS-800');
        $sensor = LearnedAliasService::wordStems('Датчик индуктивный наличия ступеней эскалатора XO508 PNP NO Датчик индуктивный');

        $this->assertSame([], array_intersect($handrail, $sensor));
        $this->assertNotSame([], array_intersect(LearnedAliasService::wordStems('Контроллер кабины ЩЛЗ 6100.01'), LearnedAliasService::wordStems('Контроллер кабины ЩЛЗ КК6100.01 Плата на кабине')));
        $this->assertSame([], LearnedAliasService::wordStems('Запасная часть 591876'));
        $this->assertSame('датчи', LearnedAliasService::typeStem('Датчик индуктивный'));
    }
}
