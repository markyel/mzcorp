<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Разбор заявки, закрытой потерей без КП и номера 1С (App\Services\Analytics\LossReviewService). */
class LossReview extends Model
{
    protected $fillable = [
        'request_id', 'manager_id', 'closed_at', 'auto_group', 'auto_kind', 'reasons', 'facts',
        'manual_group', 'manual_kind', 'manual_note', 'manual_by_user_id', 'manual_at', 'computed_at',
    ];

    protected $casts = [
        'closed_at' => 'datetime', 'manual_at' => 'datetime', 'computed_at' => 'datetime',
        'reasons' => 'array', 'facts' => 'array',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function manualBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manual_by_user_id');
    }

    /** Итоговая группа: правка руководителя главнее правил. */
    public function group(): string
    {
        return $this->manual_group ?: $this->auto_group;
    }

    public function kind(): ?string
    {
        return $this->manual_group ? $this->manual_kind : $this->auto_kind;
    }
}
