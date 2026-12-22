<?php

namespace App\Services\Mail;

use App\Enums\BlocklistKind;
use App\Enums\EmailCategory;
use App\Enums\RequestActivityType;
use App\Enums\RequestStatus;
use App\Jobs\Mail\ParseRequestItemsJob;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Services\Clients\RequestOrganizationResolver;
use App\Services\Request\AssignmentService;
use App\Services\Request\InternalCodeGenerator;
use App\Services\Request\RequestActivityService;
use App\Services\Supplier\SupplierInquiryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Создание Request из inbound email-а с category=client_request.
 *
 * Phase 1.8d: создаём Request со статусом `Pending` (БЕЗ assignment, БЕЗ
 * folder routing) и сразу dispatch'им `ParseRequestItemsJob`. Парсер позиций
 * после успешного persist'а вызовет `AssignmentService::autoAssign()`,
 * который сам переведёт статус в `Assigned` + назначит менеджера +
 * скопирует письмо в `MZ\|{Lastname}`.
 *
 * Менеджер видит в пуле только заявки со статусами `new` / `assigned`;
 * `pending` — это заявки, которые ещё парсятся либо парсер вернул пусто
 * (видны только РОПу/директору для контроля).
 */
class IncomingMailProcessor
{
    public function __construct(
        private readonly InternalCodeGenerator $codeGenerator,
        private readonly AssignmentService $assignment,
        private readonly MailFolderRouter $folders,
        private readonly RequestActivityService $activity,
        private readonly EmailTextCleanerService $cleaner,
        private readonly SenderBlocklistService $blocklist,
        private readonly WebFormSubmissionParser $webForm,
        private readonly ForwardedRequestParser $forwarded,
        private readonly RequestOrganizationResolver $orgResolver,
        private readonly SupplierInquiryService $supplierInquiries,
        private readonly NoReplySenderResolver $noReply,
    ) {}

