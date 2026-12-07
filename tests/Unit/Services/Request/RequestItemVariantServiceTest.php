<?php

namespace Tests\Unit\Services\Request;

use App\Models\OutboundQuoteItem;
use App\Models\RequestItem;
use App\Models\RequestItemVariant;
use App\Services\Request\RequestItemVariantService;
use Tests\TestCase;

/**
 * Варианты позиции на выбор клиенту: какой вариант оказался в нашем счёте (numberInLines). Запросили поручень,
 * предложили три бренда — в счёте один из них, его клиент и выбрал. БД не нужна — несохранённые модели.
 */
class RequestItemVariantServiceTest extends TestCase
{
    /** Поручень Kone (карточка 100, вариант 1), EHC (карточка 200), Semperit без карточки, арт. SMP-508. */
    private function handrail(): RequestItem
    {
        $item = new RequestItem(['parsed_name' => 'Поручень эскалатора', 'parsed_article' => 'KM5001', 'catalog_item_id' => 100]);
        $item->setRelation('variants', collect([
            new RequestItemVariant(['position' => 2, 'catalog_item_id' => 200, 'name' => 'Поручень EHC', 'article' => 'EHC-1']),
            new RequestItemVariant(['position' => 3, 'catalog_item_id' => null, 'name' => 'Поручень Semperit', 'article' => 'SMP-508']),
        ]));

        return $item;
    }

    private function line(?int $catalogId, ?string $article = null): OutboundQuoteItem
    {
        return new OutboundQuoteItem(['matched_catalog_item_id' => $catalogId, 'raw_article' => $article, 'raw_name' => 'Поручень']);
    }

    public function test_the_variant_in_the_invoice_is_the_one_chosen(): void
    {
        $this->assertSame(2, RequestItemVariantService::numberInLines($this->handrail(), collect([$this->line(200)])));
        $this->assertSame(1, RequestItemVariantService::numberInLines($this->handrail(), collect([$this->line(100)])));
    }

    public function test_a_variant_without_a_card_is_found_by_its_article(): void
    {
        $this->assertSame(3, RequestItemVariantService::numberInLines($this->handrail(), collect([$this->line(null, 'smp 508')])));
    }

    public function test_two_variants_in_one_invoice_choose_nothing(): void
    {
        $this->assertNull(RequestItemVariantService::numberInLines($this->handrail(), collect([$this->line(100), $this->line(200)])));
    }

    public function test_a_line_of_none_of_the_variants_chooses_nothing(): void
    {
        $this->assertNull(RequestItemVariantService::numberInLines($this->handrail(), collect([$this->line(999, 'XX')])));
        $this->assertNull(RequestItemVariantService::numberInLines($this->handrail(), null));
    }

    public function test_the_chosen_number_of_the_item(): void
    {
        $item = $this->handrail();
        $this->assertFalse($item->hasVariantChoice());
        $this->assertNull($item->chosenVariantNumber());

        $item->variant_chosen_at = now();
        $this->assertSame(1, $item->chosenVariantNumber());

        $item->variants[1]->id = 77;
        $item->variant_chosen_id = 77;
        $this->assertSame(3, $item->chosenVariantNumber());
    }
}
