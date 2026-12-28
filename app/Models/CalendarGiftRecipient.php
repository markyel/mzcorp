<?php

namespace App\Models;

use App\Enums\MessengerChannel;
use App\Support\LegalForm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Получатель фирменного календаря (App\Services\CalendarGift): подписчик канала, записавшийся через бота, или клиент,
 * которому календарь отдал сотрудник без списка (source = manager; мессенджера у такой записи нет).
 */
class CalendarGiftRecipient extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_SENT = 'sent';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_NEW => 'записан', self::STATUS_SENT => 'выдан', self::STATUS_CANCELLED => 'отменён'];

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

    /** Записался сам через бота. */
    public const SOURCE_BOT = 'bot';

    /** Без списка: анкету на клиента заполнил сотрудник. */
    public const SOURCE_MANAGER = 'manager';

    /** Склад положил в заказ, а записи по этому счёту не было. */
    public const SOURCE_WAREHOUSE = 'warehouse';

    /** Мессенджеров нет — записался сам, заполнив анкету на myzipcalendar.ru/anketa (28.12.2026). */
    public const SOURCE_SURVEY = 'survey';

    public const SOURCES = [self::SOURCE_BOT => 'через бота', self::SOURCE_MANAGER => 'без списка', self::SOURCE_WAREHOUSE => 'по списку склада', self::SOURCE_SURVEY => 'по анкете'];

    /** Записались сами — в отличие от записей сотрудников и склада. */
    public const SELF_SOURCES = [self::SOURCE_BOT, self::SOURCE_SURVEY];

    /** Откуда взят выданный календарь (issued_from, остатки — CalendarStock): отдали в офисе в руки. */
    public const FROM_OFFICE = 'office';

    /** Уехал с заказом, который отправляли из офиса. */
    public const FROM_OFFICE_ORDER = 'office_order';

    /** Уехал с заказом со склада. */
    public const FROM_WAREHOUSE = 'warehouse';

    /** Кто выдаёт календари: ищет по коду, отмечает выдачу, вносит список склада, выдаёт без списка. */
    public const ISSUE_ROLES = ['manager', 'head_of_sales', 'secretary', 'director', 'admin'];

    /** Кто ведёт раздачу целиком: рассылает уведомления, меняет статусы, отменяет, выгружает список. */
    public const MANAGE_ROLES = ['head_of_sales', 'secretary', 'director', 'admin'];

    protected $fillable = [
        'campaign', 'messenger_chat_id', 'channel', 'external_user_id', 'contact_name', 'company_name', 'phone', 'address',
        'organization_id', 'status', 'consent_at', 'subscribed', 'subscription_checked_at', 'sent_at', 'note', 'delivery',
        'cancelled_at', 'cancel_reason', 'source', 'created_by_user_id', 'notified_at', 'notice_failed_at', 'pickup_code',
        'pickup_date', 'arrived_at', 'invoice_number', 'warehouse_told_at', 'issued_by_user_id', 'quantity',
        'code_sent_at', 'issued_from', 'ship_from',
    ];

    protected $attributes = ['source' => self::SOURCE_BOT, 'status' => self::STATUS_NEW, 'quantity' => 1];

    protected $casts = [
        'channel' => MessengerChannel::class,
        'consent_at' => 'datetime',
        'subscribed' => 'boolean',
        'subscription_checked_at' => 'datetime',
        'sent_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'notified_at' => 'datetime',
        'notice_failed_at' => 'datetime',
        'pickup_date' => 'date:Y-m-d',
        'arrived_at' => 'datetime',
        'code_sent_at' => 'datetime',
        'warehouse_told_at' => 'datetime',
        'quantity' => 'integer',
    ];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(MessengerChat::class, 'messenger_chat_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** Записи текущей раздачи (год календаря). */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('campaign', (string) config('services.calendar_gift.campaign'));
    }

    /** Ещё не получили и не отменены. */
    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_NEW);
    }

    public function isIssued(): bool
    {
        return $this->status === self::STATUS_SENT;
    }

    /** Приехал сегодня и ещё не получил. */
    public function isHere(): bool
    {
        return ! $this->isIssued() && ($this->arrived_at?->isToday() ?? false);
    }

    /** Заказ с этим календарём отправит офис, а не склад (заказчик, 25.12.2026): тратится офисный запас. */
    public function shipsFromOffice(): bool
    {
        return $this->delivery === self::DELIVERY_WITH_ORDER && $this->ship_from === self::FROM_OFFICE;
    }

    /** Чем станет issued_from, когда заказ уедет. */
    public function orderSource(): string
    {
        return $this->shipsFromOffice() ? self::FROM_OFFICE_ORDER : self::FROM_WAREHOUSE;
    }

    /** Выдан с заказом, а не в руки. */
    public function wentWithOrder(): bool
    {
        return in_array($this->issued_from, [self::FROM_OFFICE_ORDER, self::FROM_WAREHOUSE], true);
    }

    /** Выбран день самовывоза, и он ещё не прошёл. */
    public function hasDayAhead(): bool
    {
        return $this->pickup_date !== null && ($this->pickup_date->isToday() || $this->pickup_date->isFuture());
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? $this->source;
    }

    /** Название компании для сравнения: без формы собственности, кавычек и пробелов. */
    public static function companyKey(?string $name): string
    {
        $words = preg_split('/[^\p{L}\d]+/u', mb_strtolower(str_replace(['ё', 'Ё'], 'е', LegalForm::abbreviate($name) ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('', array_diff($words, ['ооо', 'одо', 'ип', 'ао', 'зао', 'пао', 'оао', 'нао', 'тсж', 'тсн', 'ано', 'пк']));
    }

    /** Контакт для сравнения: e-mail строчными или последние 10 цифр телефона; не похоже ни на то, ни на другое — null. */
    public static function contactKey(?string $contact): ?string
    {
        $contact = mb_strtolower(trim((string) $contact));
        if (str_contains($contact, '@')) {
            return $contact;
        }
        $digits = (string) preg_replace('/\D+/', '', $contact);

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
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
