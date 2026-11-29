<?php

namespace Tests\Unit\Quotes;

use App\Models\CatalogItem;
use App\Models\OutboundQuoteItem;
use App\Models\RequestItem;
use App\Services\Quotes\OutboundQuoteCatalogEnricher;
use Tests\TestCase;

class QuoteOverridesCardTest extends TestCase
{
    private function card(int $id, string $name): CatalogItem
    {
        $c = new CatalogItem;
        $c->forceFill(['id' => $id, 'name' => $name]);

        return $c;
    }

    private function line(int $id, int $position, CatalogItem $card): OutboundQuoteItem
    {
        $l = new OutboundQuoteItem;
        $l->forceFill(['id' => $id, 'position' => $position, 'matched_catalog_item_id' => $card->id, 'match_source' => OutboundQuoteItem::MATCH_SOURCE_SINGLE_PAIR]);
        $l->setRelation('catalogItem', $card);

        return $l;
    }

    private function item(string $name, CatalogItem $card): RequestItem
    {
        $i = new RequestItem;
        $i->forceFill(['id' => 10, 'parsed_name' => $name, 'is_active' => true, 'catalog_item_id' => $card->id, 'quality_assessment_payload' => ['catalog_match' => ['method' => 'D_learned_alias']]]);
        $i->setRelation('catalogItem', $card);

        return $i;
    }

    public function test_a_foreign_card_gives_way_to_the_first_variant_offered(): void
    {
        $sensor = $this->card(1, 'Датчик индуктивный наличия ступеней эскалатора XO508 PNP NO, разъем');
        $lines = collect([
            $this->line(101, 1, $this->card(2, 'Поручень резиновый тип 1879-o (OTIS-800, Thyssen) черный Slimline 76mm')),
            $this->line(102, 2, $this->card(3, 'Поручень резиновый тип C879 (Otis-800, Thyssen) черный Slimline 76mm')),
        ]);
        $ri = $this->item('Поручень эскалатора XO-508, профиль OTIS-800 (76 х 28 х 39 мм), цвет чёрный', $sensor);

        $this->assertTrue(OutboundQuoteCatalogEnricher::quoteOverridesCard($lines[0], $ri, $lines));
        $this->assertFalse(OutboundQuoteCatalogEnricher::quoteOverridesCard($lines[1], $ri, $lines));
    }

    public function test_a_card_among_the_variants_or_like_the_position_stays(): void
    {
        $rope = $this->card(5, 'Канат стальной 8 мм для лифта');
        $lines = collect([$this->line(101, 1, $rope), $this->line(102, 2, $this->card(6, 'Барабан для каната 8 мм'))]);

        $this->assertFalse(OutboundQuoteCatalogEnricher::quoteOverridesCard($lines[0], $this->item('Канат стальной 8 мм', $rope), $lines));
        $this->assertFalse(OutboundQuoteCatalogEnricher::quoteOverridesCard($lines[1], $this->item('Канат стальной 8 мм', $this->card(7, 'Канат стальной 8 мм Brugg')), $lines));
    }

    public function test_a_withdrawn_card_does_not_override(): void
    {
        $line = $this->line(101, 1, $this->card(8, '(ЗАМЕНЕН НА M27245 + M31084) Блок управления дверей Fermator VF7'));

        $this->assertFalse(OutboundQuoteCatalogEnricher::quoteOverridesCard($line, $this->item('Блок управления Fermator VF7', $this->card(9, 'Блок управления дверей Fermator VVVF7')), collect([$line])));
    }
}
