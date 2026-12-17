<?php

namespace App\Services\Mail\Routing\Handlers;

use App\Enums\ClientNotificationType;
use App\Enums\DetectorType;
use App\Enums\EmailCategory;
use App\Enums\MailDirection;
use App\Enums\MailboxType;
use App\Enums\RequestStatus;
use App\Jobs\Mail\DeliverToManagerInboxJob;
use App\Jobs\Mail\MatchClarificationAnswersJob;
use App\Jobs\Mail\ParseRequestItemsJob;
use App\Jobs\Mail\RevivalReplyMatcherJob;
use App\Models\ClarificationBatch;
use App\Models\ClientNotificationSent;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Services\DocumentDetector\AiDecisionService;
use App\Services\DocumentDetector\InboundIntentClassifier;
use App\Services\Mail\EmailTextCleanerService;
use App\Services\Mail\InternalSenderDetector;
use App\Services\Mail\PostSaleFulfillmentDetector;
use App\Services\Mail\ReplyParseGate;
use App\Services\Mail\Routing\InboundRoutingHandler;
use App\Services\Mail\Routing\RoutingContext;
use App\Services\Mail\Routing\RoutingDecision;
use App\Services\Request\AttentionService;
use App\Services\Request\DelegatedRequestNotifier;
use App\Services\Request\ReassignService;
use App\Services\Request\RequestExtensionService;
use Illuminate\Support\Facades\Log;

/**
 * Письмо привязано к существующей ОТКРЫТОЙ заявке (ответ клиента в тред):
 *  1. sticky direct_mailbox — письмо пришло в личный ящик X, а заявка у Y →
 *     переподчинить на X (Foundation §1.5, кейс M-2026-1651);
 *  2. внутренняя переписка сотрудников (клиента нет ни с одной стороны) —
 *     без эффектов на статус/attention/парсинг (кейс M-2026-6071);
 *  3. ReplyParseGate — есть ли в письме сигналы позиций;
 *  4. LLM-интент ответа (один раз, до парсинга): new_request с уверенностью ≥
 *     порога → спин-офф в отдельную заявку; additional_items на пост-КП
 *     стадии → подсказка «возможно новая заявка»;
 *  5. парсер дополнительных позиций (force), доставка/перенос письма менеджеру
 *     (Deliver → Route цепочкой), attention «ответ клиента», уведомление
 *     acting-менеджеров, запись suggestion по интенту, матчинг ответов на
 *     уточнения, матчинг ответа на оживляющее письмо.
 *
 * Перенесено из MailRouter::route() без изменений логики (2026-09-09).
 */
final class LinkedThreadHandler implements InboundRoutingHandler
{
    /**
     * Порог уверенности LLM, при котором ответ в треде разворачивается в
     * ОТДЕЛЬНУЮ новую заявку (intent=new_request). Ниже — линкуем к текущей
     * заявке как обычный reply (безопаснее: расширение обратимо разъединением).
     */
    private const NEW_REQUEST_CONFIDENCE = 0.8;

    /**
     * Плашка «возможно новая заявка» — только после счёта (решение заказчика 29.10.2026).
     * До счёта «посчитайте ещё вот это» — расширение той же сделки: на истории менеджеры
     * приняли плашку в «КП отправлено» 6 раз из 73, «На согласовании» — 1 из 9; после
     * счёта — 11 из 45.
     *
     * @var list<RequestStatus>
     */
    private const POSSIBLE_NEW_REQUEST_STATUSES = [
        RequestStatus::AwaitingInvoice,
        RequestStatus::Invoiced,
        RequestStatus::Paid,
        RequestStatus::ClosedWon,
    ];

    public function __construct(
        private readonly InternalSenderDetector $internalDetector,
        private readonly ReplyParseGate $parseGate,
        private readonly InboundIntentClassifier $inboundClassifier,
        private readonly AiDecisionService $aiDecisions,
        private readonly AttentionService $attention,
        private readonly RequestExtensionService $extension,
        private readonly PostSaleFulfillmentDetector $postSale,
        private readonly EmailTextCleanerService $cleaner,
    ) {
    }

