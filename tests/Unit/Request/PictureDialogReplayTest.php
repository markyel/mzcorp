<?php

namespace Tests\Unit\Request;

use App\Services\Request\Picture\PictureDialogReplay;
use PHPUnit\Framework\TestCase;

/** Экзамен разбора переписки: открытые вопросы сравниваются по письмам, как их берут долги картины. */
class PictureDialogReplayTest extends TestCase
{
    public function test_open_questions_are_compared_by_letter_without_quote_asks_and_linked_letters(): void
    {
        $q = fn (int $i, string $from, string $to, string $text, ?int $answer = null, array $positions = []) => ['i' => $i, 'from' => $from, 'to' => $to, 'q' => $text, 'answer_i' => $answer, 'positions' => $positions];
        $corpus = ['MZ1' => ['letters' => [['i' => 0, 'request' => null], ['i' => 1, 'request' => null], ['i' => 2, 'request' => 'MZ0'], ['i' => 3, 'request' => null]]]];
        $gold = ['MZ1' => ['questions' => [
            $q(0, 'клиент', 'мы', 'КП на пульт'),                          // просьба о КП — ведут правила по позициям
            $q(1, 'мы', 'клиент', 'Фото пульта', null, [1]),
            $q(1, 'мы', 'клиент', 'Длина каната', null, [2]),              // вторая просьба того же письма
            $q(2, 'мы', 'клиент', 'Вопрос из связанной заявки'),
            $q(3, 'мы', 'клиент', 'Выставляем счёт?', 4),
        ]]];
        $test = ['MZ1' => ['questions' => [
            $q(1, 'мы', 'клиент', 'Фото пульта и длина каната', null, [1, 2]),
            $q(2, 'мы', 'клиент', 'Вопрос из связанной заявки'),
            $q(3, 'мы', 'клиент', 'Выставляем счёт?'),                      // ответ был — «открыт» зря
        ]]];

        $res = PictureDialogReplay::compare($gold, $test, $corpus);

        $this->assertSame(['tp' => 1, 'fn' => 0, 'fp' => 1], $res['dirs']['мы>клиент']);
        $this->assertSame(1, $res['positions']['same']);
        $this->assertArrayNotHasKey('клиент>мы', $res['dirs']);
    }
    public function test_client_quote_asks_are_led_by_positions_but_invoice_requests_are_not(): void
    {
        $ask = fn (string $q) => \App\Services\Request\Picture\RequestPictureDialog::isQuoteAsk($q);
        $this->assertTrue($ask('Можете поставить 2 платы LCECPU375?'));
        $this->assertTrue($ask('Нужен редуктор главного привода'));
        $this->assertTrue($ask('Стоимость и сроки поставки фотобарьера'));
        $this->assertTrue($ask('Сможете привезти лебёдку с такими характеристиками (см. фото)?')); // MZ2026-02470
        $this->assertTrue($ask('Запрос на 1 шт. M32149')); // MZ2026-03726
        $this->assertFalse($ask('Запрос документов по сертификации'));
        $this->assertFalse($ask('Цена на двигатель с доставкой и счёт'));
        $this->assertFalse($ask('Когда можно забрать мотор?'));
        $this->assertFalse($ask('Подойдёт ли комплект M10046?'));
    }
}
