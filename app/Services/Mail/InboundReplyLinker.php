<?php

namespace App\Services\Mail;

use App\Enums\EmailCategory;
use App\Enums\RequestStatus;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Services\Request\RequestStateService;
use Illuminate\Support\Facades\Log;

/**
 * Inbound thread linking (Phase 1.9 inbound-часть).
 *
 * Когда приходит ответное письмо (Re:/Fwd: или продолжение диалога с клиентом),
 * нужно прицепить его к существующей Request, а не создавать дубликат.
 *
 * Многоуровневый matcher (приоритет ↓):
 *   1. In-Reply-To       — точное совпадение со сохранённым EmailMessage.message_id.
 *   2. References        — любой ID в цепочке (поиск с конца — самый свежий первым).
 *   3. Subject internal_code `M-2026-NNNN`  — safety net для Fwd / поломанных headers.
 *   3.5 External codes (LZ-REQ-NNNN и др.) — маркеры партнёрских систем
 *       (Liftway-saas). Через regex из `config('services.mail.external_codes')`.
 *       Находит самое раннее EmailMessage с тем же маркером и связанным Request.
 *       Решает: (а) дубль-привязку «напоминаний» партнёрской системы к случайной
 *       open Request клиента; (б) дедупликацию копий одного письма, разосланного
 *       по нескольким нашим внутренним адресам.
 *   4. From_email + open Requests этого клиента — для случаев, когда headers
 *      потеряны вовсе (mobile-клиент, ручной forward, новый thread без citing).
 *      Гейтим по category Phase 1.8c: client_request не линкуем (это новая
 *      заявка). Клиент переслал своё письмо, которое у нас есть, — за ним (его
 *      заявка или никакой, forwardedOwnLetter). При 1 открытой → она же; при
 *      2+ → передаём в уровень 5.
 *   5. AI multi-choice (`ThreadClarificationAi`, gpt-4o-mini) — если у клиента
 *      2+ открытых Request, GPT смотрит на тело письма + список тем и выбирает
 *      наиболее подходящую (или null = новая тема). На сбое — fallback на самую
 *      свежую. Source: LazyLift n8n workflow `AI Agent: Process Clarification`.
 *
 * Если совпадение найдено — `related_request_id` нового письма ставится
 * на ту же Request, и MailRouter дальше его обрабатывает идемпотентно
 * (IncomingMailProcessor::processIfRequest вернёт раньше из-за уже
 * проставленного related_request_id и не создаст новую заявку, а
 * ParseRequestItemsJob тоже не дёргается).
 */
class InboundReplyLinker
{
    public function __construct(
        private readonly ThreadClarificationAi $clarifier,
        private readonly RequestStateService $stateService,
        private readonly \App\Services\Request\RequestActivityService $activity,
    ) {
    }

    /**
     * Lookback для поиска closed_lost кандидата (Phase 2.1 наследование).
     * Кандидат — точка отсчёта для CheckInheritanceJob (LLM-проверка).
     */
    private const ARCHIVE_CANDIDATE_LOOKBACK_DAYS = 180;

    /** Окно «клиент процитировал своё письмо» — matchBySelfQuote. */
    private const SELF_QUOTE_MINUTES = 60;

    /** Окно «клиент переслал своё письмо» — forwardedOwnLetter. */
    private const OWN_FORWARD_DAYS = 14;

    /**
     * Сколько ответ ждёт, пока письмо-родитель без заявки станет заявкой (уровень 1, кейс 3, и
     * parentAwaitingRequest). Дальше родитель не держит ответ: он идёт по остальным уровням.
     */
    private const PARENT_WAIT_HOURS = 24;

