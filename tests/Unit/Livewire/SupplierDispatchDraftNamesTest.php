<?php

namespace Tests\Unit\Livewire;

use App\Livewire\Requests\SupplierDispatchPanel;
use PHPUnit\Framework\TestCase;

/**
 * MZ2026-04803 (09.12.2026): менеджер исправил название позиции в карточке, а черновик запроса поставщикам подставлял
 * старое название и его английский перевод — письмо уходило со старым. У админа (без черновика) — новое.
 */
class SupplierDispatchDraftNamesTest extends TestCase
{
    private const OLD = 'Отводной блок противовеса D480*7*d8мм, посадочный вал D60мм';

    private const NEW = 'Отводной блок D480x7xd8mm, подшипник 6312, width 110mm, groove pitch 13mm';

    public function test_a_name_changed_in_the_card_after_the_draft_is_not_restored(): void
    {
        $draft = ['baseNames' => [39870 => self::OLD, 40169 => 'Подшипник 6312 RZ'], 'editedNames' => [39870 => 'Блок отводной', 40169 => 'Подшипник 6312 RZ']];

        $this->assertSame([39870], SupplierDispatchPanel::renamedSinceDraft($draft, [39870 => self::NEW, 40169 => 'Подшипник 6312 RZ']));
        // Название в карточке то же — правка менеджера в письме остаётся.
        $this->assertSame([], SupplierDispatchPanel::renamedSinceDraft($draft, [39870 => self::OLD, 40169 => 'Подшипник 6312 RZ']));
    }

    public function test_a_draft_saved_before_the_mark_is_checked_by_its_russian_name(): void
    {
        $legacy = ['editedNames' => [39870 => self::OLD], 'editedNamesEn' => [39870 => 'Deflector sheave D=480 mm, d=8 mm']];

        $this->assertSame([39870], SupplierDispatchPanel::renamedSinceDraft($legacy, [39870 => self::NEW]));
        $this->assertSame([], SupplierDispatchPanel::renamedSinceDraft($legacy, [39870 => self::OLD, 50000 => 'Новая позиция']));
    }
}
