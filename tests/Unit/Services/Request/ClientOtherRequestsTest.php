<?php

namespace Tests\Unit\Services\Request;

use App\Models\Request;
use App\Models\RequestItem;
use App\Services\Request\ClientOtherRequests;
use PHPUnit\Framework\TestCase;

/**
 * Позиция или ответ «по другой заявке клиента» (MZ2026-04290, 07.12.2026): «жду ответ по второму запросу на вкладыш
 * башмака. Хотелось бы заказы объединить» — не дополнение этой заявки, вкладыш вёл другой менеджер в MZ2026-04674.
 */
class ClientOtherRequestsTest extends TestCase
{
    private function request(string $code, array $items): Request
    {
        $r = new Request(['internal_code' => $code]);
        $r->setRelation('items', collect(array_map(function (array $i) {
            $item = new RequestItem(['parsed_name' => $i[0], 'parsed_article' => $i[1] ?? null]);
            $item->setRelation('catalogItem', null);

            return $item;
        }, $items)));

        return $r;
    }

    public function test_the_client_refers_to_another_request(): void
    {
        $this->assertTrue(ClientOtherRequests::refersToAnother('Добрый день, жду ответ по второму запросу на вкладыш башмака. Хотелось бы заказы объединить.'));
        $this->assertTrue(ClientOtherRequests::refersToAnother('Можно объединить заказы в один счёт?'));
        $this->assertTrue(ClientOtherRequests::refersToAnother('Это есть в другой заявке'));
        $this->assertFalse(ClientOtherRequests::refersToAnother('Добавьте, пожалуйста, ещё вкладыш башмака 2 шт.'));
        $this->assertFalse(ClientOtherRequests::refersToAnother('Второй ролик тоже нужен'));
        $this->assertSame(['MZ2026-04674'], ClientOtherRequests::codesIn('Что по mz2026-04674? Это не M22754'));
    }

    public function test_the_referenced_request_is_named_or_the_only_other(): void
    {
        $a = $this->request('MZ2026-04674', [['Вкладыш башмака L=110мм направляющая 5мм', 'M22754']]);
        $b = $this->request('MZ2026-04700', [['Ролик двери', 'M06258']]);

        $this->assertSame($a, ClientOtherRequests::referenced('жду ответ по второму запросу', collect([$a])));
        $this->assertNull(ClientOtherRequests::referenced('жду ответ по второму запросу', collect([$a, $b])));
        $this->assertSame($b, ClientOtherRequests::referenced('что по MZ2026-04700?', collect([$a, $b])));
        $this->assertNull(ClientOtherRequests::referenced('добавьте ролик', collect([$a])));
    }

    public function test_an_item_already_in_another_request_is_found_by_our_code_or_its_name(): void
    {
        $others = collect([$this->request('MZ2026-04674', [['Вкладыш башмака L=110мм направляющая 5мм', 'M22754']])]);

        $this->assertNotNull(ClientOtherRequests::itemIn(['name' => 'что-то', 'article' => 'М22754'], $others));
        // По названию — только по просьбе (клиент пишет «по второму запросу») и без артикула вообще.
        $this->assertNull(ClientOtherRequests::itemIn(['name' => 'Вкладыш башмака', 'article' => null], $others));
        $this->assertSame('MZ2026-04674', ClientOtherRequests::itemIn(['name' => 'Вкладыш башмака', 'article' => null], $others, byName: true)['request']->internal_code);
        $this->assertNull(ClientOtherRequests::itemIn(['name' => 'Вкладыш башмака', 'article' => 'ВБ-110'], $others, byName: true));
        // Другой наш код — другой товар, даже при том же названии; одно общее слово — не та же позиция.
        $this->assertNull(ClientOtherRequests::itemIn(['name' => 'Вкладыш башмака', 'article' => 'M22755'], $others, byName: true));
        $this->assertNull(ClientOtherRequests::itemIn(['name' => 'Вкладыш противовеса', 'article' => null], $others, byName: true));
        $this->assertSame(['M22754'], array_keys(ClientOtherRequests::skusIn(['M22754', 'M06258'], $others)));
    }
}