    /**
     * @return Request|null  null = thread не найден, обычный flow.
     */
    public function tryLink(EmailMessage $message): ?Request
    {
        // Уже привязан — ничего не делаем.
        if ($message->related_request_id) {
            return Request::find($message->related_request_id);
        }

        // Foundation §1.5 жёсткое правило «личный ящик X → Request у X».
        // Если письмо пришло в личный ящик менеджера — все matched Request'ы
        // должны быть из его пула (текущий или исторический assigned).
        // Уровни линкера 1-5 продолжают работать, но если matched Request не
        // в scope, идём дальше — а в конце, если ни один уровень не дал
        // совпадение в scope, возвращаем null и IncomingMailProcessor создаст
        // НОВУЮ Request у этого менеджера через sticky direct_mailbox.
        //
        // Для shared-mailbox ($ownerScopeUserId = null) — scope-фильтра нет,
        // linker работает глобально как раньше.
        $ownerScopeUserId = $this->resolveOwnerScopeUserId($message);

        // Level 0: cross-mailbox дедуп по Message-ID. Одно и то же физическое
        // письмо может появиться в двух Mailbox'ах — например, мы APPEND'ули
        // оригинал в личный ящик менеджера (DeliverToManagerInboxJob),
        // и IMAP sync личного ящика создал новый EmailMessage с тем же
        // message_id, но другим mailbox_id. Уникальность БД
        // (mailbox_id, folder, message_id) разрешает оба row'а, но это —
        // ОДИН клиентский запрос, не два. Если у нас уже есть запись с
        // тем же message_id и related_request_id — линкуем эту копию туда
        // же, не создаём дубль Request.
        if ($message->message_id) {
            $sameIdLinked = EmailMessage::query()
                ->where('message_id', $message->message_id)
                ->where('id', '!=', $message->id)
                ->whereNotNull('related_request_id')
                ->orderBy('id') // самая ранняя — родительская запись
                ->get()
                // Совпадение Message-ID не гарантирует копию: Outlook
                // переиспользует Thread-Index как Message-ID. Сверяем
                // subject + Date (см. CrossMailboxCopyMatcher, M-2026-5907).
                ->first(fn (EmailMessage $candidate): bool => CrossMailboxCopyMatcher::isSamePhysicalMessage($message, $candidate));
            if ($sameIdLinked) {
                $request = Request::find($sameIdLinked->related_request_id);
                if ($request) {
                    $message->forceFill([
                        'related_request_id' => $request->id,
                    ])->save();

                    Log::info('InboundReplyLinker: linked by same message_id (cross-mailbox dedup)', [
                        'email_message_id' => $message->id,
                        'parent_email_message_id' => $sameIdLinked->id,
                        'request_id' => $request->id,
                        'message_id' => $message->message_id,
                    ]);

                    return $request;
                }
            }
        }

        $candidateIds = $this->collectCandidateMessageIds($message);
        $matched = null;
        $matchedBy = null;

        if (! empty($candidateIds)) {
            // Сначала смотрим всех parent'ов с этим Message-ID, чтобы отличить
            // три кейса: матч в активную Request / orphan-без-request_id /
            // parent-с-terminal-request.
            $parents = EmailMessage::query()
                ->whereIn('message_id', $candidateIds)
                ->orderByDesc('id')
                ->get();

            // Кейс 1 (happy path): parent есть и его Request не terminal —
            // привязываемся к ней. Для personal-ящика — только Request в
            // scope менеджера (см. resolveOwnerScopeUserId).
            $matched = $parents
                ->first(function (EmailMessage $p) use ($ownerScopeUserId, $message): bool {
                    if ($p->related_request_id === null) {
                        return false;
                    }
                    $req = Request::find($p->related_request_id);
                    if (! $req || $req->status->isTerminal()) {
                        return false;
                    }
                    // Scope-check личного ящика — НЕ отвергаем, если parent пришёл
                    // в ТОТ ЖЕ ящик (это физически тот же тред). Иначе реплай
                    // отваливается в НОВУЮ заявку, когда исходная была переназначена
                    // (напр. владелец ящика недоступен → заявка ушла доступному
                    // менеджеру, assigned != owner ящика). Кейс M-2026-11194:
                    // #68904 и reply #68936 — один ящик #13, но заявка переназначена.
                    $sameMailbox = $p->mailbox_id !== null && $p->mailbox_id === $message->mailbox_id;
                    if ($ownerScopeUserId !== null
                        && ! $sameMailbox
                        && ! $this->isRequestInScope($req, $ownerScopeUserId)) {
                        return false;
                    }
                    return true;
                });
            $matchedBy = $matched ? 'in_reply_to_or_references' : null;

            if (! $matched) {
                // Кейс 2: parent найден, но его Request в terminal (closed_won/
                // closed_lost). Это «реанимация» — клиент молчал, передумал.
                // В fallback `from_email_open_request` падать нельзя — оттуда
                // reply попадёт к ЧУЖОЙ открытой заявке клиента (кейс
                // M-2026-1558: reply на КП по закрытому КВШ-480 прицепился
                // к открытому Тросу того же клиента). Записываем inheritance
                // candidate (для UI «↻ Реанимировать»), возвращаем null.
                //
                // Для personal-ящика — terminal Request должна быть в scope
                // менеджера. Чужая закрытая Request НЕ блокирует наш linker —
                // даём шанс другим уровням найти что-то у этого менеджера.
                $terminalParent = $parents
                    ->first(function (EmailMessage $p) use ($ownerScopeUserId): bool {
                        if ($p->related_request_id === null) {
                            return false;
                        }
                        $req = Request::find($p->related_request_id);
                        if (! $req || ! $req->status->isTerminal()) {
                            return false;
                        }
                        if ($ownerScopeUserId !== null && ! $this->isRequestInScope($req, $ownerScopeUserId)) {
                            return false;
                        }
                        return true;
                    });
                if ($terminalParent) {
                    $terminalRequest = Request::find($terminalParent->related_request_id);

                    // Прямой ответ в тред УСПЕШНО закрытой (closed_won) сделки —
                    // пост-продажная переписка (доставка / документы / «подготовка
                    // поручня»). Заявку НЕ реанимируем (сделка состоялась) и НЕ
                    // плодим фейковую новую — прицепляем письмо к этой заявке.
                    // Надёжность связи = заголовочный тред (In-Reply-To/References
                    // на её сообщение), поэтому категорию LLM не спрашиваем. Статус
                    // заморозит MailRouter (post-sale). Кейс M-2026-11863→11309.
                    // closed_lost остаётся на гибриде наследование/реанимация.
                    if ($terminalRequest && $terminalRequest->status === RequestStatus::ClosedWon) {
                        $message->forceFill(['related_request_id' => $terminalRequest->id])->save();
                        $this->activity->touch(
                            $terminalRequest,
                            \App\Enums\RequestActivityType::PostSaleMessage,
                            $message->sent_at ?: now(),
                        );
                        Log::info('InboundReplyLinker: post-sale reply threaded to closed_won — attached (no new request)', [
                            'email_message_id' => $message->id,
                            'request_id' => $terminalRequest->id,
                            'internal_code' => $terminalRequest->internal_code,
                        ]);

                        return $terminalRequest;
                    }

                    // Из этого закрытого треда уже заведена открытая заявка — ответ туда,
                    // а не в ещё одну новую (MZ2026-03064 / MZ2026-03078 из треда M-2026-19174).
                    $successor = $terminalRequest
                        ? $this->openSuccessorOfClosedThread($message, $terminalRequest, $ownerScopeUserId)
                        : null;
                    if ($successor) {
                        return $this->attach($message, $successor, $ownerScopeUserId, 'closed_thread_successor', $terminalParent);
                    }

                    $this->rememberInheritanceCandidate(
                        $message,
                        $terminalRequest,
                        'in_reply_to_terminal_request',
                    );
                    Log::info('InboundReplyLinker: deferred — parent in terminal Request, inheritance candidate recorded', [
                        'email_message_id' => $message->id,
                        'parent_email_id' => $terminalParent->id,
                        'terminal_request_id' => $terminalRequest->id,
                        'terminal_status' => $terminalRequest->status->value,
                    ]);

                    return null;
                }

                // Кейс 3: parent есть, но БЕЗ related_request_id (parent
                // застрял в категоризации / упал OpenAI). НЕ падать в
                // fallback — ждём пока parent обработается, cron
                // `mail:relink-deferred` подберёт reply повторно.
                // Кейс 25.05 #3684 → M-2026-1654.
                // Ждём не дольше PARENT_WAIT_HOURS (как parentAwaitingRequest): родитель, так и не
                // ставший заявкой (наше письмо, ушедшее не из заявки), не должен отключать остальные
                // уровни — ответ проходит их как обычное письмо. MZ2026-01169 (11.11.2026): письмо
                // «Bidzaar #393-737» без заявки, ответ через 5 дней не дошёл до уровня 4, где была
                // единственная открытая заявка клиента MZ2026-00612, и стал новой заявкой.
                $orphanParent = $parents->first(fn (EmailMessage $p): bool => $p->related_request_id === null
                    && $p->created_at !== null && $p->created_at->gte(now()->subHours(self::PARENT_WAIT_HOURS)));
                if ($orphanParent) {
                    Log::info('InboundReplyLinker: deferred — parent exists but not yet linked to Request', [
                        'email_message_id' => $message->id,
                        'orphan_parent_id' => $orphanParent->id,
                        'parent_message_id' => $orphanParent->message_id,
                        'parent_categorized_at' => $orphanParent->categorized_at,
                    ]);
                    return null;
                }
            }
        }

        if (! $matched) {
            $matched = $this->matchBySubjectCode($message);
            $matchedBy = $matched ? 'subject_internal_code' : null;
        }

        // Уровень 3.5: маркеры партнёрских систем (LZ-REQ-NNNN и т.п.) —
        // см. config('services.mail.external_codes').
        if (! $matched) {
            $matched = $this->matchByExternalCode($message);
            $matchedBy = $matched ? 'external_code' : null;
        }

        // Уровень 3.7: клиент процитировал своё же недавнее письмо (ответ из
        // «Отправленных» без In-Reply-To). Работает и для client_request:
        // уточнение количества LLM видит как новую заявку.
        if (! $matched) {
            $matched = $this->matchBySelfQuote($message);
            $matchedBy = $matched ? 'self_quote' : null;
        }

        // Уровень 4: по from_email + open Requests того же клиента.
        // Возвращает Request напрямую (не EmailMessage) — у этого уровня
        // другая семантика matched-объекта.
        $directRequest = null;
        if (! $matched) {
            $directRequest = $this->matchByOpenRequestForFromEmail($message);
            $matchedBy = $directRequest ? 'from_email_open_request' : null;
        }

        // Унифицируем: либо $matched (EmailMessage с related_request_id),
        // либо $directRequest (Request напрямую).
        $request = $directRequest
            ?: ($matched && $matched->related_request_id ? Request::find($matched->related_request_id) : null);

        if (! $request) {
            return null;
        }

        // Финальный scope-check для уровней 2-5 (subject_code / external_code /
        // from_email_open_request / AI). Level 1 уже отфильтрован внутри.
        // Если линкер нашёл Request не в scope менеджера-владельца ящика —
        // игнорируем: IncomingMailProcessor создаст новую Request у этого
        // менеджера через sticky direct_mailbox. Уважаем выбор клиента.
        if ($ownerScopeUserId !== null && ! $this->isRequestInScope($request, $ownerScopeUserId)) {
            Log::info('InboundReplyLinker: matched Request out of personal-mailbox scope — ignoring link', [
                'email_message_id' => $message->id,
                'matched_request_id' => $request->id,
                'matched_request_assigned_user_id' => $request->assigned_user_id,
                'mailbox' => $message->mailbox?->email,
                'scope_owner_user_id' => $ownerScopeUserId,
                'matched_by' => $matchedBy,
            ]);
            return null;
        }

        // Автоматическая реанимация закрытых заявок ОТКЛЮЧЕНА (Phase 1
        // нового поведения). Архивная заявка — это история; новый запрос
        // клиента не должен «оживлять» её автоматически.
        //
        // НО: само наличие thread-match'а — это сигнал что новая Request
        // может быть продолжением архивной. Сохраняем кандидата в
        // detected_artifacts.inheritance_candidate_id — после парсинга
        // позиций async-job CheckInheritanceJob проверит гипотезу через
        // LLM, и при подтверждении (confidence >= threshold) свяжет новую
        // Request с архивной через RequestInheritanceService::linkChild.
        //
        // Реальные кейсы продолжения (клиент молчал → передумал, просит
        // обновить КП) — обслуживаются именно так (наследование), плюс
        // ручная кнопка «↻ Реанимировать» (Phase 3).
        if ($request->status->isTerminal()) {
            // Постпродажная переписка по УСПЕШНО закрытой (closed_won) сделке:
            // вопросы доставки, сертификатов, закрывающих документов. Заявку
            // НЕ реанимируем (сделка состоялась) — прицепляем письмо к закрытой
            // заявке, чтобы переписка жила в ней. Менеджеру MailRouter поднимет
            // алерт PostSale (отдельная секция Pool). Эскалация в новое КП
            // классифицируется как client_request → отдельная новая заявка.
            if ($request->status === RequestStatus::ClosedWon
                && $message->category === EmailCategory::PostSale->value
            ) {
                $message->forceFill(['related_request_id' => $request->id])->save();

                $this->activity->touch(
                    $request,
                    \App\Enums\RequestActivityType::PostSaleMessage,
                    $message->sent_at ?: now(),
                );

                Log::info('InboundReplyLinker: post-sale message linked to closed_won request', [
                    'email_message_id' => $message->id,
                    'request_id' => $request->id,
                    'internal_code' => $request->internal_code,
                    'matched_by' => $matchedBy,
                ]);

                return $request;
            }

            $successor = $this->openSuccessorOfClosedThread($message, $request, $ownerScopeUserId);
            if ($successor) {
                return $this->attach($message, $successor, $ownerScopeUserId, 'closed_thread_successor', $matched);
            }

            $this->rememberInheritanceCandidate($message, $request, (string) $matchedBy);

            return null;
        }

        return $this->attach($message, $request, $ownerScopeUserId, $matchedBy, $matched);
    }

