<?php

namespace App\Providers;

use App\Models\RequestItem;
use App\Models\User;
use App\Observers\RequestItemObserver;
use App\Observers\UserObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Один экземпляр на запрос / задачу: память найденных поставщиков не переживает задачу в воркере очереди.
        $this->app->scoped(\App\Services\Supplier\SupplierKeys::class);
        // Настройки — один раз за запрос / задачу (кэш в базе: каждое чтение было запросом); set() сбрасывает.
        $this->app->scoped(\App\Services\Settings\SettingsService::class);
        // Перевод примечания к запросу поставщикам — один на рассылку (запрос / job), не на каждого поставщика.
        $this->app->scoped(\App\Services\Supplier\SupplierNoteTranslator::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Любое изменение позиции (created / updated / deleted) поднимает
        // requests.last_activity_at — Pool сортирует «свежие сверху».
        RequestItem::observe(RequestItemObserver::class);

        // При архивировании пользователя автоматически деактивируем его
        // personal-mailbox'ы — иначе sync продолжает тянуть туда письма,
        // а backfill-cron APPEND'ит копии в orphan-ящик. См. UserObserver.
        User::observe(UserObserver::class);

        // Переход статуса заявки из бота — уведомление клиенту в мессенджер.
        \App\Models\RequestStateChange::observe(\App\Observers\RequestStateChangeObserver::class);

        // Сигналы заявки для теневого разбора: события в системе, которых нет в переписке (RequestSignalRecorder).
        foreach ([\App\Models\RequestStateChange::class, RequestItem::class, \App\Models\QuotePartsRfq::class, \App\Models\QuotePartsOffer::class, \App\Models\CatalogItemSupplierChoice::class] as $model) {
            $model::observe(\App\Observers\RequestSignalObserver::class);
        }

        // Картина заявки: события, которые не поднимают last_activity_at (оплата из 1С, разбор КП, цены поставщиков).
        foreach ([\App\Models\Invoice::class, \App\Models\OutboundQuote::class, \App\Models\QuotePartsOffer::class, \App\Models\SupplierOffer::class] as $model) {
            $model::observe(\App\Observers\RequestPictureObserver::class);
        }

        // Временный сбой Яндекса пишется WARNING (bootstrap/app.php), пока задача повторяется;
        // не прошла и после всех повторов — это уже ERROR.
        \Illuminate\Support\Facades\Event::listen(function (\Illuminate\Queue\Events\JobFailed $event) {
            $cause = \App\Exceptions\Mail\TransientImapException::yandexOutage($event->exception);
            if ($cause !== null) {
                \Illuminate\Support\Facades\Log::error('IMAP: job failed after all retries on a transient Yandex failure', [
                    'job' => $event->job->resolveName(),
                    'cause' => $cause,
                ]);
            }
        });
    }
}
