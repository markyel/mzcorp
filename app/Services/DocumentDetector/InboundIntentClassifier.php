<?php

namespace App\Services\DocumentDetector;

use App\Enums\DetectorType;
use App\Enums\RequestStatus;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Prompts\Mail\ClassifyClientResponsePrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\Request\ClientOtherRequests;
use Illuminate\Support\Facades\Log;

/**
 * Inbound-классификатор клиентских ответов (Foundation §7.2).
 *
 * Триггер: входящее письмо, привязанное к Request в одном из ELIGIBLE_STATUSES:
 *   new / assigned / in_progress (ранние — но автоприменяется ТОЛЬКО decline,
 *   чтобы ловить отмену ДО КП), quoted / under_review / postponed_until /
 *   awaiting_client_clarification / awaiting_invoice / invoiced.
 *   awaiting_invoice/invoiced — ловить отказ после счёта (auto-close lost).
 * LLM (gpt-4o-mini) определяет intent клиента, возвращает структурированный
 * ответ; сервис мапит intent → DetectorType и возвращает payload для
 * AiDecisionService::recordSuggestion.
 *
 * Confidence < 0.6 → принудительно unclear (защита в самом промпте,
 * дублируется в коде на всякий случай).
 */
class InboundIntentClassifier
{
    /**
     * Статусы Request, в которых имеет смысл классифицировать reply.
     * Для остальных статусов inbound — это либо новая заявка (handled
     * IncomingMailProcessor), либо нерелевантный шум.
     *
     * @var array<int, RequestStatus>
     */
    private const ELIGIBLE_STATUSES = [
        // Ранние рабочие статусы (до квотирования) — чтобы ловить явную отмену/
        // отказ клиента ДО отправки КП (кейс M-2026-4710 «задвоила запрос,
        // закрывайте»). В них автоприменяется ТОЛЬКО decline (см. EARLY_STATUSES
        // ниже) — прочие интенты тут преждевременны.
        RequestStatus::New,
        RequestStatus::Assigned,
        RequestStatus::InProgress,
        RequestStatus::Quoted,
        RequestStatus::UnderReview,
        RequestStatus::PostponedUntil,
        RequestStatus::AwaitingClientClarification,
        RequestStatus::AwaitingInvoice,
        RequestStatus::Invoiced,
    ];

    /**
     * Ранние статусы (до квотирования): классифицируем reply, но автоприменяем
     * ТОЛЬКО decline/new_request — остальные интенты (счёт/доп.позиции/
     * согласование/отложить) преждевременны, оставляем менеджеру.
     *
     * @var array<int, RequestStatus>
     */
    private const EARLY_STATUSES = [
        RequestStatus::New,
        RequestStatus::Assigned,
        RequestStatus::InProgress,
    ];

    private const CONFIDENCE_FLOOR = 0.6;

    /**
     * Потолок confidence для invoice_request БЕЗ слова «счёт» в письме: ниже
     * порога auto-apply (detector.confidence_threshold=0.85), выше floor(0.6) —
     * решение остаётся подсказкой, заявку в «ждёт счёт» авто не переводит.
     */
    private const INVOICE_NO_TOKEN_CONF_CAP = 0.7;

    /** Токены явного запроса счёта в тексте письма клиента. */
    private const INVOICE_TOKENS_RE = '/сч[её]т|на\s+оплат|invoice|инвойс/iu';

    /** Маркеры начала процитированной истории — режем перед проверкой токена. */
    private const QUOTE_MARKERS_RE = [
        '/-{10,}/u',
        '/\d{1,2}\.\d{2}\.\d{4}[ ,][^:]{0,60}?(?:пишет|написал(?:а)?|wrote)\s*:/iu',
        '/\d{1,2}\.\d{2}\.\d{4},\s*\d{1,2}:\d{2},/u',
        '/\bКому\s*:/u',
        '/\b(?:From|От\s+кого)\s*:/u',
        '/^\s*>\s?/mu',
    ];

    public function __construct(
        private readonly OpenAIChatService $openai,
        private readonly ClassifyClientResponsePrompt $prompt,
        private readonly \App\Services\Mail\InternalSenderDetector $internal = new \App\Services\Mail\InternalSenderDetector(),
    ) {}

    public function isApplicable(Request $request): bool
    {
        return in_array($request->status, self::ELIGIBLE_STATUSES, true);
    }