    public function handle(RoutingContext $ctx): ?RoutingDecision
    {
        $message = $ctx->message;
        $linkedRequest = $ctx->linkedRequest;
        if ($linkedRequest === null) {
            return null;
        }

        // Ответ поставщика в треде клиентской заявки: менеджер слал запрос цены из почтовой программы
        // в цепочке письма клиента (поставщики в скрытой копии), запроса поставщику в системе нет —
        // SupplierReplyHandler его не узнал. Отправитель — адрес из справочника поставщиков, не клиент
        // заявки и не контакт клиентов: письмо остаётся при заявке, но во вкладке «Поставщики»
        // (category=supplier_reply), без статуса, разбора позиций и переподчинения. Кейс MZ2026-00452.
        if ($this->isSupplierInClientThread($message, $linkedRequest)) {
            $message->forceFill([
                'category' => EmailCategory::SupplierReply->value,
                'categorized_at' => now(),
            ])->save();
            Log::info('MailRouter: supplier reply in a client request thread — supplier tab', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'from_email' => $message->from_email,
            ]);
            // Один открытый запрос этой организации в заявке — письмо к нему, цены разберутся (MZ2026-00795).
            try {
                $inquiry = app(\App\Services\Supplier\SupplierInquiryService::class)->attachToSoleOrgInquiry($message, $linkedRequest->id);
            } catch (\Throwable $e) {
                $inquiry = null;
                Log::warning('MailRouter: supplier org inquiry attach failed (non-fatal)', ['email_message_id' => $message->id, 'error' => $e->getMessage()]);
            }

            return new RoutingDecision('supplier_in_client_thread', $linkedRequest->id, $inquiry !== null ? ['supplier_inquiry_id' => $inquiry->id] : []);
        }

