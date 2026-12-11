<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Отметка по результатам мониторинга IQOT (IqotFeedbackService): «не тот товар» по источнику, «сомнительно» по
 * позиции (автоматом), «верно» — отмена своей отметки. Статус и итог перепроверки — из GET …/feedback.
 */
class IqotMonitoringFeedback extends Model
{
    protected $table = 'iqot_monitoring_feedback';

    public const VERDICT_WRONG_PRODUCT = 'wrong_product';

    /** Товар тот, цена не та (устарела, изменилась) — 11.12.2026; в IQOT — wrong_price. */
    public const VERDICT_WRONG_PRICE = 'wrong_price';

    public const VERDICT_OK = 'ok';

    public const VERDICT_DOUBTFUL = 'doubtful';

    /** Статусы IQOT — подписи для карточки. */
    public const STATUS_LABELS = [
        'checking' => 'перепроверяется',
        'confirmed' => 'ошибка подтверждена — снято у всех',
        'not_confirmed' => 'IQOT ошибку не нашёл — у нас скрыто',
        'not_checked' => 'не перепроверено (сайт недоступен) — у нас скрыто',
        'recorded' => 'отметка принята',
        'withdrawn' => 'отменено',
        'done' => 'перепроверено',
    ];

    protected $fillable = [
        'catalog_item_id', 'client_ref', 'source_id', 'verdict', 'comment', 'auto', 'user_id',
        'feedback_id', 'status', 'result', 'error', 'sent_at', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'auto' => 'boolean',
            'result' => 'array',
            'sent_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ($this->error ? 'не отправлено: '.$this->error : 'отправлено');
    }
}
