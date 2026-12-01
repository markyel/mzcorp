<?php

namespace App\Livewire\Requests\Mail;

use App\Enums\EmailCategory;
use App\Enums\Role;
use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\LetterTemplate;
use App\Models\Request;
use App\Models\Request as RequestModel;
use App\Models\User;
use App\Services\Mail\EmailDraftService;
use App\Services\Mail\LetterTemplateService;
use App\Services\Mail\MailQuoteBuilder;
use App\Services\Mail\OutboundReplyHooks;
use App\Services\Mail\OutgoingMailSender;
use App\Services\Mail\OutgoingSendRetryService;
use App\Services\Plan\PlanModeService;
use App\Services\Request\RequestFilesService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Compose / Reply / Reply-all форма в карточке заявки (Phase 1.9 UI-переписки).
 *
 * Inline-форма в табе «Переписка» — раскрывается из дочерних сообщений
 * (через event open-reply), либо из шапки таба (open-compose), либо из
 * draft-badge (open-draft).
 *
 * Authorization: отправлять может только assigned manager (по плану §6).
 * РОП/директор/секретарь могут просматривать тред, но не отправлять.
 */
class ComposeForm extends Component
{
    use WithFileUploads;

    public int $requestId;

    public ?int $draftId = null;

    public ?int $replyToMessageId = null;

    public string $mode = 'reply'; // reply | reply_all | compose

    public bool $open = false;

    #[Validate('required|string|max:998')]
    public string $subject = '';

    #[Validate('required|string|max:4000')]
    public string $toRaw = '';

    #[Validate('nullable|string|max:4000')]
    public string $ccRaw = '';

    /** Скрытая копия — адресаты не видны остальным получателям. */
    #[Validate('nullable|string|max:4000')]
    public string $bccRaw = '';

    /**
     * Только то, что менеджер ввёл в textarea. Подпись и цитата
     * оригинала приклеиваются при send в OutgoingMailMimeBuilder.
     */
    #[Validate('required|string|min:1')]
    public string $bodyText = '';

    /** @var array<int, TemporaryUploadedFile> */
    public array $newFiles = [];

    public function mount(int $requestId): void
    {
        $this->requestId = $requestId;
    }

    private function request(): RequestModel
    {
        return RequestModel::with('assignedUser')->findOrFail($this->requestId);
    }

    private function ensureAuthorized(): void
    {
        $req = $this->request();
        $user = auth()->user();
        if (! $user) {
            abort(403);
        }
        if (! $this->isAuthorizedToSend($req, $user)) {
            abort(403, 'Отвечать может только назначенный менеджер, acting (делегат) или admin/РОП/директорат.');
        }
    }

    private function canReply(): bool
    {
        $req = $this->request();
        $user = auth()->user();

        return $user !== null && $this->isAuthorizedToSend($req, $user);
    }

    /**
     * Кто может отправлять письма от имени заявки:
     *  - assigned-менеджер,
     *  - acting (active delegation — на время отсутствия assigned),
     *  - admin / head_of_sales / director (override для пинг-понга проблемных
     *    кейсов; см. 2026-05-28 — admin отправляет от лица менеджера).
     *
     * Mailbox для отправки определяется OutgoingMailboxResolver по
     * Request.assigned_user_id — то есть письмо всегда уходит от ящика
     * закреплённого менеджера, независимо от того кто нажал «Отправить».
     */
    private function isAuthorizedToSend(Request $req, User $user): bool
    {
        if ($req->assigned_user_id === $user->id) {
            return true; // owner
        }
        if (method_exists($req, 'isDelegatedTo') && $req->isDelegatedTo($user)) {
            return true; // acting
        }

        return $user->hasAnyRole([
            Role::Admin->value,
            Role::HeadOfSales->value,
            Role::Director->value,
        ]);
    }

    #[On('open-reply')]
    public function openReply(int $messageId, EmailDraftService $drafts, ?int $requestId = null): void
    {
        if ($requestId !== null && $requestId !== $this->requestId) {
            return;
        }
        $this->openFromMessage($messageId, replyAll: false, drafts: $drafts);
    }

