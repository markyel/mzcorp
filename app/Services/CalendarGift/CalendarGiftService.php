<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\MessengerMessage;
use App\Services\Bot\BotMessengers;
use Illuminate\Support\Facades\Log;

/**
 * Действия со списком получателей календаря: статус и сообщение получателю в бот — «календарь в пути», как обещали
 * при записи (CalendarGiftFlow::save), и «заявка отменена», если записавшийся отписался от канала (03.12.2026).
 */
class CalendarGiftService
{
    public function __construct(
        private readonly BotMessengers $messengers,
        private readonly ChannelSubscriptionChecker $checker,
    ) {}

    /** @return bool сообщение в бот ушло (false — статус сменён, написать не удалось) */
    public function setStatus(CalendarGiftRecipient $r, string $status): bool
    {
        if (! array_key_exists($status, CalendarGiftRecipient::STATUSES) || $r->status === $status) {
            return true;
        }
        $wasSent = $r->status === CalendarGiftRecipient::STATUS_SENT;
        $cancelled = $status === CalendarGiftRecipient::STATUS_CANCELLED;
        $r->forceFill([
            'status' => $status,
            'sent_at' => $status === CalendarGiftRecipient::STATUS_SENT ? now() : ($wasSent ? null : $r->sent_at),
            // Вернули из отменённых — отметка отмены больше не нужна.
            'cancelled_at' => $cancelled ? now() : null,
            'cancel_reason' => $cancelled ? CalendarGiftRecipient::CANCEL_MANUAL : null,
        ])->save();

        return $status === CalendarGiftRecipient::STATUS_SENT ? $this->tellSent($r) : true;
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
        // По способу получения (самовывоз / с очередным заказом — CalendarGiftFlow); у старых записей без выбора — общий текст.
        $text = match ($r->delivery) {
            CalendarGiftRecipient::DELIVERY_PICKUP => 'Календарь MyZip '.$r->campaign.' готов 🎁 Забрать можно в нашем офисе: '
                .e(CalendarGiftRecipient::pickupAddress()).'. Спасибо, что вы с нами!',
            CalendarGiftRecipient::DELIVERY_WITH_ORDER => 'Календарь MyZip '.$r->campaign.' положили в ваш заказ 🎁 Спасибо, что вы с нами!',
            default => 'Календарь MyZip '.$r->campaign.' передан 🎁 Спасибо, что вы с нами!',
        };

        return $this->tell($r, $text);
    }

    /** Сообщение получателю в его бот с записью в журнал чата. */
    private function tell(CalendarGiftRecipient $r, string $text, array $buttons = []): bool
    {
        $chat = $r->chat;
        $messenger = $chat ? $this->messengers->for($r->channel) : null;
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
