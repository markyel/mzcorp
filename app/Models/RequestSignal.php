<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Сигнал заявки для теневого разбора — событие в системе, которого нет в переписке (RequestSignalRecorder).
 */
class RequestSignal extends Model
{
    public const UPDATED_AT = null;

    // Позиции — правки менеджера и разбора.
    public const ITEM_ADDED = 'item_added';
    public const ITEM_MATCHED = 'item_matched';       // позиция сопоставлена с каталогом (перематч) — опознана
    public const ITEM_SUGGESTED = 'item_suggested';   // подбор не уверен: карточка предложена менеджеру на подтверждение
    public const ITEM_UNMATCHED = 'item_unmatched';
    public const ITEM_RENAMED = 'item_renamed';
    public const ITEM_QTY = 'item_qty';
    public const ITEM_REMOVED = 'item_removed';
    public const ITEM_RESTORED = 'item_restored';
    public const ITEM_DELETED = 'item_deleted';
    public const ITEMS_REVIEWED = 'items_reviewed';   // предложения разбора приняты / отклонены, позиции проверены

    // Поставщики и цены.
    public const QP_RFQ = 'qp_rfq';                   // запрос цен в QuoteParts
    public const QP_OFFER = 'qp_offer';               // цена из QuoteParts
    public const SUPPLIER_CHOSEN = 'supplier_chosen'; // выбран поставщик и цена позиции

    // Документы и деньги.
    public const QUOTE = 'quote';                     // КП отмечено отправленным без письма
    public const INVOICE = 'invoice';                 // счёт выставлен / перевыставлен / передан
    public const INVOICE_EXPIRED = 'invoice_expired';
    public const PAYMENT = 'payment';                 // оплата из 1С (в т. ч. частичная)
    public const ONEC_NUMBER = 'onec_number';         // номер 1С — КП оформляется в 1С

    // Заявка.
    public const STATUS = 'status';                   // закрыта / реанимирована / отложена — переходы не из писем
    public const BALL_CLIENT = 'ball_client';         // менеджер: «ход за клиентом»
    public const STRUCTURE = 'structure';             // объединение, выделение, остаток, преемник

    protected $fillable = ['request_id', 'kind', 'at', 'request_item_id', 'user_id', 'payload'];

    protected $casts = ['at' => 'datetime', 'payload' => 'array'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class);
    }
}
