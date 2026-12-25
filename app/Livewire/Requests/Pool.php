<?php

namespace App\Livewire\Requests;

use App\Enums\AttentionReason;
use App\Enums\ClosedLostReason;
use App\Enums\RequestActivityType;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\Request;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Пул заявок (Phase 1.8d-extended → 03-requests.html caркас).
 *
 * Менеджер видит только свои с распарсенными позициями (`new`/`assigned`).
 * Заявки в статусе `pending` (парсер позиций ещё в очереди) скрыты от
 * менеджеров — им не с чем работать. РОП/директор/секретарь видят всё,
 * включая pending — для контроля парсинг-очереди.
 *
 * Колонки таблицы (9): checkbox · код · заявка(title+badges) · статус ·
 * менеджер · клиент · сумма · возраст · ⋯. Поля Phase 2 (sum, SLA,
 * paused-until, refresh-цен) рендерятся как `—` или disabled placeholder'ы.
 */
class Pool extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    // Явный except у фильтров: без него Livewire сравнивает с ЗНАЧЕНИЕМ ПОСЛЕ mount и не пишет в
    // адрес восстановленное из сессии. Адрес «?onec=missing» без sort уходил в referrer, «← К
    // списку» открывал его, фильтр в URL отключал восстановление из сессии — сортировка слетала
    // на «По вниманию» (жалоба 08.11.2026). Теперь всё отличное от умолчания всегда в адресе.
    #[Url(as: 'scope', except: 'mine')]
    public string $scope = 'mine'; // mine | all

    #[Url(as: 'status', except: '')]
    public string $status = ''; // '' = все доступные роли, либо конкретный enum-value

    /**
     * Фильтр «только неназначенные» (assigned_user_id IS NULL) — для
     * пункта левой навигации «Нераспределённые». Привязан к URL ?unassigned=1.
     * Совместим с bucket=active и поиском.
     */
    #[Url(as: 'unassigned', except: false)]
    public bool $unassignedOnly = false;

    /**
     * Phase 1.10 — bucket-фильтр (группировка статусов для UI-chip'ов).
     *   active — все open + paused исключены, видны рабочие
     *   paused — на паузе (явно)
     *   closed — closed_won + closed_lost
     *   all    — всё (кроме pending для менеджера)
     * По умолчанию `active` — оператор не хочет видеть закрытые в основном пуле.
     */
    #[Url(as: 'bucket', except: 'active')]
    public string $bucket = 'active';

    /**
     * Уточнение фильтра «Ждут КП · цены есть» (status=priced): full — цены по
     * всем позициям, partial — по части, '' — хотя бы по одной (как карточка
     * дашборда).
     */
    #[Url(as: 'priced', except: '')]
    public string $pricedCoverage = '';

    /**
     * Псевдостатус чипа «Ждут КП · цены есть» в строке статусов: это не
     * статус заявки, а срез статусов до КП, где цены по позициям уже есть.
     */
    public const PRICED_STATUS = 'priced';

    /**
     * Фильтр «только делегированные мне» — заявки, временно открытые мне
     * коллегой через активную delegation (acting_user_id = me, ended_at IS NULL),
     * БЕЗ своих. Пункт левой навигации «Делегированные» (виден при наличии).
     */
    #[Url(as: 'delegated', except: false)]
    public bool $delegatedOnly = false;

    /**
     * Фильтр «по конкретному менеджеру» (assigned_user_id = N) — доступен
     * только для ролей с canSeeAll (РОП / директорат / секретарь / админ).
     * Менеджер этим фильтром управлять не может (видит только свои).
     * При активном фильтре scope автоматически считается 'all' внутри
     * render(), чтобы не было конфликта «мои + чужой».
     */
    #[Url(as: 'mgr')]
    public ?int $assignedUserId = null;

    /**
     * Сортировка пула. Значения:
     *   attention     — по attention_level DESC + last_activity_at DESC (default).
     *                   Менеджеру нужно сразу видеть «требует внимания» сверху.
     *   created_desc  — по дате создания заявки DESC (новые сверху).
     *   created_asc   — по дате создания заявки ASC (старые сверху — backlog).
     *
     * Дропдаун выбора доступен ВСЕМ ролям (вкл. менеджера); default — attention.
     * У менеджера scope остаётся «мои», меняется только порядок.
     */
    #[Url(as: 'sort', except: 'attention')]
    public string $sort = 'attention';

    /**
     * Фильтр по номеру заявки/КП из 1С (контроль дисциплины):
     * '' — все, 'missing' — без номера, 'present' — с номером.
     */
    #[Url(as: 'onec', except: '')]
    public string $oneCFilter = '';

    /**
     * Фильтр по типу клиента (перепродавец):
     * '' — все, 'reseller' — перекуп (email в reseller_emails),
     * 'not_reseller' — не перекуп. Источник — ResellerEmailService
     * (ручная пометка «перепродавец» на уровне client_email).
     */
    #[Url(as: 'reseller', except: '')]
    public string $resellerFilter = '';

    /**
     * Диапазон по дате ПОЯВЛЕНИЯ заявки (requests.created_at, MSK).
     * Формат 'YYYY-MM-DD'. Пусто — без ограничения. Включительно:
     * from → начало дня, to → конец дня (в app-tz Europe/Moscow).
     */
    #[Url(as: 'df', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'dt', except: '')]
    public string $dateTo = '';

    /**
     * Только заявки с этой позицией (M-артикул или код T-…) — ссылка «Заявки в работе» из «Актуализации цен». Разовый
     * отбор: сохранённые фильтры пула не читает и не меняет, снимается крестиком в заголовке.
     */
    #[Url(as: 'position', except: '')]
    public string $position = '';

    /**
     * Окно infinite-scroll: сколько строк показывать. Растёт по loadMore() при
     * долистывании вниз. НЕ в URL (эфемерное состояние). Любая смена фильтра
     * сбрасывает его в 25 через override resetPage() ниже.
     */
    public int $perPage = 25;

    /** Догрузить следующую порцию (вызывается x-intersect sentinel'ом). */
    public function loadMore(): void
    {
        $this->perPage += 25;
    }

    /**
     * Override WithPagination::resetPage — при любой смене фильтра (все
     * updating*-хуки и action'ы зовут resetPage) скроллим список в начало,
     * т.е. сбрасываем окно догрузки. Пагинации больше нет (infinite scroll).
     */
    public function resetPage($pageName = 'page'): void
    {
        $this->perPage = 25;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingScope(): void
    {
        $this->resetPage();
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function updatingBucket(): void
    {
        $this->resetPage();
        // При переключении bucket — сбрасываем уточняющий status-фильтр.
        $this->status = '';
        $this->pricedCoverage = '';
    }

    public function updatingAssignedUserId(): void
    {
        $this->resetPage();
    }

    public function updatingDelegatedOnly(): void
    {
        $this->resetPage();
    }

    /**
     * Левая навигация «Делегированные» — показать ИСКЛЮЧИТЕЛЬНО заявки,
     * открытые мне коллегой через активную delegation (без своих).
     */
    public function showDelegated(): void
    {
        $this->position = '';
        $this->delegatedOnly = true;
        $this->scope = 'mine';
        $this->bucket = 'active';
        $this->status = '';
        $this->unassignedOnly = false;
        $this->assignedUserId = null;
        $this->resetPage();
    }

    public function updatingOneCFilter(): void
    {
        $this->resetPage();
    }

    public function updatingResellerFilter(): void
    {
        $this->resetPage();
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }

    /** Сбросить диапазон дат (compound $set в Livewire 4 не парсится). */
    public function clearDateRange(): void
    {
        $this->dateFrom = '';
        $this->dateTo = '';
        $this->resetPage();
    }

    public function updatingSort(): void
    {
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $allowed = ['attention', 'created_desc', 'created_asc'];
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'attention';
        $this->resetPage();
    }

    /**
     * Установить фильтр по менеджеру (или сбросить, передав null/0).
     * При активном фильтре по менеджеру — scope автоматически 'all' и
     * unassignedOnly выключается (конфликт «нераспределённые vs менеджер»).
     */
    public function setManagerFilter(?int $userId): void
    {
        $this->assignedUserId = ($userId !== null && $userId > 0) ? $userId : null;
        if ($this->assignedUserId !== null) {
            $this->scope = 'all';
            $this->unassignedOnly = false;
        }
        $this->delegatedOnly = false;
        $this->resetPage();
    }

    /**
     * Phase 1.10: при заходе на страницу или после URL-навигации
     * проверяем что выбранный $this->status совместим с текущим $bucket.
     * Иначе сбрасываем на «Любой статус» — иначе после перехода
     * Assigned → InProgress заявка пропадала из старого URL-фильтра
     * (?status=assigned).
     */
    /**
     * Query-параметры фильтров пула (для URL-детекта и хранения в сессии).
     *
     * `q` (строка поиска) СОЗНАТЕЛЬНО НЕ входит: поиск — разовое действие в
     * топбаре (GET-форма в layouts/navigation.blade.php), его инпут отображает
     * `request()->query('q')`, а не состояние компонента. Если персистить q в
     * сессии — при возврате на голый /requests результаты фильтруются по
     * старому запросу, а поле поиска пустое (рассинхрон). Поэтому поиск всегда
     * сбрасывается при уходе, а сохранённые фильтры-дропдауны — нет. Заодно
     * приход через топбар (?q=foo без прочих параметров) НЕ считается
     * «URL-фильтрами» → сохранённые фильтры восстановятся, поиск ляжет поверх.
     */
    private const FILTER_KEYS = ['scope', 'status', 'bucket', 'mgr', 'sort', 'onec', 'reseller', 'df', 'dt', 'unassigned', 'delegated'];

    /**
     * «Заброшенные»: сколько дней НАШЕГО молчания (мяч у нас — последнее событие
     * = ответ клиента) считаем брошенной заявкой. Порог по фидбэку заказчика.
     */
    private const ABANDONED_SILENCE_DAYS = 5;

    public function mount(): void
    {
        // Восстановление фильтров между заходами: если открыт ГОЛЫЙ
        // /dashboard/requests без фильтров в URL (пункт рейла «Заявки», кнопка
        // «← К списку» с пустым referrer, закладка), поднимаем последний набор
        // фильтров из сессии. Менеджер/директор, зайдя в заявку и вернувшись,
        // попадает в тот же отфильтрованный список (жалоба: фильтры сбрасываются).
        $this->position = mb_strtoupper(trim($this->position));
        $hasUrlFilters = $this->position !== '' || collect(self::FILTER_KEYS)->contains(fn ($k) => request()->query($k) !== null);
        $restored = $hasUrlFilters ? false : $this->restoreFiltersFromSession();

        // Default scope = 'mine' (свои заявки). Но Director / Secretary НЕ
        // обрабатывают заявки сами (нет ни одной с assigned_user_id=them),
        // поэтому им бессмысленно открывать пустой «Мои». Если scope не задан
        // ни в URL, ни в восстановленной сессии → переключаем на 'all'.
        $user = auth()->user();
        $isViewerOnly = $user?->hasAnyRole([
            Role::Director->value,
            Role::Secretary->value,
            // Снабжение заявки тоже не ведёт — «Мои» у него всегда пусто.
            Role::Procurement->value,
            // Менеджер по рекламациям — тоже: ищет заявку по претензии среди всех.
            Role::ClaimsManager->value,
            Role::Admin->value,
        ]) && ! $user->hasRole(Role::HeadOfSales->value)
            && ! $user->hasRole(Role::Manager->value);
        if ($isViewerOnly && request()->query('scope') === null && ! $restored) {
            $this->scope = 'all';
        }

        $pricedOk = $this->status === self::PRICED_STATUS && $this->bucketHasPreQuote($this->statusesForBucket());
        if ($this->status !== '' && ! $pricedOk && ! in_array($this->status, $this->statusesForBucket(), true)) {
            $this->status = '';
        }
        if ($this->status !== self::PRICED_STATUS) {
            $this->pricedCoverage = '';
        }
    }

    /**
     * Восстановить фильтры из сессии. true — если восстановили.
     */
    private function restoreFiltersFromSession(): bool
    {
        $f = session('pool.filters');
        if (! is_array($f)) {
            return false;
        }
        // q (поиск) намеренно не восстанавливаем — см. FILTER_KEYS docblock.
        $this->scope = (string) ($f['scope'] ?? $this->scope);
        $this->status = (string) ($f['status'] ?? $this->status);
        $this->bucket = (string) ($f['bucket'] ?? $this->bucket);
        $this->assignedUserId = isset($f['mgr']) ? ($f['mgr'] !== null ? (int) $f['mgr'] : null) : $this->assignedUserId;
        $this->sort = (string) ($f['sort'] ?? $this->sort);
        $this->oneCFilter = (string) ($f['onec'] ?? $this->oneCFilter);
        $this->resellerFilter = (string) ($f['reseller'] ?? $this->resellerFilter);
        $this->dateFrom = (string) ($f['df'] ?? $this->dateFrom);
        $this->dateTo = (string) ($f['dt'] ?? $this->dateTo);
        $this->unassignedOnly = (bool) ($f['unassigned'] ?? $this->unassignedOnly);
        $this->delegatedOnly = (bool) ($f['delegated'] ?? $this->delegatedOnly);

        return true;
    }

    /**
     * Запомнить текущий набор фильтров. Зовётся из render() — ловит ЛЮБОЙ
     * способ смены (wire:model, action-кнопки bucket/manager, URL).
     */
    private function persistFilters(): void
    {
        // Отбор по позиции открыт по ссылке в отдельном окне — обычный список пользователя он не подменяет.
        if ($this->position !== '') {
            return;
        }
        session()->put('pool.filters', [
            // q (поиск) не сохраняем — см. FILTER_KEYS docblock.
            'scope' => $this->scope,
            'status' => $this->status,
            'bucket' => $this->bucket,
            'mgr' => $this->assignedUserId,
            'sort' => $this->sort,
            'onec' => $this->oneCFilter,
            'reseller' => $this->resellerFilter,
            'df' => $this->dateFrom,
            'dt' => $this->dateTo,
            'unassigned' => $this->unassignedOnly,
            'delegated' => $this->delegatedOnly,
        ]);
    }

    /** Снять отбор по позиции — вернуться к своему обычному списку. */
    public function clearPosition(): void
    {
        $this->position = '';
        $this->restoreFiltersFromSession();
        $this->resetPage();
    }

    /** Название позиции отбора — для заголовка. */
    #[Computed]
    public function positionName(): ?string
    {
        if ($this->position === '') {
            return null;
        }

        return \App\Models\CatalogItem::query()->where('sku', $this->position)->value('name')
            ?? \App\Models\RequestItem::query()->where('quoteparts_code', $this->position)->whereNotNull('parsed_name')->orderBy('id')->value('parsed_name');
    }

    public function setBucket(string $bucket): void
    {
        $allowed = ['active', 'overdue', 'silence', 'paused', 'closed', 'refused', 'abandoned', 'postsale', 'all'];
        $this->bucket = in_array($bucket, $allowed, true) ? $bucket : 'active';
        $this->status = '';
        $this->pricedCoverage = '';
        $this->delegatedOnly = false;
        $this->resetPage();
    }

    public function setPricedCoverage(string $coverage): void
    {
        $this->status = self::PRICED_STATUS;
        $this->pricedCoverage = in_array($coverage, ['full', 'partial'], true) ? $coverage : '';
        $this->resetPage();
    }

    /** Ушли с чипа «Ждут КП · цены есть» — его уточнение больше не действует. */
    public function updatedStatus(): void
    {
        if ($this->status !== self::PRICED_STATUS) {
            $this->pricedCoverage = '';
        }
    }

    /**
     * Есть ли в корзине статусы до КП — только там чип «Ждут КП · цены есть»
     * имеет смысл (Активные, Все).
     *
     * @param  array<int, string>  $bucketStatuses
     */
    private function bucketHasPreQuote(array $bucketStatuses): bool
    {
        return array_intersect(Request::preQuoteStatuses(), $bucketStatuses) !== [];
    }

    /** Покрытие ценами для scopeAwaitingQuoteWithPrices: full | partial | null. */
    private function pricedCoverageOrNull(): ?string
    {
        return $this->pricedCoverage !== '' ? $this->pricedCoverage : null;
    }

    /**
     * Статусы «оформленного заказа» для постпродажного bucket'а и флага
     * PostSale — счёт выставлен / оплачен / успешно закрыт. Именно к ним
     * MailRouter привязывает post_sale письмо (платёжка / отгрузка / документы).
     *
     * @return array<int, string>
     */
    private function postSaleStatuses(): array
    {
        return [
            RequestStatus::AwaitingInvoice->value,
            RequestStatus::Invoiced->value,
            RequestStatus::Paid->value,
            RequestStatus::ClosedWon->value,
        ];
    }

    /**
     * Исключить из выборки заявки, по которым КП/счёт де-факто был отправлен
     * (привязанное ИСХОДЯЩЕЕ письмо с КП/счёт-вложением по имени файла) —
     * даже если детектор его не зарегистрировал (peak_status остался NULL).
     * Такие заявки НЕ «заброшенные»: мы отреагировали. Кейс M-2026-2568 — КП
     * ушёл из личного ящика и заявку закрыли раньше, чем догоняющий детект мог
     * сработать (он терминальные пропускает). Токены имени файла — канонические
     * из OutboundDocumentDetector (единый источник).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Request>  $query
     */
    /**
     * Фильтр «Заброшенные» = где МЫ перестали отвечать клиенту при мяче на нашей
     * стороне, только заявки в работе: последнее событие по заявке — ответ клиента
     * (last_activity_type=client_replied → мяч у нас, точнее статуса: ловит
     * и quoted/invoiced, где клиент ответил после КП/счёта), и мы молчим
     * дольше ABANDONED_SILENCE_DAYS. Не paused/postponed (намеренные паузы).
     * Закрытые сюда не входят (18.11.2026, заказчик: «нужно отображать только те,
     * которые ещё в работе») — раньше шли и closed_lost, закрытые не ответив.
     * Активный владелец — атрибуция без архивных seed (как в «Наш отказ»).
     * Сигнал last_activity_type переживает простое ОТКРЫТИЕ карточки (attention-
     * флаг снимается, а тип активности — только реальным нашим ответом), поэтому
     * ловит и «посмотрел и не ответил». Кейс: фидбэк заказчика по «Заброшенным».
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Request>  $query
     */
    private function applyAbandonedFilter($query): void
    {
        $terminalOrPaused = [
            RequestStatus::ClosedWon->value,
            RequestStatus::ClosedLost->value,
            RequestStatus::Paused->value,
            RequestStatus::PostponedUntil->value,
        ];

        // В работе — мяч у нас, молчим дольше порога.
        $query->whereNotIn('status', $terminalOrPaused)
            ->where('last_activity_type', RequestActivityType::ClientReplied->value)
            ->where('last_activity_at', '<', now()->subDays(self::ABANDONED_SILENCE_DAYS))
            ->whereHas('assignedUser', fn ($q) => $q->active());
    }

    /**
     * Список enum-значений для текущего bucket.
     *
     * @return array<int, string>
     */
    private function statusesForBucket(): array
    {
        return match ($this->bucket) {
            'paused' => [RequestStatus::Paused->value],
            'closed' => [RequestStatus::ClosedWon->value, RequestStatus::ClosedLost->value],
            // «Наш отказ» — только closed_lost; доп. фильтр по причине (наша
            // инициатива) навешивается в buildQuery.
            'refused' => [RequestStatus::ClosedLost->value],
            // «Заброшенные» = где мы перестали отвечать клиенту при мяче у нас.
            // Охватывает открытые (последнее событие — ответ клиента, молчим >N
            // дней) И закрытые (closed_lost, где закрыли не ответив). Поэтому
            // базовый whereIn — широкий суперсет, точную OR-логику навешивает
            // applyAbandonedFilter в render/counts.
            'abandoned' => array_map(
                fn (RequestStatus $s) => $s->value,
                array_filter(
                    RequestStatus::cases(),
                    fn (RequestStatus $s) => $s !== RequestStatus::Pending
                        && ($this->canSeeAll || $s->isVisibleToManager()),
                ),
            ),
            // Постпродажа: заказы в статусах «счёт/оплата/успех», на которые
            // пришло постпродажное письмо (платёжка / отгрузка / документы).
            // Доп. фильтр attention_reason=post_sale + attention_required_at
            // IS NOT NULL — в render().
            'postsale' => $this->postSaleStatuses(),
            // «Все» = Активные + Закрытые + На паузе. Pending («в разборе»)
            // исключаем и из списка, чтобы он совпадал со счётчиком корзины.
            'all' => array_map(
                fn (RequestStatus $s) => $s->value,
                array_filter(
                    RequestStatus::cases(),
                    fn (RequestStatus $s) => $s !== RequestStatus::Pending
                        && ($this->canSeeAll || $s->isVisibleToManager()),
                ),
            ),
            // overdue делит пространство статусов с active (только open),
            // дополнительный фильтр attention_level=1 + reason=sla_breach — в render().
            'overdue' => array_map(
                fn (RequestStatus $s) => $s->value,
                array_filter(
                    RequestStatus::cases(),
                    fn (RequestStatus $s) => $s->isOpenForAssignment()
                        && ($this->canSeeAll || $s->isVisibleToManager()),
                ),
            ),
            // «Клиент молчит» — истёкший дедлайн в статусах «мяч у клиента»
            // (после КП / уточнения / счёта). Доп. фильтр attention_level=1 +
            // reason=awaiting_client — в render().
            'silence' => array_map(
                fn (RequestStatus $s) => $s->value,
                array_filter(
                    RequestStatus::cases(),
                    fn (RequestStatus $s) => $s->isWaitingOnClient()
                        && ($this->canSeeAll || $s->isVisibleToManager()),
                ),
            ),
            default => array_map( // active
                fn (RequestStatus $s) => $s->value,
                array_filter(
                    RequestStatus::cases(),
                    fn (RequestStatus $s) => $s->isOpenForAssignment()
                        && ($this->canSeeAll || $s->isVisibleToManager()),
                ),
            ),
        };
    }

    /**
     * Применить query из левой навигации одним движением (scope+status).
     * Через `wire:click="$set(...);$set(...)"` Livewire 4 не парсит
     * compound-выражение — нужен явный action.
     */
    public function applyView(string $scope, string $status, bool $unassigned = false): void
    {
        $this->position = '';
        $this->scope = in_array($scope, ['mine', 'all'], true) ? $scope : 'mine';
        $this->status = $status;
        $this->unassignedOnly = $unassigned;
        $this->delegatedOnly = false;
        // Для «Нераспределённые» — сбрасываем bucket в 'all' (иначе active
        // отрежет paused/closed нераспределённые, что не очевидно UX'ом).
        if ($unassigned) {
            $this->bucket = 'all';
        }
        $this->resetPage();
    }

    #[Computed]
    public function canSeeAll(): bool
    {
        return self::seesAll(auth()->user());
    }

    /** Кто видит в пуле заявки всей команды; остальные — свои и делегированные. */
    public static function seesAll(?User $user): bool
    {
        return (bool) ($user?->hasAnyRole([
            Role::HeadOfSales->value,
            Role::Director->value,
            Role::Secretary->value,
            // Снабжение работает по чужим заявкам: смотрит переписку с
            // клиентом и поставщиком, которую вёл менеджер. Без общего пула
            // поиск отдавал пустоту — своих заявок у снабженца нет.
            Role::Procurement->value,
            // Менеджер по рекламациям ищет заявку, по которой пришла претензия.
            Role::ClaimsManager->value,
            Role::Admin->value,
        ]));
    }

    /**
     * Список менеджеров для UI-фильтра. Берём роли manager + head_of_sales
     * (это те, кому реально могут быть назначены заявки — см.
     * Role::requestHandlerRoles). Подгружаем простую коллекцию id+name,
     * сортируем по имени для предсказуемого порядка в dropdown.
     *
     * Возвращается только если canSeeAll (фильтр не имеет смысла для
     * менеджера — он видит только свои).
     *
     * @return Collection<int, array{id:int, name:string}>
     */
    #[Computed]
    public function availableManagers(): Collection
    {
        if (! $this->canSeeAll) {
            return collect();
        }

        return User::query()
            ->active()
            ->role(Role::requestHandlerRoles())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
            ->values();
    }

    /**
     * Имя выбранного менеджера (для chip-подписи). null если фильтр
     * не активен или менеджер не найден.
     */
    #[Computed]
    public function selectedManagerName(): ?string
    {
        if ($this->assignedUserId === null) {
            return null;
        }
        foreach ($this->availableManagers as $m) {
            if ($m['id'] === $this->assignedUserId) {
                return $m['name'];
            }
        }

        return null;
    }

    public function render()
    {
        // Сохраняем текущий набор фильтров на каждый рендер — чтобы возврат к
        // списку (даже на голый URL) поднял их из сессии (см. mount).
        $this->persistFilters();

        $query = Request::query()
            ->with([
                'assignedUser:id,name,avatar_neutral_path,avatar_won_path,avatar_lost_path',
                'emailMessage' => fn ($q) => $q
                    ->select(['id', 'from_email', 'from_name', 'mailbox_id'])
                    ->withCount('attachments')
                    ->with(['mailbox:id,email,type,owner_user_id', 'mailbox.owner:id,name']),
                'items:id,request_id,parsed_name,parsed_brand,position,match_path,is_active',
                // latestAssignment без partial-select — `latestOfMany` делает
                // self-join, и колонки без префикса (request_id) дают
                // SQLSTATE[42702] ambiguous column.
                'latestAssignment',
                // Phase 2 delegation: для UI badge «временно от @{owner}» (acting'у)
                // и «↺ → {acting}» (РОПу/владельцу — кому делегирована).
                'activeDelegations' => fn ($q) => $q->select(['id', 'request_id', 'original_user_id', 'acting_user_id', 'started_at'])
                    ->with(['originalUser:id,name', 'actingUser:id,name']),
                // Оплаченные счета — для отметки «💰 Оплачено ДД.ММ» у закрытых
                // успехом заявок (последний по дате оплаты).
                'invoices' => fn ($q) => $q->whereIn('status', ['paid', 'partially_paid'])
                    ->select(['id', 'request_id', 'status', 'paid_at', 'partially_paid_at'])
                    ->orderByDesc('paid_at')->orderByDesc('id'),
            ])
            ->withCount('items');

        // Pool re-sort. Сортировку могут менять ВСЕ роли (UI-дропдаун в
        // pool.blade): attention (default) / created_desc / created_asc
        // (Foundation-feedback 2026-05-22: «по дате создания» для разбора
        // backlog). У менеджера scope всё равно «мои» — порядок на его выбор.
        $effectiveSort = $this->sort;
        match ($effectiveSort) {
            'created_desc' => $query->orderByDesc('created_at')->orderByDesc('id'),
            'created_asc' => $query->orderBy('created_at')->orderBy('id'),
            default => match (true) {
                in_array($this->bucket, ['active', 'overdue', 'silence'], true) => $query
                    ->orderByDesc('attention_level')
                    ->orderByRaw('last_activity_at DESC NULLS LAST')
                    ->orderByDesc('id'),
                // «Заброшенные» — дольше всех молчим сверху (самая старая
                // активность первой).
                $this->bucket === 'abandoned' => $query
                    ->orderByRaw('last_activity_at ASC NULLS LAST')
                    ->orderByDesc('id'),
                // «Ждут КП · цены есть» — очередь на выдачу: дольше всех
                // ждущие сверху, как в списке на дашборде.
                $this->status === self::PRICED_STATUS => $query
                    ->orderBy('created_at')
                    ->orderBy('id'),
                default => $query
                    ->orderByRaw('last_activity_at DESC NULLS LAST')
                    ->orderByDesc('id'),
            },
        };

        // Менеджер по умолчанию видит свои; РОП/директор — все.
        // Foundation Фаза 2: «свои» теперь включает active delegations
        // (заявки, временно открытые ему коллегой в отпуске).
        $effectiveScope = $this->canSeeAll ? $this->scope : 'mine';

        // Manager-filter (только для canSeeAll): если выбран конкретный
        // менеджер — переопределяем scope на 'all', чтобы не было
        // SQL-конфликта «assigned_user_id = me AND assigned_user_id = X».
        $managerFilterActive = $this->canSeeAll && $this->assignedUserId !== null;
        if ($managerFilterActive) {
            $effectiveScope = 'all';
            $query->where('assigned_user_id', $this->assignedUserId);
        }

        $authId = auth()->id();
        if ($this->delegatedOnly) {
            // «Делегированные» — ИСКЛЮЧИТЕЛЬНО заявки, открытые мне коллегой
            // через активную delegation (без своих). Перекрывает scope.
            $query->whereExists(function ($sub) use ($authId) {
                $sub->select(DB::raw(1))
                    ->from('request_delegations')
                    ->whereColumn('request_delegations.request_id', 'requests.id')
                    ->where('request_delegations.acting_user_id', $authId)
                    ->whereNull('request_delegations.ended_at');
            });
        } elseif ($effectiveScope === 'mine' && ! $managerFilterActive) {
            $query->where(function ($q) use ($authId) {
                $q->where('assigned_user_id', $authId)
                    ->orWhereExists(function ($sub) use ($authId) {
                        $sub->select(DB::raw(1))
                            ->from('request_delegations')
                            ->whereColumn('request_delegations.request_id', 'requests.id')
                            ->where('request_delegations.acting_user_id', $authId)
                            ->whereNull('request_delegations.ended_at');
                    });
            });
        }

        // Менеджеру не показываем pending — у него нет позиций для работы.
        // РОП/директор/секретарь видят всё (включая pending) для контроля.
        if (! $this->canSeeAll) {
            $query->where('status', '!=', RequestStatus::Pending->value);
        }

        // Phase 1.10: bucket-фильтр (группа статусов).
        $bucketStatuses = $this->statusesForBucket();
        $query->whereIn('status', $bucketStatuses);

        // Phase 1.11 + 2026-06-03: bucket=overdue — СТРОГО SLA-просрочка.
        // «Просрочено» = истёкший дедлайн (attention_reason=sla_breach + level=1).
        // Событийные сигналы (fresh_assignment «новая назначенная», client_replied
        // «клиент ответил», postponed_resume) тоже имеют level=1, но это НЕ
        // просрочка — их менеджер видит в active-пуле, в overdue не показываем.
        if ($this->bucket === 'overdue') {
            $query->where('attention_level', 1)
                ->where('attention_reason', AttentionReason::SlaBreach->value);
        }

        // «Клиент молчит» — просрочка не по вине менеджера: мяч у клиента после
        // КП / уточнения / счёта, напоминания идут автоматически. Разнесено с
        // overdue (наш долг) по attention_reason.
        if ($this->bucket === 'silence') {
            $query->where('attention_level', 1)
                ->where('attention_reason', AttentionReason::AwaitingClient->value);
        }

        // Постпродажа: closed_won заявки с непрочитанным постпродажным письмом.
        // Фильтр по attention_reason (НЕ по attention_level — sweepOverdue
        // сбрасывает level в 0 для silent-статусов, к которым относится
        // closed_won). Снимается при открытии карточки (onManagerOpened).
        if ($this->bucket === 'postsale') {
            $query->where('attention_reason', AttentionReason::PostSale->value)
                ->whereNotNull('attention_required_at');
        }

        // «Наш отказ» — closed_lost по нашей инициативе (не наша тематика /
        // не можем предложить), в отличие от потерь по вине клиента.
        // Только активные (не архивные) владельцы — ровно как фильтр менеджеров
        // (User::active()): исторические заявки на архивных seed/плейсхолдер-
        // аккаунтах в этот аналитический бакет не тянем, иначе «Все» ≠ сумме по
        // менеджерам (их нельзя выбрать в фильтре).
        if ($this->bucket === 'refused') {
            $query->whereIn('closed_lost_reason', ClosedLostReason::ourInitiativeValues())
                ->whereHas('assignedUser', fn ($q) => $q->active());
        }

        // «Заброшенные» — где МЫ перестали отвечать клиенту при мяче у нас
        // (открытые: мяч у нас, молчим >N дней; закрытые: закрыли не ответив).
        if ($this->bucket === 'abandoned') {
            $this->applyAbandonedFilter($query);
        }

        // Уточняющий status-фильтр внутри bucket'а — только если значение
        // принадлежит текущему bucket'у (защита от рассинхронизации URL).
        $validStatus = $this->status !== '' && in_array($this->status, $bucketStatuses, true);
        if ($validStatus) {
            $query->where('status', $this->status);
        } elseif ($this->status === self::PRICED_STATUS && $this->bucketHasPreQuote($bucketStatuses)) {
            // «Ждут КП · цены есть» — не статус, а срез статусов до КП с ценами;
            // то же определение, что карточка дашборда.
            $query->awaitingQuoteWithPrices($this->pricedCoverageOrNull());
        }

        // Фильтр «нераспределённые» — assigned_user_id IS NULL. Работает
        // независимо от scope/status, для пункта навигации «Нераспределённые».
        //
        // 2026-05-26: отрезаем terminal-статусы (closed_*). Для автозакрытых
        // заявок (parser_no_content) есть отдельный пул /dashboard/requests/
        // auto-closed — там их можно восстановить. В «Нераспределённых» им
        // делать нечего: это не открытые заявки, а уже закрытые системой,
        // их не надо никому распределять.
        if ($this->unassignedOnly) {
            $query->whereNull('assigned_user_id')
                ->whereIn('status', array_map(
                    fn (RequestStatus $s) => $s->value,
                    array_filter(RequestStatus::cases(), fn (RequestStatus $s) => ! $s->isTerminal()),
                ));
        }

        if ($this->position !== '') {
            $query->withPosition($this->position);
        }

        // Контроль номера 1С: пометка в строках + фильтр по наличию.
        if ($this->oneCFilter === 'missing') {
            $query->whereNull('onec_number');
        } elseif ($this->oneCFilter === 'present') {
            $query->whereNotNull('onec_number');
        }

        // Тип клиента (перекуп): email заявки в reseller_emails или нет.
        // reseller_emails.email хранится нормализованным (lower+trim),
        // поэтому сравниваем с lower(trim(client_email)). NotExists ловит
        // и заявки с NULL client_email (не перекуп).
        if ($this->resellerFilter !== '') {
            $resellerExists = function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('reseller_emails as re')
                    ->whereRaw('re.email = lower(btrim(requests.client_email))');
            };
            if ($this->resellerFilter === 'reseller') {
                $query->whereExists($resellerExists);
            } else {
                $query->whereNotExists($resellerExists);
            }
        }

        // Диапазон по дате появления заявки (created_at, MSK). Включительно.
        // Битую дату молча игнорируем (не роняем список).
        if ($this->dateFrom !== '') {
            try {
                $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse($this->dateFrom)->startOfDay());
            } catch (\Throwable) {
            }
        }
        if ($this->dateTo !== '') {
            try {
                $query->where('created_at', '<=', \Illuminate\Support\Carbon::parse($this->dateTo)->endOfDay());
            } catch (\Throwable) {
            }
        }

        if ($this->search !== '') {
            // Условий поиска столько, что PostgreSQL считает запрос «дорогим» и компилирует его (JIT): 2,2 с вместо
            // 0,5 с на каждую букву в строке поиска. Отключаем на время этого веб-запроса (24.12.2026).
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET jit = off');
            }
            $like = '%'.$this->search.'%';
            // Номер 1С хранится без ведущих нулей — ищем и по введённой форме,
            // и по форме без нулей («000327068» находит «327068»), и по чистой
            // цифровой части («КП 000327068» из буфера 1С тоже находит).
            // Числовые fallback'и (без нулей / чистые цифры) — ТОЛЬКО для поиска
            // по номеру 1С. Если пользователь ввёл наш внутренний код заявки
            // (M-2026-9129 / М-2026-9129 / MZ2026-01439), их не применяем: иначе из кода
            // извлекается ГОД «2026» и onec_number ilike '%2026%' ловит почти
            // все заявки (кейс: «M-2026-9129» находил M-2026-8165 по году,
            // «MZ2026-01439» — M-2026-21285 с номером 1С 372026).
            $isInternalCode = preg_match('/[МM][ZЗ]?-?\d{4}-\d+/iu', trim($this->search)) === 1;
            $searchNoZeros = trim((string) preg_replace('/(?<!\d)0+(?=\d)/', '', $this->search));
            $likeNoZeros = ! $isInternalCode && $searchNoZeros !== '' && $searchNoZeros !== $this->search
                ? '%'.$searchNoZeros.'%'
                : null;
            $digits = preg_match('/(\d{4,})/', $searchNoZeros, $dm) === 1 ? $dm[1] : null;
            $likeDigits = ! $isInternalCode && $digits !== null && $digits !== $searchNoZeros && $digits !== $this->search
                ? '%'.$digits.'%'
                : null;
            // Организация клиента: названия в реестре с кавычками в разных видах
            // (АО "МЛТ", ООО «Лифт-Сервис») — сравниваем без кавычек.
            $quotes = '[«»"“”„]';
            $orgNeedle = trim((string) preg_replace('/'.$quotes.'/u', '', $this->search));
            $likeOrg = mb_strlen($orgNeedle) >= 2 ? '%'.$orgNeedle.'%' : null;
            $innDigits = preg_match('/^\s*(\d{9,12})\s*$/', $this->search, $im) === 1 ? $im[1] : null;
            $orgMatch = function ($w, string $table) use ($likeOrg, $innDigits, $quotes) {
                $w->where(function ($o) use ($likeOrg, $innDigits, $quotes, $table) {
                    if ($likeOrg !== null) {
                        $o->whereRaw("regexp_replace({$table}.name, '{$quotes}', '', 'g') ilike ?", [$likeOrg])
                            ->orWhereRaw("regexp_replace(coalesce({$table}.registry_short_name, ''), '{$quotes}', '', 'g') ilike ?", [$likeOrg]);
                    }
                    if ($innDigits !== null) {
                        $o->orWhere("{$table}.inn", $innDigits);
                    }
                });
            };

            $query->where(function ($q) use ($like, $likeNoZeros, $likeDigits, $likeOrg, $innDigits, $quotes, $orgMatch) {
                // Базовые поля заявки.
                $q->where('internal_code', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like)
                    ->orWhere('client_email', 'ilike', $like)
                    ->orWhere('client_name', 'ilike', $like)
                    // Организация клиента: из письма/бота (client_company) …
                    ->when($likeOrg !== null, fn ($w) => $w->orWhereRaw("regexp_replace(coalesce(requests.client_company, ''), '{$quotes}', '', 'g') ilike ?", [$likeOrg]))
                    ->when($likeOrg !== null || $innDigits !== null, fn ($w) => $w
                        // … привязанная к заявке в реестре клиентов …
                        ->orWhereExists(function ($sub) use ($orgMatch) {
                            $sub->select(DB::raw(1))
                                ->from('organizations')
                                ->whereColumn('organizations.id', 'requests.organization_id')
                                ->where(fn ($w) => $orgMatch($w, 'organizations'));
                        })
                        // … или к адресу клиента (у заявки организация не проставлена).
                        ->orWhereExists(function ($sub) use ($orgMatch) {
                            $sub->select(DB::raw(1))
                                ->from('client_contacts')
                                ->join('organization_contact', 'organization_contact.client_contact_id', '=', 'client_contacts.id')
                                ->join('organizations as oc_org', 'oc_org.id', '=', 'organization_contact.organization_id')
                                ->whereRaw('lower(client_contacts.email) = lower(btrim(requests.client_email))')
                                ->where(fn ($w) => $orgMatch($w, 'oc_org'));
                        }))
                    // Номер заявки/КП из 1С.
                    ->orWhere('onec_number', 'ilike', $like)
                    ->when($likeNoZeros !== null, fn ($w) => $w->orWhere('onec_number', 'ilike', $likeNoZeros))
                    ->when($likeDigits !== null, fn ($w) => $w->orWhere('onec_number', 'ilike', $likeDigits))
                    // Позиции заявки — артикул / название (parsed_*).
                    // EXISTS-subquery вместо JOIN, чтобы не дублировать
                    // строки и не ломать пагинацию.
                    ->orWhereExists(function ($sub) use ($like) {
                        $sub->select(DB::raw(1))
                            ->from('request_items')
                            ->whereColumn('request_items.request_id', 'requests.id')
                            ->where('request_items.is_active', true)
                            ->where(function ($w) use ($like) {
                                $w->where('request_items.parsed_article', 'ilike', $like)
                                    ->orWhere('request_items.parsed_name', 'ilike', $like);
                            });
                    })
                    // M-SKU каталога через linked catalog_item_id.
                    ->orWhereExists(function ($sub) use ($like) {
                        $sub->select(DB::raw(1))
                            ->from('request_items')
                            ->join('catalog_items', 'catalog_items.id', '=', 'request_items.catalog_item_id')
                            ->whereColumn('request_items.request_id', 'requests.id')
                            ->where('request_items.is_active', true)
                            ->where('catalog_items.sku', 'ilike', $like);
                    })
                    // КП-коды (наши Quotation, КП-2026-NNNN).
                    ->orWhereExists(function ($sub) use ($like) {
                        $sub->select(DB::raw(1))
                            ->from('quotations')
                            ->whereColumn('quotations.request_id', 'requests.id')
                            ->where('quotations.internal_code', 'ilike', $like);
                    })
                    // Номер выставленного счёта (Invoice, «6847»).
                    ->orWhereExists(function ($sub) use ($like) {
                        $sub->select(DB::raw(1))
                            ->from('invoices')
                            ->whereColumn('invoices.request_id', 'requests.id')
                            ->where('invoices.invoice_number', 'ilike', $like);
                    })
                    // Номер отправленного КП/счёта из исходящих писем
                    // (outbound_quotes.document_number — реальные КП идут
                    // через детектор, не через внутренний редактор Quotation).
                    ->orWhereExists(function ($sub) use ($like) {
                        $sub->select(DB::raw(1))
                            ->from('outbound_quotes')
                            ->whereColumn('outbound_quotes.request_id', 'requests.id')
                            ->where('outbound_quotes.document_number', 'ilike', $like);
                    });
            });
        }

        // Плоский список с догрузкой по скроллу (infinite scroll). Группировку
        // по статусу убрали (путала оператора) — реальный статус виден чипом в
        // каждой строке. Тянем perPage строк в текущем порядке сортировки;
        // $total — для футера/empty-state, $hasMore — нужен ли sentinel догрузки.
        $total = (clone $query)->count();
        $rows = $query->take($this->perPage)->get();
        $hasMore = $rows->count() < $total;

        // Счётчики для filter-chips и left-list-nav.
        $countsBase = Request::query()
            ->when($this->position !== '', fn ($q) => $q->withPosition($this->position))
            ->when($this->delegatedOnly, fn ($q) => $q->whereExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('request_delegations')
                    ->whereColumn('request_delegations.request_id', 'requests.id')
                    ->where('request_delegations.acting_user_id', auth()->id())
                    ->whereNull('request_delegations.ended_at');
            }))
            ->when(! $this->delegatedOnly && $effectiveScope === 'mine', fn ($q) => $q->where('assigned_user_id', auth()->id()));

        // Bucket-counts: для верхней chip-row (активные / на паузе / закрытые / все).
        $openValues = array_map(
            fn (RequestStatus $s) => $s->value,
            array_filter(RequestStatus::cases(), fn (RequestStatus $s) => $s->isOpenForAssignment()),
        );
        $bucketCounts = [
            'active' => (clone $countsBase)
                ->whereIn('status', array_filter(
                    $openValues,
                    fn ($v) => $this->canSeeAll || $v !== RequestStatus::Pending->value,
                ))
                ->count(),
            'overdue' => (clone $countsBase)
                ->where('attention_level', 1)
                ->where('attention_reason', AttentionReason::SlaBreach->value)
                ->whereIn('status', array_filter(
                    $openValues,
                    fn ($v) => $this->canSeeAll || $v !== RequestStatus::Pending->value,
                ))
                ->count(),
            // «Клиент молчит» — истёкший дедлайн в статусах «мяч у клиента».
            'silence' => (clone $countsBase)
                ->where('attention_level', 1)
                ->where('attention_reason', AttentionReason::AwaitingClient->value)
                ->count(),
            'paused' => (clone $countsBase)
                ->where('status', RequestStatus::Paused->value)
                ->count(),
            'closed' => (clone $countsBase)
                ->whereIn('status', [
                    RequestStatus::ClosedWon->value,
                    RequestStatus::ClosedLost->value,
                ])
                ->count(),
            // «Наш отказ» — closed_lost по нашей инициативе, только активные
            // (не архивные) владельцы — чтобы «Все» = сумме по менеджерам.
            'refused' => (clone $countsBase)
                ->where('status', RequestStatus::ClosedLost->value)
                ->whereIn('closed_lost_reason', ClosedLostReason::ourInitiativeValues())
                ->whereHas('assignedUser', fn ($q) => $q->active())
                ->count(),
            'abandoned' => (clone $countsBase)
                ->tap(fn ($q) => $this->applyAbandonedFilter($q))
                ->count(),
            // Постпродажа: заказы со счётом/оплатой/успехом и непрочитанным
            // постпродажным письмом.
            'postsale' => (clone $countsBase)
                ->whereIn('status', $this->postSaleStatuses())
                ->where('attention_reason', AttentionReason::PostSale->value)
                ->whereNotNull('attention_required_at')
                ->count(),
            // «Все» = Активные + Закрытые + На паузе. Pending («в разборе» —
            // парсер ещё не извлёк позиции) исключаем всегда: он не входит ни в
            // одну из верхних корзин, иначе сумма не сходится (Все − активные −
            // закрытые − пауза = pending).
            'all' => (clone $countsBase)
                ->where('status', '!=', RequestStatus::Pending->value)
                ->count(),
        ];

        // Per-status counts внутри активного bucket'а — для уточняющих chip'ов.
        $statusCounts = [];
        foreach ($bucketStatuses as $sv) {
            $statusCounts[$sv] = (clone $countsBase)->where('status', $sv)->count();
        }

        // «Ждут КП · цены есть» — чип в строке статусов (перед «Согласован /
        // ждёт счёт») и разбивка «все / полностью / частично» для переключателя.
        $pricedAll = $this->bucketHasPreQuote($bucketStatuses)
            ? (clone $countsBase)->awaitingQuoteWithPrices()->count()
            : 0;
        $pricedCounts = $this->status === self::PRICED_STATUS && $pricedAll > 0
            ? [
                '' => $pricedAll,
                'full' => (clone $countsBase)->awaitingQuoteWithPrices('full')->count(),
                'partial' => (clone $countsBase)->awaitingQuoteWithPrices('partial')->count(),
            ]
            : [];

        // Левая навигация: queries «Все открытые», «Нераспределённые», «Мои».
        // Phase 2 saved views (KONE / возраст ≥ 7 / крупные клиенты) — disabled.
        $authId = auth()->id();
        $myAssigned = Request::query()
            ->where(function ($q) use ($authId) {
                $q->where('assigned_user_id', $authId)
                    ->orWhereExists(function ($sub) use ($authId) {
                        $sub->select(DB::raw(1))
                            ->from('request_delegations')
                            ->whereColumn('request_delegations.request_id', 'requests.id')
                            ->where('request_delegations.acting_user_id', $authId)
                            ->whereNull('request_delegations.ended_at');
                    });
            })
            ->whereIn('status', array_map(
                fn (RequestStatus $s) => $s->value,
                array_filter(RequestStatus::cases(), fn (RequestStatus $s) => $s->isOpenForAssignment()),
            ))
            ->count();
        // Постпродажа (мои): заказы текущего менеджера (вкл. активные
        // делегации) в статусах «счёт/оплата/успех», на которые пришло
        // постпродажное письмо и менеджер ещё не открыл карточку. Подсветка
        // в левой навигации.
        $myPostSale = Request::query()
            ->where(function ($q) use ($authId) {
                $q->where('assigned_user_id', $authId)
                    ->orWhereExists(function ($sub) use ($authId) {
                        $sub->select(DB::raw(1))
                            ->from('request_delegations')
                            ->whereColumn('request_delegations.request_id', 'requests.id')
                            ->where('request_delegations.acting_user_id', $authId)
                            ->whereNull('request_delegations.ended_at');
                    });
            })
            ->whereIn('status', $this->postSaleStatuses())
            ->where('attention_reason', AttentionReason::PostSale->value)
            ->whereNotNull('attention_required_at')
            ->count();

        // «Делегированные» — открытые заявки, временно открытые мне коллегой
        // через активную delegation (без своих). Пункт левой навигации виден
        // только когда счётчик > 0.
        $delegatedMine = Request::query()
            ->whereExists(function ($sub) use ($authId) {
                $sub->select(DB::raw(1))
                    ->from('request_delegations')
                    ->whereColumn('request_delegations.request_id', 'requests.id')
                    ->where('request_delegations.acting_user_id', $authId)
                    ->whereNull('request_delegations.ended_at');
            })
            ->whereIn('status', array_map(
                fn (RequestStatus $s) => $s->value,
                array_filter(RequestStatus::cases(), fn (RequestStatus $s) => $s->isOpenForAssignment()),
            ))
            ->count();

        // Counter «Нераспределённые» — только реально открытые (не closed_*).
        // Автозакрытые системой заявки имеют отдельный пул и не должны
        // подсвечивать этот счётчик.
        $unassigned = $this->canSeeAll
            ? Request::query()
                ->whereNull('assigned_user_id')
                ->whereIn('status', array_map(
                    fn (RequestStatus $s) => $s->value,
                    array_filter(RequestStatus::cases(), fn (RequestStatus $s) => ! $s->isTerminal()),
                ))
                ->count()
            : null;
        $allOpen = $this->canSeeAll
            ? Request::query()
                ->whereIn('status', array_map(
                    fn (RequestStatus $s) => $s->value,
                    array_filter(RequestStatus::cases(), fn (RequestStatus $s) => $s->isOpenForAssignment()),
                ))
                ->count()
            : null;

        // Автозакрытые системой заявки (parser_no_content + LLM verdict=close)
        // за последние 30 дней. Видят head_of_sales / director / admin /
        // secretary — ссылка ведёт на /dashboard/requests/auto-closed
        // где можно восстановить и запустить в работу.
        $autoClosed = (auth()->user()?->hasAnyRole(['head_of_sales', 'director', 'admin', 'secretary']))
            ? Request::query()
                ->whereNull('assigned_user_id')
                ->where('status', RequestStatus::ClosedLost->value)
                ->where('closed_lost_reason', ClosedLostReason::ParserNoContent->value)
                ->where('closed_at', '>=', now()->subDays(30))
                ->count()
            : null;

        // Phase: per-manager счётчик открытых заявок для секции «Команда»
        // в Aside. Только для canSeeAll. Один GROUP BY вместо N запросов.
        $managerOpenCounts = [];
        if ($this->canSeeAll) {
            // NB: отдельное имя ($mgrRows) — не затирать список $rows, который
            // уходит во view (иначе route('requests.show', $req) падает на
            // агрегатных строках без id). См. инцидент 2026-06-30.
            $mgrRows = Request::query()
                ->selectRaw('assigned_user_id, COUNT(*) AS cnt')
                ->whereNotNull('assigned_user_id')
                ->whereIn('status', array_map(
                    fn (RequestStatus $s) => $s->value,
                    array_filter(RequestStatus::cases(), fn (RequestStatus $s) => $s->isOpenForAssignment()),
                ))
                ->groupBy('assigned_user_id')
                ->get();
            foreach ($mgrRows as $r) {
                $managerOpenCounts[(int) $r->assigned_user_id] = (int) $r->cnt;
            }
        }

        return view('livewire.requests.pool', [
            'rows' => $rows,
            'total' => $total,
            'hasMore' => $hasMore,
            'effectiveScope' => $effectiveScope,
            'totals' => [
                // «Мои / Команда» в фильтр-баре показывают только открытые
                // (isOpenForAssignment), чтобы счётчики не «висели» после
                // массового закрытия заявок (например bulk-close-historic).
                'mine' => $myAssigned,
                'all' => $allOpen,
                'mine_open' => $myAssigned,
                'unassigned' => $unassigned,
                'all_open' => $allOpen,
                'auto_closed' => $autoClosed,
                'postsale_mine' => $myPostSale,
                'delegated_mine' => $delegatedMine,
            ],
            'statusCounts' => $statusCounts,
            'bucketCounts' => $bucketCounts,
            'pricedCounts' => $pricedCounts,
            'pricedAll' => $pricedAll,
            'bucketStatuses' => $bucketStatuses,
            'managerOpenCounts' => $managerOpenCounts,
        ]);
    }
}
