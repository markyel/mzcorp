<?php

namespace App\Services\Mail;

use App\Enums\MailDirection;
use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\Mailbox;
use App\Models\Request;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * CRUD над draft-сообщениями (Phase 1.9 UI-переписка).
 *
 * Draft = email_messages.is_draft = true с pre-filled полями. При send
 * OutgoingMailSender переписывает message_id на финальный и снимает флаг.
 * Видимость драфта — только автору + privileged (scope EmailMessage::visibleTo).
 */
class EmailDraftService
{
    public function __construct(
        private readonly OutgoingMailboxResolver $resolver,
        private readonly WebFormSubmissionParser $webForm,
        private readonly ForwardedRequestParser $forwarded,
        private readonly NoReplySenderResolver $noReply,
    ) {}

    /**
     * Создать reply-draft из существующего письма треда.
     */
    public function createReply(
        Request $request,
        EmailMessage $replyTo,
        User $author,
        bool $replyAll = false,
        bool $toColleague = false,
    ): EmailMessage {
        $resolved = $this->resolver->resolve($request);
        $mailbox = $resolved['mailbox'];

        $recipients = $this->computeRecipients($replyTo, $mailbox, $replyAll);

        // Ответ на КОНКРЕТНОЕ письмо коллеги (почта mzCorp, «Ответить» на нём):
        // отвечаем коллеге. Без этого его адрес (это наш ящик) вырезался, и
        // страховка ниже подставляла клиента заявки — ответ на внутреннее письмо
        // Марины Петровой уходил клиенту (14.10.2026, M-2026-13769). Себе не
        // отвечаем: письмо из своего же ящика — прежняя логика.
        if ($toColleague && empty($recipients['to']) && $replyTo->direction === MailDirection::Inbound) {
            $from = mb_strtolower(trim((string) $replyTo->from_email));
            $own = array_filter([mb_strtolower((string) $mailbox?->email), mb_strtolower((string) $author->email)]);
            if ($from !== '' && ! in_array($from, $own, true)) {
                $recipients['to'] = [['email' => (string) $replyTo->from_email, 'name' => (string) ($replyTo->from_name ?? '')]];
            }
        }

        // Якорь пришёл с технического ящика, а не от клиента: либо релей
        // веб-формы (order@myzip.ru), либо форвардер пересланной заявки
        // (noreply@myzip.ru). computeRecipients подставил бы в «Кому» этот
        // технический адрес. Реальный клиент уже сохранён в Request.client_email
        // (WebFormSubmissionParser / ForwardedRequestParser) — отвечаем туда.
        // Срабатывает, только пока клиент сам не написал с реального адреса
        // (тогда якорь — его письмо, from_email == client_email, гард не нужен).
        if ($replyTo->direction === MailDirection::Inbound
            && ($this->webForm->isWebFormSubmission($replyTo) || $this->forwarded->isForwarded($replyTo))
            && $request->client_email
            && mb_strtolower($request->client_email) !== mb_strtolower((string) $replyTo->from_email)
        ) {
            $recipients['to'] = [[
                'email' => $request->client_email,
                'name' => (string) ($request->client_name ?? ''),
            ]];
        }

        // Страховка «Кому пусто»: якорь — НАШЕ письмо (менеджер ответил на
        // собственное outbound) или внутреннее письмо коллеги с @myzip.ru
        // (from попал в ourEmails и был вырезан dedup'ом). Отвечаем клиенту
        // заявки. Кейс M-2026-5226: последний inbound — пересылка от коллеги
        // andrey.boev@ → «Кому» оставалось пустым.
        if (empty($recipients['to']) && $request->client_email) {
            $recipients['to'] = [[
                'email' => $request->client_email,
                'name' => (string) ($request->client_name ?? ''),
            ]];
        }

        $references = $this->mergeReferences(
            (array) ($replyTo->references_header ?? []),
            $replyTo->message_id,
        );

        // body_plain/body_html стартуют пустыми. Подпись и quote оригинала
        // приклеиваются в OutgoingMailMimeBuilder при send (чтобы менеджер
        // видел в textarea только своё письмо, а не сырой HTML цитаты).
        return $this->createDraft([
            'relatedRequestId' => $request->id,
            'mailbox' => $mailbox,
            'author' => $author,
            'subject' => $this->normalizeReplySubject($replyTo->subject),
            'to' => $recipients['to'],
            'cc' => $recipients['cc'],
            'inReplyTo' => $replyTo->message_id,
            'references' => $references,
            'bodyHtml' => '',
            'bodyPlain' => '',
        ]);
    }