    #[On('open-reply-all')]
    public function openReplyAll(int $messageId, EmailDraftService $drafts, ?int $requestId = null): void
    {
        if ($requestId !== null && $requestId !== $this->requestId) {
            return;
        }
        $this->openFromMessage($messageId, replyAll: true, drafts: $drafts);
    }

    private function openFromMessage(int $messageId, bool $replyAll, EmailDraftService $drafts): void
    {
        if (! $this->canReply()) {
            session()->flash('error', 'Отвечать может только назначенный менеджер.');

            return;
        }
        $req = $this->request();
        // Письмо-основание заявки тоже годится для ответа, даже если оно
        // привязано к другой: у заявки-наследника (created_successor_from_email)
        // исходное письмо остаётся в родителе, и кнопка «Ответить» молча не
        // открывала окно (M-2026-17143).
        $replyTo = EmailMessage::query()
            ->whereKey($messageId)
            ->where(fn ($q) => $q->where('related_request_id', $req->id)
                ->when($req->email_message_id, fn ($q) => $q->orWhere('id', $req->email_message_id)))
            ->first();
        if (! $replyTo) {
            // Молчать нельзя: ошибка в закрытом окне не видна, и кнопка
            // выглядит сломанной. Открываем новое письмо клиенту заявки.
            $draft = $drafts->createCompose($req, auth()->user());
            $this->hydrateFromDraft($draft);
            $this->replyToMessageId = null;
            $this->mode = 'compose';
            $this->open = true;
            $this->dispatch('toast', message: 'Письмо для ответа не найдено — открыто новое письмо клиенту заявки.', type: 'info');

            return;
        }

        // Отвечаем ТОЛЬКО клиенту заявки. Если целевое письмо — от ПОСТАВЩИКА
        // (rfq@mzcorp.ru CC / category=supplier_reply / привязка к инквайри),
        // reply на него ушёл бы поставщику (кейс M-2026-11814: КП уехал
        // поставщику). Вместо этого открываем ответ КЛИЕНТУ заявки. Поставщику
        // отвечают из раздела «Поставщики».
        $isSupplierMsg = (string) $replyTo->category === EmailCategory::SupplierReply->value
            || $replyTo->supplier_inquiry_id !== null;
        if ($isSupplierMsg) {
            $draft = $drafts->createCompose($req, auth()->user());
            $this->hydrateFromDraft($draft);
            $this->replyToMessageId = null;
            $this->mode = 'compose';
            $this->open = true;
            $this->dispatch('toast', message: 'Это письмо поставщика — ответ адресован клиенту заявки. Поставщику отвечайте из раздела «Поставщики».', type: 'info');

            return;
        }

        $draft = $drafts->createReply($req, $replyTo, auth()->user(), $replyAll);
        $this->hydrateFromDraft($draft);
        $this->replyToMessageId = $replyTo->id;
        $this->mode = $replyAll ? 'reply_all' : 'reply';
        $this->open = true;
    }

    #[On('open-compose')]
    public function openCompose(EmailDraftService $drafts, ?int $requestId = null): void
    {
        // Сигнатура: DI ПЕРЕД scalar-args с default value. В PHP 8.4
        // обратный порядок hard-deprecated, в 8.3 warning. Livewire 3
        // матчит named-args из dispatch payload по имени, не по позиции,
        // так что порядок параметров безопасно менять.
        if ($requestId !== null && $requestId !== $this->requestId) {
            return;
        }
        if (! $this->canReply()) {
            session()->flash('error', 'Отвечать может только назначенный менеджер, acting (делегат) или admin/РОП/директорат.');

            return;
        }
        $req = $this->request();
        try {
            $draft = $drafts->createCompose($req, auth()->user());
        } catch (\Throwable $e) {
            Log::error('ComposeForm::openCompose failed', [
                'request_id' => $req->id,
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
                'trace' => mb_substr($e->getTraceAsString(), 0, 2000),
            ]);
            session()->flash('error', 'Не удалось создать черновик: '.$e->getMessage());

            return;
        }
        $this->hydrateFromDraft($draft);
        $this->replyToMessageId = null;
        $this->mode = 'compose';
        $this->open = true;
    }

