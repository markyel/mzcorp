<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Скан анкеты, которую клиент заполнил на бумаге: страница файла — одна анкета. CRM читает её (answers), сотрудник
 * проверяет, и она становится обычной анкетой (survey_id). Убранный по ошибке скан остаётся на диске (soft delete).
 */
class CalendarGiftSurveyScan extends Model
{
    use SoftDeletes;

    /** Закрытый диск: в анкете персональные данные, файл отдаёт только CalendarSurveyScanController. */
    public const DISK = 'local';

    /** Загружен до того, как CRM научилась читать. */
    public const STATUS_NEW = 'new';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_READ = 'read';

    public const STATUS_NOT_FORM = 'not_form';

    public const STATUS_FAILED = 'failed';

    /** Проверен и сохранён анкетой. */
    public const STATUS_SAVED = 'saved';

    /** Читаем дольше — считаем, что чтение оборвалось, и даём повторить. */
    private const STUCK_MINUTES = 15;

    protected $attributes = ['status' => self::STATUS_NEW, 'page' => 1];

    protected $fillable = ['campaign', 'path', 'name', 'mime', 'size', 'sha1', 'uploaded_by_user_id', 'page', 'status', 'answers', 'read_at', 'survey_id'];

    protected $casts = ['answers' => 'array', 'read_at' => 'datetime', 'page' => 'integer'];

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('campaign', (string) config('services.calendar_gift.campaign'));
    }

    /** Ещё не стали анкетами. */
    public function scopeUnsaved(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_SAVED);
    }

    public function isReading(): bool
    {
        return $this->status === self::STATUS_QUEUED && $this->updated_at?->gt(now()->subMinutes(self::STUCK_MINUTES));
    }

    /** Страница картинкой, верхом вверх, — рядом с ней сотрудник проверяет ответы. */
    public function pagePath(): string
    {
        return dirname($this->path).'/pages/'.$this->id.'.jpg';
    }
}
