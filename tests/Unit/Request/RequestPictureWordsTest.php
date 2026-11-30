<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\RequestPictureWords;
use PHPUnit\Framework\TestCase;

/** Слова картины для менеджера: «Сводка» и основание шага без служебных формулировок. */
class RequestPictureWordsTest extends TestCase
{
    private function picture(): array
    {
        $pos = fn (int $n, string $name, string $state, array $missing = [], ?string $article = null) => ['n' => $n, 'name' => $name, 'active' => true, 'state' => $state,
            'article' => $article, 'identification' => $missing ? ['missing' => $missing] : null];

        return [
            'positions' => [$pos(1, 'Пульт ревизии эскалатора SJEC разъем 10pin', 'matched'), $pos(2, 'Шкив зубчатый электродвигателя АИР-71В8У2', 'unmatched', ['Диаметр и ручьи', 'Профиль канавки']),
                $pos(3, 'Пульт управления лифтом', 'unmatched')],
            'owed' => [
                ['key' => 'quote', 'who' => 'we', 'to' => 'client', 'what' => 'КП по позициям 1', 'since' => '2026-11-30 16:18', 'positions' => [1], 'detail' => null],
                ['key' => 'identify', 'who' => 'we', 'to' => 'client', 'what' => 'опознать позиции 2', 'since' => '2026-11-30 16:18', 'positions' => [2], 'detail' => null],
                ['key' => 'ai:q:9', 'who' => 'client', 'to' => 'we', 'what' => 'ответ на наш вопрос: Пришлите фото ответного разъема', 'since' => '2026-11-30 17:00', 'positions' => [3], 'detail' => null],
            ],
        ];
    }

    public function test_owed_lines_say_who_and_what_with_position_names(): void
    {
        $p = $this->picture();

        $this->assertSame(['who' => 'Мы', 'text' => 'КП: 1 — Пульт ревизии эскалатора SJEC разъем 10pin'], RequestPictureWords::owed($p['owed'][0], $p));
        $this->assertSame('Ответ на наш вопрос «Пришлите фото ответного разъема» (поз. 3)', RequestPictureWords::owed($p['owed'][2], $p)['text']);
        $this->assertSame('Клиент', RequestPictureWords::owed($p['owed'][2], $p)['who']);
    }

    public function test_positions_basis_goes_by_stages(): void
    {
        $this->assertSame(
            "Готово к КП: 1 — Пульт ревизии эскалатора SJEC разъем 10pin\n"
            ."Опознать: 2 — Шкив зубчатый электродвигателя АИР-71В8У2 (нужны: диаметр и ручьи, профиль канавки)\n"
            .'Ждём клиента: 3 — Пульт управления лифтом — «Пришлите фото ответного разъема», спросили 30.11.26 17:00',
            RequestPictureWords::positionsBasis($this->picture()),
        );
    }
}
