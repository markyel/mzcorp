<?php

namespace Tests\Unit\Request;

use App\Services\Request\Reading\RequestFacts;
use PHPUnit\Framework\TestCase;

/**
 * Подпись не попадает в текст для чтения: из неё модель вычитывала «просьбы», которых в письме нет.
 */
class ReadingSignatureTest extends TestCase
{
    public function test_an_accounting_note_in_the_signature_is_dropped(): void
    {
        $text = "Добрый день! Нужна стоимость и срок поставки\n1. Электромагнитный пускатель + фильтр к нему по 1шт\n2. Плата RS-14 - 1шт. Фотографии прилагаю.\n\n\n"
            ."-- \nС уважением,\nИванов Иван\n+70000000000\n\nПередайте пожалуйста в Вашу бухгалтерию!\nООО \"ПРИМЕР\"\n"
            ."наш номер ID для подключения ЭДО 2AEE5E5A4D4-B5AA-4696-B57C-E9DF1D319C77\nПросьба направить нам Приглашение на обмен электронными документами.";

        $clean = RequestFacts::withoutSignatures($text);

        $this->assertStringContainsString('Плата RS-14 - 1шт', $clean);
        $this->assertStringNotContainsString('Приглашение', $clean);
        $this->assertStringNotContainsString('С уважением', $clean);
        // Срезанное лента показывает куратору свёрнутым — оно должно быть целиком.
        $cut = RequestFacts::splitSignatures($text)['cut'];
        $this->assertStringStartsWith('С уважением,', $cut);
        $this->assertStringEndsWith('Приглашение на обмен электронными документами.', $cut);
    }

    public function test_a_forwarded_request_below_the_signature_stays(): void
    {
        $text = "Добрый день, интересует\nПлата KONE PCB781383H03 1шт\nВ счет просим включить доставку\n\nС Уважением к Вам и Вашему бизнесу,\nНачальник участка\nТел.: 8-900-000-00-00\n"
            ."От кого: ООО Пример <a@example.ru>\nКому: Менеджер <b@example.ru>\nДата: Среда, 16 декабря 2026\nТема: Fwd: Запрос КП\n\n"
            ."-------- Пересылаемое сообщение --------\nОт кого: Александр <c@example.ru>\nКому: a@example.ru\nТема: Запрос КП на ремонт лифта\n"
            ."Добрый день! Прошу Вас сделать коммерческое предложение на ремонт лифта\n\nС уважением,\nАлександр\nТел. 8-900-111-11-11";

        $clean = RequestFacts::withoutSignatures($text);

        $this->assertStringContainsString('Плата KONE PCB781383H03 1шт', $clean);
        $this->assertStringContainsString('Прошу Вас сделать коммерческое предложение на ремонт лифта', $clean);
        $this->assertStringNotContainsString('Начальник участка', $clean);
        $this->assertStringNotContainsString('8-900-111-11-11', $clean);
    }

    public function test_blank_lines_and_a_dangling_separator_are_tidied(): void
    {
        $nb = "\u{00A0}";
        $this->assertSame("Пришлите фото", RequestFacts::withoutSignatures("Пришлите фото\n\n--\nС уважением / With best regards, Дмитрий"));
        $this->assertSame("Фото прилагаю.", RequestFacts::withoutSignatures("Фото прилагаю.\n{$nb}\n {$nb}\n\n{$nb}\n--{$nb}\nС уважением,\nИван\nТел. 1"));
        $this->assertSame('Цена 10 -- 12 тыс', RequestFacts::withoutSignatures('Цена 10 -- 12 тыс'));
    }

    public function test_a_short_letter_is_left_alone(): void
    {
        $this->assertSame("Спасибо, ждём счёт\nС уважением, Иван", RequestFacts::withoutSignatures("Спасибо, ждём счёт\nС уважением, Иван"));
        $this->assertSame('', RequestFacts::withoutSignatures(''));
    }
}
