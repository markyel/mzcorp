<?php

namespace App\Services\Request\Dialog;

use App\Enums\RequestStatus;
use App\Jobs\Request\AdvanceRequestDialogJob;
use App\Models\CatalogItemSupplierChoice;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\Request;
use App\Models\RequestItem;
use App\Models\RequestSignal;
use App\Models\RequestStateChange;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Сигналы заявки для теневого разбора: события в системе, которых нет в переписке. Тень видит письма и сообщения бота
 * сама; здесь — всё остальное (обзор активности заявок 09.12.2026: журнал статусов, позиции, QuoteParts, выбор
 * поставщика). Владелец продукта: «изменение позиций менеджером — тоже сигнал: перематчил — значит, проведена
 * идентификация».
 *
 * Не пишем то, что тень выводит из писем сама: решения ИИ по ответам клиента (ai_auto_apply), разбор позиций из
 * ответа (позиции придут сигналом item_added), первичное назначение и открытие карточки.
 *
 * Заявки — services.request_signals, отдельно от прежней тени (17.12.2026): по сигналам считаются и исходы шагов
 * (StepOutcomeService), выключение тени не должно их остановить. Сбой записи сигнала не ломает действие, которое его
 * вызвало.
 */
class RequestSignalRecorder
{
    /** Событие журнала статусов → вид сигнала. Остальные переходы статуса — см. statusSignal(). */
    private const STATE_EVENTS = [
        'invoice_paid' => RequestSignal::PAYMENT, 'invoice_partially_paid' => RequestSignal::PAYMENT,
        'payment_status_bridge' => RequestSignal::PAYMENT, 'reanimated_by_payment' => RequestSignal::PAYMENT,
        'invoice_auto_issued' => RequestSignal::INVOICE, 'invoice_issued' => RequestSignal::INVOICE, 'invoice_reissued' => RequestSignal::INVOICE,
        'invoice_shared' => RequestSignal::INVOICE, 'invoice_moved_out' => RequestSignal::INVOICE, 'created_invoice_child_from_won' => RequestSignal::INVOICE,
        'invoice_expired' => RequestSignal::INVOICE_EXPIRED,
        'quotation_sent' => RequestSignal::QUOTE,
        'onec_number_set' => RequestSignal::ONEC_NUMBER, 'onec_number_changed' => RequestSignal::ONEC_NUMBER, 'onec_number_cleared' => RequestSignal::ONEC_NUMBER,
        'manual_ball_client' => RequestSignal::BALL_CLIENT,
        'merge_from' => RequestSignal::STRUCTURE, 'merged_into' => RequestSignal::STRUCTURE, 'split_from' => RequestSignal::STRUCTURE,
        'split_into' => RequestSignal::STRUCTURE, 'created_partial_quote_remainder' => RequestSignal::STRUCTURE,
        'created_successor_from_email' => RequestSignal::STRUCTURE, 'created_from_thread_reply' => RequestSignal::STRUCTURE,
        'extension_spun_off' => RequestSignal::STRUCTURE, 'remainder_created_by_mistake' => RequestSignal::STRUCTURE,
        'suggestion_applied' => RequestSignal::ITEMS_REVIEWED, 'suggestion_rejected' => RequestSignal::ITEMS_REVIEWED, 'items_checked' => RequestSignal::ITEMS_REVIEWED,
    ];

    /** Решения по письмам — тень читает письма сама. */
    private const FROM_LETTERS = ['ai_auto_apply', 'ai_manual_confirm', 'items_parsed_from_reply', 'invoice_requested_cited_quote', 'bot_invoice_request', 'system_initial', 'auto_first_open', 'quote_coverage'];

    /** @var array<int, bool> пишем ли сигналы по заявке — на время запроса */
    private static array $covered = [];

    public static function stateChange(RequestStateChange $c): void
    {
        $event = (string) $c->event;
        $kind = self::kindFor($event, $c->from_status, $c->to_status);
        if ($kind === null) {
            return;
        }
        self::record((int) $c->request_id, $kind, null, array_filter([
            'event' => $event, 'from' => $c->from_status, 'to' => $c->to_status, 'comment' => $c->comment ? mb_substr((string) $c->comment, 0, 300) : null,
            'invoice' => $c->payload['invoice_number'] ?? null, 'reason' => $c->payload['closed_lost_reason'] ?? null,
            'related' => $c->payload['source_internal_code'] ?? ($c->payload['code'] ?? null),
        ], fn ($v) => $v !== null && $v !== ''), $c->by_user_id ? (int) $c->by_user_id : null, $c->created_at?->toDateTimeString());
    }

