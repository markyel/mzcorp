<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Движение календарей: пришёл тираж, привезли партию в офис, вернули, списали. Выдача — не здесь, а в записи получателя. */
class CalendarGiftStockMove extends Model
{
    public const RECEIVED = 'received';

    public const TO_OFFICE = 'to_office';

    public const TO_WAREHOUSE = 'to_warehouse';

    public const LOST_OFFICE = 'lost_office';

    public const LOST_WAREHOUSE = 'lost_warehouse';

    public const KINDS = [
        self::TO_OFFICE => 'Привезли в офис',
        self::TO_WAREHOUSE => 'Вернули на склад',
        self::LOST_OFFICE => 'Списали в офисе',
        self::LOST_WAREHOUSE => 'Списали на складе',
        self::RECEIVED => 'Пришли на склад',
    ];

    /** Как меняет остаток: [склад, офис]. */
    public const EFFECT = [
        self::RECEIVED => [1, 0],
        self::TO_OFFICE => [-1, 1],
        self::TO_WAREHOUSE => [1, -1],
        self::LOST_OFFICE => [0, -1],
        self::LOST_WAREHOUSE => [-1, 0],
    ];

    protected $fillable = ['campaign', 'kind', 'quantity', 'moved_on', 'note', 'user_id', 'cancelled_at', 'cancelled_by_user_id'];

    protected $casts = ['quantity' => 'integer', 'moved_on' => 'date:Y-m-d', 'cancelled_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('campaign', (string) config('services.calendar_gift.campaign'));
    }

    public function label(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
