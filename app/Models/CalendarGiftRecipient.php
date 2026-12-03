<?php

namespace App\Models;

use App\Enums\MessengerChannel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Получатель фирменного календаря — подписчик канала, записавшийся через бота (App\Services\CalendarGift). */
class CalendarGiftRecipient extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_SENT = 'sent';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_NEW => 'записан', self::STATUS_SENT => 'передан', self::STATUS_CANCELLED => 'отменён'];

    /** Отменена сама: записался и отписался от канала (решение заказчика 03.12.2026), получателю написал бот. */
    public const CANCEL_UNSUBSCRIBED = 'unsubscribed';

    /** Отменена вручную в разделе. */
    public const CANCEL_MANUAL = 'manual';

    public const CANCEL_REASONS = [self::CANCEL_UNSUBSCRIBED => 'отписался от канала', self::CANCEL_MANUAL => 'вручную'];

    /** Самовывоз из офиса. */
    public const DELIVERY_PICKUP = 'pickup';

    /** Вместе с очередным заказом клиента. */
    public const DELIVERY_WITH_ORDER = 'with_order';

    /** Как получить календарь — условия кампании (решение заказчика 30.11.2026): других способов нет. */
    public const DELIVERIES = [self::DELIVERY_PICKUP => 'самовывоз', self::DELIVERY_WITH_ORDER => 'с очередным заказом'];

    protected $fillable = [
        'campaign', 'messenger_chat_id', 'channel', 'external_user_id', 'contact_name', 'company_name', 'phone', 'address',
        'organization_id', 'status', 'consent_at', 'subscribed', 'subscription_checked_at', 'sent_at', 'note', 'delivery',
        'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'channel' => MessengerChannel::class,
        'consent_at' => 'datetime',
        'subscribed' => 'boolean',
        'subscription_checked_at' => 'datetime',
        'sent_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(MessengerChat::class, 'messenger_chat_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function cancelReasonLabel(): ?string
    {
        return $this->cancel_reason !== null ? (self::CANCEL_REASONS[$this->cancel_reason] ?? $this->cancel_reason) : null;
    }

    public function deliveryLabel(): string
    {
        return self::DELIVERIES[$this->delivery] ?? 'не выбрано';
    }

    /** Адрес самовывоза — офис компании (config services.company.brand_address). */
    public static function pickupAddress(): string
    {
        return (string) config('services.calendar_gift.pickup_address') ?: (string) config('services.company.brand_address');
    }
}
