<?php

namespace App\Services\Marketing;

use App\Jobs\Marketing\SendPressReleaseLetterJob;
use App\Models\EmailMessage;
use App\Models\Mailbox;
use App\Models\PressOutlet;
use App\Models\PressRelease;
use App\Models\PressReleaseSend;
use App\Models\User;
use App\Services\Mail\EmailDraftService;
use App\Services\Mail\OutgoingMailMimeBuilder;
use App\Services\Mail\OutgoingMailSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Рассылка пресс-релиза по редакциям.
 *
 * Каждой редакции — своё письмо из обычного ящика через тот же путь, что и
 * письма менеджеров (черновик → OutgoingMailSender): подпись автора, копия в
 * «Отправленных», автоповтор при сбое SMTP. Письма уходят по одному, а не одной
 * пачкой в скрытой копии — у каждого свой Message-ID, по которому ответ редакции
 * находит релиз (PressReplyHandler).
 *
 * С 04.12.2026 — по расписанию PressSendSchedule: не больше daily_limit писем в рабочий день, ровно по окну.
 * 03.12 78 писем за час с нового ящика — с 22-го Яндекс отклонял их как спам. Отказ «как спам» переносит
 * оставшиеся письма дня на следующий рабочий.
 */
class PressMailingService
{
    public function __construct(
        private readonly EmailDraftService $drafts,
        private readonly OutgoingMailSender $sender,
        private readonly PressSendSchedule $schedule,
    ) {
    }

    /** Ящики, с которых можно рассылать. @return Collection<int, Mailbox> */
    public function senderMailboxes(): Collection
    {
        return Mailbox::query()->where('is_active', true)->orderBy('email')->get()
            ->filter(fn (Mailbox $m) => $m->canSendOutbound())
            ->values();
    }

    public function defaultMailbox(): ?Mailbox
    {
        $email = mb_strtolower((string) config('services.marketing.press.mailbox_email'));

        return $this->senderMailboxes()->first(fn (Mailbox $m) => mb_strtolower((string) $m->email) === $email)
            ?? $this->senderMailboxes()->first();
    }

    /**
     * Адресаты рассылки: активные площадки с адресом по приоритетам и категориям.
     *
     * @param  list<string>  $priorities
     * @param  list<string>  $categories  пусто — все категории
     * @return Collection<int, PressOutlet>
     */
    public function audience(array $priorities, array $categories = []): Collection
    {
        return PressOutlet::query()->active()
            ->whereIn('priority', $priorities)
            ->when($categories !== [], fn ($q) => $q->whereIn('category', $categories))
            ->orderBy('priority')->orderBy('category')->orderBy('name')
            ->get()
            ->filter(fn (PressOutlet $o) => $o->primaryEmail() !== null)
            ->values();
    }

    /**
     * Поставить рассылку в очередь. Редакции, которым этот релиз уже ушёл,
     * пропускаются — повторный запуск дошлёт только новым.
     *
     * @param  Collection<int, PressOutlet>  $outlets
     * @return array{ok: bool, message: string, queued: int}
     */
    public function queue(PressRelease $release, Collection $outlets, Mailbox $mailbox, User $author): array
    {
        if (! $release->isSendable()) {
            return ['ok' => false, 'message' => 'У релиза нет темы письма или текста.', 'queued' => 0];
        }
        if (! $mailbox->canSendOutbound()) {
            return ['ok' => false, 'message' => 'С ящика '.$mailbox->email.' сейчас нельзя отправить письмо.', 'queued' => 0];
        }

        $already = $release->sends()->pluck('press_outlet_id')->all();
        $fresh = $outlets->filter(fn (PressOutlet $o) => $o->primaryEmail() !== null && ! in_array($o->id, $already, true))->values();
        $slots = $this->schedule->slots($fresh->count());
        $queued = 0;

        foreach ($fresh as $i => $outlet) {
            $send = PressReleaseSend::create([
                'press_release_id' => $release->id,
                'press_outlet_id' => $outlet->id,
                'email' => $outlet->primaryEmail(),
                'status' => 'queued',
                'scheduled_for' => $slots[$i] ?? now(),
            ]);
            SendPressReleaseLetterJob::dispatch($send->id, $mailbox->id, $author->id)->delay($send->scheduled_for);
            $queued++;
        }

        if ($queued === 0) {
            return ['ok' => false, 'message' => 'Новых адресатов нет: всем выбранным редакциям релиз уже ушёл.', 'queued' => 0];
        }

        $release->forceFill([
            'status' => 'sent',
            'sent_at' => $release->sent_at ?? now(),
            'mailbox_id' => $mailbox->id,
        ])->save();

        return [
            'ok' => true,
            'message' => 'В очереди писем: '.$queued.'. '.self::scheduleNote($slots),
            'queued' => $queued,
        ];
    }

