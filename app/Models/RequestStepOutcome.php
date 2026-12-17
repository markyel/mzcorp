<?php

namespace App\Models;

use App\Enums\StepOutcome;
use App\Enums\StepVerb;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Совет системы «следующий шаг» и чем он кончился (StepOutcomeService): сделал ли менеджер рекомендованное — сигнал,
 * который не нужно спрашивать у менеджера.
 */
class RequestStepOutcome extends Model
{
    /** next_verb, когда шаг сняло закрытие заявки. */
    public const CLOSED = 'заявка закрыта';

    protected $fillable = ['request_id', 'manager_id', 'step_key', 'verb', 'step_verb', 'acts', 'basis', 'recommended_at', 'superseded_at',
        'next_verb', 'outcome', 'actual', 'resolved_at'];

    protected function casts(): array
    {
        return ['acts' => 'boolean', 'step_verb' => StepVerb::class, 'outcome' => StepOutcome::class, 'actual' => 'array',
            'recommended_at' => 'datetime', 'superseded_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }
}
