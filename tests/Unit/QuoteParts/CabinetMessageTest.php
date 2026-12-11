<?php

namespace Tests\Unit\QuoteParts;

use App\Services\QuoteParts\QuotePartsRfqService;
use PHPUnit\Framework\TestCase;

/**
 * Поставщикам в кабинете QuoteParts письма нет: дописанное менеджером во вступление и заключение уходит сообщением
 * запроса (M05100, 11.12.2026: «We need the price specifically for manufacturer BRUGG.» до YuanQi и OSS не дошло).
 */
class CabinetMessageTest extends TestCase
{
    private function edits(array $over = []): array
    {
        return $over + [
            'intro_ru' => QuotePartsRfqService::LETTER_INTRO_RU, 'intro_en' => QuotePartsRfqService::LETTER_INTRO_EN,
            'closing_ru' => QuotePartsRfqService::LETTER_CLOSING_RU, 'closing_en' => QuotePartsRfqService::LETTER_CLOSING_EN,
        ];
    }

    public function test_line_added_to_the_intro_goes_to_the_cabinet(): void
    {
        $edits = $this->edits(['intro_en' => QuotePartsRfqService::LETTER_INTRO_EN."\nWe need the price specifically for manufacturer BRUGG."]);

        $this->assertSame('We need the price specifically for manufacturer BRUGG.', QuotePartsRfqService::cabinetMessage('', $edits));
    }

    public function test_untouched_letter_adds_nothing_and_the_note_stays(): void
    {
        $this->assertSame('', QuotePartsRfqService::cabinetMessage('', $this->edits()));
        $this->assertSame('Срочно', QuotePartsRfqService::cabinetMessage(' Срочно ', $this->edits()));
    }

    public function test_russian_additions_when_english_is_untouched(): void
    {
        $edits = $this->edits(['closing_ru' => QuotePartsRfqService::LETTER_CLOSING_RU."\nНужен оригинал, не аналог."]);

        $this->assertSame("Нужен 1 шт.\nНужен оригинал, не аналог.", QuotePartsRfqService::cabinetMessage('Нужен 1 шт.', $edits));
    }
}
