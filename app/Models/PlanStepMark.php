<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Отметка менеджера по шагу «Моего плана» — см. App\Services\Plan\PlanMarkService. */
class PlanStepMark extends Model
{
    /** Начал делать (открыл заявку из плана) — шаг ждёт, когда система увидит результат. */
    public const STARTED = 'started';

    /** Сделал вне системы (позвонил, написал в мессенджер) — шаг скрыт до следующего события. */
    public const OFFLINE = 'offline';

    /** Отложил — до времени или в конец списка. */
    public const POSTPONED = 'postponed';

    /** Неверно — уходит РОПу на разбор. */
    public const WRONG = 'wrong';

    protected $fillable = ['request_id', 'user_id', 'step_key', 'kind', 'reason', 'until'];

    protected function casts(): array
    {
        return ['until' => 'datetime'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
