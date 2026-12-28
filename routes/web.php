<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\CatalogPhotoProxyController;
use App\Http\Controllers\DocsController;
use App\Http\Controllers\HeartbeatController;
use App\Http\Controllers\LiftwayFeedController;
use App\Http\Controllers\LoginArcadeController;
use App\Http\Controllers\Mail\AddressBookController;
use App\Http\Controllers\Mail\NewMailSignalController;
use App\Http\Controllers\OAuthYandexController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\CorrespondencePdfController;
use App\Http\Controllers\QuotationPdfController;
use App\Http\Controllers\SupportAttachmentController;
use App\Http\Controllers\Marketing\MarketingReportController;
use App\Http\Controllers\MarketingBlockImageController;
use App\Http\Controllers\UserAvatarController;
use App\Http\Controllers\YandexDirectFeedController;
use App\Models\ChangelogEntry;
use App\Models\ClientContact;
use App\Models\ClientNotificationTemplate;
use App\Models\MailRoutingRule;
use App\Models\Organization;
use App\Models\OrganizationLinkRequest;
use App\Models\Request;
use App\Models\Supplier;
use App\Models\SupplierInquiry;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route(auth()->check() ? 'dashboard' : 'login');
});

// Публичная мини-аркада «Лови заявки» на странице входа (герои — аватарки
// сотрудников). БЕЗ auth — логин для неавторизованных. См. LoginArcadeController
// и resources/views/auth/login.blade.php.
Route::get('/arcade/roster', [LoginArcadeController::class, 'roster'])->name('arcade.roster');
Route::get('/arcade/avatar/{user}/{variant}', [LoginArcadeController::class, 'avatar'])
    ->where('variant', 'neutral|won|lost')
    ->name('arcade.avatar');

// Публичный YML-фид «Цены и наличие» для площадки LazyLift/Liftway
// (MyLift как поставщик). БЕЗ auth — pull-интеграция опрашивает URL по
// расписанию. См. LiftwayFeedController / LiftwayFeedService.
Route::get('/feeds/liftway/prices.yml', [LiftwayFeedController::class, 'prices'])
    ->name('feeds.liftway.prices');
Route::get('/feeds/liftway/in-transit.yml', [LiftwayFeedController::class, 'inTransit'])
    ->name('feeds.liftway.in_transit');
// ТЕСТОВЫЙ фид полной карточки товара (100 позиций, config full_limit).
Route::get('/feeds/liftway/full.yml', [LiftwayFeedController::class, 'full'])
    ->name('feeds.liftway.full');

// Обзор недели: архив, статья и RSS для отраслевых порталов. БЕЗ auth —
// ленту забирают роботы порталов; черновик открывается только сотруднику.
Route::get('/news', [\App\Http\Controllers\NewsController::class, 'index'])->name('news.index');
Route::get('/news/rss.xml', [\App\Http\Controllers\NewsController::class, 'rss'])->name('news.rss');
Route::get('/news/{slug}', [\App\Http\Controllers\NewsController::class, 'show'])
    ->where('slug', '[0-9]+(-[a-z0-9-]*)?')
    ->name('news.show');

// Обложки постов медиаплана. БЕЗ auth — картинку забирают площадки и лента.
Route::get('/media/cover/{name}', [\App\Http\Controllers\MediaCoverController::class, 'show'])
    ->where('name', '[a-f0-9-]{36}\.jpg')
    ->name('media.cover');

// YML-фид товарной кампании Яндекс.Директа. БЕЗ auth (забирает робот Яндекса),
// секрет — в самом адресе: фид раскрывает розничные цены, которых на сайте
// анонимному посетителю не видно. Токен в YANDEX_DIRECT_FEED_TOKEN.
Route::get('/feeds/direct/{token}/products.yml', [YandexDirectFeedController::class, 'products'])
    ->where('token', '[A-Za-z0-9_-]{16,128}')
    ->name('feeds.direct.products');

// Опрос «Фото для календаря» — для сотрудников и вне MyLift: БЕЗ auth. Вход по личной одноразовой
// ссылке (дальше устройство помнит cookie), фото — только участникам и организаторам (проверка в контроллере).
Route::get('/calendar/{token}', [\App\Http\Controllers\CalendarPollController::class, 'enter'])
    ->where('token', '[A-Za-z0-9]{48}')->name('calendar-poll.enter');
Route::post('/calendar/{token}/resend', [\App\Http\Controllers\CalendarPollController::class, 'resend'])
    ->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:10,1')->name('calendar-poll.resend');
// Анкета вместо подписки на канал (28.12.2026): открывается на myzipcalendar.ru/anketa (deploy/nginx/myzipcalendar.conf).
// Без CSRF: входа нет, а у долго заполнявшего анкету истёкшая сессия стёрла бы ответы.
Route::get('/anketa', [\App\Http\Controllers\CalendarSurveyController::class, 'show'])->name('calendar-survey.show');
Route::post('/anketa', [\App\Http\Controllers\CalendarSurveyController::class, 'store'])->middleware('throttle:10,1')
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)->name('calendar-survey.store');
// Просмотры роликов по QR-кодам календаря: сообщает страница ролика (public/myzipcalendar/video-count.js); сессия не нужна.
Route::post('/video-view', \App\Http\Controllers\CalendarVideoViewController::class)->middleware('throttle:120,1')
    ->withoutMiddleware('web')->name('calendar-video.view');
