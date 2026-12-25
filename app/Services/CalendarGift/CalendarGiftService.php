<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\MessengerMessage;
use App\Models\User;
use App\Services\Bot\BotMessengers;
use Illuminate\Support\Facades\Log;

/**
 * Действия со списком получателей календаря: выдача (кто, сколько, кому — по списку и без него), статус и сообщение
 * получателю в бот — «выдан», «положили в ваш заказ» и «заявка отменена», если записавшийся отписался от канала (03.12.2026).
 */
class CalendarGiftService
{
    public function __construct(
        private readonly BotMessengers $messengers,
        private readonly ChannelSubscriptionChecker $checker,
    ) {}

    /**
     * Выдать календарь: кто выдал, сколько, когда, откуда (офис или склад); получателю — сообщение в бот. Двое нажали одновременно — второму null.
     *
     * @return bool|null сообщение в бот ушло; null — уже выдан или заявка отменена, ничего не изменили
     */
    public function issue(CalendarGiftRecipient $r, User $by, int $quantity = 1, string $from = CalendarGiftRecipient::FROM_OFFICE): ?bool
    {
        $done = CalendarGiftRecipient::query()->whereKey($r->id)->where('status', CalendarGiftRecipient::STATUS_NEW)->update([
            'status' => CalendarGiftRecipient::STATUS_SENT,
            'sent_at' => now(),
            'issued_by_user_id' => $by->id,
            'issued_from' => $from,
            'quantity' => max(1, $quantity),
            'updated_at' => now(),
        ]);
        $r->refresh();
        if ($done === 0) {
            return null;
        }
        Log::info('CalendarGift: issued', ['recipient_id' => $r->id, 'user_id' => $by->id, 'quantity' => $r->quantity, 'invoice' => $r->invoice_number]);

        return $this->tellSent($r);
    }

    /**
     * Без списка (заказчик, 25.12.2026): сотрудник отдаёт календарь клиенту для лояльности и заполняет анкету. Отдан
     * сейчас — сразу выдан; с заказом — ждёт отправки по номеру счёта вместе с остальными.
     *
     * @param  array{company_name: string, contact_name: string, phone?: ?string, organization_id?: ?int, quantity: int, note?: ?string, invoice_number?: ?string, ship_from?: ?string, source?: string}  $data
     */
    public function giveWithoutList(array $data, User $by): CalendarGiftRecipient
    {
        $invoice = trim((string) ($data['invoice_number'] ?? '')) ?: null;

        return CalendarGiftRecipient::query()->create([
            'campaign' => (string) config('services.calendar_gift.campaign'),
            'source' => $data['source'] ?? CalendarGiftRecipient::SOURCE_MANAGER,
            'contact_name' => trim($data['contact_name']),
            'company_name' => trim($data['company_name']),
            'phone' => trim((string) ($data['phone'] ?? '')) ?: null,
            'organization_id' => $data['organization_id'] ?? null,
            'quantity' => max(1, (int) $data['quantity']),
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
            'delivery' => $invoice !== null ? CalendarGiftRecipient::DELIVERY_WITH_ORDER : CalendarGiftRecipient::DELIVERY_PICKUP,
            'invoice_number' => $invoice,
            'created_by_user_id' => $by->id,
        ] + ($invoice !== null ? ['ship_from' => $data['ship_from'] ?? null] : [
            'status' => CalendarGiftRecipient::STATUS_SENT, 'sent_at' => now(), 'issued_by_user_id' => $by->id,
            'issued_from' => CalendarGiftRecipient::FROM_OFFICE,
        ]));
    }

    /** Номер счёта, с которым поедет календарь, вписал сотрудник; пусто — убрать. На складе уже знают — не меняем. */
    public function setInvoice(CalendarGiftRecipient $r, ?string $number): bool
    {
        if ($r->status !== CalendarGiftRecipient::STATUS_NEW || $r->warehouse_told_at !== null) {
            return false;
        }
        $number = mb_substr(trim((string) preg_replace('/^\s*(?:сч[её]т|№|\s)+/iu', '', (string) $number)), 0, 30);

        return $r->forceFill(['invoice_number' => $number !== '' ? $number : null, 'delivery' => CalendarGiftRecipient::DELIVERY_WITH_ORDER,
            // Другой заказ — откуда он уедет, решают заново.
            'ship_from' => $number === (string) $r->invoice_number ? $r->ship_from : null])->save();
    }

    /** Откуда уедет заказ с календарём: из офиса или со склада. На складе уже знают — сначала вернуть. */
    public function setShipFrom(CalendarGiftRecipient $r, bool $office): bool
    {
        if ($r->status !== CalendarGiftRecipient::STATUS_NEW || $r->delivery !== CalendarGiftRecipient::DELIVERY_WITH_ORDER || $r->warehouse_told_at !== null) {
            return false;
        }

        return $r->forceFill(['ship_from' => $office ? CalendarGiftRecipient::FROM_OFFICE : null])->save();
    }

