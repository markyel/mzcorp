<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftRecipient;
use App\Models\MessengerChat;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Ответы клиента о получении календаря (заказчик, 25.12.2026): день самовывоза, «заберу сегодня», «я уже приехал» —
 * в ответ код получения, его называют секретарю или менеджеру; номер счёта — календарь поедет с этим заказом.
 *
 * Кнопки — «cal_day», «cal_here», «cal_inv…», шаги — STEP_*; сюда их передаёт CalendarGiftFlow.
 */
class CalendarHandoutFlow
{
    public const STEP_DAY = 'cal_day';

    public const STEP_INVOICE = 'cal_inv';

    public const BUTTONS = ['cal_day', 'cal_day_other', 'cal_here', 'cal_inv', 'cal_inv_ask', 'cal_inv_none'];

    public function __construct(
        private readonly CalendarHandout $handout,
        private readonly ChannelSubscriptionChecker $checker,
    ) {}

    /** Мягкое ожидание (спросили мы сами), а написали о другом — сообщение разбирает бот как обычно. */
    public static function notForUs(MessengerChat $chat, string $awaiting, string $text): bool
    {
        if (! in_array($awaiting, [self::STEP_DAY, self::STEP_INVOICE], true) || ! $chat->stateGet('cal_soft', false)) {
            return false;
        }
        if (mb_strlen($text) > 80) {
            return true;
        }

        return $awaiting === self::STEP_DAY
            ? CalendarAnswerParser::day($text) === null && ! CalendarAnswerParser::arrived($text)
            : CalendarAnswerParser::invoiceNumber($text) === null;
    }

    /** «Я приехал», «заберу сегодня» — без слов про заказ и товар: за ними тоже приезжают. */
    public static function isPickupPhrase(string $text): bool
    {
        $t = mb_strtolower($text);

        return mb_strlen($t) <= 80
            && preg_match('/заказ|товар|груз|запчаст|детал|[mм]\d{4}/u', $t) !== 1
            && (CalendarAnswerParser::arrived($t) || preg_match('/заберу|забрать|заеду|подъеду|приеду/u', $t) === 1);
    }

    /** Фраза вне вопроса — от записавшегося на самовывоз, когда раздача началась. @return bool разобрали */
    public function onPickupPhrase(MessengerChat $chat, CalendarGiftRecipient $r, string $text, Closure $say): bool
    {
        if ($r->isIssued() || $r->delivery !== CalendarGiftRecipient::DELIVERY_PICKUP || ! $this->handout->started($r->delivery)) {
            return false;
        }
        if (CalendarAnswerParser::arrived($text)) {
            $this->arrived($chat, $r, $say);

            return true;
        }
        $day = CalendarAnswerParser::day($text);
        if ($day === null) {
            return false;
        }
        $this->chooseDay($chat, $r, $day, $say);

        return true;
    }

    public function onButton(MessengerChat $chat, CalendarGiftRecipient $r, string $action, ?string $arg, Closure $say): void
    {
        match ($action) {
            'cal_day' => ($day = CalendarAnswerParser::day(self::ruDate((string) $arg))) !== null
                ? $this->chooseDay($chat, $r, $day, $say) : $this->ask($chat, $r, $say),
            'cal_day_other' => $this->askOtherDay($r, $say),
            'cal_here' => $this->arrived($chat, $r, $say),
            'cal_inv' => $this->saveInvoice($chat, $r, (string) CalendarAnswerParser::invoiceNumber((string) $arg), $say),
            'cal_inv_ask' => $this->askInvoiceNumber($r, $say),
            'cal_inv_none' => $this->noInvoice($chat, $say),
        };
    }

