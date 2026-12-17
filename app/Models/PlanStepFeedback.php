<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Замечание менеджера «Шаг неверный» своими словами — что система не так поняла и как должно быть (01.12.2026), со
 * снимком картины, из которой построен шаг. Копится навсегда и разбирается пачками (plan:feedback): по замечаниям
 * правятся правила картины и промпты, замечание становится тестом. Отметка шага (PlanStepMark) — отдельно.
 */
class PlanStepFeedback extends Model
{
    public const NEW = 'new';

    /** Разобрано: что исправили (review_note — правка, коммит) или почему шаг был верным. */
    public const REVIEWED = 'reviewed';

    protected $table = 'plan_step_feedback';

    protected $fillable = ['request_id', 'user_id', 'step_key', 'verb', 'action', 'basis', 'reason_key', 'correct_verb', 'layer', 'comment', 'snapshot', 'status', 'review_note', 'reviewed_at'];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array', 'reviewed_at' => 'datetime',
            'correct_verb' => \App\Enums\StepVerb::class, 'layer' => \App\Enums\StepLayer::class,
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Снимок того, из чего построен шаг: долги, позиции, вопросы и слова сторон из переписки, документы, письма (суть).
     * Без писем целиком — по снимку видно, что система знала; полный текст — в заявке.
     */
    public static function snapshotOf(array $picture, array $step): array
    {
        $gists = (array) ($picture['dialog']['gists'] ?? []);

        return [
            'step' => array_intersect_key($step, array_flip(['verb', 'object', 'basis', 'comment', 'since'])),
            'status' => $picture['request']['status'] ?? null,
            'owed' => array_map(fn ($o) => array_intersect_key($o, array_flip(['key', 'who', 'to', 'what', 'since', 'positions', 'due'])), (array) ($picture['owed'] ?? [])),
            'positions' => array_map(fn ($p) => ['n' => $p['n'] ?? null, 'name' => mb_substr((string) ($p['name'] ?? ''), 0, 120), 'article' => $p['article'] ?? null,
                'active' => $p['active'] ?? null, 'state' => $p['state'] ?? null, 'state_label' => $p['state_label'] ?? null], (array) ($picture['positions'] ?? [])),
            'documents' => array_map(fn ($d) => array_intersect_key($d, array_flip(['type', 'number', 'at', 'total', 'versions', 'payment'])), (array) ($picture['documents'] ?? [])),
            'questions' => (array) ($picture['dialog']['questions'] ?? []),
            'claims' => (array) ($picture['dialog']['claims'] ?? []),
            'letters' => array_map(fn ($l) => ['at' => $l['at'] ?? null, 'who' => $l['who'] ?? null, 'request' => $l['request'] ?? null,
                'text' => mb_substr((string) ($gists[(string) ($l['id'] ?? '')] ?? $l['snippet'] ?? ''), 0, 300)], array_slice((array) ($picture['letters'] ?? []), -15)),
            'discrepancies' => (array) ($picture['discrepancies'] ?? []),
        ];
    }
}
