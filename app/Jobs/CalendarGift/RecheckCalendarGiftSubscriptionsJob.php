<?php

namespace App\Jobs\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Services\CalendarGift\CalendarGiftService;
use App\Services\CalendarGift\ChannelSubscriptionChecker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Подписаны ли ещё получатели (кто-то записался и отписался). Каждый день (routes/console.php) и кнопкой в разделе.
 * Записан и отписался — заявка отменяется, получателю пишет бот (решение заказчика 03.12.2026); календарь уже выдан или
 * на складе с заказом — только отметка. Не проверили (сеть) — прежняя отметка остаётся. Отменённых не трогаем.
 */
class RecheckCalendarGiftSubscriptionsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public string $campaign) {}

    public function uniqueId(): string
    {
        return $this->campaign;
    }

    public function handle(ChannelSubscriptionChecker $checker, CalendarGiftService $gifts): void
    {
        $cancelled = 0;
        CalendarGiftRecipient::query()->where('campaign', $this->campaign)
            ->where('status', '!=', CalendarGiftRecipient::STATUS_CANCELLED)
            // Без списка — записи сотрудников: мессенджера и подписки у них нет.
            ->whereNotNull('external_user_id')
            ->orderBy('id')->each(function (CalendarGiftRecipient $r) use ($checker, $gifts, &$cancelled) {
                $subscribed = $checker->isSubscribed($r->channel, (string) $r->external_user_id);
                // Отмена с сообщением человеку — только по двум «нет» подряд: разовый сбой площадки заявку не снимет.
                if ($subscribed === false && $r->status === CalendarGiftRecipient::STATUS_NEW && $r->warehouse_told_at === null) {
                    usleep(1_000_000);
                    $subscribed = $checker->isSubscribed($r->channel, (string) $r->external_user_id);
                    if ($subscribed === false) {
                        $told = $gifts->cancelUnsubscribed($r);
                        $cancelled++;
                        Log::info('CalendarGift: cancelled, unsubscribed', ['recipient_id' => $r->id, 'channel' => $r->channel->value, 'told' => $told]);

                        return;
                    }
                }
                if ($subscribed !== null) {
                    $r->forceFill(['subscribed' => $subscribed, 'subscription_checked_at' => now()])->save();
                }
                usleep(100_000); // площадки ограничивают частоту запросов
            });
        Log::info('CalendarGift: subscriptions rechecked', ['campaign' => $this->campaign, 'cancelled' => $cancelled]);
    }
}