Route::get('/calendar-poll/{poll}', [\App\Http\Controllers\CalendarPollController::class, 'show'])->name('calendar-poll.show');
Route::post('/calendar-poll/{poll}/link', [\App\Http\Controllers\CalendarPollController::class, 'requestLink'])
    ->middleware('throttle:10,1')->name('calendar-poll.request-link');
Route::get('/calendar-poll/{poll}/photo/{photo}/{size}', [\App\Http\Controllers\CalendarPollController::class, 'photo'])
    ->where('size', 'thumb|preview|original')->name('calendar-poll.photo');

Route::get('/dashboard', function () {
    // Менеджеру по рекламациям дашборд ни к чему (своих заявок нет) — сразу в заявки.
    $user = auth()->user();
    if ($user->hasRole('claims_manager')
        && ! $user->hasAnyRole(['manager', 'head_of_sales', 'secretary', 'director', 'admin', 'procurement'])) {
        return redirect()->route('requests.index');
    }

    return view('dashboard');
})->middleware('auth')->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Yandex 360 OAuth flow для подключения почтовых ящиков (XOAUTH2).
    Route::get('/oauth/yandex/authorize', [OAuthYandexController::class, 'authorize'])
        ->name('oauth.yandex.authorize');
    Route::get('/oauth/yandex/callback', [OAuthYandexController::class, 'callback'])
        ->name('oauth.yandex.callback');
    // Ящик внесистемных поставщиков QuoteParts (orders@): вход здесь, токены — в QuoteParts.
    Route::get('/oauth/yandex/quoteparts', [OAuthYandexController::class, 'authorizeQuoteParts'])
        ->name('oauth.yandex.quoteparts');

    // Heartbeat присутствия — фронтенд (layouts/app.blade.php) пингует, пока
    // вкладка видима. Доступен всем авторизованным (менеджеры тоже пишут).
    // Питает раздел «Использование системы» (admin/director).
    Route::post('/heartbeat', HeartbeatController::class)->name('heartbeat.ping');

    // Сигнал о новой почте — опрашивается из layouts/app.blade.php в любом
    // разделе. Без личного ящика отвечает enabled=false, поэтому без ролей.
    Route::get('/dashboard/mail-signal', NewMailSignalController::class)->name('mail.signal');

    // «Честный знак» — разбор PDF с кодами маркировки (DataMatrix, одна
    // страница = один код) и заполнение файла поставки (GTIN/КИЗ по MZ-ID).
    // Директорат, РОП, секретарь, снабжение, админ.
    Route::middleware('role:head_of_sales,director,secretary,procurement,admin')->group(function () {
        Route::get('/dashboard/honest-sign', function () {
            return view('honest-sign.index');
        })->name('honest-sign.index');
    });

    // «Синхронизация каталога» — выгрузка 1С с актуализированными ценами и остатками: разбор,
    // «было → стало», применение. Раздел виден всем; загружает и применяет секретарь (выгружает
    // из 1С) и руководство — ManualSync::MANAGE_ROLES.
    Route::get('/dashboard/catalog-sync', fn () => view('catalog-sync.index'))->name('catalog-sync.index');
    Route::post('/dashboard/catalog-sync', \App\Http\Controllers\Catalog\ManualSyncUploadController::class)
        ->middleware('role:'.implode(',', \App\Livewire\Catalog\ManualSync::MANAGE_ROLES))
        ->name('catalog-sync.upload');

    // «Использование системы» — статистика активности менеджеров
    // (время в системе, отправленные письма, сопоставления каталогу,
    // уточняющие вопросы). Только директорат и админ.
    Route::middleware('role:director,admin')->group(function () {
        Route::get('/dashboard/usage', function () {
            return view('usage-stats.index');
        })->name('usage-stats.index');
    });

    // «Качество почты» — дрейф решений почтового конвейера (детекторы, откаты
    // статусов, заявки-фантомы, маршрут писем). РОП, директорат, админ.
    Route::middleware('role:head_of_sales,director,admin')->group(function () {
        Route::get('/dashboard/mail-quality', function () {
            return view('mail-quality.index');
        })->name('mail-quality.index');
        // Опрос «Фото для календаря»: фото, участники, рассылка ссылок, итоги.
        Route::get('/dashboard/calendar-poll', fn () => view('calendar-poll.manage'))->name('calendar-poll.manage');
        Route::get('/dashboard/calendar-poll/{poll}/winners.zip', [\App\Http\Controllers\CalendarPollAdminController::class, 'winners'])
            ->name('calendar-poll.winners');
    });

    // «Календари»: выдача по коду, самовывоз, с заказами, без списка — менеджеры, секретарь, руководство; выгрузка
    // списка — MANAGE_ROLES (App\Models\CalendarGiftRecipient).
    Route::get('/dashboard/calendar-gift', fn () => view('calendar-gift.index'))
        ->middleware('role:'.implode(',', \App\Models\CalendarGiftRecipient::ISSUE_ROLES))->name('calendar-gift.index');
    Route::get('/dashboard/calendar-gift/poster', fn () => view('calendar-gift.poster'))
        ->middleware('role:'.implode(',', \App\Models\CalendarGiftRecipient::ISSUE_ROLES))->name('calendar-gift.poster');
    Route::get('/dashboard/calendar-gift/scan/{scan}', \App\Http\Controllers\CalendarSurveyScanController::class)->whereNumber('scan')
        ->middleware('role:'.implode(',', \App\Models\CalendarGiftRecipient::MANAGE_ROLES))->name('calendar-gift.scan');
    Route::get('/dashboard/calendar-gift/export.xlsx', \App\Http\Controllers\CalendarGiftExportController::class)
        ->middleware('role:'.implode(',', \App\Models\CalendarGiftRecipient::MANAGE_ROLES))->name('calendar-gift.export');

    // Заявки — пул менеджера и карточка. Все 4 роли;
    // фильтрация «своё/всё» — внутри Pool component. claims_manager — менеджер по
    // рекламациям: карточки только на чтение (Request::isViewableBy), вложения,
    // экспорт переписки; почта и адресная книга ниже закрыты своими списками ролей.
    Route::middleware('role:manager,head_of_sales,director,secretary,admin,procurement,claims_manager')->group(function () {
        Route::get('/dashboard/requests', function () {
            return view('requests.index');
        })->name('requests.index');

        // «Почта выбывших» (РОП/директор) / «Почта» (менеджер) — переписка
        // недоступных менеджеров, НЕ привязанная к заявкам. Назначение
        // ответственного — только привилегированным; разграничение и доступ
        // (manager + privileged) проверяются внутри Livewire-компонента.
        Route::get('/dashboard/mail/absent', function () {
            return view('mail.absent');
        })->name('mail.absent');

        // Раздел «Почта» — почтовый клиент менеджера (личный + общие +
        // делегированные ящики, папки, чтение; ответ/пересылка — Фаза 2).
        // Отдельный инструмент, НЕ /dashboard/mail (та — org-wide витрина для
        // секретаря). Доступ: manager + РОП + admin + director.
        Route::get('/dashboard/mail/inbox', function () {
            return view('mail.inbox');
        })->middleware('role:manager,head_of_sales,admin,director')->name('mail.inbox');

        // Адресная книга почты — подсказки адресатов и личные контакты для обоих
        // композеров (почта и карточка заявки). Роли — как у почтового клиента.
        Route::middleware('role:manager,head_of_sales,admin,director')
            ->prefix('/dashboard/address-book')->name('address-book.')
            ->controller(AddressBookController::class)->group(function () {
                Route::get('/suggest', 'suggest')->name('suggest');
                Route::get('/', 'browse')->name('browse');
                Route::post('/contacts', 'store')->name('store');
                Route::delete('/contacts/{contact}', 'destroy')->whereNumber('contact')->name('destroy');
            });

        // ВАЖНО: статичные роуты должны быть ОБЪЯВЛЕНЫ ДО `{request}`-биндинга,
        // иначе Laravel матчит `auto-closed` как ID модели → invalid integer
        // → 500. Доступ внутри страницы дополнительно фильтруется в Livewire
        // через canSeeAll/role-check.
        Route::get('/dashboard/requests/auto-closed', function () {
            abort_unless(
                auth()->user()?->hasAnyRole(['head_of_sales', 'director', 'admin', 'secretary']),
                403,
            );

            return view('admin.auto-closed.index');
        })->name('requests.auto-closed');

        Route::get('/dashboard/requests/{request}', function (Request $request) {
            return view('requests.show', ['request' => $request]);
        })->name('requests.show');

        // Экспорт переписки заявки в PDF (или ZIP с файлами-вложениями).
        // Permission проверяется в контроллере (owner/acting/privileged).
        Route::get('/dashboard/requests/{request}/correspondence/export',
            [CorrespondencePdfController::class, 'export'])
            ->name('requests.correspondence.export');

        // Похожие карточки каталога к позициям без карточки — строки вкладки «Позиции» дочитывают их после открытия.
        Route::get('/dashboard/requests/{request}/similar-cards', \App\Http\Controllers\RequestSimilarCardsController::class)
            ->name('requests.similar-cards');
        // Тело письма переписки — документ для iframe карточки заявки (partials/email-body).
        Route::get('/dashboard/requests/{request}/letters/{letter}/body', [\App\Http\Controllers\RequestLetterController::class, 'show'])
            ->whereNumber('letter')
            ->name('requests.letters.body');

        Route::get('/attachments/{attachment}', [AttachmentController::class, 'download'])
            ->name('attachments.download');
        // Фото и файлы переписки с клиентом в Telegram/MAX (окно переписки в заявке).
        Route::get('/messenger-files/{message}/{index}', [\App\Http\Controllers\MessengerFileController::class, 'show'])
            ->whereNumber('index')
            ->name('messenger.file');
        Route::get('/attachments/{attachment}/preview', [AttachmentController::class, 'preview'])
            ->name('attachments.preview');
        Route::get('/attachments/cid/{emailMessage}/{contentId}', [AttachmentController::class, 'inline'])
            ->where('contentId', '.*')
            ->name('attachments.inline');

        // Картинка в тело письма из редактора почтового клиента (inline-вложение
        // черновика; только автор черновика — проверка в контроллере).
        Route::post('/dashboard/mail/drafts/{draft}/inline-images', [\App\Http\Controllers\Mail\InlineImageController::class, 'store'])
            ->whereNumber('draft')
            ->name('mail.inline-images.store');

        // Аватарки пользователей (3 варианта: neutral/won/lost). Отдача с
        // приватного диска через контроллер. Доступно всем ролям на чтение.
        Route::get('/avatars/{user}/{variant}', [UserAvatarController::class, 'show'])
            ->where('user', '\d+')
            ->where('variant', 'neutral|won|lost')
            ->name('user.avatar');

        // Прокси фото каталога с дисковым кэшем (Phase B / 2026-05-21).
        // Внешний photo_url (mylift.ru) делает 302 → CDN, что даёт
        // ~500-800мс на фото × 20 thumb = 10+ секунд waterfall. Прокси
        // кэширует на диск + ставит браузеру Cache-Control max-age=30days.
        Route::get('/img/catalog/{id}', [CatalogPhotoProxyController::class, 'show'])
            ->where('id', '\d+')
            ->name('catalog.photo');

        // КП (наши исходящие) — preview + download PDF. Permission проверяется
        // в контроллере (owner/acting/privileged).
        Route::get('/dashboard/quotations/{quotation}/preview',
            [QuotationPdfController::class, 'preview'])
            ->name('quotations.preview');
        Route::get('/dashboard/quotations/{quotation}/download',
            [QuotationPdfController::class, 'download'])
            ->name('quotations.download');

        // «Фото»: пачка фото → очистка фона (Clipping Magic) → архив; фото позиций — в каталог без водяного знака.
        // Всем сотрудникам (23.10.2026).
        Route::get('/dashboard/photos', fn () => view('photos.index'))->name('photos.index');
        Route::get('/dashboard/photos/{batch}/archive', [\App\Http\Controllers\PhotoController::class, 'archive'])->name('photos.archive');
        Route::get('/dashboard/photos/item/{item}', [\App\Http\Controllers\PhotoController::class, 'item'])->name('photos.item');
        Route::get('/img/catalog-clean/{id}', [\App\Http\Controllers\PhotoController::class, 'catalogClean'])
            ->where('id', '\d+')
            ->name('catalog.clean-photo');

        // Standalone-поиск по каталогу (без привязки к заявке) —
        // тот же hybrid pipeline (code + trgm + vector), что в
        // ItemCatalogLinkDialog «Похожие из каталога». Доступен всем
        // авторизованным ролям как справочник.
        Route::get('/dashboard/catalog/search', function () {
            return view('catalog.search');
        })->name('catalog.search');
        // Карточка товара под позицией заявки — кусок разметки, приходит по клику «📦 «название»».
        Route::get('/dashboard/catalog/{id}/card', \App\Http\Controllers\Catalog\CatalogItemCardController::class)
            ->whereNumber('id')
            ->name('catalog.item-card');

        // Раздел «Обновления» (changelog) — лента важных изменений системы.
        // Доступен на чтение ВСЕМ ролям без разделения. Публикация — ниже,
        // в privileged-группе (updates.manage/create/edit).
        Route::get('/dashboard/updates', function () {
            return view('updates.index');
        })->name('updates.index');
    });

    // Раздел «Почта» — read-only листинг писем всех ящиков (общих +
    // личных менеджеров). Для head_of_sales / secretary / director / admin.
    // Менеджеры в этот раздел не ходят — у них своя карточка заявки с тред-табом.
    Route::middleware('role:head_of_sales,secretary,director,admin')->group(function () {
        Route::get('/dashboard/mail', function () {
            return view('mail.index');
        })->name('mail.index');

        // Раздел «Аналитика» — метрики по менеджерам (динамика закрытых,
        // Успех/Потеря, время закрытия, детализация обработки заявок).
        Route::get('/dashboard/analytics', function () {
            return view('analytics.index');
        })->name('analytics.index');

        // Отчёт «Топ позиций» — самые продаваемые / отказные позиции каталога.
        Route::get('/dashboard/analytics/positions', function () {
            return view('analytics.positions');
        })->name('analytics.positions');

        // Ретроспектива изменения цен каталога (было → стало, тренд).
        Route::get('/dashboard/analytics/price-changes', function () {
            return view('analytics.price-changes');
        })->name('analytics.price-changes');

        // Потери без КП: ошибка системы или недоработка (LossReviewService, 16.12.2026).
        Route::get('/dashboard/analytics/losses', function () {
            return view('analytics.losses');
        })->name('analytics.losses');

        // «Разбор шагов» — вердикты кураторов по советам системы (роли проверяет компонент: РОП, директорат, админ).
        Route::get('/dashboard/analytics/picture-review', function () {
            return view('admin.picture-review.index');
        })->name('analytics.picture-review');

        // Foundation Фаза 2: auto-rejection — пересмотр писем, которые AI
        // классифицировал как irrelevant/reclamation/accounting/..., и
        // реоткрытие ошибочно отклонённых как Request. Секретарь отвечает за
        // контроль маршрутизации, поэтому имеет доступ наравне с РОП/директором.
        Route::get('/dashboard/mail-review', function () {
            return view('admin.mail-review.index');
        })->name('mail-review.index');

        // Триаж исходящих счетов, не нашедших заявку (Слой B). Авто-привязка
        // (mail:relink-deferred-outbound) разбирает только то, что линкуется по
        // заголовкам; остальное — сюда, привилегированный привязывает вручную.
        Route::get('/dashboard/invoices/unlinked', function () {
            return view('invoices.unlinked');
        })->name('invoices.unlinked');

        // Внешние оплаты из импорта 1С: оплаченные по банку счета, которых нет
        // в CRM. Привязка к заявке / игнор; автопривязка при появлении счёта.
        Route::get('/dashboard/invoices/external', function () {
            return view('invoices.external');
        })->name('invoices.external');
    });

    // Phase 4: раздел «Счета». Менеджер видит свои Invoice, привилегированные
    // (РОП / директор / секретарь / админ) — все. Permission-фильтр scope='mine'
    // принудительно установлен для менеджеров внутри Livewire-компонента.
    Route::middleware('role:manager,head_of_sales,secretary,director,admin,procurement')->group(function () {
        Route::get('/dashboard/invoices', function () {
            return view('invoices.index');
        })->name('invoices.index');

        // Авто-КП — холостой прогон автоматической выдачи: что автомат выдал бы
        // по заявке и чем это расходится с тем, что ушло клиенту. Ничего не
        // создаёт и не отправляет, поэтому открыт всем сотрудникам — раздел
        // лежал в admin-группе, и даже директор получал 403.
        Route::get('/dashboard/auto-quote', function () {
            return view('auto-quote.index');
        })->name('auto-quote.index');

        // Раздел «Клиенты» — реестр организаций + контактов (email). Доступен и
        // редактируется всеми ролями (реквизиты/скидки нужны в работе).
        Route::get('/dashboard/clients', function () {
            return view('clients.index');
        })->name('clients.index');

        Route::get('/dashboard/clients/contact/{contact}', function (ClientContact $contact) {
            return view('clients.contact', ['contact' => $contact]);
        })->name('clients.contact');

        Route::get('/dashboard/clients/org/{organization}', function (Organization $organization) {
            return view('clients.show', ['organization' => $organization]);
        })->name('clients.show');

        // Подтверждение сомнительной привязки контрагента к адресу заказчика —
        // ссылка из письма менеджеру (OrganizationLinkGuard).
        Route::get('/dashboard/clients/link/{linkRequest}', function (OrganizationLinkRequest $linkRequest) {
            return view('clients.link-request', ['linkRequest' => $linkRequest]);
        })->name('clients.link-requests.show');

        // Раздел «Поставщики» — запросы расценки поставщикам (SupplierInquiry).
        // Тред, помеченный как наш запрос поставщику; ответы в нём — переписка,
        // не клиентские заявки. Доступ всем ролям (как «Клиенты»).
        Route::get('/dashboard/suppliers', function () {
            return view('suppliers.index');
        })->name('suppliers.index');

        // Карточка поставщика из реестра (Фаза 3.1) — объявлена ДО {inquiry},
        // чтобы статичный сегмент registry не матчился как id запроса.
        Route::get('/dashboard/suppliers/registry/{supplier}', function (Supplier $supplier) {
            // Адрес поставщика — контакт организации: карточка теперь у поставщика целиком.
            if ($supplier->supplier_organization_id !== null) {
                return redirect()->route('suppliers.card', ['org' => $supplier->supplier_organization_id] + request()->query());
            }

            return view('suppliers.supplier-edit', ['supplier' => $supplier]);
        })->name('suppliers.registry-edit');

        // Карточка поставщика — организация, копия QuoteParts (переезд поставщиков, 06.11.2026).
        Route::get('/dashboard/suppliers/card/{org}', function (\App\Models\SupplierOrganization $org) {
            return view('suppliers.supplier-card', ['org' => $org]);
        })->name('suppliers.card');

        // Экспорт переписки с поставщиком — тот же документ, что по клиентской
        // заявке. Объявлен ДО {inquiry}, иначе сегмент пути съест маршрут.
        Route::get('/dashboard/suppliers/{inquiry}/correspondence/export',
            [CorrespondencePdfController::class, 'exportSupplier'])
            ->name('suppliers.correspondence.export');

        Route::get('/dashboard/suppliers/{inquiry}', function (SupplierInquiry $inquiry) {
            return view('suppliers.show', ['inquiry' => $inquiry]);
        })->name('suppliers.show');

        // Раздел «Снабжение» (Фаза 4) — топ M-позиций, сдерживающих выдачу КП
        // (до-КП заявки с неактуальной ценой), формирование запросов
        // поставщикам по M-артикулу, контроль обновления цен. Доступ:
        // снабжение + менеджер (часто инициатор) + РОП/директор/админ.
        Route::get('/dashboard/procurement', function () {
            return view('procurement.index');
        })->name('procurement.index');

        // Файл выгрузки новых цен поставщиков (вкладка «Выгрузки цен»).
        Route::get('/dashboard/procurement/price-exports/{export}/download', function (\App\Models\PriceExport $export) {
            abort_unless($export->file_path && \Illuminate\Support\Facades\Storage::disk(config('procurement.price_export.disk', 'local'))->exists($export->file_path), 404);

            return \Illuminate\Support\Facades\Storage::disk(config('procurement.price_export.disk', 'local'))->download($export->file_path, basename($export->file_path));
        })->whereNumber('export')->name('procurement.price-exports.download');

        // Справочник контрагентов 1С УНФ — коды поставщиков для выгрузки цен.
        Route::post('/dashboard/procurement/onec-counterparties', \App\Http\Controllers\Procurement\OnecCounterpartiesUploadController::class)
            ->name('procurement.onec-counterparties.upload');

        // Еженедельные персональные отчёты менеджеров. Менеджер видит свои
        // (вкл. прошлые), РОП/директор/админ — все (фильтр по менеджеру внутри
        // компонента). См. App\Livewire\Reports\Weekly.
        Route::get('/dashboard/reports/weekly', function () {
            return view('reports.weekly-page');
        })->name('reports.weekly');

        // «Мой план» — следующий шаг по каждой открытой заявке менеджера (App\Livewire\Plan\MyPlan). РОП, директор и
        // админ выбирают менеджера внутри компонента.
        Route::get('/dashboard/plan', function () {
            abort_unless(auth()->user()?->hasAnyRole(['manager', 'head_of_sales', 'director', 'admin']), 403);

            return view('plan.index');
        })->name('plan.index');

        // «Не найдено в каталоге» — топ повторяющихся OEM-кодов из заявок без
        // совпадения в каталоге: пробелы базы синонимов + кандидаты на
        // расширение ассортимента.
        Route::get('/dashboard/procurement/missing-codes', function () {
            return view('procurement.missing-codes');
        })->name('procurement.missing-codes');

        // Шаблоны писем — общая библиотека для вкладки «Переписка».
        // Управляют менеджеры/РОП/директор/админ (gate в компоненте).
        Route::get('/dashboard/letter-templates', function () {
            return view('admin.letter-templates.index');
        })->name('letter-templates.index');
    });

    // Рекламные блоки в письмах клиентам — директорат и админ.
    Route::middleware('role:director,admin')->group(function () {
        Route::get('/dashboard/marketing-blocks', function () {
            return view('admin.marketing-blocks.index');
        })->name('marketing-blocks.index');
    });

    // Картинка рекламного блока — всем сотрудникам: она стоит в отправленных письмах, а переписку заявки читают
    // менеджеры, и вместо баннера у них был отказ 403 (24.12.2026). Сами блоки — группа выше.
    Route::get('/dashboard/marketing-blocks/{block}/image', [MarketingBlockImageController::class, 'show'])
        ->whereNumber('block')
        ->name('marketing-blocks.image');

    // QuoteParts — передача пула позиций на платформу работы с поставщиками. Открыт всем
    // (23.10.2026, решение заказчика); вход в кабинет поставщика — только директорат и админ (Index::accessLink).
    Route::group([], function () {
        Route::get('/dashboard/quoteparts', function () {
            return view('quoteparts.index');
        })->name('quoteparts.index');
        Route::post('/dashboard/quoteparts/purchase-prices', \App\Http\Controllers\QuoteParts\PurchasePriceUploadController::class)
            ->name('quoteparts.purchase-prices.upload');
        // Файл выгрузки цен в 1С из истории «Актуализации цен».
        Route::get('/dashboard/quoteparts/price-exports/{export}/download', function (\App\Models\PriceExport $export) {
            $disk = \Illuminate\Support\Facades\Storage::disk(config('procurement.price_export.disk', 'local'));
            abort_unless($export->file_path && $disk->exists($export->file_path), 404);

            return $disk->download($export->file_path, basename($export->file_path));
        })->whereNumber('export')->name('quoteparts.price-exports.download');
        // Сопроводительный файл той же выгрузки: что покупаем здесь и у кого.
        Route::get('/dashboard/quoteparts/price-exports/{export}/companion', function (\App\Models\PriceExport $export) {
            $disk = \Illuminate\Support\Facades\Storage::disk(config('procurement.price_export.disk', 'local'));
            abort_unless($export->companion_path && $disk->exists($export->companion_path), 404);

            return $disk->download($export->companion_path, basename($export->companion_path));
        })->whereNumber('export')->name('quoteparts.price-exports.companion');
    });

    // Файл из обращения к поставщику через QuoteParts (доступ проверяет контроллер: QuotePartsPilot::canConverse).
    Route::get('/dashboard/quoteparts/conversations/{conversation}/messages/{message}/files/{index}', \App\Http\Controllers\QuoteParts\ConversationFileController::class)
        ->whereNumber(['conversation', 'message', 'index'])
        ->name('quoteparts.conversation-file');

    // Картинка в тексте ответа поддержки QuoteParts — до отправки лежит у нас (доступ: QuotePartsPilot::canAnswer).
    Route::post('/dashboard/quoteparts/support/images/{draft}', [\App\Http\Controllers\QuoteParts\SupportInlineImageController::class, 'store'])
        ->where('draft', '[A-Za-z0-9]{16}')
        ->name('quoteparts.support.images.store');
    Route::get('/dashboard/quoteparts/support/images/{draft}/{name}', [\App\Http\Controllers\QuoteParts\SupportInlineImageController::class, 'show'])
        ->where(['draft' => '[A-Za-z0-9]{16}', 'name' => 'qpi-[a-z0-9]{12}\.(png|jpg|gif)'])
        ->name('quoteparts.support.images.show');

    // Фото предложения поставщика из QuoteParts (копия, восстановленное, аналог).
    Route::get('/dashboard/quoteparts/offers/{offer}/photos/{index}', \App\Http\Controllers\QuoteParts\OfferPhotoController::class)
        ->whereNumber(['offer', 'index'])
        ->name('quoteparts.offer-photo');

    // Вложение письма, не привязанного QuoteParts к запросу (вкладка «Письма без запроса»).
    Route::get('/dashboard/quoteparts/letters/{letter}/files/{index}', \App\Http\Controllers\QuoteParts\InboundLetterFileController::class)
        ->whereNumber(['letter', 'index'])
        ->name('quoteparts.letter-file');

    // Файл из переписки по запросу через QuoteParts (письмо поставщика, вопрос из кабинета).
    Route::get('/dashboard/quoteparts/rfqs/{rfq}/messages/{message}/files/{index}', \App\Http\Controllers\QuoteParts\RfqFileController::class)
        ->whereNumber(['rfq', 'message', 'index'])
        ->name('quoteparts.rfq-file');

    // Файл, ушедший с самим запросом (фото из каталога, загруженное снабженцем).
    Route::get('/dashboard/quoteparts/rfqs/{rfq}/attachments/{index}', \App\Http\Controllers\QuoteParts\RfqAttachmentController::class)
        ->whereNumber(['rfq', 'index'])
        ->name('quoteparts.rfq-attachment');

    // Раздел «IQOT» — анализ цен конкурентов: пул позиций (из проигранных КП
    // + ручные из каталога), статусы submission и отчёты по позициям. Снабжению открыт 26.11.2026.
    Route::get('/dashboard/iqot', function () {
        return view('iqot.index');
    })->middleware('role:'.implode(',', \App\Livewire\Iqot\Index::ROLES))->name('iqot.index');

    // «Позиция в рынке» — доли прайса на мониторинге IQOT по зонам относительно рынка (в наличии / под заказ).
    Route::get('/dashboard/iqot/market', function () {
        return view('iqot.market');
    })->middleware('role:'.implode(',', \App\Livewire\Iqot\Index::ROLES))->name('iqot.market');

    // «Работа с ценами» — позиции, которые недобирают продаж из-за цены выше рынка, с запросом цен в QuoteParts.
    Route::get('/dashboard/iqot/prices', function () {
        return view('iqot.prices');
    })->middleware('role:'.implode(',', \App\Livewire\Iqot\Index::ROLES))->name('iqot.prices');

    // «Сайты-близнецы» — одна компания под несколькими сайтами в ценах рынка IQOT.
    Route::get('/dashboard/iqot/twins', function () {
        return view('iqot.twins');
    })->middleware('role:'.implode(',', \App\Livewire\Iqot\Index::ROLES))->name('iqot.twins');

    // Mail routing rules — управление правилами для РОП и директора.
    Route::middleware('role:head_of_sales,director,admin')->group(function () {
        // «Боты» — диалоги ботов заявок Telegram/MAX: воронка и ленты для разбора.
        Route::get('/dashboard/bot-chats', function () {
            return view('admin.bot-chats.index');
        })->name('bot-chats.index');

        // «Аудит матчинга» — расхождения авто-матча позиций с каталогом,
        // указанным менеджером в отправленном КП (кандидаты в ложные матчи).
        Route::get('/dashboard/catalog/match-audit', function () {
            return view('catalog.match-audit');
        })->name('catalog.match-audit');

        // «Справочник опознания» — что спросить у клиента, чтобы опознать деталь; пополняется сам по письмам.
        Route::get('/dashboard/catalog/identification', function () {
            return view('catalog.identification-hints');
        })->name('catalog.identification');

        // Макет «Мой план» на срезе данных (tools/plan-mockup): файл с письмами клиентов кладётся на сервер
        // в storage/app/private/plan-mockup/ вручную — в репозиторий (публичный) он не попадает.
        Route::get('/dashboard/plan-mockup', function () {
            $path = \Illuminate\Support\Facades\Storage::disk('local')->path('plan-mockup/plan-mockup.html');
            abort_unless(is_file($path), 404);

            return response()->file($path, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
        })->name('plan-mockup');

        Route::get('/dashboard/mail-rules', function () {
            return view('admin.mail-rules.index');
        })->name('mail-rules.index');

        Route::get('/dashboard/mail-rules/create', function () {
            return view('admin.mail-rules.edit', ['rule' => new MailRoutingRule]);
        })->name('mail-rules.create');

        Route::get('/dashboard/mail-rules/{rule}/edit', function (MailRoutingRule $rule) {
            return view('admin.mail-rules.edit', ['rule' => $rule]);
        })->name('mail-rules.edit');

        // Стоп-лист отправителей — Phase 1.X (ручной CRUD + кнопка «Закрыть как спам»
        // на карточке заявки). Письма из стоп-листа не попадают в pipeline создания
        // заявок. Менеджер сам сюда не ходит — это административный экран.
        Route::get('/dashboard/sender-blocklist', function () {
            return view('admin.sender-blocklist.index');
        })->name('sender-blocklist.index');

        // Управление менеджерами (Phase 1.13) — список + create/edit + OAuth-привязка ящиков.
        Route::get('/dashboard/managers', function () {
            return view('admin.managers.index');
        })->name('managers.index');

        Route::get('/dashboard/managers/create', function () {
            return view('admin.managers.edit', ['user' => new User]);
        })->name('managers.create');

        Route::get('/dashboard/managers/{user}/edit', function (User $user) {
            return view('admin.managers.edit', ['user' => $user]);
        })->name('managers.edit');

        // Phase 2: настройки приложения (catalog matching, тарифы и т.п.).
        // Override поверх config(), редактируется через Livewire-страницу.
        Route::get('/dashboard/settings', function () {
            return view('admin.settings.index');
        })->name('settings.index');

        // Phase 6: автоматические уведомления клиенту — toggle по типам +
        // редактируемые тексты + превью с реальной заявкой.
        Route::get('/dashboard/notifications', function () {
            return view('admin.notifications.index');
        })->name('notifications.index');

        Route::get('/dashboard/notifications/{template}/edit', function (ClientNotificationTemplate $template) {
            return view('admin.notifications.edit', ['template' => $template]);
        })->name('notifications.edit');

        // Стоп-лист авто-уведомлений по e-mail клиента: для адреса не слать
        // выбранные типы уведомлений (проверяется в ClientNotificationService::dispatch).
        Route::get('/dashboard/notification-optouts', function () {
            return view('admin.notification-optouts.index');
        })->name('notification-optouts.index');

        // Управление разделом «Обновления» (changelog) — создание/редактирование/
        // публикация записей. Чтение ленты — всем (updates.index выше).
        Route::get('/dashboard/updates/manage', function () {
            return view('admin.updates.index');
        })->name('updates.manage');

        Route::get('/dashboard/updates/manage/create', function () {
            return view('admin.updates.edit', ['entry' => new ChangelogEntry]);
        })->name('updates.create');

        Route::get('/dashboard/updates/manage/{entry}/edit', function (ChangelogEntry $entry) {
            return view('admin.updates.edit', ['entry' => $entry]);
        })->name('updates.edit');
    });

    // Общие почтовые ящики (mail@myzip.ru, info@myzip.ru и т.п.) —
    // подключение, OAuth/app-password, активация/деактивация
    // распределения заявок. Доступно ТОЛЬКО админу: критично, что
    // ни директор, ни РОП не могут случайно отключить основную почту.
    Route::middleware('role:admin')->group(function () {
        Route::get('/dashboard/mailboxes', function () {
            return view('admin.mailboxes.index');
        })->name('mailboxes.index');

        // Раздел «Маркетинг» — рабочее место по договору оказания маркетинговых
        // услуг: доступы к внешним сервисам (шифрованные пароли), план и
        // заметки, журнал работ, ежемесячный отчёт по форме Приложения № 1.
        // Только админ — в разделе лежат пароли от рекламных кабинетов.
        Route::get('/dashboard/marketing', function () {
            return view('marketing.index');
        })->name('marketing.index');

        // Вход администратора сообщества ВК (VK ID) — для фото в постах.
        Route::get('/dashboard/marketing/vk/{channel}/connect',
            [\App\Http\Controllers\Marketing\VkAdminAuthController::class, 'connect'])
            ->whereNumber('channel')
            ->name('marketing.vk.connect');
        Route::get('/dashboard/marketing/vk/callback',
            [\App\Http\Controllers\Marketing\VkAdminAuthController::class, 'callback'])
            ->name('marketing.vk.callback');

        Route::get('/dashboard/marketing/reports/{report}/download',
            [MarketingReportController::class, 'download'])
            ->whereNumber('report')
            ->name('marketing.report.download');
        Route::get('/dashboard/marketing/reports/{report}/act',
            [MarketingReportController::class, 'act'])
            ->whereNumber('report')
            ->name('marketing.report.act');

        // Раздел «Директ» — реклама складских позиций через API: сколько
        // объявлений держим, очередь позиций, связь с API. Только админ.
        Route::get('/dashboard/direct', function () {
            return view('direct.index');
        })->name('direct.index');

    });

    // Скидки контрагентов — загрузка выгрузки из корпоративной базы. Скидка
    // уходит в карточку организации и оттуда в КП, включая автоматическое.
    // Раздел задумывался «РОП и выше», и компонент так и проверяет, но сам
    // роут лежал в admin-группе — РОП с директором упирались в 403.
    Route::get('/dashboard/client-discounts', function () {
        return view('clients.discounts');
    })->middleware('role:head_of_sales,director,admin')->name('client-discounts.index');

    // Документация — рукописные гайды по ролям (resources/docs/{section}/*.md).
    // Доступ к разделам фильтруется DocsService по ролям пользователя; admin видит всё.
    Route::prefix('docs')->name('docs.')->group(function () {
        Route::get('/', [DocsController::class, 'index'])->name('index');
        // Preview UI-мокапы из design/ui_kits/crm/ — для iframe-вставок
        // в гайды. Поставлен ДО show, иначе show ловил бы /preview/{x}
        // как section=preview/slug=x.
        Route::get('/preview/{name}', [DocsController::class, 'preview'])
            ->where('name', '[a-z0-9-]+')
            ->name('preview');
        Route::get('/{section}/{slug}', [DocsController::class, 'show'])
            ->where(['section' => '[a-z_-]+', 'slug' => '[a-z0-9_-]+'])
            ->name('show');
    });

    // Связь с создателем — тикет-система. Открыта всем авторизованным:
    // любой может создать тикет, видеть СВОИ обращения и скачивать
    // вложения из своих. Админский инбокс — только role:admin.
    Route::prefix('support')->name('support.')->group(function () {
        Route::get('/my', fn () => view('support.my'))->name('my');

        Route::get('/attachments/{attachment}', [SupportAttachmentController::class, 'download'])
            ->name('attachment.download');

        Route::middleware('role:admin')->group(function () {
            Route::get('/', fn () => view('support.inbox'))->name('inbox');
        });

        // Динамическая страница тикета — после статичных, иначе
        // /my / /attachments / / могут схлопнуться в {ticket}.
        Route::get('/{ticket}', function (SupportTicket $ticket) {
            return view('support.show', ['ticket' => $ticket]);
        })->name('show');
    });
});

require __DIR__.'/auth.php';