    public function processIfRequest(EmailMessage $message): ?Request
    {
        // Defense-in-depth для ящиков снабжения: вся их входящая — переписка с
        // поставщиком, клиентские заявки НЕ создаём. MailRouter уже отбивает
        // это ДО категоризации, но cron (mail:create-requests) минует router.
        $mailbox = $message->mailbox;
        if ($mailbox !== null && $mailbox->isProcurementMailbox()) {
            try {
                $this->supplierInquiries->ingestSupplierMessage($message);
            } catch (\Throwable $e) {
                Log::warning('IncomingMailProcessor: procurement mailbox ingest failed', [
                    'email_message_id' => $message->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return null;
        }

        // То же для ящика маркетинга: router отбивает раньше (MarketingMailboxHandler).
        if ($mailbox !== null && $mailbox->isMarketingMailbox()) {
            return null;
        }

        // Defense-in-depth для стоп-листа: MailRouter уже отбивает blocked
        // ДО категоризации, но cron-команды `mail:create-requests` /
        // `mail:categorize` могут вызвать processIfRequest напрямую,
        // обходя router. Повторная проверка дешёвая (локальный SELECT).
        $blockEntry = $this->blocklist->match($message->from_email);
        if ($blockEntry !== null) {
            if ($blockEntry->kind === BlocklistKind::Supplier) {
                // Пул поставщика — читаем как переписку, не создаём заявку.
                try {
                    $this->supplierInquiries->ingestSupplierMessage($message);
                } catch (\Throwable $e) {
                    Log::warning('IncomingMailProcessor: supplier-blocklist ingest failed', [
                        'email_message_id' => $message->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                return null;
            }

            Log::info('IncomingMailProcessor: skip — sender in blocklist (spam)', [
                'email_message_id' => $message->id,
                'from_email' => $message->from_email,
            ]);

            return null;
        }

        // Принимаем client_request (новая заявка) и thread_reply (ответ
        // в треде). Для thread_reply создаём Request ТОЛЬКО когда linker
        // не нашёл existing — это «висящий» reply на тред которого у нас
        // нет (forward старой переписки клиента, например). Без этого
        // fallback'а такие письма пропадали без следа. Кейс M-?-?
        // (Ангелина «Re: Fwd: Запрос стоимости лм3245» — после удаления
        // Level-2 классификатора thread_reply без linker-match выпадал).
        $acceptedCategories = [
            EmailCategory::ClientRequest->value,
            EmailCategory::ThreadReply->value,
        ];
        if (! in_array($message->category, $acceptedCategories, true)) {
            return null;
        }

        // Идемпотентность: уже привязали Request к этому письму.
        if ($message->related_request_id) {
            return Request::find($message->related_request_id);
        }

        // Defense-in-depth для модуля поставщиков: MailRouter уже отбивает
        // ответы в помеченных тредах поставщиков ДО создания заявки, но
        // cron-команды (mail:create-requests / mail:categorize --include-orphans)
        // вызывают processIfRequest напрямую, минуя router. Повторно матчим:
        // совпало → прицепляем как переписку с поставщиком, заявку не создаём.
        $supplierInquiry = $this->supplierInquiries->matchInbound($message);
        if ($supplierInquiry !== null) {
            $this->supplierInquiries->attachMessage($supplierInquiry, $message);
            Log::info('IncomingMailProcessor: supplier inquiry reply — attached, no request', [
                'email_message_id' => $message->id,
                'supplier_inquiry_id' => $supplierInquiry->id,
            ]);

            return null;
        }

        // Empty-content guard: если очищенное тело короче порога И нет
        // attachment'ов — это «А вложения и не было )» / односложный ответ,
        // парсер позиций отработает в ноль. Создавать Request бессмысленно.
        // Переписываем category на irrelevant с пометкой, чтобы письмо
        // попало в /dashboard/mail-review (РОП может «↻ Это заявка» если
        // ошибочно).
        if ($this->isContentEmpty($message)) {
            $message->forceFill([
                'category' => EmailCategory::Irrelevant->value,
                'category_reasoning' => 'Empty body, no attachments — not actionable (auto-guard)',
            ])->save();

            Log::info('IncomingMailProcessor: skip empty content (auto-guard)', [
                'email_message_id' => $message->id,
                'from_email' => $message->from_email,
                'subject' => mb_substr((string) $message->subject, 0, 80),
            ]);

            return null;
        }

        // Заявка с сайта (order@myzip.ru → info@): реальный клиент указан в
        // теле, а не в From. Извлекаем его контакты, иначе вся переписка и
        // уведомления уходили бы на технический ящик формы.
        $client = $this->buildClientFields($message);

        $created = false;
        $request = DB::transaction(function () use ($message, $client, &$created) {
            // Гонка создания (кейс M-2026-14649/14650: два прохода по одному
            // письму в одну секунду — роутер и крон/персистер). Блокируем строку
            // письма и перепроверяем привязку уже под блокировкой.
            $locked = EmailMessage::query()->whereKey($message->id)->lockForUpdate()->first();
            if ($locked && $locked->related_request_id) {
                $message->related_request_id = $locked->related_request_id;

                return Request::find($locked->related_request_id);
            }

            $created = true;
            $req = Request::create(array_merge([
                'internal_code' => $this->codeGenerator->next(),
                'email_message_id' => $message->id,
                // Pending: парсер позиций ещё не отработал. Менеджеру
                // в пуле такие заявки не показываются.
                'status' => RequestStatus::Pending,
                'subject' => $message->subject,
            ], $client));

            $message->forceFill(['related_request_id' => $req->id])->save();

            // Точная привязка к организации (раздел «Клиенты»). Срабатывает для
            // повторных клиентов, чей email уже привязан к одной организации,
            // либо при совпадении client_company. Для новых — null, привязку
            // позже доставит clients:backfill / связывание email↔организация.
            $this->orgResolver->attach($req);

            $this->activity->touch($req, RequestActivityType::RequestCreated);

            return $req;
        });

        if (! $created) {
            Log::info('IncomingMailProcessor: request already created by a parallel pass — reused', [
                'email_message_id' => $message->id,
                'request_id' => $request?->id,
            ]);

            return $request;
        }

        // Phase 1.8d: парсер позиций в очереди. После успешного persist'а
        // RequestItemPersister сам вызовет AssignmentService::autoAssign(),
        // который переведёт статус Pending → Assigned + назначит менеджера +
        // скопирует письмо в подпапку MZ\|{Lastname}.
        ParseRequestItemsJob::dispatch($message->id);

        Log::info('Request created from incoming mail (pending parse)', [
            'email_message_id' => $message->id,
            'request_id' => $request->id,
            'internal_code' => $request->internal_code,
        ]);

        return $request->fresh();
    }

    /**
     * Контактные поля клиента для Request.
     *
     * По умолчанию — из конверта письма (From). Для заявок с сайта
     * (order@myzip.ru) реальный клиент указан в теле — WebFormSubmissionParser
     * извлекает его e-mail/имя/телефон/организацию/адрес, чтобы переписка и
     * уведомления велись на адрес клиента, а не на технический ящик формы.
     *
     * @return array{client_email: string, client_name: ?string, client_phone?: ?string, client_company?: ?string, client_address?: ?string}
     */
    private function buildClientFields(EmailMessage $message): array
    {
        $default = [
            'client_email' => $message->from_email ?: '',
            'client_name' => $message->from_name,
        ];

        // Заявка с сайта (order@) — реальный клиент в теле HTML-формы.
        if ($this->webForm->isWebFormSubmission($message)) {
            $parsed = $this->webForm->parse($message);
            if ($parsed === null) {
                // Не распознали тело формы / нет валидного e-mail — оставляем
                // From, чтобы заявка не потерялась. РОП увидит order@ и разберётся.
                Log::warning('IncomingMailProcessor: web-form parse failed, keeping From', [
                    'email_message_id' => $message->id,
                    'from_email' => $message->from_email,
                ]);

                return $default;
            }

            Log::info('IncomingMailProcessor: web-form client resolved', [
                'email_message_id' => $message->id,
                'relay_from' => $message->from_email,
                'client_email' => $parsed['email'],
            ]);

            return [
                'client_email' => $parsed['email'],
                'client_name' => $parsed['name'] ?: $parsed['company'] ?: $message->from_name,
                'client_phone' => $parsed['phone'],
                'client_company' => $parsed['company'],
                'client_address' => $parsed['address'],
            ];
        }

        // Пересланная заявка (noreply@) — реальный отправитель в блоке пересылки.
        if ($this->forwarded->isForwarded($message)) {
            $parsed = $this->forwarded->parse($message);
            if ($parsed === null) {
                Log::warning('IncomingMailProcessor: forwarded parse failed, keeping From', [
                    'email_message_id' => $message->id,
                    'from_email' => $message->from_email,
                ]);

                return $default;
            }

            Log::info('IncomingMailProcessor: forwarded client resolved', [
                'email_message_id' => $message->id,
                'forwarder_from' => $message->from_email,
                'client_email' => $parsed['email'],
            ]);

            return [
                'client_email' => $parsed['email'],
                'client_name' => $parsed['name'] ?: $message->from_name,
            ];
        }

        // Письмо из CRM клиента с no-reply@ — настоящий адрес в Reply-To (MZ2026-06560).
        $real = $this->noReply->realSender($message);
        if ($real !== null) {
            Log::info('IncomingMailProcessor: no-reply sender, client from Reply-To', [
                'email_message_id' => $message->id,
                'from_email' => $message->from_email,
                'client_email' => $real['email'],
            ]);

            return ['client_email' => $real['email'], 'client_name' => $real['name']];
        }

        return $default;
    }

    /**
     * Тело письма пустое для создания заявки?
     *
     * Считает «пустым» когда:
     *   - нет attachments, И
     *   - очищенное тело (dequote + removeSignature + удаление external-маркеров)
     *     короче `config('services.mail.empty_body_guard_min_chars')` символов.
     *
     * Порог 40 символов — типичные «А вложения не было», «Спасибо!»,
     * «Получили». Реальные заявки даже в одну строку длиннее.
     */
    private function isContentEmpty(EmailMessage $message): bool
    {
        if ($message->attachments()->count() > 0) {
            return false;
        }

        $threshold = (int) config('services.mail.empty_body_guard_min_chars', 40);
        if ($threshold <= 0) {
            return false; // guard выключен
        }

        $plain = (string) $message->body_plain;
        if ($plain === '' || $this->cleaner->bodyPlainLooksBroken($plain)) {
            $plain = $this->cleaner->htmlToText((string) $message->body_html);
        }

        // Тема + тело — часть клиентов пишет всю заявку одной строкой
        // в subject (артикул + qty), body содержит только подпись или
        // вообще пуст. Раньше guard смотрел только в body и резал такие
        // письма. Кейсы M-2026-1815 (MAA250AY301 1 штука), M-2026-1816
        // (GAA737AA1 6 штук).
        //
        // НО в ОТВЕТАХ (Re:/Fwd:) тема унаследована от исходной заявки и
        // содержит её артикул — поэтому «спасибо»-ответ на товарный тред
        // ложно проходил как заявка (кейсы «Re: Schmersal AZ02» + пустое тело).
        // Для ответов артикул ищем ТОЛЬКО в свежем теле; тема не в счёт.
        $isReply = $this->cleaner->isReply($message);
        $articleHaystack = $isReply ? $plain : ((string) $message->subject . "\n" . $plain);

        // M-артикул — внутренний SKU MyZip, сильнейший сигнал
        // товарной заявки. Кейс M-2026 (Liftway): subject=«Счёт»,
        // body=«M04990 - 1шт.» (12 симв) — реальная заявка на счёт.
        if (preg_match('/\bM\d{4,}\b/u', $articleHaystack)) {
            return false;
        }

        // Артикул-подобный токен: uppercase ASCII letters + digits.
        // Ловит KONE/OTIS-style codes (MAA250AY301, GAA737AA1,
        // KM713857G01), стандартные подшипники (6308-2RS1 — нет, тут
        // нет uppercase letters, OK), и пр. Cyrillic буквы не попадают
        // (паттерн ASCII-only), русский текст не триггерит false-positive.
        if (preg_match('/\b[A-Z]{1,4}\d{2,}[A-Z0-9]*\b/u', $articleHaystack)) {
            return false;
        }

        $cleaned = $this->cleaner->cleanInboundReferenceText($plain);

        // Срезаем external-маркеры (LZ-REQ-NNNN и т.п.) — они header, не контент.
        $patterns = (array) config('services.mail.external_codes', []);
        foreach ($patterns as $p) {
            $cleaned = (string) preg_replace($p, '', $cleaned);
        }

        return mb_strlen(trim($cleaned)) < $threshold;
    }
}