    /**
     * Свободный reply — ответ на письмо БЕЗ привязки к заявке (почтовый
     * клиент). Ящик-отправитель = ящик, в котором лежит письмо (отвечаем из
     * того же ящика). related_request_id = null → пайплайн статусов не
     * запускается (чистая почта). Для писем, привязанных к заявке, вызывающий
     * код использует createReply() (с гибрид-хуками).
     */
    public function createReplyFree(EmailMessage $replyTo, User $author, bool $replyAll = false): EmailMessage
    {
        $mailbox = $replyTo->mailbox ?? ($replyTo->mailbox_id ? Mailbox::find($replyTo->mailbox_id) : null);
        $recipients = $this->computeRecipients($replyTo, $mailbox, $replyAll);

        if (empty($recipients['to']) && $replyTo->from_email) {
            $recipients['to'] = [['email' => (string) $replyTo->from_email, 'name' => (string) ($replyTo->from_name ?? '')]];
        }

        $references = $this->mergeReferences(
            (array) ($replyTo->references_header ?? []),
            $replyTo->message_id,
        );

        return $this->createDraft([
            'relatedRequestId' => null,
            'mailbox' => $mailbox,
            'author' => $author,
            'subject' => $this->normalizeReplySubject($replyTo->subject),
            'to' => $recipients['to'],
            'cc' => $recipients['cc'],
            'inReplyTo' => $replyTo->message_id,
            'references' => $references,
            'bodyHtml' => '',
            'bodyPlain' => '',
        ]);
    }

    /**
     * Создать compose-draft — новое письмо клиенту в рамках заявки.
     */
    public function createCompose(Request $request, User $author): EmailMessage
    {
        $resolved = $this->resolver->resolve($request);
        $mailbox = $resolved['mailbox'];

        $to = $request->client_email
            ? [['email' => $request->client_email, 'name' => $request->client_name ?: '']]
            : [];

        $subject = $request->subject
            ? '['.$request->internal_code.'] '.$request->subject
            : '['.$request->internal_code.']';

        return $this->createDraft([
            'relatedRequestId' => $request->id,
            'mailbox' => $mailbox,
            'author' => $author,
            'subject' => $subject,
            'to' => $to,
            'cc' => [],
            'inReplyTo' => null,
            'references' => [],
            'bodyHtml' => '',
            'bodyPlain' => '',
        ]);
    }

