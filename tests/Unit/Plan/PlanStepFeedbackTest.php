<?php

namespace Tests\Unit\Plan;

use App\Models\PlanStepFeedback;
use Tests\TestCase;

/** Снимок картины к замечанию «Шаг неверный» — то, из чего построен шаг, без лишнего. */
class PlanStepFeedbackTest extends TestCase
{
    public function test_the_snapshot_keeps_what_the_step_was_built_from(): void
    {
        $picture = [
            'request' => ['status' => 'under_review'],
            'owed' => [['key' => 'ai:q:1', 'who' => 'we', 'to' => 'client', 'what' => 'ответ на вопрос клиента: Выставьте счет', 'since' => '2026-11-12 10:44', 'positions' => [], 'detail' => 'длинно']],
            'positions' => [['n' => 1, 'name' => 'Дисплей OTIS', 'article' => 'FAA25000DG3', 'active' => true, 'state' => 'quoted', 'state_label' => 'в КП', 'asked' => [['supplier' => 'X']]]],
            'documents' => [['type' => 'КП', 'number' => '373504', 'at' => '2026-11-12 13:14', 'total' => 128144.06, 'lines' => 3]],
            'dialog' => ['gists' => ['2' => 'КП направлено собственнику'], 'questions' => [['q' => 'Выставьте счет']], 'claims' => [['kind' => 'передали на согласование']]],
            'letters' => [['id' => 1, 'at' => '2026-11-12 10:44', 'who' => 'client', 'snippet' => 'Выставьте счет'], ['id' => 2, 'at' => '2026-11-16 06:25', 'who' => 'client', 'snippet' => 'полный текст']],
            'discrepancies' => [],
        ];
        $s = PlanStepFeedback::snapshotOf($picture, ['verb' => 'Выставить счёт', 'object' => 'на 2 дисплея', 'basis' => 'Клиент 12.11 просит счёт', 'acts' => true]);

        $this->assertSame(['verb' => 'Выставить счёт', 'object' => 'на 2 дисплея', 'basis' => 'Клиент 12.11 просит счёт'], $s['step']);
        $this->assertArrayNotHasKey('detail', $s['owed'][0]);
        $this->assertArrayNotHasKey('asked', $s['positions'][0]);
        $this->assertArrayNotHasKey('lines', $s['documents'][0]);
        $this->assertSame('КП направлено собственнику', $s['letters'][1]['text']);
        $this->assertSame('передали на согласование', $s['claims'][0]['kind']);
    }
}