    /**
     * Вид сигнала по записи журнала статусов; null — не сигнал (решение по письму, служебное). Переход статуса не из
     * писем — закрытие, реанимация, пауза, ручная смена — сигнал status.
     */
    public static function kindFor(string $event, ?string $from, ?string $to): ?string
    {
        if (isset(self::STATE_EVENTS[$event])) {
            return self::STATE_EVENTS[$event];
        }
        if (in_array($event, self::FROM_LETTERS, true) || $from === $to) {
            return null;
        }
        $edge = [RequestStatus::ClosedWon->value, RequestStatus::ClosedLost->value, RequestStatus::Paused->value, RequestStatus::PostponedUntil->value];

        return in_array($to, $edge, true) || in_array($from, $edge, true) || $event === 'manual' ? RequestSignal::STATUS : null;
    }

    public static function itemSaved(RequestItem $it, bool $created): void
    {
        $base = ['name' => mb_substr((string) $it->parsed_name, 0, 300), 'article' => $it->parsed_article, 'catalog_item_id' => $it->catalog_item_id];
        if ($created) {
            self::record((int) $it->request_id, RequestSignal::ITEM_ADDED, (int) $it->id, $base + [
                'qty' => $it->parsed_qty, 'source' => $it->data_source, 'source_email_id' => $it->source_email_message_id,
                'pending' => $it->suggestion_status === 'pending', 'active' => (bool) $it->is_active,
            ]);

            return;
        }
        if ($it->wasChanged('catalog_item_id')) {
            $old = $it->getOriginal('catalog_item_id');
            self::record((int) $it->request_id, $it->catalog_item_id ? RequestSignal::ITEM_MATCHED : RequestSignal::ITEM_UNMATCHED, (int) $it->id, $base + [
                'old_catalog_item_id' => $old, 'sku' => $it->catalog_item_id ? \App\Models\CatalogItem::query()->whereKey($it->catalog_item_id)->value('sku') : null,
            ]);
        }
        if ($it->wasChanged(['parsed_name', 'parsed_article'])) {
            self::record((int) $it->request_id, RequestSignal::ITEM_RENAMED, (int) $it->id, $base + [
                'old_name' => mb_substr((string) $it->getOriginal('parsed_name'), 0, 300), 'old_article' => $it->getOriginal('parsed_article'),
            ]);
        }
        if ($it->wasChanged('parsed_qty')) {
            self::record((int) $it->request_id, RequestSignal::ITEM_QTY, (int) $it->id, $base + ['qty' => $it->parsed_qty, 'old_qty' => $it->getOriginal('parsed_qty')]);
        }
        if ($it->wasChanged('is_active')) {
            self::record((int) $it->request_id, $it->is_active ? RequestSignal::ITEM_RESTORED : RequestSignal::ITEM_REMOVED, (int) $it->id, $base + [
                'suggestion' => $it->suggestion_status,
            ]);
        }
    }

    /** Подбор предложил карточку на подтверждение. Повторный подбор с тем же итогом — не новость. */
    public static function itemSuggested(RequestItem $it, \App\Models\CatalogItem $card, string $by): void
    {
        try {
            $last = RequestSignal::query()->where('request_item_id', $it->id)->where('kind', RequestSignal::ITEM_SUGGESTED)->latest('id')->first();
        } catch (Throwable) {
            $last = null;
        }
        if ($last !== null && (int) ($last->payload['catalog_item_id'] ?? 0) === (int) $card->id) {
            return;
        }
        self::record((int) $it->request_id, RequestSignal::ITEM_SUGGESTED, (int) $it->id, [
            'name' => mb_substr((string) $it->parsed_name, 0, 300), 'article' => $it->parsed_article, 'catalog_item_id' => (int) $card->id, 'sku' => $card->sku, 'by' => $by,
        ]);
    }