    #[On('open-draft')]
    public function openDraft(int $draftId, ?int $requestId = null): void
    {
        if ($requestId !== null && $requestId !== $this->requestId) {
            return;
        }
        if (! $this->canReply()) {
            return;
        }
        $draft = EmailMessage::with('attachments')
            ->where('related_request_id', $this->requestId)
            ->where('is_draft', true)
            ->where('draft_author_user_id', auth()->id())
            ->whereKey($draftId)
            ->first();
        if (! $draft) {
            return;
        }
        $this->hydrateFromDraft($draft);
        $this->replyToMessageId = null;
        $this->mode = $draft->in_reply_to ? 'reply' : 'compose';
        $this->open = true;
    }

    private function hydrateFromDraft(EmailMessage $draft): void
    {
        $this->draftId = $draft->id;
        $this->subject = (string) $draft->subject;
        $this->toRaw = $this->formatRecipients((array) ($draft->to_recipients ?? []));
        $this->ccRaw = $this->formatRecipients((array) ($draft->cc_recipients ?? []));
        $this->bccRaw = $this->formatRecipients((array) ($draft->bcc_recipients ?? []));
        // В textarea показываем ТОЛЬКО plain текст, который менеджер ввёл.
        // Подпись и quote оригинала рисуются ниже отдельным preview-блоком.
        $this->bodyText = (string) $draft->body_plain;
        $this->resetErrorBag();
    }

    /**
     * Вставить шаблон письма в тело (append в конец через пустую строку).
     * Вызывается из insertTemplateById() (inline-меню «Шаблоны»). Тело —
     * plain-text (как и $bodyText); подпись/цитата приклеиваются при отправке,
     * поэтому шаблон их не несёт. Тема подставляется только если она сейчас
     * пуста — не затираем ввод.
     */
    public function insertTemplate(string $body, EmailDraftService $drafts, ?string $subject = null, ?int $requestId = null): void
    {
        if ($requestId !== null && $requestId !== $this->requestId) {
            return;
        }
        $body = trim($body);
        if ($body === '') {
            return;
        }
        $this->bodyText = trim($this->bodyText) === ''
            ? $body
            : rtrim($this->bodyText)."\n\n".$body;

        if ($subject !== null && trim($subject) !== '' && trim($this->subject) === '') {
            $this->subject = mb_substr($subject, 0, 998);
        }

        $this->autoSave($drafts); // сразу сохранить в черновик
    }

    /**
     * Сохранить текущее письмо как шаблон (общая библиотека).
     * $parentId — папка назначения (null = корень).
     */
    public function saveAsTemplate(string $name, ?int $parentId, LetterTemplateService $templates): void
    {
        $name = trim($name);
        if ($name === '') {
            $this->addError('bodyText', 'Укажите название шаблона.');

            return;
        }
        if (trim($this->bodyText) === '') {
            $this->addError('bodyText', 'Нельзя сохранить пустой шаблон.');

            return;
        }
        $templates->saveFromLetter(
            name: $name,
            body: $this->bodyText,
            parentId: $parentId,
            subject: trim($this->subject) !== '' ? $this->subject : null,
            by: auth()->user(),
        );
        session()->flash('status', 'Шаблон сохранён.');
    }

    /**
     * Вставить шаблон по id — из inline-меню «Шаблоны» (без модалки-пикера).
     * Тонкая обёртка над insertTemplate(): грузит тело/тему шаблона и делает append.
     */
    public function insertTemplateById(int $id, EmailDraftService $drafts): void
    {
        $tpl = LetterTemplate::templates()
            ->ownedBy((int) auth()->id())
            ->find($id);
        if (! $tpl) {
            return;
        }
        $this->insertTemplate(
            body: (string) $tpl->body,
            drafts: $drafts,
            subject: (string) ($tpl->subject ?? ''),
            requestId: $this->requestId,
        );
    }

