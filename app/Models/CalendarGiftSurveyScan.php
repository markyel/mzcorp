<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Скан анкеты, которую клиент заполнил на бумаге. Убранный по ошибке остаётся на диске (soft delete). */
class CalendarGiftSurveyScan extends Model
{
    use SoftDeletes;

    /** Закрытый диск: в анкете персональные данные, файл отдаёт только CalendarSurveyScanController. */
    public const DISK = 'local';

    protected $fillable = ['campaign', 'path', 'name', 'mime', 'size', 'sha1', 'uploaded_by_user_id'];

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('campaign', (string) config('services.calendar_gift.campaign'));
    }
}
