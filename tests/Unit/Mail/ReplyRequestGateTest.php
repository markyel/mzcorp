<?php

namespace Tests\Unit\Mail;

use App\Services\Mail\Routing\ReplyRequestGate;
use PHPUnit\Framework\TestCase;

/** Ответ на наше письмо вне заявок: заявка — только если в нём есть что продавать (MZ2026-05813, 16.12.2026). */
class ReplyRequestGateTest extends TestCase
{
    public function test_thanks_and_accounting_replies_have_nothing_to_sell(): void
    {
        $this->assertFalse(ReplyRequestGate::sellable('спасибо', 'Re: Запрос акта сверки ООО "ПроектСервис"', []));
        $this->assertFalse(ReplyRequestGate::sellable("Получили, спасибо!\n\nС уважением, Вера Зимина\nОтдел снабжения\nТел.: +7 (3462) 55-04-94 доб.906, моб. 8 922 786 23 37\nр/счет 40702810123450001234, ИНН 7702123456",
            'Re: для бухгалтерии ООО "Мой лифт"', []));
        $this->assertFalse(ReplyRequestGate::sellable('Направляем подписанный акт', 'Re: Акт сверки', ['Акт сверки 2026.pdf', 'УПД_123.pdf']));
        $this->assertFalse(ReplyRequestGate::sellable('Добрый день, договор во вложении. 16.12.2026г', 'RE: Договор_АО Соломон', ['Договор поставки.docx']));
    }

    public function test_reply_to_our_quote_or_a_new_ask_is_a_request(): void
    {
        // Ответ на наше КП из 1С письмом — номер КП в теме.
        $this->assertTrue(ReplyRequestGate::sellable('Согласны, ждём', 'RE: 375314', []));
        $this->assertTrue(ReplyRequestGate::sellable('Оплатили', 'RE: 12760', []));
        $this->assertTrue(ReplyRequestGate::sellable('Прошу выставить счёт на 5 штук', 'Re: Кнопки - статус', []));
        $this->assertTrue(ReplyRequestGate::sellable('А есть ещё KM713160G02?', 'Re: уточнение', []));
        $this->assertTrue(ReplyRequestGate::sellable('Нужен M12345 — 2 шт', 'Re: письмо', []));
        $this->assertTrue(ReplyRequestGate::sellable('Какая цена на двигатель?', 'Re: Двигатель привода дверей Doppler', []));
        $this->assertTrue(ReplyRequestGate::sellable('', 'Re: письмо', ['IMG_2031.jpg']));
    }
}
