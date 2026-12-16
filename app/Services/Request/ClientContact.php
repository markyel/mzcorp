<?php

namespace App\Services\Request;

use App\Enums\MailDirection;
use App\Models\ClientNotificationSent;
use App\Models\EmailMessage;
use App\Models\MessengerMessage;
use App\Models\Request;
use Illuminate\Support\Carbon;

/**
 * Что МЫ (менеджер, не автоматика) писали клиенту по заявке: письмо из ящика менеджера или сообщение менеджера в боте.
 * Автоответ «заявка принята», напоминания и прочие уведомления (ClientNotificationSent) — не в счёт.
 *
 * Разбор потерь 16.12.2026: заявки закрывали «клиент не ответил на уточнение», хотя вопроса клиенту не было
 * (MZ2026-04543, 04546 — только автоответ; MZ2026-04423 — «Пока нет.» на напоминание клиента).
 */
final class ClientContact
{
    /** Последнее наше письмо / сообщение клиенту (до $until). @return array{at: Carbon, text: string}|null */
    public static function last(Request $request, ?Carbon $until = null): ?array
    {
        $auto = ClientNotificationSent::query()->where('request_id', $request->id)->whereNotNull('outgoing_email_message_id')
            ->pluck('outgoing_email_message_id')->all();
        $mail = EmailMessage::withHistory()->withoutRawSource()
            ->where('related_request_id', $request->id)
            ->where('direction', MailDirection::Outbound->value)
            ->where('is_draft', false)
            ->whereNull('supplier_inquiry_id')
            ->when($auto !== [], fn ($q) => $q->whereNotIn('id', $auto))
            ->when($until, fn ($q) => $q->where('sent_at', '<=', $until))
            ->orderByDesc('sent_at')->orderByDesc('id')
            ->get(['id', 'sent_at', 'body_plain', 'body_html', 'to_recipients', 'mailbox_id'])
            // Письмо поставщику из треда заявки — не клиенту.
            ->first(fn (EmailMessage $m) => self::toClient($request, $m));
        $bot = MessengerMessage::query()->where('request_id', $request->id)->whereIn('kind', ['manager', 'live'])
            ->when($until, fn ($q) => $q->where('created_at', '<=', $until))
            // Служебные «на связи» / «разговор завершён» живого чата — не вопрос клиенту.
            ->where(fn ($q) => $q->whereNull('meta->event'))
            ->latest('created_at')->first();

        $candidates = array_filter([
            $mail ? ['at' => Carbon::parse($mail->sent_at), 'text' => self::ownText($mail)] : null,
            $bot ? ['at' => Carbon::parse($bot->created_at), 'text' => trim(strip_tags((string) $bot->text))] : null,
        ]);
        usort($candidates, fn ($a, $b) => $b['at'] <=> $a['at']);

        return $candidates[0] ?? null;
    }

    /** Писали ли мы клиенту хоть что-то по этой заявке. */
    public static function asked(Request $request): bool
    {
        return self::last($request) !== null;
    }

    private static function toClient(Request $request, EmailMessage $m): bool
    {
        $to = array_values(array_filter(array_map(fn ($r) => mb_strtolower(trim((string) (is_array($r) ? ($r['email'] ?? '') : $r))), (array) ($m->to_recipients ?? []))));
        $client = mb_strtolower(trim((string) $request->client_email));

        // Адресаты не разобраны — считаем письмом клиенту (ответ в треде заявки).
        return $to === [] || $client === '' || in_array($client, $to, true)
            || ($client !== '' && array_filter($to, fn ($e) => str_ends_with($e, strstr($client, '@') ?: '@@')) !== []);
    }

    /** Наш текст письма без цитаты и подписи. */
    private static function ownText(EmailMessage $m): string
    {
        $text = app(\App\Services\Mail\EmailTextCleanerService::class)->clientOwnText($m);
        $text = preg_split('/\n\s*--\s*\n|\n\s*с уважением|\nидентификатор участника эдо/iu', "\n".$text)[0] ?? $text;

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