    public function onAnswer(MessengerChat $chat, CalendarGiftRecipient $r, string $step, string $text, Closure $say): void
    {
        if ($step === self::STEP_INVOICE) {
            $number = CalendarAnswerParser::invoiceNumber($text);
            $number !== null
                ? $this->saveInvoice($chat, $r, $number, $say)
                : $say('Напишите номер счёта цифрами, например 13825.', [[['text' => '🕓 Счёта пока нет', 'data' => 'cal_inv_none']], [['text' => 'Меню', 'data' => 'menu']]]);

            return;
        }
        if (CalendarAnswerParser::arrived($text)) {
            $this->arrived($chat, $r, $say);

            return;
        }
        $day = CalendarAnswerParser::day($text);
        $day !== null
            ? $this->chooseDay($chat, $r, $day, $say)
            : $say('Напишите день, например 28.12 или «завтра».', $this->handout->dayButtons());
    }

    /** Спросить то, чего не хватает: день самовывоза или номер счёта. Уже известно — напомнить. */
    public function ask(MessengerChat $chat, CalendarGiftRecipient $r, Closure $say): void
    {
        if ($r->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER && $r->invoice_number !== null) {
            $told = $r->warehouse_told_at !== null;
            $say('Календарь поедет с заказом по счёту № '.e($r->invoice_number).($told ? ' — уже передали на склад.' : '.'),
                $told ? [[['text' => 'Меню', 'data' => 'menu']]] : [[['text' => '✍️ Другой счёт', 'data' => 'cal_inv_ask']], [['text' => '🏢 Заберу сам из офиса', 'data' => 'cal_dlv_pickup']], [['text' => 'Меню', 'data' => 'menu']]]);

            return;
        }
        if ($r->delivery === CalendarGiftRecipient::DELIVERY_PICKUP && $r->pickup_code !== null
            && ($r->isHere() || ($r->pickup_date !== null && ! $r->pickup_date->isPast()) || $r->pickup_date?->isToday())) {
            $say($r->isHere() ? 'Ваш код получения: '.self::code($r)."\n\nНазовите его секретарю или менеджеру."
                : 'Ждём вас: '.CalendarHandout::dayLabel($r->pickup_date).'. Код получения: '.self::code($r)."\n\n".CalendarHandout::officeLine(), self::afterDayButtons());

            return;
        }
        [$text, $buttons] = $this->handout->question($r);
        $this->markAsked($r);
        $say($text, array_merge($buttons, [[['text' => '✏️ Изменить данные', 'data' => 'cal_edit']]]));
        $this->handout->expectAnswer($r, soft: true);
    }

    /**
     * Человек в офисе: код получения сразу. Подписку проверяем ещё раз — календарь дарим подписчикам канала; не смогли
     * проверить — не задерживаем.
     */
    public function arrived(MessengerChat $chat, CalendarGiftRecipient $r, Closure $say): void
    {
        if ($r->delivery === CalendarGiftRecipient::DELIVERY_WITH_ORDER && $r->warehouse_told_at !== null) {
            $this->ask($chat, $r, $say);

            return;
        }
        if ($this->checker->isSubscribed($chat->channel, (string) $chat->external_user_id) === false) {
            $buttons = ($url = $this->checker->channelUrl($chat->channel)) ? [[['text' => '📣 Подписаться на канал', 'url' => $url]]] : [];
            $buttons[] = [['text' => '✅ Я подписался', 'data' => 'cal_here']];
            $say('Календарь дарим подписчикам канала, а вашей подписки пока не видно. Подпишитесь и нажмите «Я подписался» — сразу пришлём код получения.', $buttons);

            return;
        }
        $code = $this->handout->ensureCode($r);
        $r->forceFill([
            'arrived_at' => now(), 'pickup_date' => now()->toDateString(), 'delivery' => CalendarGiftRecipient::DELIVERY_PICKUP,
            'notified_at' => $r->notified_at ?? now(), 'invoice_number' => null,
        ])->save();
        $this->done($chat);
        $say('Ваш код получения: <b>'.$code."</b>\n\nНазовите его секретарю или менеджеру — вам выдадут календарь.");
    }

