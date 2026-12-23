<?php

namespace Tests\Unit\QuoteParts;

use App\Livewire\Suppliers\SupplierCard;
use PHPUnit\Framework\TestCase;

/** Язык контакта в карточке поставщика: Dynatech 21.12.2026 — компания английская, контакты остались русскими. */
class SupplierCardContactLanguageTest extends TestCase
{
    private function row(string $email, ?string $locale): array
    {
        return ['email' => $email, 'name' => 'Имя', 'phone' => '', 'topics' => ['quoting'], 'locale' => $locale];
    }

    public function test_only_a_changed_language_is_sent(): void
    {
        $known = SupplierCard::contactLanguages(['contacts' => [
            ['email' => 'A@x.example', 'locale' => 'ru'], ['email' => 'b@x.example', 'locale' => 'ru'],
        ]]);

        $sent = SupplierCard::contactsPayload([$this->row('a@x.example', 'en'), $this->row('b@x.example', 'ru'), $this->row('new@x.example', 'en')], $known);

        $this->assertSame('en', $sent[0]['locale']);
        $this->assertArrayNotHasKey('locale', $sent[1]);
        $this->assertSame('en', $sent[2]['locale']);
        $this->assertSame([1, 2, 3], array_column($sent, 'position'));
        $this->assertArrayNotHasKey('phone', $sent[0]);
    }

    public function test_an_unknown_language_is_not_sent(): void
    {
        $this->assertArrayNotHasKey('locale', SupplierCard::contactsPayload([$this->row('a@x.example', 'de')], [])[0]);
    }

    /** 23.12.2026: галочка «Писать всем контактам на одном языке» — язык профиля или «каждому на его языке». */
    public function test_letter_language_is_sent_only_when_one_language_for_all_is_on(): void
    {
        $this->assertSame('en', SupplierCard::letterLocalePayload(true, 'en'));
        $this->assertNull(SupplierCard::letterLocalePayload(false, 'en'));
        $this->assertNull(SupplierCard::letterLocalePayload(true, ''));
    }
}