    /** @return bool сообщение в бот ушло (false — статус сменён, написать не удалось) */
    public function setStatus(CalendarGiftRecipient $r, string $status, User $by): bool
    {
        if (! array_key_exists($status, CalendarGiftRecipient::STATUSES) || $r->status === $status) {
            return true;
        }
        if ($status === CalendarGiftRecipient::STATUS_SENT) {
            // Из отменённых — сначала вернуть, выдаём только записанным.
            if ($r->status === CalendarGiftRecipient::STATUS_CANCELLED) {
                $r->forceFill(['status' => CalendarGiftRecipient::STATUS_NEW, 'cancelled_at' => null, 'cancel_reason' => null])->save();
            }

            return (bool) $this->issue($r, $by, (int) $r->quantity,
                $r->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER ? $r->orderSource() : CalendarGiftRecipient::FROM_OFFICE);
        }
        $wasSent = $r->status === CalendarGiftRecipient::STATUS_SENT;
        $cancelled = $status === CalendarGiftRecipient::STATUS_CANCELLED;
        $r->forceFill([
            'status' => $status,
            'sent_at' => $wasSent ? null : $r->sent_at,
            'issued_by_user_id' => $wasSent ? null : $r->issued_by_user_id,
            'issued_from' => $wasSent ? null : $r->issued_from,
            // Вернули из отменённых — отметка отмены больше не нужна.
            'cancelled_at' => $cancelled ? now() : null,
            'cancel_reason' => $cancelled ? CalendarGiftRecipient::CANCEL_MANUAL : null,
        ])->save();
        Log::info('CalendarGift: status changed', ['recipient_id' => $r->id, 'status' => $status, 'was_issued' => $wasSent, 'user_id' => $by->id]);

        return true;
    }

    /**
     * Записался и отписался от канала — заявка отменяется, получателю пишет бот (решение заказчика 03.12.2026).
     * Подписался снова — может записаться заново: CalendarGiftFlow::save вернёт запись в «записан».
     *
     * @return bool сообщение в бот ушло
     */
    public function cancelUnsubscribed(CalendarGiftRecipient $r): bool
    {
        $r->forceFill([
            'status' => CalendarGiftRecipient::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancel_reason' => CalendarGiftRecipient::CANCEL_UNSUBSCRIBED,
            'subscribed' => false,
            'subscription_checked_at' => now(),
        ])->save();

        $buttons = [];
        if ($url = $this->checker->channelUrl($r->channel)) {
            $buttons[] = [['text' => '📣 Подписаться на канал', 'url' => $url]];
        }
        $buttons[] = [['text' => '🎁 Записаться снова', 'data' => 'cal_start']];

        return $this->tell($r, 'Ваша заявка на календарь MyZip '.e($r->campaign).' отменена: вы отписались от нашего канала в '
            .$r->channel->label().".\n\nКалендарь дарим подписчикам канала. Если отписались случайно — подпишитесь снова и запишитесь ещё раз.", $buttons);
    }

    private function tellSent(CalendarGiftRecipient $r): bool
    {
        // Записан «с заказом», а отдали в офисе — в заказ ничего не клали.
        $text = $r->wentWithOrder()
            ? 'Календарь MyZip '.e($r->campaign).' положили в ваш заказ'.($r->invoice_number ? ' по счёту № '.e($r->invoice_number) : '').' 🎁 Спасибо, что вы с нами!'
            : 'Календарь MyZip '.e($r->campaign).' выдан 🎁 Спасибо, что вы с нами!';

        return $this->tell($r, $text);
    }

    /** Сообщение получателю в его бот с записью в журнал чата. */
    public function tell(CalendarGiftRecipient $r, string $text, array $buttons = []): bool
    {
        $chat = $r->chat;
        $messenger = $chat && $r->channel !== null ? $this->messengers->for($r->channel) : null;
        if ($chat === null || $messenger === null || $chat->blocked_at !== null) {
            return false;
        }
        try {
            $ok = $messenger->sendText((string) $chat->chat_id, $text, $buttons);
        } catch (\Throwable $e) {
            Log::warning('CalendarGift: notice failed', ['recipient_id' => $r->id, 'error' => $e->getMessage()]);
            $ok = false;
        }
        MessengerMessage::create(['messenger_chat_id' => $chat->id, 'direction' => 'out', 'kind' => 'bot', 'text' => $text, 'meta' => $ok ? null : ['send_failed' => true]]);

        return $ok;
    }
}