    /**
     * Привязать письмо к заявке: related_request_id, делегированный тред, событие
     * «ответ клиента» (или поставщика) в пуле.
     */
    private function attach(EmailMessage $message, Request $request, ?int $ownerScopeUserId, ?string $matchedBy, ?EmailMessage $matched): Request
    {
        $message->forceFill(['related_request_id' => $request->id])->save();
        $this->markDelegatedThread($message, $request, $ownerScopeUserId);

        // Pool: входящее от клиента → ClientReplied (требует внимания).
        // sent_at — стабильный порядок при бэкфилле/перезапуске sync'а.
        // Автоответ, письмо коллеги или mzCorp, одно «спасибо» хода нам не передают (18.11.2026, «Заброшенные»):
        // письмо в треде, а последнее событие заявки остаётся прежним.
        $notReply = app(ClientReplySignal::class)->notAClientReply($message);
        if ($notReply === null) {
            $this->activity->touch(
                $request,
                \App\Enums\RequestActivityType::ClientReplied,
                $message->sent_at ?: now(),
            );
        } elseif ($notReply === 'supplier') {
            // Ответ поставщика на наш запрос (MZ2026-02323): в списке — «Ответ поставщика», не «Ответ клиента».
            $this->activity->touch($request, \App\Enums\RequestActivityType::SupplierReplied, $message->sent_at ?: now());
        } else {
            Log::info('InboundReplyLinker: linked, but not a client reply — the ball stays', [
                'email_message_id' => $message->id,
                'request_id' => $request->id,
                'reason' => $notReply,
            ]);
        }

        Log::info('InboundReplyLinker: linked to existing Request', [
            'email_message_id' => $message->id,
            'request_id' => $request->id,
            'internal_code' => $request->internal_code,
            'matched_by' => $matchedBy,
            'matched_email_id' => $matched?->id,
            'reanimated_count' => $request->reanimated_count,
        ]);

        return $request;
    }

