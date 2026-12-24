<?php

namespace App\Services\Bot;

use App\Enums\RequestStatus;
use App\Models\MessengerChat;
use App\Models\MessengerMessage;
use App\Models\Request;

/**
 * Клиент в чате пишет дальше, а по заявке КП уже отправлено: это ответ по ней или новая потребность? Чат 555
 * (MZ2026-05887, 17.12.2026): после КП на шкив клиент прислал фото плат «нужно 3 шт» — всё ушло в старую заявку,
 * новой не появилось. Похоже на новую — бот спрашивает; «спасибо», «когда счёт» и ответ на вопрос менеджера — нет.
 */
final class BotNewNeed
{
    /** Ответ на вопрос менеджера приходит несколькими сообщениями — столько минут после первого. */
    private const ANSWER_MINUTES = 30;

    /** КП или счёт уже у клиента (либо сделка закончена). */
    private const AFTER_QUOTE = [
        RequestStatus::Quoted, RequestStatus::PartiallyQuoted, RequestStatus::UnderReview, RequestStatus::PostponedUntil,
        RequestStatus::AwaitingInvoice, RequestStatus::Invoiced, RequestStatus::Paid, RequestStatus::ClosedWon, RequestStatus::ClosedLost,
    ];

    /** Про саму сделку: счёт, оплата, доставка, документы — это по заявке. */
    private const ABOUT_DEAL = '/сч[её]т|оплат|оплач|плат[её]ж|реквизит|карточк|договор|спецификац|доставк|отгруз|самовывоз|забра|срок|скидк|дешевле|(?<!\p{L})(?:кп|упд|ндс|инн|эдо)(?!\p{L})|предложени|согласов|накладн|довереннос|трек/iu';

    private const NEED = '/(?<!\p{L})(?:нуж[не]\p{L}*|надо|требу\p{L}+|интересу\p{L}+|посмотри\p{L}*|подбер\p{L}+|подбор\p{L}*|найд\p{L}+|цен[ауы]|стоимост\p{L}+|сколько стоит|есть ли|ещ[её]|также|так(?:ой|ая|ое|ую|ие|их)|запрос\p{L}*|заявк\p{L}*|заказать|\d+\s*(?:шт|штук\p{L}*|компл\p{L}*|пар\p{L}?|метр\p{L}*))(?!\p{L})/iu';

    public static function quoteIsOut(Request $request): bool
    {
        return in_array($request->status, self::AFTER_QUOTE, true);
    }

    /**
     * Похоже на новую потребность.
     *
     * @param  list<string>  $fileNames
     */
    public static function looksLike(string $text, array $fileNames = []): bool
    {
        $text = trim($text);
        // Платёжка, карточка предприятия, подписанный счёт — по этой же сделке.
        if (self::aboutDeal($text.' '.implode(' ', $fileNames))) {
            return false;
        }

        return $fileNames !== [] || BotPriceService::skusIn($text) !== [] || preg_match(self::NEED, $text) === 1;
    }

    /** Про счёт, оплату, доставку, документы — не новая деталь. */
    public static function aboutDeal(string $text): bool
    {
        return preg_match(self::ABOUT_DEAL, $text) === 1;
    }

    /** Сообщение менеджера ждёт ответа клиента. */
    public static function isQuestion(string $text): bool
    {
        return preg_match('/\?|(?<!\p{L})(?:прошу(?!\s+прощени)|уточн\p{L}+|пришлит\p{L}*|подскажит\p{L}*|напишит\p{L}*|сообщит\p{L}*|нужн\p{L}+\s+(?:фото|уточн\p{L}+)|как(?:ой|ая|ое|ие))(?!\p{L})/iu', $text) === 1;
    }

    /** Клиент сейчас отвечает на вопрос менеджера по этой заявке. */
    public static function answersManager(MessengerChat $chat, Request $request): bool
    {
        $own = fn () => MessengerMessage::query()->where('messenger_chat_id', $chat->id)->where('request_id', $request->id);
        $last = $own()->whereIn('kind', ['manager', 'live'])->whereNull('meta->event')->latest('id')->first();
        if ($last === null || ! self::isQuestion(strip_tags((string) $last->text))) {
            return false;
        }
        $first = $own()->where('kind', 'client')->where('id', '>', $last->id)->oldest('id')->first();

        return $first === null || $first->created_at->gt(now()->subMinutes(self::ANSWER_MINUTES));
    }

    /**
     * Спросить клиента: к заявке $request или новая?
     *
     * @param  list<string>  $fileNames
     */
    public static function shouldAsk(MessengerChat $chat, Request $request, string $text, array $fileNames = []): bool
    {
        return self::quoteIsOut($request) && self::looksLike($text, $fileNames) && ! self::answersManager($chat, $request);
    }
}