    /**
     * Свои папки для выбора при «Сохранить как шаблон» (личная библиотека).
     *
     * @return Collection<int, LetterTemplate>
     */
    #[Computed]
    public function templateFolders()
    {
        return LetterTemplate::folders()
            ->ownedBy((int) auth()->id())
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Личное дерево шаблонов для inline-меню вставки.
     *
     * @return Collection<int, LetterTemplate>
     */
    #[Computed]
    public function templateTree()
    {
        return app(LetterTemplateService::class)->tree((int) auth()->id());
    }

    public function close(): void
    {
        $this->open = false;
        // Черновик остаётся — покажем его бейджем в треде сразу, без
        // перезагрузки страницы (Detail::$thread — mount-снапшот).
        if ($this->draftId) {
            $this->dispatch('composer-draft-closed', draftId: $this->draftId, requestId: $this->requestId);
        }
    }

    /**
     * Auto-save при изменении полей (вызывается через wire:model.live.debounce.1500ms).
     */
    public function updatedSubject(EmailDraftService $drafts): void
    {
        $this->autoSave($drafts);
    }

    public function updatedToRaw(EmailDraftService $drafts): void
    {
        $this->autoSave($drafts);
    }

    public function updatedCcRaw(EmailDraftService $drafts): void
    {
        $this->autoSave($drafts);
    }

    public function updatedBccRaw(EmailDraftService $drafts): void
    {
        $this->autoSave($drafts);
    }

    public function updatedBodyText(EmailDraftService $drafts): void
    {
        $this->autoSave($drafts);
    }

    private function autoSave(EmailDraftService $drafts): void
    {
        if (! $this->draftId) {
            return;
        }
        $draft = EmailMessage::where('is_draft', true)
            ->where('draft_author_user_id', auth()->id())
            ->whereKey($this->draftId)
            ->first();
        if (! $draft) {
            return;
        }
        $drafts->update($draft, [
            'subject' => mb_substr($this->subject, 0, 998),
            'to_recipients' => $this->parseRecipients($this->toRaw),
            'cc_recipients' => $this->parseRecipients($this->ccRaw),
            'bcc_recipients' => $this->parseRecipients($this->bccRaw) ?: null,
            // В БД храним только plain (что менеджер ввёл). body_html
            // перезапишется при send в Sender → composeFinalBody().
            'body_plain' => $this->bodyText,
            'body_html' => '',
        ]);
    }

    /**
     * Livewire lifecycle: сработает сразу после выбора файлов в input.
     * Автоматически материализует tmp → EmailAttachment, чтобы менеджеру
     * не нужно было отдельной кнопкой «прикрепить» (UX-trap: если
     * нажать «Отправить» с непрожатой кнопкой — файлы НЕ попадают в MIME).
     */
    public function updatedNewFiles(): void
    {
        if (empty($this->newFiles)) {
            return;
        }
        $this->uploadAttachments();
    }

    /**
     * Загрузить новые файлы → перенести в постоянное хранилище → создать
     * EmailAttachment-записи. Вызывается автоматически через updatedNewFiles
     * (и опционально по клику кнопки, если включена в view).
     */
    public function uploadAttachments(): void
    {
        $this->ensureAuthorized();
        $this->validate([
            'newFiles.*' => 'file|max:25600', // 25 МБ на файл
        ]);
        $draft = $this->loadDraftOrFail();

        foreach ($this->newFiles as $tmp) {
            $original = $tmp->getClientOriginalName();
            $mime = $tmp->getMimeType() ?: 'application/octet-stream';
            $size = $tmp->getSize() ?: 0;
            $relativePath = sprintf(
                'mail/%d/drafts/%d/%s',
                $draft->mailbox_id ?? 0,
                $draft->id,
                Str::random(8).'_'.$this->safeFilename($original),
            );
            Storage::disk('local')->put($relativePath, $tmp->get());

            EmailAttachment::create([
                'email_message_id' => $draft->id,
                'filename' => mb_substr($original, 0, 255),
                'mime_type' => $mime,
                'size_bytes' => $size,
                'content_id' => null,
                'file_path' => $relativePath,
                'disk' => 'local',
                'is_inline' => false,
            ]);
        }
        $this->newFiles = [];
        // Сбросим кэш computed-метода чтобы новый список сразу появился.
        unset($this->attachments);
        // Сообщаем dropzone (Alpine) очистить <input>.files. Без этого
        // следующий drag&drop собрал бы старые DOM-файлы + новые, и
        // backend сохранил бы дубли.
        $this->dispatch('attachments-uploaded');
    }

    public function removeAttachment(int $attachmentId, EmailDraftService $drafts): void
    {
        $this->ensureAuthorized();
        $draft = $this->loadDraftOrFail();
        $attachment = EmailAttachment::where('email_message_id', $draft->id)
            ->whereKey($attachmentId)
            ->first();
        if (! $attachment) {
            return;
        }
        $drafts->removeAttachment($draft, $attachment);
    }

    public function send(EmailDraftService $drafts, OutgoingMailSender $sender)
    {
        $this->ensureAuthorized();
        $this->validate();

        // SMTP-отправка с вложениями к Yandex может занимать 20-40+ сек
        // (TLS handshake + upload). Default PHP-FPM request_terminate_timeout
        // ≈ 30 сек убил бы процесс посреди send'а. Поднимаем для этого
        // конкретного запроса.
        @set_time_limit(180);
        @ini_set('max_execution_time', '180');

        $this->autoSave($drafts); // финальный flush subject/to/cc/body
        // Если менеджер выбрал файлы в input, но не дождался auto-upload —
        // прикручиваем их сейчас, чтобы не уходить без вложений.
        if (! empty($this->newFiles)) {
            $this->uploadAttachments();
        }
        $draft = $this->loadDraftOrFail();

        // Ручная отправка — новая серия попыток.
        app(OutgoingSendRetryService::class)->reset($draft);
        $result = $sender->sendDraft($draft->id, queueOnTransientFailure: true);
        if ($result['queued'] ?? false) {
            // SMTP недоступен — письмо в очереди автоповтора; хуки после
            // отправки (статусы, детект документов) выполнит SendQueuedDraftJob.
            session()->flash('send_queued', OutgoingSendRetryService::queuedMessage($result['next_attempt_at']));
            $this->open = false;

            return $this->redirect(
                \Illuminate\Support\Facades\Request::header('Referer')
                    ?: route('requests.show', $this->requestId),
                navigate: false,
            );
        }
        if (! ($result['success'] ?? false)) {
            $this->addError('subject', $this->describeError((string) ($result['error'] ?? 'unknown')));

            return null;
        }

        // Гибрид-пайплайн (вынесено в OutboundReplyHooks — переиспользуется
        // почтовым клиентом): clarification_batch/quotation_sent markers →
        // статусы; иначе send-time детект приложенных документов.
        $sent = $result['draft'] ?? $draft;
        $hooks = app(OutboundReplyHooks::class);
        $handledByHooks = $hooks->applyPostSendHooks($sent, auth()->user());
        if (! $handledByHooks) {
            $hooks->detectOutboundDocuments($sent);
        }

        session()->flash('status', $sent->sent_via
            ? "Письмо отправлено через {$sent->sent_via}: почтовый сервер Яндекса сейчас недоступен."
            : 'Письмо отправлено.');
        $this->open = false;

        // navigate: false — full reload надёжнее (wire:navigate иногда
        // оставляет btn в loading state если что-то в ответе не так).
        return $this->redirect(
            \Illuminate\Support\Facades\Request::header('Referer')
                ?: route('requests.show', $this->requestId),
            navigate: false,
        );
    }

    public function discard(EmailDraftService $drafts): void
    {
        if (! $this->draftId) {
            $this->open = false;

            return;
        }
        $draft = EmailMessage::where('is_draft', true)
            ->where('draft_author_user_id', auth()->id())
            ->whereKey($this->draftId)
            ->first();
        if ($draft) {
            $drafts->delete($draft);
            // Убрать бейдж черновика из треда без перезагрузки.
            $this->dispatch('composer-draft-discarded', draftId: $draft->id, requestId: $this->requestId);
        }
        $this->reset(['draftId', 'replyToMessageId', 'subject', 'toRaw', 'ccRaw', 'bccRaw', 'bodyText']);
        $this->open = false;
    }

    #[Computed]
    public function mailboxLabel(): ?string
    {
        if (! $this->draftId) {
            return null;
        }
        $draft = EmailMessage::with('mailbox')->find($this->draftId);
        $mailbox = $draft?->mailbox;
        if (! $mailbox) {
            return 'не назначен — обратитесь к РОПу';
        }
        $assignedId = $this->request()->assigned_user_id;
        $isPersonal = $mailbox->owner_user_id === $assignedId;
        $suffix = $isPersonal ? '' : ' (общий)';

        return $mailbox->email.$suffix;
    }

    /** Подсказка шага «Моего плана», если менеджер пишет по шагу этой заявки (режим плана, PlanModeService). */
    #[Computed]
    public function planHint(): ?array
    {
        $m = app(PlanModeService::class)->current();

        return $m !== null && (int) $m['request_id'] === $this->requestId ? ['action' => $m['action'], 'text' => $m['comment']] : null;
    }

    /**
     * Файлы заявки для «Из заявки» — те же, что в «Файлах» карточки и плана (RequestFilesService). Запоминаем на 5 минут:
     * окно перерисовывается на каждом автосохранении черновика, пересобирать список так часто незачем.
     */
    #[Computed(persist: true, seconds: 300)]
    public function requestFilesToAttach(): array
    {
        try {
            return app(RequestFilesService::class)->forRequest($this->request(), auth()->user());
        } catch (\Throwable $e) {
            return []; // список — подсказка: без него письмо пишется
        }
    }

    /** «Из заявки»: копия файла заявки (фото клиента, КП, счёт) во вложения черновика — как при пересылке письма. */
    public function attachFromRequest(int $attachmentId): void
    {
        $this->ensureAuthorized();
        abort_unless(collect($this->requestFilesToAttach)->contains('id', $attachmentId), 404);
        $draft = $this->loadDraftOrFail();
        $src = EmailAttachment::query()->findOrFail($attachmentId);
        try {
            $content = $src->contents();
        } catch (\Throwable $e) {
            $content = null;
        }
        if ($content === null) {
            Log::warning('ComposeForm: request file not readable', ['request_id' => $this->requestId, 'attachment_id' => $attachmentId]);
            $this->dispatch('toast', type: 'error', message: 'Файл не прочитался — приложите его с компьютера.');

            return;
        }
        $name = mb_substr($src->display_filename, 0, 255);
        $path = sprintf('mail/%d/drafts/%d/%s', $draft->mailbox_id ?? 0, $draft->id, Str::random(8).'_'.$this->safeFilename($name));
        Storage::disk('local')->put($path, $content);
        EmailAttachment::create([
            'email_message_id' => $draft->id,
            'filename' => $name,
            'mime_type' => $src->mime_type ?: 'application/octet-stream',
            'size_bytes' => $src->size_bytes ?: strlen($content),
            'content_id' => null,
            'file_path' => $path,
            'disk' => 'local',
            'is_inline' => false,
        ]);
        unset($this->attachments);
    }

    #[Computed]
    public function attachments()
    {
        if (! $this->draftId) {
            return collect();
        }

        return EmailAttachment::where('email_message_id', $this->draftId)->get();
    }

    /**
     * HTML-превью цитируемого исходного письма (под textarea) — ровно та
     * цитата, что уйдёт в письмо: собирается тем же MailQuoteBuilder, что и
     * при send (attribution + blockquote из body_html). Рендерится в
     * sandbox-iframe с фиксированной высотой — стили письма не текут в CRM.
     *
     * Раньше превью строилось из body_plain (plain-часть письма клиента
     * бывает склеена без переносов — «Просьба выставить счет.Карточка
     * клиента…») и выглядело не так, как то же письмо во вкладке
     * «Переписка» (там рендерится body_html). Баг-репорт 2026-07-09.
     */
    #[Computed]
    public function quotePreviewHtml(): ?string
    {
        if (! $this->draftId) {
            return null;
        }
        $draft = EmailMessage::find($this->draftId);
        if (! $draft || ! $draft->in_reply_to) {
            return null;
        }
        $replyTo = EmailMessage::query()
            ->where('message_id', $draft->in_reply_to)
            ->where('is_draft', false)
            ->first();
        if (! $replyTo) {
            return null;
        }

        $quote = app(MailQuoteBuilder::class)->build($replyTo);

        // Мини-документ для iframe: базовый шрифт как в письме.
        return '<!DOCTYPE html><html><head><meta charset="utf-8"></head>'
            .'<body style="margin:8px 10px;font-family:-apple-system,Arial,sans-serif;'
            .'font-size:13px;line-height:1.5;color:#374151;word-break:break-word">'
            .$quote['html']
            .'</body></html>';
    }

    /**
     * Подпись автора drafft'а — для preview под textarea.
     */
    #[Computed]
    public function signaturePreview(): ?string
    {
        $sig = trim((string) (auth()->user()?->email_signature ?? ''));

        return $sig !== '' ? $sig : null;
    }

    public function render()
    {
        return view('livewire.requests.mail.compose-form');
    }

    /* ----------------------- helpers ----------------------- */

    private function loadDraftOrFail(): EmailMessage
    {
        if (! $this->draftId) {
            abort(404);
        }
        $draft = EmailMessage::where('is_draft', true)
            ->where('draft_author_user_id', auth()->id())
            ->where('related_request_id', $this->requestId)
            ->whereKey($this->draftId)
            ->first();
        if (! $draft) {
            abort(404);
        }

        return $draft;
    }

    /**
     * @return array<int, array{email: string, name: string}>
     */
    private function parseRecipients(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $items = preg_split('/[,;\n]+/u', $raw) ?: [];
        $out = [];
        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (preg_match('/^(.*?)<([^>]+)>$/u', $item, $m)) {
                $email = trim($m[2]);
                $name = trim($m[1], " \t\"");
            } else {
                $email = $item;
                $name = '';
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[] = ['email' => $email, 'name' => $name];
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array{email: string, name?: string}>  $list
     */
    private function formatRecipients(array $list): string
    {
        $out = [];
        foreach ($list as $r) {
            $email = (string) ($r['email'] ?? '');
            $name = trim((string) ($r['name'] ?? ''));
            if ($email === '') {
                continue;
            }
            $out[] = $name !== '' ? "{$name} <{$email}>" : $email;
        }

        return implode(', ', $out);
    }

    private function safeFilename(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._\-]/', '_', $name) ?? 'file';

        return mb_substr($name, 0, 80);
    }

    private function describeError(string $code): string
    {
        return match ($code) {
            'no_mailbox' => 'Не назначен ящик для отправки — обратитесь к РОПу.',
            'mailbox_cannot_send' => 'Ящик неактивен или OAuth-токен не обновился.',
            'oauth_refresh_failed' => 'Не удалось обновить OAuth-токен — РОП должен переподключить ящик.',
            'smtp_send_failed' => 'Не удалось отправить через SMTP — попробуйте ещё раз.',
            'mime_build_failed' => 'Письмо не собралось (ошибка в адресах или служебных заголовках) — повтор не поможет, сообщите администратору.',
            'not_a_draft' => 'Черновик уже отправлен.',
            'send_in_progress' => 'Письмо уже отправляется — подождите минуту.',
            default => 'Не удалось отправить письмо: '.$code,
        };
    }
}