    /**
     * Заявка, к которой письмо относится по ЗАГОЛОВКАМ треда
     * (In-Reply-To / References) — независимо от статуса и scope.
     *
     * Возвращает родительскую Request, если Message-ID parent'а есть у нас в
     * БД и привязан к заявке. Это сигнал «письмо — продолжение известного
     * треда», даже если route() не залинковал его (родитель закрыт / в чужом
     * scope / только дубль-копия). ParseRequestItemsJob использует это, чтобы
     * не плодить пустую заявку из reply в уже закрытый тред.
     */
    /**
     * Письмо-родитель у нас есть, но заявки у него пока нет.
     *
     * Так бывает, когда исходное письмо клиента задержалось в разборе (сбой
     * OpenAI, долгая очередь), а ответ уже пришёл. Кейс M-2026-15434 /
     * M-2026-15464: клиент прислал обратно наше КП 10.09 в 15:53, заявка по
     * его же первому письму появилась только в 23:42 — ответ не к чему было
     * прицепить, и он завёл вторую заявку по той же сделке.
     *
     * В таком случае заявку по ответу создавать нельзя: родитель вот-вот
     * получит свою, и `mail:relink-deferred` прицепит ответ к ней.
     */
    public function parentAwaitingRequest(EmailMessage $message): bool
    {
        $candidateIds = $this->collectCandidateMessageIds($message);
        if ($candidateIds === []) {
            return false;
        }

        $parents = EmailMessage::query()
            ->whereIn('message_id', $candidateIds)
            ->where('id', '!=', $message->id)
            ->whereNull('related_request_id')
            // Ждём недолго: если родитель за сутки заявкой не стал, ответ
            // должен жить своей — потерять письмо хуже, чем задвоить.
            ->where('created_at', '>=', now()->subHours(self::PARENT_WAIT_HOURS))
            ->get(['id', 'direction', 'in_reply_to']);
        foreach ($parents as $p) {
            if (($p->direction?->value ?? $p->direction) !== \App\Enums\MailDirection::Outbound->value) {
                return true;
            }
            // Наше письмо само заявкой не станет. Ждём, только если оно — ответ на письмо клиента, которое ещё
            // разбирается (M-2026-15434: наше КП на застрявшее первое письмо). Наше письмо вне заявок (бухгалтерия,
            // документы) ждать бессмысленно — MZ2026-05813, «спасибо» на «переслал в бухгалтерию».
            if ($p->in_reply_to && EmailMessage::query()->where('message_id', $this->normalize((string) $p->in_reply_to))
                ->where('direction', \App\Enums\MailDirection::Inbound->value)->whereNull('related_request_id')->whereNull('categorized_at')->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Письмо-родитель — наше письмо вне заявок (бухгалтерия, документы, КП из 1С письмом): по цепочке заголовков
     * у ответа есть наше исходящее, и ни одно письмо цепочки к заявке не привязано.
     */
    public function repliesToOurLetterOutsideRequests(EmailMessage $message): bool
    {
        $candidateIds = $this->collectCandidateMessageIds($message);
        if ($candidateIds === []) {
            return false;
        }
        $parents = EmailMessage::withHistory()->whereIn('message_id', $candidateIds)->where('id', '!=', $message->id)
            ->get(['id', 'direction', 'related_request_id']);

        return $parents->isNotEmpty()
            && $parents->every(fn (EmailMessage $p) => $p->related_request_id === null)
            && $parents->contains(fn (EmailMessage $p) => ($p->direction?->value ?? $p->direction) === \App\Enums\MailDirection::Outbound->value);
    }

    public function findHeaderParentRequest(EmailMessage $message): ?Request
    {
        $candidateIds = $this->collectCandidateMessageIds($message);
        if (empty($candidateIds)) {
            return null;
        }

        $parent = EmailMessage::query()
            ->whereIn('message_id', $candidateIds)
            ->whereNotNull('related_request_id')
            ->where('id', '!=', $message->id)
            ->orderByDesc('id')
            ->first();

        return $parent ? Request::find($parent->related_request_id) : null;
    }

    /**
     * Собрать всех кандидатов на match: in_reply_to + references_header.
     * References — массив (cast в EmailMessage), идём с конца (свежие первыми).
     *
     * @return array<int, string>
     */
    private function collectCandidateMessageIds(EmailMessage $message): array
    {
        $ids = [];

        if ($message->in_reply_to) {
            $ids[] = $this->normalize($message->in_reply_to);
        }

        if (is_array($message->references_header)) {
            foreach (array_reverse($message->references_header) as $ref) {
                $clean = $this->normalize((string) $ref);
                if ($clean !== '') {
                    $ids[] = $clean;
                }
            }
        }

        return array_values(array_unique(array_filter($ids, fn ($v) => $v !== '')));
    }

    /**
     * Subject-парсинг как safety net: ищем `M-2026-NNNN` в subject ИЛИ body
     * (Fwd часто оборачивает оригинал в body, subject теряется).
     */
    private function matchBySubjectCode(EmailMessage $message): ?EmailMessage
    {
        $haystack = trim(((string) $message->subject) . "\n" . ((string) $message->body_plain));
        if ($haystack === '') {
            return null;
        }

        $code = \App\Support\RequestCode::find($haystack);
        if ($code === null) {
            return null;
        }

        $request = Request::where('internal_code', $code)->first();
        if (! $request || ! $request->email_message_id) {
            return null;
        }

        return EmailMessage::find($request->email_message_id);
    }

    /**
     * Уровень 3.5: маркеры партнёрских систем.
     *
     * Извлекаем все маркеры по конфигурируемым regex-паттернам из subject+body.
     * Для каждого маркера ищем самое раннее EmailMessage с тем же маркером и
     * непустым related_request_id — это «правильный родитель».
     *
     * Идея: 6 копий одного письма с `LZ-REQ-1208` (рассылка партнёра на наши
     * адреса) → первое создаст Request, остальные 5 через этот уровень
     * прицепятся к нему. То же — для напоминаний без header threading.
     */
    private function matchByExternalCode(EmailMessage $message): ?EmailMessage
    {
        $patterns = (array) config('services.mail.external_codes', []);
        if (empty($patterns)) {
            return null;
        }

        $haystack = ((string) $message->subject) . "\n" . ((string) $message->body_plain);
        $haystack = trim($haystack);
        if ($haystack === '') {
            return null;
        }

        $codes = [];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $haystack, $m)) {
                foreach ($m[0] as $code) {
                    $codes[$code] = true;
                }
            }
        }
        if (empty($codes)) {
            return null;
        }

        // Сначала ищем самое раннее письмо для каждого маркера. Из всех
        // найденных родителей берём тот, что в самой ранней Request (id ASC).
        $bestParent = null;
        foreach (array_keys($codes) as $code) {
            $parent = EmailMessage::query()
                ->whereNotNull('related_request_id')
                ->where('id', '!=', $message->id)
                ->where(function ($q) use ($code) {
                    $needle = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $code) . '%';
                    $q->where('subject', 'ilike', $needle)
                        ->orWhere('body_plain', 'ilike', $needle);
                })
                ->orderBy('id')
                ->first(['id', 'related_request_id']);

            if ($parent === null) {
                continue;
            }
            if ($bestParent === null || $parent->id < $bestParent->id) {
                $bestParent = $parent;
            }
        }