    /** Отправить одно письмо рассылки (из очереди). */
    public function sendOne(PressReleaseSend $send, Mailbox $mailbox, User $author): void
    {
        $send->loadMissing(['release', 'outlet']);
        $release = $send->release;
        if ($release === null || $send->status !== 'queued') {
            return;
        }

        $draft = $this->drafts->createComposeFree($mailbox, $author);
        $this->drafts->update($draft, [
            'subject' => (string) $release->subject,
            'to_recipients' => [['email' => $send->email, 'name' => (string) $send->outlet?->name]],
            'body_plain' => $this->letter($release),
            'body_html' => $this->letterHtml($release),
        ]);
        // Рекламный блок под подписью — для писем клиентам, не редакциям:
        // «без блока» фиксируется заранее, как это делает сам MarketingBlockService.
        $draft->forceFill(['detected_artifacts' => $this->artifacts($release)])->save();

        try {
            $res = $this->sender->sendDraft($draft->id, queueOnTransientFailure: true);
        } catch (\Throwable $e) {
            $res = ['success' => false, 'error' => 'exception', 'error_message' => $e->getMessage()];
        }

        if ($res['success'] || ($res['queued'] ?? false)) {
            // Встало в очередь повторов SMTP — письмо уйдёт само, ответ найдёт
            // релиз по email_message_id: Message-ID допишется при отправке.
            $fresh = EmailMessage::find($draft->id);
            $send->forceFill([
                'status' => 'sent',
                'email_message_id' => $draft->id,
                'message_id' => $res['success'] ? $fresh?->message_id : null,
                'sent_at' => $res['success'] ? now() : null,
                'error' => $res['success'] ? null : 'SMTP недоступен, письмо в очереди повторов.',
            ])->save();

            return;
        }

        Log::warning('PressMailingService: письмо не ушло', [
            'press_release_send_id' => $send->id,
            'email' => $send->email,
            'error' => $res['error'] ?? null,
            'message' => $res['error_message'] ?? null,
        ]);
        $error = (string) ($res['error_message'] ?? $res['error'] ?? 'ошибка отправки');
        $send->forceFill([
            'status' => 'failed',
            'error' => mb_substr($error, 0, 1000),
        ])->save();
        // Яндекс счёл рассылку спамом — на сегодня хватит: остальные письма дня — на следующий рабочий.
        if (self::isSpamRejection($error)) {
            $moved = $this->schedule->postponeToday();
            Log::warning('PressMailingService: Яндекс отклонил письмо как спам, остальные письма дня перенесены', ['press_release_send_id' => $send->id, 'moved' => $moved]);
        }

        // Неотправленный черновик не должен висеть в «Почте» автора.
        try {
            $draft = EmailMessage::find($draft->id);
            if ($draft?->is_draft) {
                $this->drafts->delete($draft);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Пробное письмо на свой адрес — посмотреть, как релиз выглядит у
     * редакции (подпись, абзацы). В рассылку не записывается.
     *
     * @return array{ok: bool, message: string}
     */
    public function sendTest(PressRelease $release, Mailbox $mailbox, User $author, string $email): array
    {
        if (! $release->isSendable()) {
            return ['ok' => false, 'message' => 'У релиза нет темы письма или текста.'];
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'message' => 'Неверный адрес для пробы.'];
        }

        $draft = $this->drafts->createComposeFree($mailbox, $author);
        $this->drafts->update($draft, [
            'subject' => '[проба] '.$release->subject,
            'to_recipients' => [['email' => $email, 'name' => '']],
            'body_plain' => $this->letter($release),
            'body_html' => $this->letterHtml($release),
        ]);
        $draft->forceFill(['detected_artifacts' => $this->artifacts($release)])->save();

        $res = $this->sender->sendDraft($draft->id);
        if ($res['success']) {
            return ['ok' => true, 'message' => 'Пробное письмо ушло на '.$email.'.'];
        }

        $draft = EmailMessage::find($draft->id);
        if ($draft?->is_draft) {
            $this->drafts->delete($draft);
        }

        return ['ok' => false, 'message' => 'Не ушло: '.($res['error_message'] ?? $res['error'] ?? 'ошибка отправки')];
    }

    /** Повторить неушедшие письма релиза — по расписанию, не больше daily_limit в рабочий день. */
    public function retryFailed(PressRelease $release, Mailbox $mailbox, User $author): int
    {
        $failed = $release->sends()->where('status', 'failed')->orderBy('id')->get();
        $slots = $this->schedule->slots($failed->count());
        foreach ($failed->values() as $i => $send) {
            $send->forceFill(['status' => 'queued', 'error' => null, 'scheduled_for' => $slots[$i] ?? now()])->save();
            SendPressReleaseLetterJob::dispatch($send->id, $mailbox->id, $author->id)->delay($send->scheduled_for);
        }

        return $failed->count();
    }

    /** «Яндекс отклонил как спам»: 554 5.7.1 … suspicion of SPAM. */
    public static function isSpamRejection(string $error): bool
    {
        return preg_match('/suspicion of spam|5\.7\.1.*spam/iu', $error) === 1;
    }

    /**
     * Когда уйдут письма: «сегодня до 16:25» / «с 05.12 по 10.12, по 12 в рабочий день».
     *
     * @param  list<\Illuminate\Support\Carbon>  $slots
     */
    public static function scheduleNote(array $slots): string
    {
        if ($slots === []) {
            return '';
        }
        $first = $slots[0];
        $last = end($slots);
        $limit = (int) config('services.marketing.press.daily_limit', 12);

        return $first->isSameDay($last)
            ? 'Уходят по одному, '.($first->isToday() ? 'сегодня' : $first->format('d.m')).' с '.$first->format('H:i').' до '.$last->format('H:i').'.'
            : 'Уходят по '.$limit.' в рабочий день, с '.$first->format('d.m H:i').' по '.$last->format('d.m H:i').'.';
    }

    /** Текст письма: сопроводительный абзац и релиз под ним. */
    public function letter(PressRelease $release): string
    {
        $cover = trim((string) $release->cover_note);

        return ($cover !== '' ? $cover."\n\n" : '').trim((string) $release->body);
    }

    /**
     * HTML письма: сопроводительный абзац обычным текстом и свёрстанный релиз
     * (press_releases.body_html) под ним. Пусто, если вёрстки нет, — тогда
     * письмо собирается из текста, как раньше.
     */
    public function letterHtml(PressRelease $release): string
    {
        $html = trim((string) $release->body_html);
        if ($html === '') {
            return '';
        }

        $cover = trim((string) $release->cover_note);
        $paragraphs = $cover === '' ? [] : (preg_split('/\n\s*\n/u', $cover) ?: []);
        $coverHtml = implode('', array_map(
            fn (string $p) => '<p style="margin:0 0 14px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#17181b;">'
                .nl2br(e(trim($p))).'</p>',
            $paragraphs,
        ));

        return ($coverHtml !== '' ? '<div style="margin:0 0 24px;">'.$coverHtml.'</div>' : '').$html;
    }

    /**
     * Метки драфта: без рекламного блока (письма клиентам, не редакциям) и,
     * если релиз свёрстан, вёрстка уходит как есть.
     *
     * @return array<string, mixed>
     */
    private function artifacts(PressRelease $release): array
    {
        $artifacts = [MarketingBlockService::ARTIFACT_BLOCK_ID => null];
        if (trim((string) $release->body_html) !== '') {
            $artifacts[OutgoingMailMimeBuilder::ARTIFACT_HTML_VERBATIM] = true;
        }

        return $artifacts;
    }

    /**
     * Письмо — ответ на нашу рассылку? Матч по In-Reply-To / References с
     * Message-ID отправленного письма.
     */
    public function matchReply(EmailMessage $message): ?PressReleaseSend
    {
        $ids = array_values(array_filter(array_unique(array_merge(
            [(string) $message->in_reply_to],
            array_map('strval', (array) ($message->references_header ?? [])),
        ))));
        if ($ids === []) {
            return null;
        }

        return PressReleaseSend::query()
            ->whereIn('email_message_id', EmailMessage::query()->select('id')->whereIn('message_id', $ids))
            ->latest('id')
            ->first();
    }

    public function attachReply(PressReleaseSend $send, EmailMessage $message): void
    {
        $send->forceFill([
            'status' => 'replied',
            'replied_at' => $send->replied_at ?? ($message->sent_at ?? now()),
            'reply_email_message_id' => $send->reply_email_message_id ?? $message->id,
        ])->save();
    }
}