        // Жёсткое правило sticky direct_mailbox для reply'ев (Foundation §1.5):
        // если письмо пришло в личный ящик X, а связанная Request у другого
        // assigned-менеджера Y — переподчинить Request на X. Уважаем выбор клиента.
        // После reassign MailDeliverToManagerService пометит «already in manager
        // mailbox, skip» — никаких лишних копий.
        try {
            $this->applyStickyDirectMailboxOnReply($message, $linkedRequest);
            // Refresh — assigned_user_id мог поменяться внутри reassign.
            $linkedRequest = $linkedRequest->fresh() ?? $linkedRequest;
            $ctx->linkedRequest = $linkedRequest;
        } catch (\Throwable $e) {
            Log::warning('MailRouter: sticky direct_mailbox reassign failed (non-fatal)', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Внутренняя переписка сотрудников (наш отправитель, заказчика нет
        // среди получателей — напр. руководитель→менеджер с личным CC) НЕ
        // влияет на заявку: ни статус, ни attention «клиент ответил», ни
        // автопарсинг позиций. Письмо остаётся в треде (видно + доставляется),
        // но эффектов не даёт. Кейс M-2026-6071. Гейт статуса продублирован
        // в InboundIntentClassifier::classify (покрывает и крон self-heal).
        $internalOnly = ! $this->internalDetector->affectsRequestStatus($message, $linkedRequest->client_email);
        if ($internalOnly) {
            Log::info('MailRouter: internal correspondence (no client on any side) — no status/parse effects', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'from' => $message->from_email,
            ]);
        }

        // ReplyParseGate отрезает «спасибо, фото прилагаю» — короткие
        // сопроводительные reply'и, где Vision на attachments мог бы ложно
        // сгенерировать дубликаты позиций (см. M-2026-0759).
        $shouldParse = true;
        try {
            $shouldParse = $this->parseGate->shouldParse($message);
        } catch (\Throwable $e) {
            Log::warning('MailRouter: ReplyParseGate failed (default to parse)', [
                'email_message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Foundation §7.2 + расширение vs новая заявка: классифицируем intent
        // ОДИН раз ЗДЕСЬ (до парсинга), чтобы при new_request успеть развернуть
        // письмо в ОТДЕЛЬНУЮ заявку ДО того, как парсер добавит позиции в
        // текущую. Результат переиспользуем ниже для recordSuggestion.
        $intentResult = null;
        if (! $internalOnly && $this->inboundClassifier->isApplicable($linkedRequest)) {
            try {
                $intentResult = $this->inboundClassifier->classify($message->fresh(), $linkedRequest);
            } catch (\Throwable $e) {
                Log::warning('MailRouter: inbound intent classifier failed (non-fatal)', [
                    'email_message_id' => $message->id,
                    'request_id' => $linkedRequest->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // new_request: клиент прислал СОВЕРШЕННО НОВУЮ заявку в старом треде.
        // Разворачиваем письмо в отдельную Request (с авто-назначением),
        // текущую не трогаем и выходим. Гейт: сигналы позиций (shouldParse) +
        // порог уверенности. Ошибка LLM обратима (merge назад).
        $confirmsOrder = false;
        if ($linkedRequest->status->isPostQuote()) {
            // Подтверждение уже размещённого заказа («прошу принять заказ ЦБ-2237»,
            // PDF «Заказ поставщику № …», подписанная спецификация) после нашего
            // КП/счёта — не новая заявка, даже если LLM уверен и в PDF есть
            // позиции (они те же). Кейс M-2026-18707 из треда счёта 10536.
            $confirmsOrder = $this->postSale->confirmsPlacedOrder($this->cleaner->clientOwnText($message));
            if ($confirmsOrder && ($intentResult['payload']['intent'] ?? null) === 'new_request') {
                Log::info('MailRouter: order confirmation in a post-quote thread — new_request intent ignored, no spin-off', [
                    'email_message_id' => $message->id,
                    'request_id' => $linkedRequest->id,
                    'intent_confidence' => (float) ($intentResult['confidence'] ?? 0),
                ]);
            }
        }

        // Клиент отвечает на наш вопрос — это ответ, а не новая заявка, как бы ни решил LLM (MZ2026-02505 → 02520,
        // 20.11.2026: «укажите марку эскалатора и пришлите фото» → клиент прислал фото и марку, под цитатой исходного
        // запроса — LLM увидел «новую заявку» с уверенностью 0,95).
        $answersUs = ($intentResult['payload']['intent'] ?? null) === 'new_request' && $this->answersOurQuestion($message, $linkedRequest);
        if ($answersUs) {
            Log::info('MailRouter: reply to our question — new_request intent ignored, no spin-off', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'intent_confidence' => (float) ($intentResult['confidence'] ?? 0),
            ]);
        }

        if ($shouldParse
            && ! $confirmsOrder
            && ! $answersUs
            && ($intentResult['payload']['intent'] ?? null) === 'new_request'
            && (float) ($intentResult['confidence'] ?? 0) >= self::NEW_REQUEST_CONFIDENCE
        ) {
            try {
                $new = $this->extension->spinOffNewRequest($message, $linkedRequest);
                if ($new !== null) {
                    return new RoutingDecision('thread_spin_off', $new->id, [
                        'source_request_id' => $linkedRequest->id,
                        'intent_confidence' => (float) ($intentResult['confidence'] ?? 0),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('MailRouter: new_request spin-off failed (fallback to reply)', [
                    'email_message_id' => $message->id,
                    'request_id' => $linkedRequest->id,
                    'error' => $e->getMessage(),
                ]);
            }
            // спин-офф не удался — продолжаем как обычный reply ниже.
        }

        // Approach B (подсказка, НЕ авто-форк): заявка уже в пост-КП стадии, а
        // клиент в треде просит добавить позиции / счёт на новое (intent
        // additional_items ИЛИ new_request ниже порога) — вероятно ОТДЕЛЬНАЯ
        // новая заявка. Поднимаем менеджеру подсказку «Создать новую заявку»;
        // auto_mode для inbound_possible_new_request выключен по умолчанию.
        // С 29.10.2026 — только после счёта и не на просьбу поправить КП/счёт
        // («добавьте в КП M00217», «внесите изменения в счёт»): там менеджеры
        // отклоняли плашку в 34 случаях из 37 — это та же сделка.
        $intent = $intentResult['payload']['intent'] ?? null;
        $intentConf = (float) ($intentResult['confidence'] ?? 0);
        // Классификатор уверенно видит «клиент добавляет позиции», а фильтр сигналов не нашёл — разбираем:
        // 21 такой ответ с 09.11 прошёл без разбора, позиции терялись.
        if (! $shouldParse && ! $internalOnly && $intent === 'additional_items' && $intentConf >= 0.7) {
            $shouldParse = true;
            Log::info('MailRouter: parse forced by intent additional_items', ['email_message_id' => $message->id, 'confidence' => $intentConf]);
        }
        if ($shouldParse
            && in_array($linkedRequest->status, self::POSSIBLE_NEW_REQUEST_STATUSES, true)
            && ! self::isQuoteEditText($this->cleaner->clientOwnText($message))
            && (
                $intent === 'additional_items'
                || ($intent === 'new_request' && $intentConf < self::NEW_REQUEST_CONFIDENCE)
            )
        ) {
            try {
                $this->aiDecisions->recordSuggestion(
                    DetectorType::InboundPossibleNewRequest,
                    $linkedRequest,
                    $message,
                    max($intentConf, 0.6),
                    ['signals' => ['intent' => $intent, 'stage' => $linkedRequest->status->value]],
                );
            } catch (\Throwable $e) {
                Log::warning('MailRouter: possible-new-request suggestion failed (non-fatal)', [
                    'email_message_id' => $message->id,
                    'request_id' => $linkedRequest->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Парсер дополнительных позиций («забыл указать ещё M-1234 - 3 шт»).
        // RequestItemPersister идемпотентен: дубликаты по article+name
        // пропускает, новые добавляет к существующей Request.
        if ($shouldParse && ! $internalOnly) {
            ParseRequestItemsJob::dispatch($message->id, true, false, is_string($intent) ? $intent : null);
        }

        // Доставка reply'я в личный INBOX менеджера + перенос в подпапку
        // MZ|{Lastname} общего ящика — цепочкой Deliver → Route (Route меняет
        // UID, по которому Deliver re-fetch'ит RFC822). Кейс M-2026-1928.
        // Пока заявка делегирована — исполняющему: ответственный в отпуске письмо у себя не откроет (M-2026-9463).
        $mailTarget = \App\Models\RequestDelegation::mailTargetUserId($linkedRequest);
        if ($mailTarget) {
            try {
                DeliverToManagerInboxJob::chainWithRouting($message->id, $mailTarget);
            } catch (\Throwable $e) {
                Log::warning('MailRouter: dispatch reply routing/delivery failed (non-fatal)', [
                    'email_message_id' => $message->id,
                    'request_id' => $linkedRequest->id,
                    'manager_id' => $mailTarget,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Attention «📨 Ответ от клиента» — пометить заявку «есть новости» на
        // любом не-терминальном статусе (onClientReplied сам пропустит
        // silent-статусы).
        try {
            if (! $internalOnly) {
                $this->attention->onClientReplied($linkedRequest);
            }
        } catch (\Throwable $e) {
            Log::warning('MailRouter: attention onClientReplied failed (non-fatal)', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Информирование ACTING-менеджеров о новом событии по ДЕЛЕГИРОВАННОЙ
        // им заявке: колокольчик + email. Только на реальном письме клиента.
        try {
            if (! $internalOnly) {
                app(DelegatedRequestNotifier::class)->notifyActingManagers($linkedRequest);
            }
        } catch (\Throwable $e) {
            Log::warning('MailRouter: delegated activity notify failed (non-fatal)', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Phase 4 (Foundation §7.2): suggestion по intent'у, классифицированному
        // выше. type === null — new_request, не развёрнутый в новую заявку:
        // перехода статуса нет, suggestion не пишем. Заявка уже в целевом
        // статусе (маршрут по процитированному КП сам перевёл в «ждёт счёт»,
        // M-2026-19057) — плашка «перевести туда же» лишняя.
        $alreadyThere = $intentResult !== null
            && ($intentResult['type'] ?? null) !== null
            && $intentResult['type']->targetStatus() !== null
            && $intentResult['type']->targetStatus() === $linkedRequest->fresh()?->status;
        if ($intentResult !== null && ($intentResult['type'] ?? null) !== null && ! $alreadyThere) {
            try {
                $this->aiDecisions->recordSuggestion(
                    $intentResult['type'],
                    $linkedRequest,
                    $message,
                    (float) $intentResult['confidence'],
                    $intentResult['payload'],
                );
            } catch (\Throwable $e) {
                Log::warning('MailRouter: recordSuggestion failed (non-fatal)', [
                    'email_message_id' => $message->id,
                    'request_id' => $linkedRequest->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Foundation §6.2 Phase B/C: pending clarification batches (sent, без
        // answered_at) — async LLM-job сматчит ответ клиента с вопросами.
        try {
            $pendingBatches = ClarificationBatch::query()
                ->where('request_id', $linkedRequest->id)
                ->where('status', ClarificationBatch::STATUS_SENT)
                ->whereNull('answered_at')
                ->pluck('id');
            foreach ($pendingBatches as $batchId) {
                MatchClarificationAnswersJob::dispatch($message->id, $batchId);
            }
        } catch (\Throwable $e) {
            Log::warning('MailRouter: dispatch clarification matcher failed (non-fatal)', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Оживляющее письмо (RevivalOffer): reply на проигранную заявку, по
        // которой отправлено оживляющее письмо без ответа — async LLM-job
        // классифицирует согласие клиента и при положительном реанимирует.
        try {
            if ($linkedRequest->status === RequestStatus::ClosedLost) {
                $revivalSent = ClientNotificationSent::query()
                    ->where('request_id', $linkedRequest->id)
                    ->where('type', ClientNotificationType::RevivalOffer->value)
                    ->whereNull('responded_at')
                    ->orderByDesc('id')
                    ->first();
                if ($revivalSent) {
                    RevivalReplyMatcherJob::dispatch($message->id, $revivalSent->id);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('MailRouter: dispatch revival reply matcher failed (non-fatal)', [
                'email_message_id' => $message->id,
                'request_id' => $linkedRequest->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Ответ в тред: заявка уже есть — процессор создания ничего не сделает,
        // правила маршрутизации (forward/label) прогоняем как раньше.
        return new RoutingDecision('thread_reply', $linkedRequest->id, [], runRules: true);
    }

    /**
     * Жёсткое правило «личный ящик X → Request у X», применённое для reply'ев
     * (Foundation §1.5, parallel со sticky Level 0 в AssignmentService).
     * Кейс M-2026-1651 / msg#5298: клиент написал reply лично Курзаеву (РОП),
     * но linker по In-Reply-To привязал к Request у Головнева. Уважаем выбор
     * клиента. Гарды: origin mailbox — Personal; owner существует, не archived,
     * не в долгом unavailable; текущий assigned_user_id !== owner_user_id.
     */
    /** Наш вопрос клиенту: вопросительный знак или просьба сообщить/прислать/уточнить. */
    private const OUR_QUESTION = '/\?|(?<!\p{L})(укажите|пришлите|пришлёте|вышлите|уточните|подтвердите|сообщите|напишите|скажите|подскажите|какой|какая|какие|нужн[аоы]? ли)(?!\p{L})/iu';

    /**
     * Клиент отвечает на наш вопрос: последнее наше письмо по заявке до его письма (не старше недели) — с вопросом, и
     * после него мы ничего не писали. Клиент может ответить и на своё же письмо (фото, потом марка — MZ2026-02505),
     * поэтому смотрим наше последнее письмо, а не In-Reply-To.
     */
    private function answersOurQuestion(EmailMessage $message, Request $request): bool
    {
        $at = $message->sent_at ?? now();
        $ours = EmailMessage::query()->where('related_request_id', $request->id)
            ->where('direction', MailDirection::Outbound->value)->whereNull('supplier_inquiry_id')
            ->where('sent_at', '<=', $at)->where('sent_at', '>=', $at->copy()->subDays(7))
            ->orderByDesc('sent_at')->first();
        if ($ours === null) {
            return false;
        }
        $text = $this->cleaner->removeSignature($this->cleaner->cutQuotedReplyTail((string) ($ours->body_plain ?: strip_tags((string) $ours->body_html))));
        // Автоуведомление «Ваше письмо получено, номер заявки…» — не вопрос.
        if (preg_match('/принято в работу|номер вашей заявки/iu', $text) === 1) {
            return false;
        }

        return preg_match(self::OUR_QUESTION, $text) === 1;
    }

    /**
     * Отправитель — адрес из справочника поставщиков, не клиент заявки (тот же домен, на бесплатной
     * почте — тот же адрес) и не контакт клиентов: у двойных адресов (дилер, «Метеор») письмо клиентское.
     */
    private function isSupplierInClientThread(EmailMessage $message, Request $request): bool
    {
        if ($message->direction !== MailDirection::Inbound) {
            return false;
        }
        $from = mb_strtolower(trim((string) $message->from_email));
        if ($from === '' || ! \App\Models\Supplier::query()->whereRaw('LOWER(email) = ?', [$from])->exists()) {
            return false;
        }
        if (\App\Models\ClientContact::query()->whereRaw('LOWER(email) = ?', [$from])->exists()) {
            return false;
        }
        $free = array_map('mb_strtolower', (array) config('services.mail.free_mail_domains', []));
        $key = function (string $email) use ($free): string {
            $email = mb_strtolower(trim($email));
            $domain = (string) substr(strrchr($email, '@') ?: '', 1);

            return in_array($domain, $free, true) ? $email : $domain;
        };
        $client = trim((string) $request->client_email);

        return $client === '' || $key($from) !== $key($client);
    }

    private function applyStickyDirectMailboxOnReply(EmailMessage $message, Request $request): void
    {
        $mailbox = $message->mailbox;
        if (! $mailbox || $mailbox->type !== MailboxType::Personal) {
            return;
        }
        // Клиент ответил лично менеджеру, который вёл заявку раньше или ИСПОЛНЯЛ
        // ОБЯЗАННОСТИ по ней (делегирование на время отсутствия основного). Это не
        // выбор клиента сменить менеджера — сделку ведёт нынешний, письмо ему
        // доставляется (кейсы M-2026-16890, MZ2026-04570).
        // См. InboundReplyLinker::markDelegatedThread.
        if (! empty(($message->detected_artifacts ?? [])['delegated_thread'])) {
            return;
        }
        $ownerId = $mailbox->owner_user_id;
        if (! $ownerId) {
            return;
        }
        if ((int) $request->assigned_user_id === (int) $ownerId) {
            return;
        }

        $owner = $mailbox->owner;
        if (! $owner) {
            return;
        }
        if ($owner->archived_at !== null) {
            return;
        }
        if ($owner->intake_paused || ($owner->unavailable_until !== null && $owner->unavailable_until->isFuture())) {
            // Ещё не приступил или в долгом отпуске — не вешаем заявку на него, оставляем текущего.
            return;
        }

        Log::info('MailRouter: sticky direct_mailbox reassign on reply', [
            'email_message_id' => $message->id,
            'request_id' => $request->id,
            'internal_code' => $request->internal_code,
            'from_user_id' => $request->assigned_user_id,
            'to_user_id' => $owner->id,
            'origin_mailbox' => $mailbox->email,
        ]);

        app(ReassignService::class)->reassign(
            request: $request,
            newAssignee: $owner,
            reason: 'sticky_direct_mailbox_on_reply email_message_id=' . $message->id,
            by: null, // system-actor — переподчинение по правилу, не вручную
        );
    }

    /**
     * Клиент просит поправить уже отправленный КП или счёт: «добавьте в КП M00217 - 1 шт»,
     * «прошу обновить КП и добавить подшипник», «внесите изменения в счёт 11200», «в счёт
     * добавьте ещё…». Это та же сделка, не новая заявка. Смотрим начало собственного текста.
     */
    public static function isQuoteEditText(string $text): bool
    {
        $h = mb_strtolower(mb_substr($text, 0, 600));

        return preg_match(
            '~(добав\w*|включ\w*|допиш\w*)[^.!?\n]{0,40}(кп|сч[её]т|предложени|заказ)'
            .'|(обнов\w*|актуализ\w*|измен\w*|исправ\w*|перевыстав\w*|поправ\w*|скорректир\w*)[^.!?\n]{0,30}(кп|сч[её]т|предложени)'
            .'|(в|к)\s+(кп|сч[её]т\w*|предложени\w*)\s+(добав|включ)~u',
            $h,
        ) === 1;
    }
}
