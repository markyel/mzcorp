<?php

namespace App\Services\Mail;

use App\Enums\MailDirection;
use App\Models\EmailMessage;
use App\Models\Request;
use Illuminate\Support\Carbon;

/**
 * Повтор письма клиента: то же письмо от того же отправителя, по которому уже
 * заведена открытая заявка.
 *
 * Клиенты нажимают «Отправить» дважды (Битрикс24 — два письма за 20 секунд с
 * разными Message-ID, MZ2026-06560/06562) или повторяют запрос через несколько
 * часов, не дождавшись ответа. Для почты это разные письма, и каждое заводило
 * свою заявку: с 09.11 по 22.12.2026 таких пар 18.
 *
 * Повтор — когда совпадает всё: адрес клиента (за no-reply — Reply-To), текст
 * письма без учёта пробелов и регистра, набор вложений (имя и размер). Только
 * чтение, без записи — решение применяет DuplicateLetterHandler.
 */
class DuplicateLetterDetector
{
    /** Короче — не текст запроса («см. вложение»), совпадение ничего не значит без вложений. */
    private const MIN_TEXT_CHARS = 20;

    /**
     * Письмо без текста, только файл, — повтор лишь при двойной отправке. Через сутки тот же «Заказ.doc» того же
     * размера оказался новой оплаченной сделкой (MZ2026-01404 и 01593).
     */
    private const FILES_ONLY_MINUTES = 30;

    /** Сколько прежних писем клиента за окно смотреть. */
    private const MAX_CANDIDATES = 50;

    public function __construct(private readonly NoReplySenderResolver $noReply) {}

    /**
     * Прежнее письмо клиента с той же начинкой, чья заявка ещё открыта.
     *
     * @return array{message: EmailMessage, request: Request}|null
     */
    public function original(EmailMessage $message): ?array
    {
        $hours = (int) config('services.mail.duplicate_letter_window_hours', 0);
        $from = mb_strtolower(trim((string) $message->from_email));
        if ($hours <= 0 || $from === '' || $message->direction !== MailDirection::Inbound) {
            return null;
        }

        $text = $this->textKey($message);
        $files = $this->attachmentKey($message);
        $filesOnly = mb_strlen($text) < self::MIN_TEXT_CHARS;
        if ($filesOnly && $files === []) {
            return null;
        }

        $client = $this->noReply->clientEmail($message);
        $at = Carbon::parse($message->sent_at ?? $message->created_at ?? now());

        $candidates = EmailMessage::query()
            ->where('direction', MailDirection::Inbound->value)
            ->whereRaw('lower(from_email) = ?', [$from])
            ->where('id', '<', $message->id)
            ->whereNotNull('related_request_id')
            ->where('is_draft', false)
            ->whereBetween('sent_at', [$filesOnly ? $at->copy()->subMinutes(self::FILES_ONLY_MINUTES) : $at->copy()->subHours($hours), $at])
            ->when($message->message_id, fn ($q) => $q->where('message_id', '!=', $message->message_id))
            ->with(['attachments', 'relatedRequest'])
            ->orderByDesc('id')
            ->limit(self::MAX_CANDIDATES)
            ->get();

        foreach ($candidates as $earlier) {
            $request = $earlier->relatedRequest;
            if ($request === null || $request->status->isTerminal()) {
                continue;
            }
            if ($this->noReply->clientEmail($earlier) !== $client) {
                continue;
            }
            if ($this->textKey($earlier) !== $text || $this->attachmentKey($earlier) !== $files) {
                continue;
            }
            if (! $this->sameOwner($message, $earlier, $request)) {
                continue;
            }

            return ['message' => $earlier, 'request' => $request];
        }

        return null;
    }

    /** Текст письма без различий в пробелах и регистре. */
    public function textKey(EmailMessage $message): string
    {
        $text = trim((string) $message->body_plain);
        if ($text === '' && (string) $message->body_html !== '') {
            $text = html_entity_decode(strip_tags((string) $message->body_html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * Вложения письма (без встроенных картинок подписи): имя и размер, по порядку.
     *
     * @return list<string>
     */
    public function attachmentKey(EmailMessage $message): array
    {
        $keys = $message->attachments
            ->reject(fn ($a) => (bool) $a->is_inline)
            ->map(fn ($a) => mb_strtolower((string) $a->filename).'|'.(int) $a->size_bytes)
            ->values()
            ->all();
        sort($keys);

        return $keys;
    }

    /**
     * Письмо в личном ящике менеджера остаётся в его пуле (Foundation §1.5):
     * к заявке другого менеджера повтор не цепляем. Общие ящики — без ограничений.
     */
    private function sameOwner(EmailMessage $message, EmailMessage $earlier, Request $request): bool
    {
        $ownerId = $message->mailbox?->owner_user_id;
        if ($ownerId === null) {
            return true;
        }
        if ((int) $request->assigned_user_id === (int) $ownerId) {
            return true;
        }

        return $request->assigned_user_id === null && (int) $earlier->mailbox_id === (int) $message->mailbox_id;
    }
}
