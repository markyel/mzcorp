<?php

namespace App\Services\Mail;

use App\Models\EmailMessage;

/**
 * Настоящий адрес клиента за отправителем «не отвечайте на это письмо».
 *
 * CRM клиента (Битрикс24 и т.п.) шлёт его письмо с технического адреса
 * no-reply@…, а адрес для ответа кладёт в заголовок Reply-To. Почтовые
 * программы отвечают на Reply-To; MyLift брал From — заявка заводилась на
 * no-reply, и ответ менеджера ушёл бы в никуда (кейс MZ2026-06560, 22.12.2026).
 *
 * Подмена только когда From — no-reply (config services.mail.no_reply_local_parts),
 * а Reply-To — внешний адрес, не наш и сам не no-reply. Остальные письма с
 * Reply-To (рассылки, поставщики, ответы на наш адрес) не трогаем.
 */
class NoReplySenderResolver
{
    /**
     * @return array{email: string, name: ?string}|null null — подменять нечего
     */
    public function realSender(EmailMessage $message): ?array
    {
        $from = mb_strtolower(trim((string) $message->from_email));
        if (! $this->isNoReply($from) || $this->isInternal($from)) {
            return null;
        }

        foreach ($this->replyToAddresses($message) as $candidate) {
            $email = mb_strtolower(trim((string) ($candidate['mail'] ?? '')));
            if ($email === '' || $email === $from || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if ($this->isNoReply($email) || $this->isInternal($email)) {
                continue;
            }
            $name = trim((string) ($candidate['personal'] ?? ''), " \t\"'");

            return [
                'email' => $email,
                'name' => $name !== '' ? mb_substr($name, 0, 255) : ($message->from_name ?: null),
            ];
        }

        return null;
    }

    /** Адрес клиента письма: Reply-To за no-reply, иначе From. */
    public function clientEmail(EmailMessage $message): string
    {
        return $this->realSender($message)['email'] ?? mb_strtolower(trim((string) $message->from_email));
    }

    public function isNoReply(string $email): bool
    {
        $at = mb_strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $local = mb_strtolower(mb_substr($email, 0, $at));

        return in_array($local, (array) config('services.mail.no_reply_local_parts', []), true);
    }

    /**
     * Reply-To из сохранённых заголовков: один адрес — массив полей
     * (mail, personal…), несколько — список таких массивов.
     *
     * @return list<array<string, mixed>>
     */
    private function replyToAddresses(EmailMessage $message): array
    {
        $headers = is_array($message->headers) ? $message->headers : [];
        $raw = $headers['reply_to'] ?? null;
        if (! is_array($raw)) {
            return [];
        }
        if (isset($raw['mail'])) {
            return [$raw];
        }

        return array_values(array_filter($raw, 'is_array'));
    }

    private function isInternal(string $email): bool
    {
        foreach ((array) config('services.mail.internal_domains', []) as $d) {
            $d = mb_strtolower(trim((string) $d));
            if ($d !== '' && str_ends_with($email, '@'.$d)) {
                return true;
            }
        }

        return false;
    }
}