    public static function itemDeleted(RequestItem $it): void
    {
        self::record((int) $it->request_id, RequestSignal::ITEM_DELETED, (int) $it->id, ['name' => mb_substr((string) $it->parsed_name, 0, 300), 'catalog_item_id' => $it->catalog_item_id]);
    }

    public static function qpRfq(QuotePartsRfq $rfq): void
    {
        if (! $rfq->request_id) {
            return;
        }
        $lines = [];
        foreach ((array) (($rfq->snapshot ?? [])['suppliers'] ?? []) as $sp) {
            foreach ((array) ($sp['lines'] ?? []) as $l) {
                $lines[] = $l['code'] ?? null;
            }
        }
        self::record((int) $rfq->request_id, RequestSignal::QP_RFQ, null, ['tag' => $rfq->tag, 'codes' => array_values(array_unique(array_filter($lines))),
            'suppliers' => count((array) (($rfq->snapshot ?? [])['suppliers'] ?? []))],
            $rfq->created_by_user_id ? (int) $rfq->created_by_user_id : null);
    }

    public static function qpOffer(QuotePartsOffer $o): void
    {
        $requestId = (int) ($o->getAttribute('request_id') ?? 0);
        if ($requestId === 0) {
            return;
        }
        self::record($requestId, RequestSignal::QP_OFFER, null, array_filter([
            'tag' => $o->getAttribute('rfq_tag'), 'supplier' => $o->supplier_name, 'sku' => $o->sku, 'catalog_item_id' => $o->catalog_item_id,
            'price' => $o->price, 'currency' => $o->currency, 'kind' => $o->kind, 'status' => $o->status,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /** Поставщик выбран (с ценой) — в каждой открытой заявке с этой позицией каталога или черновым кодом QuoteParts. */
    public static function supplierChosen(CatalogItemSupplierChoice $ch): void
    {
        if ($ch->chosen_at === null) {
            return;
        }
        $items = RequestItem::query()->where('is_active', true)
            ->where(fn ($q) => $ch->catalog_item_id
                ? $q->where('catalog_item_id', $ch->catalog_item_id)
                : $q->whereRaw('upper(quoteparts_code) = ?', [mb_strtoupper((string) $ch->draft_code)]))
            ->whereHas('request', fn ($q) => $q->whereNull('closed_at')->whereNull('merged_into_id'))
            ->latest('id')->limit(20)->get(['id', 'request_id']);
        foreach ($items as $it) {
            self::record((int) $it->request_id, RequestSignal::SUPPLIER_CHOSEN, (int) $it->id, array_filter([
                'supplier' => $ch->supplier_name, 'source' => $ch->source, 'price' => $ch->price, 'currency' => $ch->currency,
                'catalog_item_id' => $ch->catalog_item_id, 'draft_code' => $ch->draft_code,
            ], fn ($v) => $v !== null && $v !== ''), $ch->chosen_by_user_id ? (int) $ch->chosen_by_user_id : null);
        }
    }

    public static function covers(Request $r): bool
    {
        return (bool) config('services.request_signals.enabled', true) && ! $r->merged_into_id && $r->created_at !== null
            && $r->created_at->gte(\Illuminate\Support\Carbon::parse((string) config('services.request_signals.since', '2026-11-09')));
    }

    public static function record(int $requestId, string $kind, ?int $itemId, array $payload, ?int $userId = null, ?string $at = null): void
    {
        try {
            if (! (self::$covered[$requestId] ??= ($r = Request::query()->find($requestId, ['id', 'created_at', 'merged_into_id'])) !== null && self::covers($r))) {
                return;
            }
            RequestSignal::query()->create([
                'request_id' => $requestId, 'kind' => $kind, 'at' => $at ?? now(), 'request_item_id' => $itemId,
                'user_id' => $userId ?? auth()->id(), 'payload' => $payload,
            ]);
            // Тень разбирает сигнал вместе с письмами (правилами, без модели).
            AdvanceRequestDialogJob::dispatchFor($requestId);
        } catch (Throwable $e) {
            Log::warning('RequestSignal: record failed', ['request_id' => $requestId, 'kind' => $kind, 'error' => $e->getMessage()]);
        }
    }
}
