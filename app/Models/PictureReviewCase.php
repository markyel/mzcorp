<?php

namespace App\Models;

use App\Enums\StepLayer;
use App\Enums\StepVerb;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Случай на разбор куратору: чтение писем новой системой (v4) и её шаг на момент чтения; куратор исправляет ответы и
 * отмечает шаг (PictureReviewService). Совет нынешней системы на тот же момент (live_verb, step_verb) куратору не
 * показывается — по нему сравнение считается само.
 */
class PictureReviewCase extends Model
{
    /** Откуда случай — по приоритету очереди. */
    public const FEEDBACK = 'feedback';

    /** Новая и нынешняя система на один момент советуют разное. */
    public const DIFFER = 'differ';

    /** Новая система чего-то не видит: шаг «не видно» или ответ «не видно». */
    public const UNCLEAR = 'unclear';

    /** Менеджер после чтения сделал не то, что советовала новая система. */
    public const OTHER = 'other';

    /** Только у случаев до 18.12.2026: очередь строилась по советам нынешней системы. */
    public const LOSS = 'loss';

    /** Случайная выборка — только по ней считается доля верных шагов. */
    public const RANDOM = 'random';

    public const SOURCES = [
        self::FEEDBACK => 'замечание менеджера', self::DIFFER => 'системы разошлись', self::UNCLEAR => 'система не всё видит',
        self::OTHER => 'менеджер сделал другое', self::RANDOM => 'случайная', self::LOSS => 'потеря при нашем ходе',
    ];

    public const RIGHT = 'right';

    public const WRONG = 'wrong';

    /** По данным системы не понять, какой шаг верный: решает то, чего в ней нет (звонок, личная встреча). */
    public const UNSEEN = 'unseen';

    /** Не разобрали за неделю — место в очереди освобождается, в счёт не идёт. */
    public const EXPIRED = 'expired';

    public const VERDICTS = [self::RIGHT => 'всё верно', self::WRONG => 'есть ошибки', self::UNSEEN => 'не понять по данным'];

    /** Что система поняла не так в точке ленты — и к какому слою это относится. */
    public const WHATS = [
        'missed' => ['не заметила в письме', StepLayer::Reading],
        'misread' => ['неверно поняла письмо', StepLayer::Reading],
        'rule' => ['поняла верно, шаг выбрала не тот', StepLayer::Rule],
        'data' => ['неверные данные в системе', StepLayer::Fact],
    ];

    protected $fillable = ['request_id', 'source', 'picked_on', 'live_verb', 'step_verb', 'shadow_verb', 'basis', 'recommended_at', 'snapshot', 'feedback_id',
        'outcome_id', 'reading_id', 'reading_verb', 'reading_step', 'corrections', 'gold_answers', 'points', 'verdict', 'correct_verb', 'layer', 'note', 'reviewer_id', 'reviewed_at'];

    protected function casts(): array
    {
        return ['picked_on' => 'date', 'recommended_at' => 'datetime', 'reviewed_at' => 'datetime', 'snapshot' => 'array',
            'reading_verb' => StepVerb::class, 'reading_step' => 'array', 'corrections' => 'array', 'gold_answers' => 'array', 'points' => 'array',
            'step_verb' => StepVerb::class, 'correct_verb' => StepVerb::class, 'layer' => StepLayer::class];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function feedback(): BelongsTo
    {
        return $this->belongsTo(PlanStepFeedback::class, 'feedback_id');
    }

    /** Новое чтение писем (v4), которое куратор проверяет вместе с шагом. */
    public function reading(): BelongsTo
    {
        return $this->belongsTo(RequestReading::class, 'reading_id');
    }

    /** Верный шаг по вердикту; null — вердикта нет или «не понять по данным». Вердикт — о шаге новой системы. */
    public function rightVerb(): ?StepVerb
    {
        return match ($this->verdict) {
            self::RIGHT => $this->reading_verb,
            self::WRONG => $this->correct_verb,
            default => null,
        };
    }

    public function outcome(): BelongsTo
    {
        return $this->belongsTo(RequestStepOutcome::class, 'outcome_id');
    }
}
