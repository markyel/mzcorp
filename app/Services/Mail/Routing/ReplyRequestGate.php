<?php

namespace App\Services\Mail\Routing;

use App\Enums\EmailCategory;
use App\Models\EmailMessage;
use App\Services\Mail\EmailTextCleanerService;
use App\Services\Mail\InboundReplyLinker;
use App\Services\RequestItemParsingService;

/**
 * Можно ли заводить заявку по ответу клиента, который ни к одной заявке не привязался. Общий шаг для разбора письма
 * (CreateRequestHandler) и догона категорий (mail:categorize): догон заводил заявки в обход ожидания родителя —
 * MZ2026-05813, 16.12.2026: «спасибо» на «переслал в бухгалтерию» стало заявкой через две минуты.
 *
 *   reply_awaits_parent — письмо-родитель ещё станет заявкой (застрявшее письмо клиента), ждём, чтобы не задвоить сделку;
 *   reply_without_request_content — ответ на наше письмо вне заявок (акт сверки, документы, оплата), а продавать в нём
 *       нечего: нет артикулов, количества, номера нашего КП / счёта, вопроса о цене или покупке, файлов по делу.
 *       Ответ на наше КП из 1С письмом («RE: 375314») или новая просьба — заявка, как раньше (за 30 дней до 16.12 так
 *       было 12 сделок из 42 таких ответов).
 */
final class ReplyRequestGate
{
    public const AWAITS_PARENT = 'reply_awaits_parent';

    public const NO_CONTENT = 'reply_without_request_content';

    /** Документы бухгалтерии во вложениях — не повод для заявки. */
    private const ACCOUNTING_FILE = '/(акт|сверк|упд|сч[её]т[-\s_]?фактур|платеж|платёж|п[\s_.]*п|выписк|реквизит|договор|доверенност)/iu';

    public function __construct(
        private readonly InboundReplyLinker $linker,
        private readonly EmailTextCleanerService $cleaner,
    ) {
    }

    /** @return string|null причина не заводить заявку (стадия журнала решений) или null — заводить */
    public function holds(EmailMessage $message): ?string
    {
        if ($this->linker->parentAwaitingRequest($message)) {
            return self::AWAITS_PARENT;
        }
        if ($message->category === EmailCategory::ThreadReply->value && $this->linker->repliesToOurLetterOutsideRequests($message)) {
            $files = $message->attachments()->get(['filename', 'mime_type', 'is_inline', 'content_id', 'size_bytes'])
                ->reject(fn ($a) => RequestItemParsingService::isOwnEmbeddedImage($a))
                ->filter(fn ($a) => ! $a->is_inline)
                ->pluck('filename')->map(fn ($n) => (string) $n)->all();

            if (! self::sellable($this->cleaner->clientOwnText($message), (string) $message->subject, $files)) {
                return self::NO_CONTENT;
            }
        }

        return null;
    }

    /**
     * Есть ли в ответе что продавать. Сомнение — в пользу заявки: потерять сделку хуже, чем закрыть лишнюю заявку.
     *
     * @param  list<string>  $files  имена вложений клиента (без наших логотипов)
     */
    public static function sellable(string $ownText, string $subject, array $files): bool
    {
        // Адреса и ссылки — не артикулы (proektservis174@yandex.ru).
        $text = mb_strtolower((string) preg_replace(['/\S+@\S+/u', '/https?:\/\/\S+/u'], ' ', $ownText));
        $subj = mb_strtolower($subject);

        // Номер нашего КП (33xxxx–39xxxx) или счёта в теме / тексте: «RE: 375314», «Re: 22 342588/ 2771», «FW: 12878»,
        // «счёт 12760».
        if (preg_match('/(?<![\d\p{L}])3[3-9]\d{4}(?![\d])/u', $subj.' '.$text)
            || preg_match('/^\W*(?:(?:re|fw|fwd|ответ|пересл\p{L}*)\s*:\s*)*\d{4,6}\b/iu', $subject)
            // «р/счет 40702810…» в подписи — не номер счёта на оплату.
            || preg_match('/сч[её]т\p{L}*\D{0,12}\d{4,6}(?!\d)/u', $subj.' '.$text)) {
            return true;
        }
        // Артикулы: наши M-коды и коды из букв с цифрами (KM713160G02, LXW5-11G3, ПЛВ13-К1В0105). Не артикулы — «доб.906»,
        // «2026г», «тел.8-922…» из подписи.
        if (preg_match('/(?<![\p{L}\d])[mм]\d{4,6}(?!\d)/u', $text)) {
            return true;
        }
        foreach (preg_split('/[\s,;:()«»"\'!?]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $token = trim($token, '.-/');
            if (mb_strlen($token) >= 5 && preg_match_all('/\p{L}/u', $token) >= 2 && preg_match_all('/\d/u', $token) >= 3
                && ! preg_match('/^(?:доб|тел|моб|факс|инн|кпп|огрн|бик|р\/?с|к\/?с|оф|кв|стр|корп|д\.|г\.)/u', $token)) {
                return true;
            }
        }
        // Количество и слова покупки.
        if (preg_match('/\d+\s*(?:шт|штук|компл|пар[аы]?\b|м\b|метр|рулон)/u', $text)
            || preg_match('/(?:цен[аыуе]|стоимост|наличи|коммерческ|предложени|\bкп\b|выстав|заказ|купить|приобр|нужн[оаы]?\b|требует|интересует|подбер|подобр|аналог|срок\p{L}*\s+поставк|поставк|запчаст|деталь|позици|(?<![\p{L}\/])сч[её]т(?!\s*\d{15})|самовывоз|отгруз|забер|доставк)/u', $text)) {
            return true;
        }
        // Файлы по делу (фото детали, спецификация, заявка); документы бухгалтерии — нет.
        foreach ($files as $name) {
            if (! preg_match(self::ACCOUNTING_FILE, $name)) {
                return true;
            }
        }

        return false;
    }
}
