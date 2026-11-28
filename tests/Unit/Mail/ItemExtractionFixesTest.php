<?php

namespace Tests\Unit\Mail;

use App\Services\Request\RequestItemPersister;
use App\Services\RequestItemParsingService;
use ReflectionMethod;
use Tests\TestCase;

/** Ошибки извлечения позиций, найденные разбором заявок с 09.11.2026. */
class ItemExtractionFixesTest extends TestCase
{
    public function test_service_filter_keeps_goods_and_catches_real_services(): void
    {
        $this->assertFalse(RequestItemParsingService::isServiceItem('Паллета B=1000мм черная XOP-NC XAA26340H3'));
        $this->assertFalse(RequestItemParsingService::isServiceItem('Сервисный прибор Orona'));
        $this->assertFalse(RequestItemParsingService::isServiceItem('Сервистул для E-Type MM'));
        $this->assertTrue(RequestItemParsingService::isServiceItem('Паллета деревянная'));
        $this->assertTrue(RequestItemParsingService::isServiceItem('Сервисное обслуживание'));
        $this->assertTrue(RequestItemParsingService::isServiceItem('Модернизация лифтов'));
        $this->assertTrue(RequestItemParsingService::isServiceItem('Доставка до терминала'));
    }

    public function test_bonus_cards_are_recognised(): void
    {
        foreach (['Бонусная карта №20006176', 'Б.карта 10000519', 'Карта 20001012', 'Карта ЩЛЗ 10000036'] as $name) {
            $this->assertTrue(RequestItemParsingService::isBonusCard($name), $name);
        }
        $this->assertFalse(RequestItemParsingService::isBonusCard('Карта памяти 8GB'));
        $this->assertFalse(RequestItemParsingService::isBonusCard('Плата управления'));
    }

    private function dedupe(array $items): array
    {
        $m = new ReflectionMethod(RequestItemParsingService::class, 'dedupeWithinList');

        return $m->invoke(app(RequestItemParsingService::class), $items);
    }

    public function test_same_item_from_two_sources_is_not_doubled(): void
    {
        $out = $this->dedupe([
            ['name' => 'Башмак двери 62х40х11', 'article' => 'YA047C168-02', 'qty' => 4, '__source' => 'text'],
            ['name' => 'Башмак двери 62х40х11', 'article' => 'YA047C168-02', 'qty' => 4, '__source' => 'file:ТЗ.docx'],
        ]);
        $this->assertCount(1, $out);
        $this->assertEquals(4, $out[0]['__qty_summed']);
    }

    public function test_repeated_row_in_one_source_is_summed(): void
    {
        $out = $this->dedupe([
            ['name' => 'Реле AVNS4', 'article' => 'AVNS4', 'qty' => 4, '__source' => 'file:list.xlsx'],
            ['name' => 'Реле AVNS4', 'article' => 'AVNS4', 'qty' => 4, '__source' => 'file:list.xlsx'],
        ]);
        $this->assertEquals(8, $out[0]['__qty_summed']);
    }

    public function test_variants_of_one_article_stay_apart(): void
    {
        $out = $this->dedupe([
            ['name' => 'Кнопка стрелка вверх', 'article' => 'AK-25B', 'qty' => 10, '__source' => 'text'],
            ['name' => 'Кнопка стрелка вниз', 'article' => 'AK-25B', 'qty' => 10, '__source' => 'text'],
            ['name' => 'Датчик NO', 'article' => 'S-1', 'qty' => 4, '__source' => 'text'],
            ['name' => 'Датчик NC', 'article' => 'S-1', 'qty' => 4, '__source' => 'text'],
        ]);
        $this->assertCount(4, $out);
    }

    public function test_alternatives_stay_one_item(): void
    {
        $out = RequestItemParsingService::splitMultiArticleItems([
            ['name' => 'Ролик или поддерживающий ролик', 'article' => 'M06097, M00055', 'qty' => 6],
            ['name' => 'Цепь привода поручня + замок', 'article' => 'M00839, M00840', 'qty' => 1],
        ]);
        $this->assertCount(3, $out);
        $this->assertSame('M06097', $out[0]['article']);
        $this->assertStringContainsString('M00055', $out[0]['note']);
    }

    public function test_a_reply_item_is_a_clarification_only_of_the_same_product(): void
    {
        $t = (object) ['parsed_article' => 'GAA50AHF1', 'parsed_name' => 'Ролик', 'parsed_qty' => '2.000'];
        $this->assertFalse(RequestItemParsingService::canBeClarificationOf(['name' => 'Ролик', 'article' => 'GAA50AHF1', 'qty' => 4], $t), 'другое количество');
        $this->assertTrue(RequestItemParsingService::canBeClarificationOf(['name' => 'Ролик 50 мм', 'article' => 'GAA50AHF1', 'qty' => 1], $t));
        $this->assertFalse(RequestItemParsingService::canBeClarificationOf(['name' => 'Ролик', 'article' => 'DAA263B1', 'qty' => 1], $t), 'другой код');
        $bare = (object) ['parsed_article' => null, 'parsed_name' => 'Комплект подшипников', 'parsed_qty' => '1.000'];
        $this->assertTrue(RequestItemParsingService::canBeClarificationOf(['name' => 'Подшипник', 'article' => '22210CCW33', 'qty' => 1], $bare), 'артикул к позиции без артикула');
        $m = (object) ['parsed_article' => 'M10058', 'parsed_name' => 'Шкив', 'parsed_qty' => '1.000'];
        $this->assertFalse(RequestItemParsingService::canBeClarificationOf(['name' => 'Шкив', 'article' => 'M10059', 'qty' => 1], $m));
    }

    public function test_reply_codes_are_compared_exactly(): void
    {
        $m = new ReflectionMethod(RequestItemPersister::class, 'bestArticleSimilarity');
        $persister = app(RequestItemPersister::class);
        $existing = collect([(object) ['is_active' => true, 'parsed_article' => 'M04213']]);
        $this->assertSame(0.0, $m->invoke($persister, 'M04231', $existing));
        $this->assertSame(1.0, $m->invoke($persister, 'M04213', $existing));
    }
}