    private function chooseDay(MessengerChat $chat, CalendarGiftRecipient $r, CarbonImmutable $day, Closure $say): void
    {
        if (! $this->handout->isWorkday($day)) {
            $say(mb_convert_case(mb_substr($label = CalendarHandout::dayLabel($day), 0, 1), MB_CASE_UPPER).mb_substr($label, 1)
                .' — выходной, офис не работает. Выберите, пожалуйста, другой день.', $this->handout->dayButtons());

            return;
        }
        $this->handout->ensureCode($r);
        $r->forceFill(['pickup_date' => $day->toDateString(), 'arrived_at' => null, 'notified_at' => $r->notified_at ?? now()])->save();
        $this->done($chat);
        $say('Хорошо, ждём вас: '.CalendarHandout::dayLabel($day).'. Код получения: '.self::code($r)
            ."\n\nНазовите его секретарю или менеджеру.\n".CalendarHandout::officeLine(), self::afterDayButtons());
    }

    private function askOtherDay(CalendarGiftRecipient $r, Closure $say): void
    {
        $say('Напишите день, когда приедете, например 28.12 или «в понедельник».');
        $this->handout->expectAnswer($r, soft: false);
    }

    private function askInvoiceNumber(CalendarGiftRecipient $r, Closure $say): void
    {
        $say('Напишите номер счёта, с которым отправить календарь, например 13825.');
        $this->handout->expectAnswer($r, soft: false);
    }

    private function saveInvoice(MessengerChat $chat, CalendarGiftRecipient $r, string $number, Closure $say): void
    {
        if ($r->warehouse_told_at !== null) {
            $this->ask($chat, $r, $say);

            return;
        }
        if ($number === '') {
            $this->askInvoiceNumber($r, $say);

            return;
        }
        $r->forceFill(['invoice_number' => $number, 'delivery' => CalendarGiftRecipient::DELIVERY_WITH_ORDER, 'notified_at' => $r->notified_at ?? now()])->save();
        $this->done($chat);
        $say('Записали: счёт № '.e($number).'. Положим календарь в этот заказ и напишем, когда отправим.',
            [[['text' => '✍️ Другой счёт', 'data' => 'cal_inv_ask']], [['text' => 'Меню', 'data' => 'menu']]]);
    }

    private function noInvoice(MessengerChat $chat, Closure $say): void
    {
        $this->done($chat);
        $say('Хорошо, календарь за вами. Когда получите счёт, нажмите «Указать номер счёта» или напишите сюда «календарь».',
            [[['text' => '✍️ Указать номер счёта', 'data' => 'cal_inv_ask']], [['text' => '🏢 Заберу сам из офиса', 'data' => 'cal_dlv_pickup']], [['text' => 'Меню', 'data' => 'menu']]]);
    }

    private function markAsked(CalendarGiftRecipient $r): void
    {
        if ($r->notified_at === null) {
            $r->forceFill(['notified_at' => now(), 'notice_failed_at' => null])->save();
        }
    }

    private function done(MessengerChat $chat): void
    {
        $chat->stateForget('awaiting', 'cal_soft');
        $chat->save();
    }

    private static function code(CalendarGiftRecipient $r): string
    {
        return '<b>'.e((string) $r->pickup_code).'</b>';
    }

    /** @return list<list<array<string, mixed>>> */
    private static function afterDayButtons(): array
    {
        return [[['text' => '📍 Я приехал', 'data' => 'cal_here']], [['text' => '📅 Другой день', 'data' => 'cal_day_other']], [['text' => 'Меню', 'data' => 'menu']]];
    }

    /** Дата кнопки (Y-m-d) — в вид, который понимает общий разбор: прошедший день он отклонит. */
    private static function ruDate(string $ymd): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m) === 1 ? $m[3].'.'.$m[2].'.'.$m[1] : '';
    }
}
