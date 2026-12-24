<?php

namespace App\Livewire\QuoteParts;

use App\Jobs\QuoteParts\SyncQuotePartsPoolJob;
use App\Models\QuotePartsPoolItem;
use App\Services\Procurement\PriceRefreshCandidates;
use App\Services\QuoteParts\QuotePartsClient;
use App\Services\QuoteParts\QuotePartsPoolService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * Раздел «QuoteParts» (на время тестирования платформы): тот же пул, что «К актуализации»
 * в «Снабжении», с выбором группы позиций для передачи в QuoteParts, и сами переданные
 * позиции со статусом из QuoteParts. Доступ — директорат и админ.
 */
class Index extends Component
{
    use \Livewire\WithPagination;

    public const PER_PAGE = 50;

    // По умолчанию — «Актуализация цен» (решение заказчика 12.11.2026): там ежедневная работа снабжения.
    #[Url(except: 'offers')]
    public string $tab = 'offers';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public int $perPage = self::PER_PAGE;

    /** Сколько позиций пула показано (пул бывает в тысячи позиций — частями). */
    public int $poolShown = 200;

    /** @var array<int|string, bool> catalog_item_id => отмечено (вкладка кандидатов) */
    public array $selected = [];

    /** @var array<int|string, bool> pool item id => отмечено (вкладка «В QuoteParts») */
    public array $selectedPool = [];