    /**
     * @return ?array{type: ?DetectorType, confidence: float, payload: array<string, mixed>}
     *                                                                                       type === null с payload.intent === 'new_request' — сигнал «это отдельная
     *                                                                                       новая заявка в треде» (обрабатывает MailRouter, не AiDecisionService).
     */
    public function classify(EmailMessage $message, Request $request): ?array
    {
        if (! $this->isApplicable($request)) {
            return null;
        }

        // Породившее (первое) письмо заявки НЕ классифицируем как reply/intent:
        // его содержимое УЖЕ определило заявку и её позиции при создании — это
        // не ответ клиента на нашу реакцию. Признак: письмо заингестилось РАНЬШЕ
        // создания заявки (заявку создают ИЗ него) → created_at письма < created_at
        // заявки. Настоящий ответ клиента всегда приходит ПОСЛЕ создания заявки.
        // Кейс M-2026-6860: заявка создана из письма «нужен арт IPEH-002021»;
        // из-за гонки КП успел увести в Quoted, после чего intent на ТОМ ЖЕ
        // первом письме классифицировался как additional_items → откат
        // Quoted→InProgress, и заявка застряла (InProgress авто-закрытием не
        // покрыт). Гард покрывает и старые тредовые письма, привязанные
        // reply-linker'ом задним числом (они тоже предшествуют заявке).
        if ($message->created_at !== null && $request->created_at !== null
            && $message->created_at->lessThan($request->created_at)) {
            EmailMessage::query()->whereKey($message->id)->update(['intent_classified_at' => now()]);
            Log::info('InboundIntentClassifier: originating/pre-request email — intent not applied', [
                'email_message_id' => $message->id,
                'request_id' => $request->id,
                'message_created_at' => (string) $message->created_at,
                'request_created_at' => (string) $request->created_at,
            ]);

            return null;
        }

        // Внутренняя переписка сотрудников НЕ влияет на статус заявки: влияют
        // только письма, где заказчик на одной из сторон (отправитель или
        // получатель). Кейс M-2026-6071: письмо руководителя менеджеру (наш
        // отправитель, заказчика среди получателей нет — только личный CC
        // коллеги) авто-переводило «КП отправлено» → «На согласовании».
        // Помечаем intent_classified_at, чтобы догоняющий крон не перебирал.
        if (! $this->internal->affectsRequestStatus($message, $request->client_email)) {
            EmailMessage::query()->whereKey($message->id)->update(['intent_classified_at' => now()]);
            Log::info('InboundIntentClassifier: internal-only email — status not affected', [
                'email_message_id' => $message->id,
                'request_id' => $request->id,
                'from' => $message->from_email,
            ]);

            return null;
        }

        $messages = $this->prompt->build($message, $request);

        try {
            $result = $this->openai->chat(
                $messages,
                config('services.openai.intent_model', 'gpt-4o-mini'),
                [
                    'temperature' => 0,
                    'max_tokens' => 600,
                    'response_format' => ['type' => 'json_object'],
                ],
            );
        } catch (\Throwable $e) {
            Log::warning('InboundIntentClassifier: LLM call failed (non-fatal)', [
                'email_message_id' => $message->id,
                'request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $parsed = json_decode($result['content'] ?? '', true);
        if (! is_array($parsed) || ! isset($parsed['intent'])) {
            Log::warning('InboundIntentClassifier: invalid LLM response', [
                'email_message_id' => $message->id,
                'request_id' => $request->id,
                'raw' => mb_substr((string) ($result['content'] ?? ''), 0, 400),
            ]);

            return null;
        }

        // LLM ОТВЕТИЛ (валидный JSON) — помечаем письмо как классифицированное,
        // даже если intent окажется unclear/non-actionable. Транзиентный сбой
        // выше (429/quota) сюда не доходит (return null без отметки), поэтому
        // догоняющий крон повторит ТОЛЬКО реально пролетевшие письма.
        EmailMessage::query()->whereKey($message->id)->update(['intent_classified_at' => now()]);

        $intent = (string) $parsed['intent'];
        $confidence = (float) ($parsed['confidence'] ?? 0);

        // Floor: ниже порога — unclear.
        if ($confidence < self::CONFIDENCE_FLOOR) {
            $intent = 'unclear';
        }

        $type = $this->intentToDetectorType($intent, $request->status);

        // Клиент отозвал просьбу о счёте («отбой, не надо пока счёт»), а счёт ещё не выставлен: заявка из
        // «ждёт счёт» — обратно в «КП отправлено». Модель читает это как «отложил» (подсказка, статус не
        // двигался — MZ2026-01114, 13.11.2026). Явный отказ (decline) главнее — его не перекрываем.
        if ($request->status === RequestStatus::AwaitingInvoice
            && $type !== DetectorType::InboundDecline
            && self::withdrawsInvoiceRequest($this->ownText($message))
            && ! \App\Models\Invoice::query()->where('request_id', $request->id)->whereNull('cancelled_at')->exists()
        ) {
            $type = DetectorType::InboundInvoiceWithdrawn;
            $confidence = max($confidence, 0.9);
        }

        // new_request не мапится в DetectorType (это не переход статуса, а
        // создание ОТДЕЛЬНОЙ заявки). Пробрасываем сигнал через payload.intent —
        // MailRouter сам разветвит (spin-off). Прочие intent'ы без типа → null.
        if ($type === null && $intent !== 'new_request') {
            return null;
        }

        // Дополнительная защита: clarification_response уместен ТОЛЬКО при
        // awaiting_client_clarification. Если LLM ошибся — downgrade в unclear.
        if ($type === DetectorType::InboundClarificationResponse
            && $request->status !== RequestStatus::AwaitingClientClarification
        ) {
            $type = DetectorType::InboundUnclear;
        }

        // Детерминированный гард авто-счёта: invoice_request авто-переводит
        // заявку в awaiting_invoice («ждёт счёт»). Но модель охотно принимает
        // любое подтверждение («Да», «да, такой нужен», «верно», «вы же уже
        // выставляли КП») за согласие на счёт. Если в НОВОМ тексте письма
        // (без цитаты) нет явного упоминания счёта/оплаты — НЕ авто-применяем:
        // роняем confidence ниже порога auto-apply, решение остаётся подсказкой
        // менеджеру. Кейсы M-2026-4607/5074/5978/5857. Промптом это не лечится —
        // у модели сильный прайор «подтверждение после КП = счёт».
        if ($type === DetectorType::InboundInvoiceRequest
            && ! $this->mentionsInvoiceToken($message)
            && $confidence > self::INVOICE_NO_TOKEN_CONF_CAP
        ) {
            $confidence = self::INVOICE_NO_TOKEN_CONF_CAP;
        }

        // Счёт обещан ПОТОМ: «да всё подходит, ждём оплату, как оплатят — мы
        // попросим счёт» (M-2026-18985), «при поступлении предоплаты запросим
        // счёт» (M-2026-4162). Слово «счёт» есть, но клиент ждёт денег у себя —
        // это «на согласовании», а не «ждёт счёт».
        if ($type === DetectorType::InboundInvoiceRequest
            && (new \App\Services\Mail\InvoiceMentionMatcher)->defersInvoice($this->ownText($message))
        ) {
            $type = DetectorType::InboundUnderReview;
        }

        // В ранних статусах (до квотирования) автоприменяем ТОЛЬКО decline
        // (явная отмена/отказ). Остальные интенты (счёт/доп.позиции/согласование/
        // отложить) на ранней стадии преждевременны — downgrade в unclear,
        // решает менеджер. new_request (type=null) проходит — это спин-офф.
        if (in_array($request->status, self::EARLY_STATUSES, true)
            && $type !== null
            && $type !== DetectorType::InboundDecline
        ) {
            $type = DetectorType::InboundUnclear;
        }

        // «Клиент добавил позиции» откатывает заявку «в работу» — поэтому два
        // детерминированных гарда (кейсы M-2026-17147, M-2026-17148, 24.09):
        //  • письмо устарело: после него мы уже отправили распознанный КП или
        //    счёт — уточнение из письма («10 штук») уже в документе, откат
        //    стирал бы результат работы;
        //  • это подтверждение заказа, а не новые позиции: «прошу поставить на
        //    комплектацию», «в резерв», «отгружайте» — после счёта модель
        //    читала это как расширение сделки;
        //  • это правка уже выставленного документа, а не новая позиция:
        //    «бонусную карту прикрепите», «со скидкой», «поменяйте реквизиты»
        //    (M-2026-16514: «Бонусную карту ещё прикрепите» после счёта).
        // Во всех случаях — подсказка менеджеру (unclear), статус не двигаем.
        if ($type === DetectorType::InboundExtension
            && ($this->answeredByLaterDocument($message, $request) || $this->looksLikeOrderConfirmation($message) || $this->looksLikeDocumentAdjustment($message))
        ) {
            $type = DetectorType::InboundUnclear;
        }

        // Клиент пишет про ДРУГУЮ свою открытую заявку: «жду ответ по второму запросу на вкладыш башмака. Хотелось бы
        // заказы объединить», её номер — не дополнение этой (MZ2026-04290, 07.12.2026: вкладыш дописался сюда, а вёл
        // его другой менеджер в MZ2026-04674). Подсказка менеджеру, статус не двигаем.
        $otherRequest = null;
        if ($type === DetectorType::InboundExtension) {
            $own = $this->ownText($message);
            $others = ClientOtherRequests::of($request);
            if ($others->isNotEmpty() && (ClientOtherRequests::refersToAnother($own) || ClientOtherRequests::referenced($own, $others) !== null)) {
                $type = DetectorType::InboundUnclear;
                $otherRequest = ClientOtherRequests::referenced($own, $others)?->internal_code;
            }
        }

        $payload = [
            'intent' => $intent,
            'reasoning' => $parsed['reasoning'] ?? null,
            'suggested_resume_date' => $parsed['suggested_resume_date'] ?? null,
            'suggested_closed_lost_reason' => $parsed['suggested_closed_lost_reason'] ?? null,
            'cited_phrase' => $parsed['cited_phrase'] ?? null,
            // Клиент пишет про другую свою заявку — какую (подсказка менеджеру).
            'other_request' => $otherRequest,
            'usage' => $result['usage'] ?? null,
        ];

        // Если LLM прислал дату для postponement — пробросим её в payload
        // как postponed_until для использования при apply (transitionTo с
        // payload, AttentionService прочитает его).
        if (! empty($parsed['suggested_resume_date'])
            && $type === DetectorType::InboundPostponed
        ) {
            $payload['transition_payload'] = [
                'postponed_until' => $parsed['suggested_resume_date'],
            ];
        }

        Log::info('InboundIntentClassifier: classified', [
            'email_message_id' => $message->id,
            'request_id' => $request->id,
            'intent' => $intent,
            'type' => $type?->value,
            'confidence' => $confidence,
        ]);

        return [
            'type' => $type,
            'confidence' => $confidence,
            'payload' => $payload,
        ];
    }

    /**
     * Есть ли в НОВОМ тексте письма клиента (без процитированной истории)
     * явное упоминание счёта/оплаты. Цитату режем — иначе «счёт» из нашего же
     * КП/предыдущего письма в цитате даст ложное срабатывание.
     */
    private function mentionsInvoiceToken(EmailMessage $message): bool
    {
        $text = $this->ownText($message);
        if ($text === '') {
            return false;
        }

        // Слабое упоминание счёта — единый владелец понятия InvoiceMentionMatcher.
        return (new \App\Services\Mail\InvoiceMentionMatcher)->mentions($text);
    }

    /**
     * Клиент отзывает просьбу о счёте: «отбой, не надо пока счёт», «счёт не нужен», «не выставляйте счёт»,
     * «отмените счёт». Только по собственному тексту клиента (без цитаты).
     */
    public static function withdrawsInvoiceRequest(string $own): bool
    {
        if ($own === '') {
            return false;
        }
        // Между отрицанием и «счёт» — только служебные слова: иначе «Выставляйте счёт. Доставки не надо»,
        // «не отправляем за счёт», «Мне нужен счёт» (в «Мне нужен» — «не нужен») читались как отзыв.
        // Только «счёт/счёта» (не «в счёте», «по счёту»), вопрос («Обновлять счёт не нужно?») — не отзыв.
        $fill = '(?:(?:пока|нам|вам|уже|ещё|еще|этот|новый|выставлять|высылать|присылать|делать|пожалуйста)[\s,]+){0,3}';
        $neg = '(?<!\p{L})(?:не\s+(?:надо|нужно|нужен|требуется|выставля\S*|высыла\S*|присыла\S*|отправля\S*|делайте)|отбой|отмен\S*|отзыва\S*)';
        $bill = '(?<!\p{L})сч[её]та?(?!\p{L})';

        return (bool) preg_match('/'.$neg.'[\s,.!—-]*'.$fill.$bill.'(?![^.!?\n]*\?)/iu', $own)
            || (bool) preg_match('/'.$bill.'[\s,]+'.$fill.'(?:не\s+(?:надо|нужно|нужен|требуется)|отменя\S*|отмен\S*)(?![^.!?\n]*\?)/iu', $own);
    }

    /**
     * Собственный текст клиента — единый владелец понятия
     * (EmailTextCleanerService::clientOwnText). Если после среза цитаты
     * осталось меньше 12 символов (ответ-«одно слово» под цитатой), как и
     * раньше берём весь текст, чтобы не потерять короткое «Счёт, пожалуйста».
     */
    private function ownText(EmailMessage $message): string
    {
        $raw = trim((string) ($message->body_plain ?: strip_tags((string) $message->body_html)));
        if ($raw === '') {
            return '';
        }
        $own = trim(app(\App\Services\Mail\EmailTextCleanerService::class)->clientOwnText($message));

        return mb_strlen($own) >= 12 ? $own : $raw;
    }

    /** После письма клиента по заявке уже ушёл распознанный КП или счёт. */
    private function answeredByLaterDocument(EmailMessage $message, Request $request): bool
    {
        if ($message->sent_at === null) {
            return false;
        }

        return \App\Models\OutboundQuote::query()
            ->where('outbound_quotes.request_id', $request->id)
            ->join('email_messages as em', 'em.id', '=', 'outbound_quotes.email_message_id')
            ->where('em.sent_at', '>', $message->sent_at)
            ->exists();
    }

    /**
     * «Прошу поставить на комплектацию / в резерв», «отгружайте», «запускайте в
     * работу» — клиент подтверждает заказ, а не добавляет позиции.
     */
    public static function isOrderConfirmationText(string $text): bool
    {
        return (bool) preg_match(
            '~постав\w*\s+(на|в)\s+(комплектаци|резерв|сборк)|в\s+резерв|отгружайте|запускайте|отгрузите|собирайте~iu',
            $text,
        );
    }

    /**
     * «Бонусную карту прикрепите», «примените скидку», «поменяйте реквизиты /
     * плательщика», «перевыставьте счёт» — правка КП/счёта, а не новая позиция.
     * Если в письме названы артикулы или количества («М09436 - 13 шт. Реквизиты
     * Заказчика: …», M-2026-3461) — это дозаказ, гард не срабатывает.
     */
    public static function isDocumentAdjustmentText(string $text): bool
    {
        $adjusts = preg_match(
            '~(бонусн|скидочн|дисконтн)\w*\s+карт|карт\w*\s+(клиента|лояльности|покупателя)|скидк|реквизит|плательщик|перевыстав|переделайте\s+сч|исправьте\s+сч|пересчитайте\s+сч~iu',
            $text,
        );
        $namesPositions = preg_match('~\b[MМ]\d{4,6}\b|\d+\s*(шт|штук|компл|пар)\b~iu', $text);

        return $adjusts && ! $namesPositions;
    }

    private function looksLikeDocumentAdjustment(EmailMessage $message): bool
    {
        $own = trim(app(\App\Services\Mail\EmailTextCleanerService::class)->clientOwnText($message));

        return $own !== '' && self::isDocumentAdjustmentText($own);
    }

    private function looksLikeOrderConfirmation(EmailMessage $message): bool
    {
        $own = trim(app(\App\Services\Mail\EmailTextCleanerService::class)->clientOwnText($message));

        return $own !== '' && self::isOrderConfirmationText($own);
    }

    private function intentToDetectorType(string $intent, RequestStatus $currentStatus): ?DetectorType
    {
        return match ($intent) {
            'under_review_acknowledgment' => DetectorType::InboundUnderReview,
            'postponement_request' => DetectorType::InboundPostponed,
            'invoice_request' => DetectorType::InboundInvoiceRequest,
            'decline_with_reason' => DetectorType::InboundDecline,
            'clarification_response' => DetectorType::InboundClarificationResponse,
            'additional_items' => DetectorType::InboundExtension,
            'unclear' => DetectorType::InboundUnclear,
            // 'new_request' намеренно не мапится — обрабатывается отдельно.
            default => null,
        };
    }
}
