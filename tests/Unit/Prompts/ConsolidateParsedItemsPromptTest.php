<?php

namespace Tests\Unit\Prompts;

use App\Prompts\Mail\ConsolidateParsedItemsPrompt;
use Tests\TestCase;

/** Количество кандидатов в промпте консолидации — без потери нулей (MZ2026-02199: 30 → 3, 40 → 4). */
class ConsolidateParsedItemsPromptTest extends TestCase
{
    public function test_quantities_keep_their_zeros(): void
    {
        $msg = ConsolidateParsedItemsPrompt::userMessage('Тема', 'Текст', null, [
            ['index' => 0, 'source' => 'text', 'name' => 'Башмачок ДШ', 'qty' => 30.0, 'unit' => 'шт.'],
            ['index' => 1, 'source' => 'text', 'name' => 'Проволока', 'qty' => 4650, 'unit' => 'кг'],
            ['index' => 2, 'source' => 'text', 'name' => 'Канат', 'qty' => 12.5, 'unit' => 'м'],
            ['index' => 3, 'source' => 'text', 'name' => 'Ролик', 'qty' => 1000, 'unit' => 'шт.'],
        ]);
        $this->assertStringContainsString('кол-во: 30 шт.', $msg);
        $this->assertStringContainsString('кол-во: 4650 кг', $msg);
        $this->assertStringContainsString('кол-во: 12.5 м', $msg);
        $this->assertStringContainsString('кол-во: 1000 шт.', $msg);
    }
}