        return $bestParent;
    }

    private function normalize(string $id): string
    {
        return trim($id, " \t\n\r\0\x0B<>");
    }

    /**
     * Уровень 4 + 5: пробуем угадать thread по from_email + открытые Request клиента.
     *
     * Логика:
     *   - Категоризатор Phase 1.8c сказал client_request → точно НЕ линкуем
     *     (это новая заявка, возможно параллельная к открытым).
     *   - Если category=thread_reply ИЛИ subject начинается с Re:/Fwd:/Fw:
     *     — это reply. Ищем открытые заявки этого клиента:
     *        · 0 → null (новая заявка с reply-subject, бывает от мобилок);
     *        · 1 → возвращаем эту;
     *        · 2+ → 5-й уровень: AI clarifier выбирает наиболее подходящую
     *          (или возвращает null если AI считает что это новая тема).
     *   - Иначе — не линкуем.
     */
    /**
     * Клиент ответил на СВОЁ письмо (из «Отправленных») — Outlook не ставит
     * In-Reply-To, в теле только шапка цитаты «From: <его адрес> … Subject:
     * <тема>». M-2026-18558/18559: «Запрос» со ссылкой на M26067, через 32 с
     * «RE: Запрос» с количеством — вторая заявка и второе «принята в работу».
     *
     * Условия: тема ответа (RE/FW) совпадает с темой недавнего (SELF_QUOTE_MINUTES)
     * письма того же отправителя; в теле есть его адрес в шапке цитаты и
     * исходная тема; исходное письмо уже лежит в заявке этого клиента.
     */
    private function matchBySelfQuote(EmailMessage $message): ?EmailMessage
    {
        $from = mb_strtolower(trim((string) $message->from_email));
        $subject = (string) $message->subject;
        if ($from === '' || ! $this->subjectLooksLikeReply($subject)) {
            return null;
        }
        $base = $this->baseSubject($subject);
        $body = mb_strtolower((string) $message->body_plain);
        if ($base === '' || ! str_contains($body, $from)
            || preg_match('/(^|\n)\s*(from|от|отправитель)\s*:/u', $body) !== 1) {
            return null;
        }

        $since = ($message->sent_at ?? now())->copy()->subMinutes(self::SELF_QUOTE_MINUTES);
        $parents = EmailMessage::query()
            ->where('id', '!=', $message->id)
            ->whereRaw('lower(from_email) = ?', [$from])
            ->where('direction', 'inbound')
            ->whereNotNull('related_request_id')
            ->where('sent_at', '>=', $since)
            ->where('sent_at', '<=', $message->sent_at ?? now())
            ->orderByDesc('sent_at')
            ->limit(20)
            ->get(['id', 'subject', 'related_request_id', 'sent_at']);

        foreach ($parents as $p) {
            if ($this->baseSubject((string) $p->subject) !== $base) {
                continue;
            }
            // Тема исходного письма должна стоять в шапке цитаты.
            if (! str_contains($body, mb_strtolower(trim((string) $p->subject)))) {
                continue;
            }
            $req = Request::query()->find($p->related_request_id);
            if ($req === null || mb_strtolower(trim((string) $req->client_email)) !== $from) {
                continue;
            }

            return $p;
        }

        return null;
    }

    /**
     * Своё письмо клиента, которое он переслал или процитировал (Re:/Fw:/Fwd:), — за
     * OWN_FORWARD_DAYS дней, без требования к заявке (в отличие от matchBySelfQuote):
     * тот же отправитель, та же тема без префиксов, его адрес в теле, и начало
     * собственного текста того письма есть в теле пересылки — так из нескольких
     * писем с одной темой («Заявка ООО Атлас, Челябинск» на каждый заказ) выбирается
     * именно пересланное.
     */
    private function forwardedOwnLetter(EmailMessage $message): ?EmailMessage
    {
        $from = mb_strtolower(trim((string) $message->from_email));
        $subject = (string) $message->subject;
        if ($from === '' || ! $this->subjectLooksLikeReply($subject)) {
            return null;
        }
        $base = $this->baseSubject($subject);
        $body = mb_strtolower((string) $message->body_plain);
        if ($base === '' || ! str_contains($body, $from)) {
            return null;
        }
        $flatBody = $this->flatText($body);

        $sentAt = $message->sent_at ?? now();
        $candidates = EmailMessage::query()
            ->where('id', '!=', $message->id)
            ->whereRaw('lower(from_email) = ?', [$from])
            ->where('direction', 'inbound')
            ->where('sent_at', '>=', $sentAt->copy()->subDays(self::OWN_FORWARD_DAYS))
            ->where('sent_at', '<', $sentAt)
            ->orderByDesc('sent_at')
            ->limit(20)
            ->get();

        $cleaner = app(EmailTextCleanerService::class);
        foreach ($candidates as $p) {
            if ($this->baseSubject((string) $p->subject) !== $base) {
                continue;
            }
            try {
                $own = $cleaner->clientOwnText($p);
            } catch (\Throwable) {
                continue;
            }
            $snippet = trim(mb_substr($this->flatText(mb_strtolower($own)), 0, 60));
            if (mb_strlen($snippet) >= 15 && str_contains($flatBody, $snippet)) {
                return $p;
            }
        }

        return null;
    }

    /** Только буквы и цифры, по одному пробелу: разметка пересылки (звёздочки, переносы) не мешает сравнению. */
    private function flatText(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }

    /** Тема без префиксов Re:/Fw:/Fwd: (в любом количестве), в нижнем регистре. */
    private function baseSubject(string $subject): string
    {
        $s = (string) preg_replace('/^(\s*(re|fwd?|отв|ответ)\s*(\[\d+\])?\s*:\s*)+/iu', '', $subject);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }

    private function matchByOpenRequestForFromEmail(EmailMessage $message): ?Request
    {
        if (! $message->from_email) {
            return null;
        }

        // Жёсткий блок: AI говорит «это новая заявка» — верим.
        if ($message->category === EmailCategory::ClientRequest->value) {
            return null;
        }

        // Irrelevant — это категорически «не клиент». Чаще всего сюда
        // попадают supplier-reply на наши закупочные запросы, авто-ответы,
        // newsletter'ы. Level 4 (from_email + open Request) для них опасен:
        // supplier мог раньше писать нам по другому поводу, и его новый
        // reply прицепится к чужой клиентской заявке. Header threading
        // (levels 1-3) для irrelevant остаётся — там точное совпадение
        // по Message-ID, можно безопасно положить в наш тред.
        if ($message->category === EmailCategory::Irrelevant->value) {
            return null;
        }

        $isReply = $this->subjectLooksLikeReply((string) $message->subject);
        $isThreadReply = $message->category === EmailCategory::ThreadReply->value;

        if (! $isReply && ! $isThreadReply) {
            return null;
        }

        // Клиент переслал (или процитировал) СВОЁ письмо, которое у нас есть, — заявку
        // не угадываем по отправителю, а идём за этим письмом: оно в заявке — туда же;
        // без заявки — не привязываем (любая открытая заявка клиента — догадка).
        // Атлас, 28.10.2026: «Почему-то не доходят письма» + Fwd письма с тремя
        // позициями, не ставшего заявкой, прицепился к M-2026-20869 — заявке от 26.10
        // на другую позицию с той же темой «Заявка ООО Атлас, Челябинск».
        $own = $this->forwardedOwnLetter($message);
        if ($own !== null) {
            $ownRequest = $own->related_request_id !== null ? Request::find($own->related_request_id) : null;
            Log::info('InboundReplyLinker: own letter forwarded — following it, not the sender', [
                'email_message_id' => $message->id,
                'own_letter_id' => $own->id,
                'request_id' => $ownRequest?->id,
            ]);

            return $ownRequest;
        }

        // ВСЕ активные не-терминальные статусы, а не только ранние
        // (Pending/New/Assigned). Кейс M-2026-6860: клиент ответил в живом
        // треде заявки, которая была уже в `quoted` (КП отправлен, шло
        // согласование). Ранее продвинутые статусы в кандидаты НЕ попадали →
        // ответ не привязывался к своей заявке и создавался ДУБЛЬ-фрагмент.
        // При нескольких кандидатах ниже дизамбигуирует LLM-clarifier по
        // теме/тексту; при одном — прямая привязка. Терминальные (closed_*)
        // сюда НЕ входят — они идут отдельным closedCandidates-пулом
        // (наследование), Paused намеренно исключён (заморожен менеджером).
        $openStatuses = [
            RequestStatus::Pending->value,
            RequestStatus::New->value,
            RequestStatus::Assigned->value,
            RequestStatus::InProgress->value,
            RequestStatus::AwaitingClientClarification->value,
            RequestStatus::Quoted->value,
            RequestStatus::UnderReview->value,
            RequestStatus::PostponedUntil->value,
            RequestStatus::AwaitingInvoice->value,
            RequestStatus::Invoiced->value,
        ];

        $openCandidates = Request::query()
            ->where('client_email', $message->from_email)
            ->whereIn('status', $openStatuses)
            ->orderByDesc('created_at')
            ->get();

        // Phase 2.1+ (M-2026-1558): closed-кандидаты тоже подкладываем в LLM
        // clarifier, не только когда открытых нет. Иначе reply на КП по
        // закрытой заявке (клиент молчал → передумал) у клиента с >0
        // открытыми темами всегда уходит к КАКОЙ-ТО открытой через clarifier,
        // никогда не доходит до закрытой. С единым пулом LLM видит обе
        // группы и по subject/body может выбрать закрытую — дальше
        // tryLink() терминал-ветка → rememberInheritanceCandidate →
        // CheckInheritanceJob.
        $lookbackDate = now()->subDays(self::ARCHIVE_CANDIDATE_LOOKBACK_DAYS);
        $closedCandidates = Request::query()
            ->where('client_email', $message->from_email)
            ->where('status', RequestStatus::ClosedLost->value)
            ->where('closed_at', '>=', $lookbackDate)
            // Guard A: массово-закрытые без явного клиентского триггера
            // (closed_lost_source_message_id IS NULL) — административные
            // действия (Pre-launch cleanup, cron-recovery), исходный
            // контекст потерян, наследовать бессмысленно.
            ->whereNotNull('closed_lost_source_message_id')
            ->orderByDesc('closed_at')
            ->limit(5)
            ->get();

        $candidates = $openCandidates->merge($closedCandidates);

        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() === 1) {
            // Один кандидат — возвращаем напрямую (LLM не нужен).
            // Если он terminal — tryLink() ниже сам пойдёт по
            // rememberInheritanceCandidate-ветке.
            return $candidates->first();
        }

        // 5-й уровень: AI multi-choice. Выбирает между всеми (open +
        // closed) по subject/body. На сбое clarifier возвращает либо
        // самую свежую открытую (fallback), либо null (новая тема).
        return $this->clarifier->chooseRequest($message, $candidates);
    }

    /**
     * Phase 2.1 — записать кандидата в наследование (hint).
     * Дёргается из tryLink() когда matched-request имеет terminal статус.
     */
    /**
     * Открытая заявка, уже заведённая из ответа в тот же закрытый (closed_lost) тред.
     *
     * Ответ в тред закрытой заявки становится новой заявкой с кандидатом наследования
     * (rememberInheritanceCandidate). Следующий ответ клиента в тот же тред ссылается
     * заголовками на закрытую заявку, а не на новую, — без этой проверки он заводил
     * ещё одну (MZ2026-03078 рядом с открытой MZ2026-03064, обе из M-2026-19174).
     * Связь — тот же тред и тот же отправитель, не «любая открытая заявка клиента».
     */
    private function openSuccessorOfClosedThread(EmailMessage $message, Request $closed, ?int $ownerScopeUserId): ?Request
    {
        $from = mb_strtolower(trim((string) $message->from_email));
        if ($from === '' || $closed->status !== RequestStatus::ClosedLost) {
            return null;
        }

        $candidates = Request::query()
            ->where('id', '!=', $closed->id)
            ->whereNull('merged_into_id')
            ->whereNotIn('status', [RequestStatus::ClosedWon->value, RequestStatus::ClosedLost->value])
            ->whereRaw('LOWER(client_email) = ?', [$from])
            ->whereNotNull('email_message_id')
            ->where('email_message_id', '!=', $message->id)
            ->where('created_at', '>=', $closed->closed_at ?? $closed->created_at)
            ->orderByDesc('id')
            ->limit(20)
            ->get();
        if ($candidates->isEmpty()) {
            return null;
        }

        $fromThread = EmailMessage::query()
            ->whereIn('id', $candidates->pluck('email_message_id'))
            ->get(['id', 'detected_artifacts'])
            ->filter(fn (EmailMessage $m): bool => (int) (($m->detected_artifacts ?? [])['inheritance_candidate_id'] ?? 0) === $closed->id)
            ->pluck('id')
            ->all();

        return $candidates->first(fn (Request $r): bool => in_array($r->email_message_id, $fromThread, true)
            && ($ownerScopeUserId === null || $this->isRequestInScope($r, $ownerScopeUserId)));
    }

    private function rememberInheritanceCandidate(EmailMessage $message, Request $candidate, string $matchedBy): void
    {
        $artifacts = (array) ($message->detected_artifacts ?? []);
        $artifacts['inheritance_candidate_id'] = $candidate->id;
        $artifacts['inheritance_candidate_matched_by'] = $matchedBy;
        $message->forceFill(['detected_artifacts' => $artifacts])->save();

        Log::info('InboundReplyLinker: archive candidate remembered for inheritance check', [
            'email_message_id' => $message->id,
            'candidate_request_id' => $candidate->id,
            'candidate_status' => $candidate->status->value,
            'matched_by' => $matchedBy,
        ]);
    }

    /**
     * Subject «Re:», «Fwd:», «Fw:» (любой регистр / без пробела после двоеточия).
     */
    private function subjectLooksLikeReply(string $subject): bool
    {
        if ($subject === '') {
            return false;
        }

        return preg_match('/^\s*(re|fwd|fw)\s*:/iu', $subject) === 1;
    }

    /**
     * Foundation §1.5 scope для personal-mailbox.
     *
     * Возвращает user_id владельца ящика, в который пришло письмо, если
     * это personal-ящик. Linker тогда ограничивает все matched Request'ы
     * до пула этого менеджера (текущий или исторический assigned).
     *
     * Для shared-mailbox (info@/mail@/notifications@) возвращает null —
     * linker работает глобально, как раньше.
     */
    private function resolveOwnerScopeUserId(EmailMessage $message): ?int
    {
        $mailbox = $message->mailbox;
        if (! $mailbox) {
            return null;
        }
        if ($mailbox->type !== \App\Enums\MailboxType::Personal) {
            return null;
        }
        return $mailbox->owner_user_id ?: null;
    }

    /**
     * Request «в scope» менеджера, если:
     *  - текущий assigned_user_id == userId, ИЛИ
     *  - есть запись в request_assignments с user_id=userId (история).
     *
     * Включает делегации/реассайны: если заявка когда-то была у менеджера,
     * клиент имеет право ему о ней написать.
     */
    private function isRequestInScope(Request $request, int $userId): bool
    {
        if ((int) $request->assigned_user_id === $userId) {
            return true;
        }

        return \App\Models\RequestAssignment::query()
            ->where('request_id', $request->id)
            ->where('user_id', $userId)
            ->exists()
            || $this->wasActingFor($request, $userId);
    }

    /**
     * Менеджер исполнял обязанности по заявке (делегирование — сейчас или в
     * прошлом). Пока основной менеджер отсутствовал, исполняющий отвечал
     * клиенту — и клиент потом пишет ему лично. Кейс M-2026-16890: Румянцев
     * в отпуске 24–25.09, Агрызков ответил клиенту, 28.09 ответ пришёл лично
     * Агрызкову; делегирование уже закончилось, в пуле его заявка не числилась,
     * письмо повисло без заявки, а вернувшийся Румянцев его не получил.
     */
    private function wasActingFor(Request $request, int $userId): bool
    {
        return \App\Models\RequestDelegation::query()
            ->where('request_id', $request->id)
            ->where('acting_user_id', $userId)
            ->exists();
    }

    /**
     * Клиент ответил лично тому, кто вёл заявку раньше (её передали другому) или
     * исполнял обязанности на время отсутствия: письмо привязывается к заявке,
     * но саму заявку ему не возвращаем (LinkedThreadHandler), а нынешнему
     * менеджеру доставляем копию (MailDeliverToManagerService).
     * Метка detected_artifacts.delegated_thread.
     *
     * Прежний ответственный — с 17.12.2026: ответ на старое письмо не выбор
     * клиента. До этого 7 из 26 возвратов отменяли решение руководителя, а
     * MZ2026-04570 за четыре минуты трижды сменила менеджера.
     */
    private function markDelegatedThread(EmailMessage $message, Request $request, ?int $ownerScopeUserId): void
    {
        if ($ownerScopeUserId === null
            || $request->assigned_user_id === null
            || (int) $request->assigned_user_id === $ownerScopeUserId
            || ! $this->isRequestInScope($request, $ownerScopeUserId)) {
            return;
        }
        $artifacts = (array) ($message->detected_artifacts ?? []);
        $artifacts['delegated_thread'] = [
            'request_id' => $request->id,
            'assigned_user_id' => $request->assigned_user_id,
            'acting_user_id' => $ownerScopeUserId,
        ];
        $message->forceFill(['detected_artifacts' => $artifacts])->save();
        Log::info('InboundReplyLinker: reply to a former or acting manager — linked, stays with the assigned manager', [
            'email_message_id' => $message->id,
            'request_id' => $request->id,
            'assigned_user_id' => $request->assigned_user_id,
            'acting_user_id' => $ownerScopeUserId,
        ]);
    }
}
