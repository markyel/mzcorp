<?php

namespace App\Services\Mail;

use App\Models\Mailbox;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Служебные письма сотрудникам (поддержка «связь с создателем» и т.п.).
 *
 * На проде MAIL_MAILER=log — стандартный Laravel Mail никуда не отправляет.
 * Реальная отправка в системе живёт через SMTP конкретных ящиков
 * (OutgoingMailSender, XOAUTH2) — переиспользуем её: рендерим Mailable и шлём
 * с ОБЩЕГО ящика (services.mail_outbound.shared_email), без создания
 * EmailMessage-записей (это внутренняя почта, не переписка с клиентом).
 *
 * Fail-soft: нет ящика/сбой SMTP → фолбэк в стандартный Mail (уйдёт в лог)
 * + warning; вызывающий код не падает.
 */
class SystemNotificationMailer
{
    public function __construct(private readonly OutgoingMailSender $sender)
    {
    }

    /**
     * @param  string|null  $fromName  имя отправителя; клиентам — «MyZip», а не внутреннее «MyLift CRM»
     * @param  string|null  $messageId  свой Message-ID (без <>) — чтобы сопоставить письмо
     *                                  с его локальной копией в почте mzCorp
     */
    public function sendMailable(string $to, Mailable $mailable, ?string $fromName = null, ?string $messageId = null): bool
    {
        $to = trim($to);
        if ($to === '') {
            return false;
        }
        // Автоматические служебные письма можно выключить целиком (services.mail_outbound.system_notifications);
        // письма, которые отправляет человек (объявление, обращение в поддержку, код по запросу клиента), — уходят.
        if (! config('services.mail_outbound.system_notifications', true)
            && ! in_array($mailable::class, (array) config('services.mail_outbound.system_notifications_by_person', []), true)) {
            Log::info('SystemNotificationMailer: automatic notification switched off', ['to' => $to, 'mail' => class_basename($mailable)]);

            return false;
        }

        $mailbox = $this->sharedMailbox();
        if ($mailbox === null) {
            Log::warning('SystemNotificationMailer: shared mailbox unavailable — falling back to default mailer', ['to' => $to]);
            Mail::to($to)->send($mailable);

            return false;
        }

        try {
            $subject = (string) ($mailable->envelope()->subject ?? 'MyLift CRM');
            $html = $mailable->render();

            $email = (new Email())
                ->from(new Address($mailbox->email, $fromName ?? 'MyLift CRM'))
                ->to($to)
                ->subject($subject)
                ->html($html);
            // Маркер для пайплайна: копия из «Отправленных» и входящие копии
            // в личных ящиках НЕ должны линковаться к заявкам / плодить
            // заявки / попадать в mail-review (гард в MailRouter::route).
            $email->getHeaders()->addTextHeader('X-MyLift-System-Notification', '1');
            if ($messageId !== null) {
                $email->getHeaders()->addIdHeader('Message-ID', $messageId);
            }

            // sendAdHoc: свежий OAuth-токен + резервный канал при сбое Яндекса.
            $this->sender->sendAdHoc($mailbox, $email);

            return true;
        } catch (\Throwable $e) {
            Log::error('SystemNotificationMailer: send failed', [
                'to' => $to,
                'mailable' => get_class($mailable),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /** Настроенный общий ящик, а если он отключён (на проде mail@) — первый живой общий, кроме маркетинга (info@). */
    private function sharedMailbox(): ?Mailbox
    {
        return Mailbox::systemSender();
    }
}