    public function mount(): void
    {
        // Раздел открыт всем (23.10.2026); вход в кабинет поставщика — отдельно, директорат и админ.
        abort_unless(auth()->check(), 403);
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['candidates', 'pool', 'suppliers', 'offers', 'pricelists', 'results', 'questions', 'letters', 'support', 'prices', 'groups', 'pilot'], true) ? $tab : 'offers';
        $this->perPage = self::PER_PAGE;
        $this->resetPage('sp');
    }

    public function updatedSearch(): void
    {
        $this->perPage = self::PER_PAGE;
        $this->resetPage('sp');
    }

    public function loadMore(): void
    {
        $this->perPage += self::PER_PAGE;
    }

    /** Кандидаты: причина в списке — '' все, 1 «на складе, цены нет», 2 «регулярный спрос». */
    #[Url(as: 'why', except: '')]
    public string $reason = '';

    /** Кандидаты: группа товара из карточки (SupplyGroup); '' — все. */
    #[Url(as: 'sg', except: '')]
    public string $supplyGroup = '';

    /** @var list<int> кандидаты с раскрытыми ценами рынка */
    public array $openMarkets = [];

    /** @var list<int> кандидаты с раскрытой карточкой товара каталога */
    public array $openCards = [];

    /** Все кандидаты до фильтров по причине и группе (поиск — учтён). @return list<array<string, mixed>> */
    #[Computed]
    public function allCandidates(): array
    {
        $rows = app(PriceRefreshCandidates::class)->list();
        $search = trim($this->search);

        if ($search !== '') {
            $rows = array_values(array_filter($rows,
                fn ($r) => mb_stripos($r['sku'].' '.$r['name'].' '.(string) $r['brand'], $search) !== false));
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    #[Computed]
    public function candidates(): array
    {
        return array_values(array_filter($this->allCandidates, fn ($r) => ($this->reason === '' || (string) $r['priority'] === $this->reason)
            && ($this->supplyGroup === '' || in_array($this->supplyGroup, $this->candidateGroups[$r['cid']] ?? [], true))));
    }

    /** @return array<int, list<string>> позиция => коды групп товара из карточки (по всем кандидатам) */
    #[Computed]
    public function candidateGroups(): array
    {
        return app(\App\Services\Catalog\SupplyGroupService::class)->groupsFor(array_column($this->allCandidates, 'cid'));
    }

    /** @return array<string, int> группа => кандидатов (с учётом фильтра по причине) */
    #[Computed]
    public function candidateGroupCounts(): array
    {
        $out = array_fill_keys(\App\Models\SupplyGroup::codes(), 0);
        foreach ($this->allCandidates as $r) {
            if ($this->reason !== '' && (string) $r['priority'] !== $this->reason) {
                continue;
            }
            foreach ($this->candidateGroups[$r['cid']] ?? [] as $code) {
                if (isset($out[$code])) {
                    $out[$code]++;
                }
            }
        }

        return array_filter($out);
    }

    public function setReason(string $reason): void
    {
        $this->reason = in_array($reason, ['1', '2'], true) && $this->reason !== $reason ? $reason : '';
        $this->perPage = self::PER_PAGE;
    }

    public function setSupplyGroup(string $code): void
    {
        $this->supplyGroup = in_array($code, \App\Models\SupplyGroup::codes(), true) && $this->supplyGroup !== $code ? $code : '';
        $this->perPage = self::PER_PAGE;
    }

    /**
     * Показанные кандидаты — как в «Работе с ценами» IQOT (заказчик, 16.12.2026): группы товара, последняя закупка 1С
     * (от неё рассчитана цена каталога), когда цена каталога менялась, цены рынка IQOT (медиана, лучшая, сколько цен).
     *
     * @return array<int, array{groups: list<string>, last: ?\App\Models\CatalogSupplierPrice, priced_at: mixed, market: ?array}>
     */
    #[Computed]
    public function candidateInfo(): array
    {
        $cids = array_column(array_slice($this->candidates, 0, $this->perPage), 'cid');
        if ($cids === []) {
            return [];
        }
        $last = \App\Models\CatalogSupplierPrice::query()->whereIn('catalog_item_id', $cids)->where('kind', \App\Models\CatalogSupplierPrice::KIND_LAST)
            ->orderBy('priced_at')->get()->keyBy('catalog_item_id');
        $changed = \App\Models\CatalogPriceChange::query()->whereIn('catalog_item_id', $cids)->whereColumn('new_price', '!=', 'old_price')
            ->groupBy('catalog_item_id')->selectRaw('catalog_item_id, max(changed_at) as at')->pluck('at', 'catalog_item_id');
        $cats = \App\Models\CatalogItem::query()->whereIn('id', $cids)->get()->keyBy('id');
        $mons = \App\Models\IqotMonitoringItem::query()->whereIn('catalog_item_id', $cids)->get()->keyBy('catalog_item_id');
        $poss = \App\Models\IqotPosition::query()->whereIn('catalog_item_id', $cids)->whereNotNull('report')->get()->keyBy('catalog_item_id');
        $out = [];
        foreach ($cids as $cid) {
            $market = null;
            if (($cat = $cats[$cid] ?? null) && (isset($mons[$cid]) || isset($poss[$cid]))) {
                $pos = $poss[$cid] ?? null;
                $pos?->setRelation('catalogItem', $cat);
                $m = \App\Services\Iqot\IqotMarket::for($cat, $pos, $mons[$cid] ?? null);
                $market = $m['offers'] > 0 ? $m : null;
            }
            $out[$cid] = [
                'groups' => array_values(array_filter(array_map(fn ($c) => \App\Models\SupplyGroup::label($c), $this->candidateGroups[$cid] ?? []))),
                'last' => $last[$cid] ?? null,
                'priced_at' => $changed[$cid] ?? null,
                'market' => $market,
                // Закупочная цена карточки (с НДС, как цена каталога).
                'purchase' => ($cat = $cats[$cid] ?? null) && is_numeric($cat->purchase_price) && (float) $cat->purchase_price > 0 ? (float) $cat->purchase_price : null,
            ];
        }

        return $out;
    }

    /** Раскрыть / свернуть цены рынка IQOT под строкой кандидата. */
    public function toggleMarket(int $cid): void
    {
        $this->openMarkets = in_array($cid, $this->openMarkets, true)
            ? array_values(array_diff($this->openMarkets, [$cid]))
            : [...$this->openMarkets, $cid];
    }

    /** @return array<int, array{market: array, mon: ?\App\Models\IqotMonitoringItem, pos: ?\App\Models\IqotPosition}> */
    #[Computed]
    public function candidateMarkets(): array
    {
        $cids = array_values(array_map('intval', $this->openMarkets));
        if ($cids === []) {
            return [];
        }
        $cats = \App\Models\CatalogItem::query()->whereIn('id', $cids)->get()->keyBy('id');
        $mons = \App\Models\IqotMonitoringItem::query()->whereIn('catalog_item_id', $cids)->get()->keyBy('catalog_item_id');
        $poss = \App\Models\IqotPosition::query()->whereIn('catalog_item_id', $cids)->whereNotNull('report')->get()->keyBy('catalog_item_id');
        $out = [];
        foreach ($cids as $cid) {
            if (! ($cat = $cats[$cid] ?? null)) {
                continue;
            }
            $pos = $poss[$cid] ?? null;
            $pos?->setRelation('catalogItem', $cat);
            $out[$cid] = ['market' => \App\Services\Iqot\IqotMarket::for($cat, $pos, $mons[$cid] ?? null), 'mon' => $mons[$cid] ?? null, 'pos' => $pos];
        }

        return $out;
    }

    /** Карточка товара каталога под строкой — как в «Снабжении» и на странице IQOT. */
    public function toggleCard(int $cid): void
    {
        $this->openCards = in_array($cid, $this->openCards, true)
            ? array_values(array_diff($this->openCards, [$cid]))
            : [...$this->openCards, $cid];
        unset($this->productCards);
    }

    public function isCardOpen(int $cid): bool
    {
        return in_array($cid, $this->openCards, true);
    }

    /** @return array<int, array{cat: \App\Models\CatalogItem, pc: ?\App\Models\CatalogPriceChange, history: ?array}> */
    #[Computed]
    public function productCards(): array
    {
        $ids = array_values(array_unique(array_map('intval', $this->openCards)));
        if ($ids === []) {
            return [];
        }
        $cats = \App\Models\CatalogItem::query()->whereIn('id', $ids)->get()->keyBy('id');
        $pcs = \App\Models\CatalogPriceChange::query()->whereIn('catalog_item_id', $ids)
            ->orderByDesc('changed_at')->orderByDesc('id')->get()->unique('catalog_item_id')->keyBy('catalog_item_id');
        $history = app(\App\Services\Supplier\CatalogSupplierHistoryService::class)->forCatalogIds($ids);
        $out = [];
        foreach ($ids as $id) {
            if (isset($cats[$id])) {
                $out[$id] = ['cat' => $cats[$id], 'pc' => $pcs[$id] ?? null, 'history' => $history[$id] ?? null];
            }
        }

        return $out;
    }

    /** @return array<int, QuotePartsPoolItem> catalog_item_id => позиция пула */
    #[Computed]
    public function poolByCatalogId(): array
    {
        // Только для показанных кандидатов: весь пул (тысячи позиций) не грузим.
        $cids = array_column(array_slice($this->candidates, 0, $this->perPage), 'cid');

        return QuotePartsPoolItem::query()->inPool()->whereIn('catalog_item_id', $cids)->get()->keyBy('catalog_item_id')->all();
    }

    /**
     * Движение по показанным позициям в QuoteParts: предложения, вопросы, отказы (артикул => сводка).
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function activity(): array
    {
        $skus = match ($this->tab) {
            'candidates' => array_column(array_slice($this->candidates, 0, $this->perPage), 'sku'),
            'pool' => $this->poolItems->pluck('sku')->all(),
            default => [],
        };

        return app(\App\Services\QuoteParts\QuotePartsSkuActivity::class)->for($skus);
    }

    public function showMorePool(): void
    {
        $this->poolShown += 200;
        unset($this->poolItems);
    }

    #[Computed]
    public function poolItems()
    {
        $search = trim($this->search);

        return QuotePartsPoolItem::query()->inPool()
            ->with('catalogItem:id,sku,name,brand')
            ->when($search !== '', fn ($q) => $q->whereHas('catalogItem', fn ($c) => $c
                ->where('sku', 'ilike', '%'.$search.'%')->orWhere('name', 'ilike', '%'.$search.'%')))
            ->orderByRaw("case status when 'paused' then 0 when 'error' then 1 when 'pending' then 2 else 3 end")
            ->orderBy('sku')
            ->limit($this->poolShown)
            ->get();
    }

    /** @return array<string, int> */
    #[Computed]
    public function poolCounts(): array
    {
        return QuotePartsPoolItem::query()->inPool()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
    }

    /** Свежие (7 дней) действующие предложения поставщиков — счётчик вкладки «Актуализация цен». */
    #[Computed]
    public function freshOffersCount(): int
    {
        return \App\Models\QuotePartsOffer::query()->usable()
            ->where(fn ($q) => $q->where('remote_updated_at', '>=', now()->subDays(7))->orWhere('created_at', '>=', now()->subDays(7)))
            ->count();
    }

    /** Позиции с открытыми вопросами поставщиков — счётчик вкладки «Вопросы поставщиков». */
    #[Computed]
    public function openQuestionsCount(): int
    {
        // Минуту — из кэша, у каждого свой (по умолчанию — его запросы): счётчик в шапке пересчитывался на каждое переключение вкладки, а читает он все
        // запросы с перепиской (24.12.2026).
        return (int) \Illuminate\Support\Facades\Cache::remember('qp-open-questions-count-'.auth()->id(), 60,
            fn () => app(\App\Livewire\QuoteParts\SupplierQuestions::class)->items()->where('open', '>', 0)->count());
    }

    /** Счётчик вкладки «К актуализации»: на ней самой — по фильтрам, на остальных — все, минуту из кэша. */
    #[Computed]
    public function candidatesCount(): int
    {
        return $this->tab === 'candidates' ? count($this->candidates)
            : (int) \Illuminate\Support\Facades\Cache::remember('qp-candidates-count', 60, fn () => count(app(PriceRefreshCandidates::class)->list()));
    }

    /**
     * Письма на support@, ждущие ответа, — счётчик вкладки «Поддержка». Из QuoteParts, поэтому на пару
     * минут в кэш (раздел перерисовывается на каждый клик); QuoteParts не ответил — без счётчика.
     */
    /** Ключ кэша счётчика «Письма без запроса» (сбрасывается после привязки/отклонения). */
    public const LETTERS_CACHE = 'qp-unmatched-letters-count';

    /** Письма, которые QuoteParts не привязал к запросу сам (вкладка «Письма без запроса»); null — QuoteParts не ответил. */
    #[Computed]
    public function lettersCount(): ?int
    {
        $n = \Illuminate\Support\Facades\Cache::remember(self::LETTERS_CACHE, 60, function () {
            try {
                return count(app(\App\Services\QuoteParts\QuotePartsClient::class)->inboundLetters());
            } catch (\Throwable) {
                return -1;
            }
        });

        return $n >= 0 ? $n : null;
    }

    #[\Livewire\Attributes\On('qp-letters-changed')]
    public function lettersChanged(): void
    {
        \Illuminate\Support\Facades\Cache::forget(self::LETTERS_CACHE);
        unset($this->lettersCount);
    }

    #[Computed]
    public function supportWaitingCount(): ?int
    {
        // -1 — QuoteParts не ответил (null кэш не хранит, и каждый клик ждал бы таймаут).
        $n = \Illuminate\Support\Facades\Cache::remember(\App\Livewire\QuoteParts\SupportRequests::WAITING_CACHE, 120, function () {
            try {
                return collect(app(\App\Services\QuoteParts\QuotePartsClient::class)->supportConversations())
                    ->filter(fn ($c) => \App\Livewire\QuoteParts\SupportRequests::waiting($c))->count();
            } catch (\Throwable) {
                return -1;
            }
        });

        return $n >= 0 ? $n : null;
    }

    /** Поставщики, приглашённые в QuoteParts (приглашают из карточки поставщика). */
    private function invitedSuppliersQuery(): \Illuminate\Database\Eloquent\Builder
    {
        // Архивные (07.11.2026) — только в реестре с фильтром «Архив».
        return \App\Models\Supplier::query()->whereNotNull('quoteparts_link_id')->notArchived();
    }

    /** Сколько поставщиков (связей QuoteParts) приглашено — счётчик вкладки, без загрузки списка. */
    #[Computed]
    public function invitedGroupsCount(): int
    {
        return $this->invitedSuppliersQuery()->distinct()->count('quoteparts_link_id');
    }

    /**
     * Приглашённые поставщики группами: одна связь QuoteParts (организация) — одна строка со
     * всеми её адресами. Статус и комментарий у связи общие. Поиск (по названию организации,
     * имени, адресу, контакту) и страницы — в базе: поставщиков сотни, адресов тысячи.
     *
     * @return \Illuminate\Pagination\LengthAwarePaginator<int, array{name:string, edit_url:string, status:?string, comment:?string, invited_at:mixed, suppliers:\Illuminate\Support\Collection}>
     */
    #[Computed]
    public function invitedGroups()
    {
        $search = trim($this->search);
        $like = '%'.addcslashes($search, '%_\\').'%';

        $page = $this->invitedSuppliersQuery()
            ->when($search !== '', fn ($q) => $q->whereIn('quoteparts_link_id', $this->invitedSuppliersQuery()
                ->select('quoteparts_link_id')
                ->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like)->orWhere('contact_person', 'ilike', $like)
                    ->orWhereIn('supplier_organization_id', \App\Models\SupplierOrganization::query()->select('id')->where('name', 'ilike', $like)))))
            ->selectRaw('quoteparts_link_id')
            ->groupBy('quoteparts_link_id')
            // Сначала ждущие решения: обсуждение условий, затем приглашённые, затем активные; внутри — свежие.
            ->orderByRaw("min(case quoteparts_status when 'terms_discussed' then 0 when 'invited' then 1 when 'active' then 2 else 3 end)")
            ->orderByRaw('max(quoteparts_invited_at) desc nulls last')
            ->orderBy('quoteparts_link_id')
            ->paginate(self::PER_PAGE, pageName: 'sp');

        $linkIds = $page->getCollection()->pluck('quoteparts_link_id')->all();
        $rowsByLink = $this->invitedSuppliersQuery()->whereIn('quoteparts_link_id', $linkIds)
            ->orderByRaw("case quoteparts_status when 'terms_discussed' then 0 when 'invited' then 1 when 'active' then 2 else 3 end")
            ->orderByDesc('quoteparts_invited_at')
            ->get(['id', 'name', 'email', 'contact_person', 'language', 'supplier_organization_id', 'quoteparts_link_id', 'quoteparts_status', 'quoteparts_invited_at', 'quoteparts_comment'])
            ->groupBy('quoteparts_link_id');

        $orgs = \App\Models\SupplierOrganization::query()
            ->whereIn('id', $rowsByLink->flatten()->pluck('supplier_organization_id')->filter()->unique())->pluck('name', 'id');

        return $page->setCollection(collect($linkIds)
            ->map(fn ($id) => $rowsByLink->get($id))
            ->filter()
            ->map(function ($rows) use ($orgs) {
                $first = $rows->sortBy('quoteparts_invited_at')->first();

                return [
                    'name' => (string) ($orgs[$first->supplier_organization_id] ?? null ?: $first->name ?: $first->email),
                    // Куда вести на редактирование: карточка организации, без неё — карточка адреса.
                    'edit_url' => ($orgId = $rows->pluck('supplier_organization_id')->filter()->first())
                        ? route('suppliers.card', $orgId)
                        : route('suppliers.registry-edit', $first),
                    'status' => $rows->first()->quoteparts_status,
                    'comment' => $rows->pluck('quoteparts_comment')->filter()->first(),
                    'invited_at' => $rows->min('quoteparts_invited_at'),
                    'suppliers' => $rows->sortBy('quoteparts_invited_at')->values(),
                ];
            })
            ->values());
    }

    /**
     * Ссылка для входа в личный кабинет поставщика от имени этого адреса — в буфер обмена
     * (страница копирует её сама). Живёт 2 часа; каждую выдачу QuoteParts пишет в журнал.
     */
    public function accessLink(int $supplierId, QuotePartsClient $client): ?string
    {
        abort_unless(auth()->user()?->hasAnyRole(['director', 'admin']), 403);
        $s = \App\Models\Supplier::query()->whereNotNull('quoteparts_link_id')->findOrFail($supplierId);
        try {
            $r = $client->supplierAccessLink($s->quotepartsKey(), (string) $s->email, auth()->user()->name);
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: mb_substr($e->getMessage(), 0, 300));

            return null;
        }
        \Illuminate\Support\Facades\Log::info('QuoteParts supplier cabinet link copied', ['user_id' => auth()->id(), 'supplier_id' => $s->id, 'email' => $r['email'] ?? $s->email]);

        return (string) $r['url'];
    }

    public function refreshSupplierStatuses(\App\Services\QuoteParts\QuotePartsSupplierService $service): void
    {
        try {
            $n = $service->refreshStatuses();
        } catch (Throwable) {
            $n = 0;
        }
        unset($this->invitedGroups, $this->invitedGroupsCount);
        $this->dispatch('toast', type: 'success', message: 'Статусы поставщиков обновлены'.($n ? ': '.$n : '').'.');
    }

    /* ----------------------------- Пилот ----------------------------------- */

    #[Computed]
    public function pilotSwitchedOn(): bool
    {
        return \App\Services\QuoteParts\QuotePartsPilot::switchedOn();
    }

    /** Кто может участвовать: те, кто отправляет запросы поставщикам. */
    #[Computed]
    public function pilotCandidates()
    {
        return \App\Models\User::query()
            ->whereNull('archived_at')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['manager', 'head_of_sales', 'procurement', 'director', 'admin']))
            ->orderByDesc('quoteparts_pilot')->orderBy('name')
            ->get(['id', 'name', 'email', 'quoteparts_pilot', 'quoteparts_mirror']);
    }

    /** Куда приходят копии переписки: личный ящик сотрудника, иначе адрес входа. */
    #[Computed]
    public function mirrorAddresses(): array
    {
        $personal = \App\Models\Mailbox::query()
            ->where('type', \App\Enums\MailboxType::Personal->value)->where('is_active', true)
            ->whereIn('owner_user_id', $this->pilotCandidates->pluck('id'))
            ->orderBy('id')->get(['owner_user_id', 'email'])
            ->unique('owner_user_id')->pluck('email', 'owner_user_id');

        return $this->pilotCandidates->mapWithKeys(fn ($u) => [$u->id => (string) ($personal[$u->id] ?? $u->email)])->all();
    }

    /**
     * Дублирование переписки — настройка сотрудника, а не запроса: ответы поставщиков
     * по всем его запросам через QuoteParts приходят ему копией, ответ на копию уходит поставщику.
     */
    public function togglePilotMirror(int $userId): void
    {
        $user = \App\Models\User::findOrFail($userId);
        $user->forceFill(['quoteparts_mirror' => ! $user->quoteparts_mirror])->save();
        unset($this->pilotCandidates);
    }

    /** Поставщики, принявшие приглашение, — запросы через QuoteParts у всех сотрудников. */
    #[Computed]
    public function routingOn(): bool
    {
        return \App\Services\QuoteParts\QuotePartsRouting::enabled();
    }

    #[Computed]
    public function routedSuppliers()
    {
        return \App\Models\Supplier::query()->where('quoteparts_status', 'active')->with('organization:id,name')->orderBy('name')->get(['id', 'name', 'email', 'supplier_organization_id']);
    }

    /** Ящики «Почты», куда приходят сообщения поставщиков из переписки QuoteParts. */
    public const MIRROR_SETTING = 'quoteparts.conversation_mailboxes';

    /** @var list<string> */
    public array $mirrorMailboxes = [];

    public bool $mirrorLoaded = false;

    /** Ящик внесистемных в QuoteParts (orders@): состояние из API, грузится при открытии вкладки. */
    public ?array $offsystemBox = null;

    public bool $offsystemLoaded = false;

    public function loadOffsystem(\App\Services\QuoteParts\QuotePartsClient $client): void
    {
        try {
            $this->offsystemBox = $client->offsystemMailbox();
        } catch (\Throwable $e) {
            $this->offsystemBox = ['connected' => false, 'load_error' => mb_substr($e->getMessage(), 0, 200)];
        }
        $this->offsystemLoaded = true;
    }

    /** Код, который Яндекс показал после входа (приложение mzCorp настроено на verification_code). */
    public string $offsystemCode = '';

    public ?string $offsystemMessage = null;

    /**
     * Код подтверждения Яндекса → токены → в QuoteParts (там проверка входа под ящиком).
     * В mzCorp ящик не заводим и токены не храним.
     */
    public function connectOffsystemCode(\App\Services\Mail\YandexOAuthService $oauth, \App\Services\QuoteParts\QuotePartsClient $client): void
    {
        $code = preg_replace('/\s+/', '', $this->offsystemCode) ?? '';
        $this->offsystemCode = '';
        if ($code === '') {
            $this->offsystemMessage = 'Вставьте код, который показал Яндекс.';

            return;
        }
        $address = (string) config('services.quoteparts.offsystem_mailbox');
        try {
            $tokens = $oauth->exchangeCode($code);
            if (empty($tokens['refresh_token'])) {
                throw new \RuntimeException('Яндекс не выдал refresh-токен.');
            }
            $this->offsystemBox = $client->connectOffsystemMailbox([
                'address' => $address,
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'expires_in' => max(60, (int) now()->diffInSeconds($tokens['expires_at'])),
            ]);
            $this->offsystemMessage = "Ящик {$address} подключён к QuoteParts через Яндекс.";
            \Illuminate\Support\Facades\Log::info('QuoteParts offsystem mailbox connected', ['address' => $address, 'user_id' => auth()->id()]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('QuoteParts offsystem mailbox connect failed', ['address' => $address, 'error' => $e->getMessage()]);
            $this->offsystemMessage = "Ящик {$address} не подключён: ".mb_substr($e->getMessage(), 0, 300).' Код одноразовый — получите новый.';
        }
    }

    #[Computed]
    public function offsystemSuppliers()
    {
        return \App\Models\Supplier::query()->where('quoteparts_offsystem', true)->with('organization:id,name')->orderBy('name')->get(['id', 'name', 'email', 'supplier_organization_id']);
    }

    #[Computed]
    public function mailboxOptions()
    {
        return \App\Models\Mailbox::query()->where('is_active', true)->with('owner:id,name')
            ->orderByRaw("case when type = 'shared' then 0 else 1 end")->orderBy('email')->get(['id', 'email', 'type', 'owner_user_id']);
    }

    public function loadMirror(): void
    {
        $this->mirrorMailboxes = array_values((array) app_setting(self::MIRROR_SETTING, ['info@myzip.ru']));
        $this->mirrorLoaded = true;
    }

    public function saveMirror(\App\Services\Settings\SettingsService $settings, \App\Services\QuoteParts\QuotePartsClient $client): void
    {
        $valid = $this->mailboxOptions->pluck('email')->map(fn ($e) => mb_strtolower($e))->all();
        $emails = array_values(array_intersect(array_map('mb_strtolower', $this->mirrorMailboxes), $valid));
        try {
            $client->setConversationMirror($emails);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'QuoteParts не ответил: '.mb_substr($e->getMessage(), 0, 200));

            return;
        }
        $settings->set(self::MIRROR_SETTING, $emails, \App\Models\AppSetting::TYPE_JSON, auth()->id(), 'QuoteParts: ящики «Почты» для сообщений поставщиков из переписки');
        $this->mirrorMailboxes = $emails;
        $this->dispatch('toast', type: 'success', message: $emails === [] ? 'Сообщения поставщиков в «Почту» больше не приходят.' : 'Сообщения поставщиков будут приходить в: '.implode(', ', $emails).'.');
    }

    public function toggleRouting(\App\Services\Settings\SettingsService $settings): void
    {
        $on = ! (bool) app_setting(\App\Services\QuoteParts\QuotePartsRouting::SETTING, true);
        $settings->set(\App\Services\QuoteParts\QuotePartsRouting::SETTING, $on, \App\Models\AppSetting::TYPE_BOOL, auth()->id(),
            'QuoteParts: поставщикам, принявшим приглашение, запросы через платформу');
        unset($this->routingOn);
        $this->dispatch('toast', type: 'success', message: $on ? 'Принявшим приглашение запросы идут через QuoteParts.' : 'Всем поставщикам — снова письмом.');
    }

    public function togglePilotSwitch(\App\Services\Settings\SettingsService $settings): void
    {
        $on = ! $this->pilotSwitchedOn;
        $settings->set(\App\Services\QuoteParts\QuotePartsPilot::SETTING, $on, \App\Models\AppSetting::TYPE_BOOL, auth()->id(),
            'QuoteParts: канал «Запрос через QuoteParts» для участников пилота');
        unset($this->pilotSwitchedOn);
        $this->dispatch('toast', type: 'success', message: $on ? 'QuoteParts включён для участников пилота.' : 'QuoteParts выключен: все работают как раньше.');
    }

    public function togglePilotUser(int $userId): void
    {
        $user = \App\Models\User::findOrFail($userId);
        $user->forceFill(['quoteparts_pilot' => ! $user->quoteparts_pilot])->save();
        unset($this->pilotCandidates);
    }

    #[Computed]
    public function configured(): bool
    {
        return app(QuotePartsClient::class)->isConfigured();
    }

    /** Отметить показанные: и уже переданные в пул — по ним тоже запрашивают цены (11.11.2026). */
    public function selectShown(): void
    {
        foreach (array_slice($this->candidates, 0, $this->perPage) as $row) {
            $this->selected[$row['cid']] = true;
        }
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->selectedPool = [];
    }

    /** Отмеченные позиции вкладки — в панель «Запрос цен» (PriceRequest). */
    public function requestPrices(): void
    {
        $cids = $this->tab === 'pool'
            ? QuotePartsPoolItem::query()->whereIn('id', array_map('intval', array_keys(array_filter($this->selectedPool))))
                ->pluck('catalog_item_id')->map(fn ($v) => (int) $v)->all()
            : array_map('intval', array_keys(array_filter($this->selected)));
        if ($cids !== []) {
            $this->dispatch('qp-price-request', cids: $cids)->to(PriceRequest::class);
        }
    }

    #[\Livewire\Attributes\On('qp-price-request-sent')]
    public function afterPriceRequest(): void
    {
        $this->selected = [];
        $this->selectedPool = [];
        unset($this->activity);
    }

    public function transfer(QuotePartsPoolService $pool): void
    {
        $ids = array_map('intval', array_keys(array_filter($this->selected)));
        if ($ids === []) {
            return;
        }

        $result = $pool->add($ids, auth()->user());
        SyncQuotePartsPoolJob::dispatch();

        $this->selected = [];
        unset($this->poolByCatalogId, $this->poolItems, $this->poolCounts);
        $this->dispatch('toast', type: 'success', message: 'В QuoteParts передаётся позиций: '.$result['added']
            .($result['already'] ? ', уже были в пуле: '.$result['already'] : '').'. Статус обновится через минуту.');
    }

    public function remove(QuotePartsPoolService $pool): void
    {
        $ids = array_map('intval', array_keys(array_filter($this->selectedPool)));
        if ($ids === []) {
            return;
        }

        try {
            $n = $pool->remove($ids);
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'QuoteParts не ответил: '.mb_substr($e->getMessage(), 0, 200));

            return;
        }

        $this->selectedPool = [];
        unset($this->poolByCatalogId, $this->poolItems, $this->poolCounts);
        $this->dispatch('toast', type: 'success', message: 'Убрано из QuoteParts: '.$n.'. История там сохраняется.');
    }

    /**
     * Решение по позициям на паузе (существенно изменилась карточка) прямо из пула, без похода в
     * QuoteParts (10.11.2026). Тот же товар — в работу, цены поставщиков в силе; другой товар — в
     * работу с новой версией, прежние цены в историю; снять с работы — в архив QuoteParts.
     */
    public const PAUSE_DECISIONS = [
        'same_product' => ['Тот же товар', 'Описание уточнили, товар прежний. Позиция вернётся в работу, полученные цены останутся в силе.'],
        'new_product' => ['Другой товар', 'Под кодом теперь другой товар. Позиция вернётся в работу, прежние цены уйдут в историю, запрашиваем заново.'],
        'retire' => ['Снять с работы', 'Позиция уйдёт в архив QuoteParts, запросы по ней не отправляются.'],
    ];

    /** @param  int|null  $rowId  одна строка пула; null — все отмеченные, что на паузе */
    public function decidePaused(string $decision, ?int $rowId = null): void
    {
        if (! isset(self::PAUSE_DECISIONS[$decision])) {
            return;
        }
        $ids = $rowId !== null ? [$rowId] : array_map('intval', array_keys(array_filter($this->selectedPool)));
        $rows = QuotePartsPoolItem::query()->whereIn('id', $ids)->where('status', QuotePartsPoolItem::STATUS_PAUSED)->get();
        if ($rows->isEmpty()) {
            $this->dispatch('toast', type: 'error', message: 'Среди отмеченных нет позиций на паузе.');

            return;
        }

        try {
            $result = collect(app(\App\Services\QuoteParts\QuotePartsClient::class)->decideItems(
                $rows->map(fn ($r) => ['code' => $r->sku, 'decision' => $decision])->values()->all(),
                auth()->user()?->name,
            ))->keyBy('code');
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'QuoteParts не ответил: '.mb_substr($e->getMessage(), 0, 200));

            return;
        }

        $done = 0;
        $errors = [];
        foreach ($rows as $row) {
            $r = $result->get($row->sku);
            if (isset($r['status'])) {
                $row->forceFill([
                    'status' => $r['status'],
                    'remote_version' => $r['version'] ?? $row->remote_version,
                    'pause_reasons' => $r['status'] === QuotePartsPoolItem::STATUS_PAUSED ? $row->pause_reasons : null,
                ])->save();
            }
            if (isset($r['error'])) {
                $errors[] = $row->sku.': '.$r['error'];
            } elseif ($r !== null) {
                $done++;
            }
        }
        \Illuminate\Support\Facades\Log::info('QuoteParts paused items decided', [
            'decision' => $decision, 'skus' => $rows->pluck('sku')->all(), 'done' => $done, 'errors' => $errors, 'user_id' => auth()->id(),
        ]);

        $this->selectedPool = [];
        unset($this->poolByCatalogId, $this->poolItems, $this->poolCounts);
        $this->dispatch('toast', type: $errors === [] ? 'success' : 'error',
            message: self::PAUSE_DECISIONS[$decision][0].' — позиций: '.$done.($errors !== [] ? '. Не прошло: '.implode('; ', $errors) : '.'));
    }

    /**
     * «Просмотрено»: изменения карточки позиции в работе увидели — убрать пометку. С 10.11.2026
     * существенные изменения не ставят позицию на паузу, а копятся пометкой до просмотра.
     */
    public function dismissChange(int $rowId): void
    {
        $row = QuotePartsPoolItem::query()->whereKey($rowId)->where('status', '!=', QuotePartsPoolItem::STATUS_PAUSED)->first();
        if ($row === null) {
            return;
        }
        \Illuminate\Support\Facades\Log::info('QuoteParts pool change seen', ['sku' => $row->sku, 'reasons' => $row->pause_reasons, 'user_id' => auth()->id()]);
        $row->forceFill(['pause_reasons' => null])->save();
        unset($this->poolItems);
    }

    public function refreshStatuses(QuotePartsPoolService $pool): void
    {
        SyncQuotePartsPoolJob::dispatch();
        $n = 0;
        try {
            $n = $pool->refreshPausedStatuses();
        } catch (Throwable) {
        }
        unset($this->poolByCatalogId, $this->poolItems, $this->poolCounts);
        $this->dispatch('toast', type: 'success', message: $n > 0 ? 'Статусы обновлены: '.$n.'.' : 'Статусы актуальны; недошедшие позиции отправятся повторно.');
    }

    public function render()
    {
        return view('livewire.quoteparts.index');
    }
}
