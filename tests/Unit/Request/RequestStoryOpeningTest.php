<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\RequestStoryService;
use PHPUnit\Framework\TestCase;

/** Как пришёл запрос — правилами, без модели: откуда, чем, сколько позиций, есть ли артикулы. */
class RequestStoryOpeningTest extends TestCase
{
    public function test_opening_says_how_and_with_what_the_request_came(): void
    {
        $pos = fn (int $n, string $name, ?string $art) => ['n' => $n, 'name' => $name, 'article' => $art, 'active' => true, 'origin' => ['kind' => 'first_letter']];
        $p = [
            'request' => ['channel' => 'почта', 'created_at' => '2026-11-30 16:17', 'related' => []],
            'letters' => [['who' => 'client', 'origin' => true, 'snippet' => 'Есть ли в наличии пульт…', 'files' => ['IMG_1.jpg']]],
            'positions' => [$pos(1, 'Пульт ревизии эскалатора SJEC разъем 10pin', null), $pos(2, 'Шкив зубчатый', null)],
        ];

        $this->assertSame('30.11 запрос по почте — текстом и 1 фото: 2 поз. (Пульт ревизии эскалатора SJEC разъем…, Шкив зубчатый), без артикулов. Клиент написал: «Есть ли в наличии пульт…»', RequestStoryService::opening($p));

        $p['request']['related'] = [['code' => 'M-2026-4384', 'relation' => 'родитель (эта — child)']];
        $p['positions'][1]['article'] = 'M01234';
        $this->assertStringStartsWith('30.11 продолжение заявки M-2026-4384, запрос по почте', RequestStoryService::opening($p));
        $this->assertStringContainsString(', с артикулами 1.', RequestStoryService::opening($p));

        // Позиций из письма нет (скопированы, добавлены менеджером) — не выдаём чужие позиции за просьбу клиента.
        $p['positions'] = [['n' => 24, 'name' => 'Плата Kone LCECPU561 (G06)', 'article' => null, 'active' => true, 'origin' => ['kind' => 'manual']]];
        $this->assertStringContainsString('позиции из письма в заявку не заведены. Клиент написал:', RequestStoryService::opening($p));
        $this->assertStringNotContainsString('LCECPU561', RequestStoryService::opening($p));
    }
}
