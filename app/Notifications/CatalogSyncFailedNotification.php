<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Админам: каталог из 1С не обновляется дольше services.catalog_sync.alert_stale_hours —
 * catalog:sync-from-url раз за разом падает (18–23.12.2026 источник пять дней отвечал HTTP 500,
 * новые позиции из 1С не приходили, и никто не знал).
 *
 * Channels: database (колокольчик) + mail, если задан SUPPORT_DEVELOPER_EMAIL.
 */
class CatalogSyncFailedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $error,
        public readonly int $failedRuns,
        public readonly string $failingSince,
        public readonly ?string $lastImportAt,
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];
        if (config('support.developer_email')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'catalog_sync_failed',
            'error' => mb_substr($this->error, 0, 200),
            'failed_runs' => $this->failedRuns,
            'failing_since' => $this->failingSince,
            'last_import_at' => $this->lastImportAt,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lastImport = $this->lastImportAt
            ? Carbon::parse($this->lastImportAt)->timezone('Europe/Moscow')->format('d.m.Y H:i')
            : 'нет данных';

        return (new MailMessage())
            ->subject('MyLift · каталог из 1С не обновляется с ' . $lastImport)
            ->greeting('Каталог из 1С не обновляется.')
            ->line('Последняя загрузка каталога: **' . $lastImport . '**. Неудачных попыток подряд: ' . $this->failedRuns . '.')
            ->line('Ошибка: ' . mb_substr($this->error, 0, 300))
            ->line('Новые позиции, цены и остатки из 1С в MyLift не попадают. Проверьте выгрузку каталога на стороне 1С / mylift.ru — после починки MyLift подтянет каталог сам при ближайшем запуске.')
            ->salutation('— MyLift CRM');
    }
}