    /**
     * Пересылка письма (почтовый клиент) — Fwd:, тело оригинала в body, перенос
     * вложений. Получатель пустой (заполнит менеджер). Свободное (без заявки),
     * ящик-отправитель = ящик исходного письма. Новая цепочка (не reply).
     */
    public function createForward(EmailMessage $source, User $author): EmailMessage
    {
        $mailbox = $source->mailbox ?? ($source->mailbox_id ? Mailbox::find($source->mailbox_id) : null);

        $fromLine = trim(($source->from_name ? $source->from_name.' ' : '').'<'.$source->from_email.'>');
        $to = $this->formatRecipientsInline((array) ($source->to_recipients ?? []));
        $date = $source->sent_at ? $source->sent_at->format('d.m.Y H:i') : '';

        // HTML: сохраняем ВЁРСТКУ оригинала (таблицы/форматирование), а не
        // плоский текст. Если html пуст — из plain через nl2br.
        $origHtml = trim((string) $source->body_html);
        if ($origHtml === '') {
            $origHtml = nl2br(e(trim((string) $source->body_plain)));
        }
        $e = fn ($s) => e((string) $s);
        $headerHtml = '<br><div>---------- Пересылаемое сообщение ----------</div>'
            .'<div>От: '.$e($fromLine).'</div>'
            .($date !== '' ? '<div>Дата: '.$e($date).'</div>' : '')
            .($to !== '' ? '<div>Кому: '.$e($to).'</div>' : '')
            .'<div>Тема: '.$e($source->subject).'</div><br>';
        $bodyHtml = $headerHtml
            .'<blockquote style="margin:0;padding-left:12px;border-left:2px solid #d0d0d0">'.$origHtml.'</blockquote>';

        // Plain-версия (для plain-альтернативы MIME + деривации в композере).
        $origPlain = trim((string) $source->body_plain);
        if ($origPlain === '' && $source->body_html) {
            $origPlain = trim(html_entity_decode(strip_tags($source->body_html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $bodyPlain = "\n\n---------- Пересылаемое сообщение ----------\n"
            ."От: {$fromLine}\n"
            .($date !== '' ? "Дата: {$date}\n" : '')
            .($to !== '' ? "Кому: {$to}\n" : '')
            .'Тема: '.(string) $source->subject."\n\n"
            .$origPlain;

        $draft = $this->createDraft([
            'relatedRequestId' => null,
            'mailbox' => $mailbox,
            'author' => $author,
            'subject' => $this->normalizeForwardSubject($source->subject),
            'to' => [],
            'cc' => [],
            'inReplyTo' => null,
            'references' => [],
            'bodyHtml' => $bodyHtml,
            'bodyPlain' => $bodyPlain,
        ]);

        // Перенос вложений оригинала (best-effort копирование файлов).
        // Inline-картинки (cid: в теле) переносим как inline с тем же
        // content_id, а в HTML черновика cid: → наш inline-роут, чтобы редактор
        // и тред их показывали; при отправке MimeBuilder вернёт cid:.
        // Копия письма заявки в личном ящике своих вложений не имеет — берём у оригинала.
        EmailMessage::borrowOriginAttachments([$source]);
        $inlineCids = [];
        foreach ($source->attachments as $att) {
            try {
                $content = Storage::disk($att->disk)->get($att->file_path);
                if ($content === null) {
                    continue;
                }
                $cid = trim((string) ($att->content_id ?? ''), "<> \t");
                $isInline = (bool) $att->is_inline && $cid !== '';
                // Раскрываем MIME encoded-word в имени (иначе в чипах «?»).
                $name = mb_substr($att->display_filename, 0, 255);
                $safe = preg_replace('/[^\p{L}\p{N}._\- ]/u', '_', $name) ?? 'file';
                $newPath = sprintf('mail/%d/drafts/%d/%s', $mailbox?->id ?? 0, $draft->id, Str::random(8).'_'.mb_substr($safe, 0, 80));
                Storage::disk('local')->put($newPath, $content);
                EmailAttachment::create([
                    'email_message_id' => $draft->id,
                    'filename' => $name,
                    'mime_type' => $att->mime_type,
                    'size_bytes' => $att->size_bytes,
                    'content_id' => $isInline ? $cid : null,
                    'file_path' => $newPath,
                    'disk' => 'local',
                    'is_inline' => $isInline,
                ]);
                if ($isInline) {
                    $inlineCids[] = $cid;
                }
            } catch (\Throwable) {
                // best-effort: пропускаем нечитаемое вложение
            }
        }

        if ($inlineCids !== []) {
            $draftId = $draft->id;
            $rewritten = preg_replace_callback(
                '/(src|href)\s*=\s*(["\'])cid:([^"\']+)\2/i',
                function (array $m) use ($draftId, $inlineCids): string {
                    $cid = trim(rawurldecode($m[3]), "<> \t");
                    if (! in_array($cid, $inlineCids, true)) {
                        return $m[0];
                    }
                    $url = route('attachments.inline', ['emailMessage' => $draftId, 'contentId' => rawurlencode($cid)]);

                    return $m[1].'='.$m[2].$url.$m[2];
                },
                $bodyHtml,
            );
            if (is_string($rewritten) && $rewritten !== $bodyHtml) {
                $draft->update(['body_html' => $rewritten]);
            }
        }

        return $draft;
    }

    /**
     * Удалить inline-картинки черновика, на которые тело больше не ссылается
     * (вставили и стёрли). Вызывается перед отправкой и при автосохранении.
     * Возвращает число удалённых.
     */
    public function pruneUnreferencedInlineImages(EmailMessage $draft, string $bodyHtml): int
    {
        if (! $draft->is_draft) {
            return 0;
        }
        $used = app(OutboundHtmlPostProcessor::class)->referencedCids($bodyHtml, (int) $draft->id);
        $removed = 0;
        foreach ($draft->attachments()->where('is_inline', true)->whereNotNull('content_id')->get() as $att) {
            $cid = trim((string) $att->content_id, "<> \t");
            if (in_array($cid, $used, true)) {
                continue;
            }
            $this->deleteAttachmentFile($att);
            $att->delete();
            $removed++;
        }

        return $removed;
    }

    /**
     * Свободное новое письмо (почтовый клиент) — без заявки, с выбранного
     * ящика-отправителя. Тема/получатели пустые (заполнит менеджер).
     */
    public function createComposeFree(Mailbox $from, User $author): EmailMessage
    {
        return $this->createDraft([
            'relatedRequestId' => null,
            'mailbox' => $from,
            'author' => $author,
            'subject' => '',
            'to' => [],
            'cc' => [],
            'inReplyTo' => null,
            'references' => [],
            'bodyHtml' => '',
            'bodyPlain' => '',
        ]);
    }

    /**
     * Частичный апдейт draft'а (auto-save из Livewire).
     *
     * @param  array{subject?: string, to_recipients?: array, cc_recipients?: array, bcc_recipients?: array, body_html?: string, body_plain?: string}  $data
     */
    public function update(EmailMessage $draft, array $data): void
    {
        if (! $draft->is_draft) {
            throw new \LogicException('Cannot update non-draft EmailMessage');
        }

        $allowed = array_intersect_key($data, array_flip([
            'subject', 'to_recipients', 'cc_recipients', 'bcc_recipients', 'body_html', 'body_plain',
        ]));
        if ($allowed === []) {
            return;
        }

        $allowed['last_edited_at'] = now();
        // Правка письма снимает его с очереди автоповтора отправки: в очереди
        // должна стоять ровно та версия, которую автор отправил.
        $allowed['send_status'] = null;
        $allowed['send_next_attempt_at'] = null;

        $draft->update($allowed);
    }

    /**
     * Удалить draft + физические файлы вложений.
     */
    public function delete(EmailMessage $draft): void
    {
        if (! $draft->is_draft) {
            throw new \LogicException('Cannot delete non-draft EmailMessage via this method');
        }

        DB::transaction(function () use ($draft) {
            foreach ($draft->attachments as $attachment) {
                $this->deleteAttachmentFile($attachment);
                $attachment->delete();
            }
            $draft->delete();
        });
    }

    /**
     * Удалить одно вложение из draft'а.
     */
    public function removeAttachment(EmailMessage $draft, EmailAttachment $attachment): void
    {
        if (! $draft->is_draft) {
            throw new \LogicException('Cannot modify attachments of non-draft EmailMessage');
        }
        if ($attachment->email_message_id !== $draft->id) {
            throw new \LogicException('Attachment does not belong to this draft');
        }

        $this->deleteAttachmentFile($attachment);
        $attachment->delete();
    }

    /* ----------------------- internals ----------------------- */

    /**
     * @param  array{relatedRequestId: ?int, mailbox: ?Mailbox, author: User, subject: string, to: array, cc: array, inReplyTo: ?string, references: array, bodyHtml: string, bodyPlain: string}  $params
     */
    private function createDraft(array $params): EmailMessage
    {
        $mailbox = $params['mailbox'];

        // Mailbox может быть null если resolver не нашёл подходящего —
        // создаём draft всё равно, при send ругнётся. Это нормально для
        // UX: пользователь видит черновик и понимает, что нужно подключить
        // ящик / попросить РОПа.
        $mailboxId = $mailbox?->id;
        $fromEmail = $mailbox?->email ?? '';

        // Временный message_id (UUID). Финальный пишется в OutgoingMailSender
        // при build MIME. Сейчас нужен только потому что колонка NOT NULL.
        $tempMessageId = 'draft.'.Str::uuid()->toString().'@mzcorp.ru';

        return EmailMessage::create([
            'mailbox_id' => $mailboxId,
            'folder' => 'Sent',
            'direction' => MailDirection::Outbound,
            'imap_uid' => null,
            'message_id' => $tempMessageId,
            'in_reply_to' => $params['inReplyTo'],
            'references_header' => $params['references'] ?: null,
            'subject' => mb_substr($params['subject'], 0, 998),
            'from_email' => $fromEmail,
            // Из ящика маркетинга пишет пресс-служба — как и в подписи
            // (OutgoingMailMimeBuilder::signatureAuthor), не имя из профиля.
            'from_name' => $mailbox?->isMarketingMailbox()
                ? (string) config('services.marketing.press.signature_name')
                : $params['author']->name,
            'to_recipients' => $params['to'],
            'cc_recipients' => $params['cc'] ?: null,
            'sent_at' => null,
            'body_plain' => $params['bodyPlain'],
            'body_html' => $params['bodyHtml'],
            'headers' => [
                'X-MyLift-Author-User-Id' => (string) $params['author']->id,
            ],
            'related_request_id' => $params['relatedRequestId'],
            'is_draft' => true,
            'draft_author_user_id' => $params['author']->id,
            'last_edited_at' => now(),
        ]);
    }

    /**
     * @return array{to: array<int, array{email: string, name: string}>, cc: array<int, array{email: string, name: string}>}
     */
    private function computeRecipients(EmailMessage $replyTo, ?Mailbox $fromMailbox, bool $replyAll): array
    {
        $excludeEmails = $this->ourEmails($fromMailbox);

        // С no-reply@ (CRM клиента) отвечаем на Reply-To, как почтовая программа (MZ2026-06560).
        $real = $replyTo->direction === MailDirection::Inbound ? $this->noReply->realSender($replyTo) : null;
        $to = [[
            'email' => $real['email'] ?? $replyTo->from_email,
            'name' => (string) ($real['name'] ?? $replyTo->from_name ?? ''),
        ]];

        $cc = [];
        if ($replyAll) {
            foreach ((array) ($replyTo->to_recipients ?? []) as $rcpt) {
                $cc[] = $rcpt;
            }
            foreach ((array) ($replyTo->cc_recipients ?? []) as $rcpt) {
                $cc[] = $rcpt;
            }
        }

        $to = $this->dedupRecipients($to, $excludeEmails);
        $cc = $this->dedupRecipients($cc, $excludeEmails, alreadyIn: $to);

        return ['to' => $to, 'cc' => $cc];
    }

    /**
     * @return array<int, string> lowercase emails to exclude
     */
    private function ourEmails(?Mailbox $fromMailbox): array
    {
        $configured = (array) config('services.mail_outbound.our_emails', []);
        if ($configured === []) {
            $configured = Mailbox::query()->pluck('email')->all();
        }
        $result = array_map('mb_strtolower', array_map('strval', $configured));
        if ($fromMailbox !== null) {
            $result[] = mb_strtolower($fromMailbox->email);
        }

        return array_values(array_unique(array_filter($result)));
    }

    /**
     * @param  array<int, array{email: string, name: string}>  $recipients
     * @param  array<int, string>  $exclude  lowercase
     * @param  array<int, array{email: string, name: string}>  $alreadyIn  чтобы не дублировать To в Cc
     * @return array<int, array{email: string, name: string}>
     */
    private function dedupRecipients(array $recipients, array $exclude, array $alreadyIn = []): array
    {
        $seen = [];
        foreach ($alreadyIn as $r) {
            $seen[mb_strtolower((string) ($r['email'] ?? ''))] = true;
        }

        $out = [];
        foreach ($recipients as $r) {
            $email = mb_strtolower((string) ($r['email'] ?? ''));
            if ($email === '' || in_array($email, $exclude, true) || isset($seen[$email])) {
                continue;
            }
            $seen[$email] = true;
            $out[] = [
                'email' => (string) $r['email'],
                'name' => (string) ($r['name'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $existing
     * @return array<int, string>
     */
    private function mergeReferences(array $existing, string $replyToMessageId): array
    {
        // Санитизация: References входящих от некоторых клиентов (mail.ru)
        // разделены запятыми — токены приходят с хвостовой ',' или вовсе
        // одиночной ','. Битый ID роняет отправку в Symfony Address
        // («Email "," does not comply with addr-spec»). Дубль-защита есть и
        // в OutgoingMailMimeBuilder::sanitizeMessageIds на build.
        $clean = [];
        foreach (array_merge($existing, [$replyToMessageId]) as $id) {
            $id = trim((string) $id, " \t\r\n<>,;");
            if ($id !== '' && str_contains($id, '@') && ! preg_match('/\s/', $id)) {
                $clean[] = $id;
            }
        }
        $merged = array_values(array_unique($clean));

        // Защита от overflow по RFC 5322 998 char/header.
        $joinedLen = strlen(implode(' ', $merged));
        while ($joinedLen > 900 && count($merged) > 2) {
            // Срезаем самые старые (RFC 2822 §3.6.4 рекомендует сохранять
            // первый и последние).
            array_splice($merged, 1, 1);
            $joinedLen = strlen(implode(' ', $merged));
        }

        return $merged;
    }

    private function normalizeForwardSubject(?string $subject): string
    {
        $s = trim((string) $subject);
        $s = preg_replace('/^\s*(re|fwd|fw)\s*:\s*/i', '', $s) ?? $s;
        $s = trim($s);

        return $s === '' ? 'Fwd:' : 'Fwd: '.$s;
    }

    /** @param array<int, array{email?: string, name?: string}> $list */
    private function formatRecipientsInline(array $list): string
    {
        $out = [];
        foreach ($list as $r) {
            $email = trim((string) ($r['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            $name = trim((string) ($r['name'] ?? ''));
            $out[] = $name !== '' ? "{$name} <{$email}>" : $email;
        }

        return implode(', ', $out);
    }

    private function normalizeReplySubject(?string $subject): string
    {
        $s = trim((string) $subject);
        if ($s === '') {
            return 'Re:';
        }
        if (preg_match('/^re:\s*/i', $s)) {
            return $s;
        }

        return 'Re: '.$s;
    }

    private function deleteAttachmentFile(EmailAttachment $attachment): void
    {
        try {
            Storage::disk($attachment->disk)->delete($attachment->file_path);
        } catch (\Throwable) {
            // best-effort: оставляем orphan-файл, БД будет источником истины
        }
    }
}
