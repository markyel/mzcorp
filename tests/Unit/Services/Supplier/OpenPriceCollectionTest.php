<?php

namespace Tests\Unit\Services\Supplier;

use App\Mail\OpenPriceCollectionMail;
use App\Models\Request;
use App\Services\Supplier\OpenPriceCollection;
use Tests\TestCase;

/**
 * Сбор цен по закрытой заявке (MZ2026-03813, 09.12.2026): клиент отказался, а поставщики готовили цены на лебёдку и
 * получали напоминания. Только новая номенклатура и только те, кто ещё не ответил.
 */
class OpenPriceCollectionTest extends TestCase
{
    public function test_only_drafts_still_awaited_count(): void
    {
        // Снимок MZ2026-03813: [QP-THANZ5] — один поставщик отказал, второй задал вопрос.
        $snapshot = ['suppliers' => [
            ['external_id' => 'org:1', 'lines' => [['code' => 'T-DIPBHZ', 'name' => 'Winch', 'name_ru' => 'лебёдка Forvorda GETM3.5DF', 'draft' => true, 'status' => 'declined']]],
            ['external_id' => 'org:2', 'lines' => [['code' => 'T-DIPBHZ', 'name' => 'Winch', 'name_ru' => 'лебёдка Forvorda GETM3.5DF', 'draft' => true, 'status' => 'question']]],
            // Позиция каталога — цена нужна каталогу и без заявки.
            ['external_id' => 'org:3', 'lines' => [['code' => 'M12534', 'name' => 'КВШ', 'draft' => false, 'status' => 'pending']]],
        ]];

        $this->assertSame(['items' => ['T-DIPBHZ' => 'лебёдка Forvorda GETM3.5DF'], 'keys' => ['org:2']], OpenPriceCollection::awaitedDrafts($snapshot));
        $this->assertSame(['items' => [], 'keys' => []], OpenPriceCollection::awaitedDrafts(['suppliers' => [
            ['external_id' => 'org:1', 'lines' => [['code' => 'T-DIPBHZ', 'draft' => true, 'status' => 'withdrawn']]],
        ]]));
    }

    public function test_the_manager_letter_names_the_items_and_links_to_the_suppliers_tab(): void
    {
        $r = new Request(['internal_code' => 'MZ2026-03813']);
        $r->id = 22459;
        $html = (new OpenPriceCollectionMail($r, [['item' => 'лебёдка Forvorda GETM3.5DF', 'suppliers' => ['Ningbo Lift'], 'via' => 'QuoteParts [QP-THANZ5]']]))->render();

        $this->assertStringContainsString('MZ2026-03813', $html);
        $this->assertStringContainsString('лебёдка Forvorda GETM3.5DF', $html);
        $this->assertStringContainsString('tab=suppliers', $html);
    }
}
