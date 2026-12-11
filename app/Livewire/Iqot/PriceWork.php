<?php

namespace App\Livewire\Iqot;

use App\Livewire\QuoteParts\PriceRequest;
use App\Models\CatalogItem;
use App\Models\CatalogSupplierPrice;
use App\Models\IqotMonitoringFeedback;
use App\Models\IqotMonitoringItem;
use App\Models\IqotPosition;
use App\Models\PriceWorkExclusion;
use App\Models\SupplyGroup;
use App\Services\Catalog\SupplyGroupService;
use App\Services\Iqot\IqotFeedbackService;
use App\Services\Iqot\IqotMarket;
use App\Services\Iqot\IqotMarketPositionService;
use App\Services\Iqot\MarketPriceWork;
use App\Services\Iqot\MarketSalesChart;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Работа с ценами» (/dashboard/iqot/prices): позиции, которые недобирают продаж из-за цены выше рынка (MarketPriceWork),
 * с запросом цен у поставщиков через QuoteParts — та же панель «Запрос поставщикам», что в разделе «QuoteParts».
 * Доступ — как у раздела IQOT.
 */
class PriceWork extends Component
{
    public const PAGE = 40;

    public const GROUPS = ['all' => 'Все', 'in' => 'В наличии', 'ord' => 'Под заказ'];

    #[Url(as: 'g', except: 'all')]
    public string $group = 'all';

    /** Без позиций, отправленных в IQOT на перепроверку (рынок, похоже, не тот) — как на «Позиции в рынке». */
    #[Url(as: 'adjust', except: true)]
    public bool $adjust = true;

    /** Скрыть позиции, запрошенные в QuoteParts за FRESH_DAYS дней. */
    #[Url(as: 'fresh', except: false)]
    public bool $fresh = false;

    /** Группа товара из карточки (SupplyGroup: Китай, Россия, Европа…); '' — все. */
    #[Url(as: 'sg', except: '')]
    public string $supplyGroup = '';

    public int $shown = self::PAGE;

    /** Показать исключённые из списка (вместо списка в работу). */
    #[Url(as: 'ex', except: false)]
    public bool $showExcluded = false;

    /** @var list<int> позиции с раскрытыми ценами рынка */
    public array $openMarkets = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(Index::ROLES), 403, 'Раздел «IQOT» доступен РОПу, директорату, снабжению и админам.');
    }

    public function setGroup(string $group): void
    {
        $this->group = array_key_exists($group, self::GROUPS) ? $group : 'all';
        $this->shown = self::PAGE;
    }

    public function showMore(): void
    {
        $this->shown += self::PAGE;
    }

    /** Расчёт по всем позициям — кэш до следующей синхронизации цен рынка и не дольше 30 минут (КП и продажи идут весь день). */
    #[Computed]
    public function calc(): array
    {
        $s = app(IqotMarketPositionService::class)->summary();
        $key = 'iqot:price-work:v1:'.md5(($s['synced_at'] ?? '').'|'.$s['with_market'].'|'.($this->adjust ? 1 : 0).'|t'.\App\Services\Iqot\SellerTwins::version());

        return Cache::remember($key, now()->addMinutes(30), function () use ($s) {
            $pairs = app(MarketSalesChart::class)->pairs($s['items']);

            return app(MarketPriceWork::class)->build($s['items'], $pairs, $this->adjust ? MarketSalesChart::rechecked() : []);
        });
    }

    /** @return array<string, string> M-артикул => дата последнего запроса в QuoteParts */
    #[Computed]
    public function asked(): array
    {
        return Cache::remember('iqot:price-work:asked', now()->addMinutes(10), fn () => MarketPriceWork::askedDates());
    }

    /** @return list<array> позиции по фильтрам */
    #[Computed]
    public function rows(): array
    {
        $since = now()->subDays(MarketPriceWork::FRESH_DAYS)->toDateString();

        return array_values(array_filter($this->calc['rows'], fn ($r) => isset($this->exclusions[$r['cid']]) === $this->showExcluded
            && ($this->group === 'all' || ($this->group === 'in') === $r['in'])
            && ($this->supplyGroup === '' || in_array($this->supplyGroup, $this->supplyGroups[$r['cid']] ?? [], true))
            && (! $this->fresh || ($this->asked[$r['sku']] ?? '0000') < $since)));
    }

    /** @return array<int, PriceWorkExclusion> позиция => исключение из списка */
    #[Computed]
    public function exclusions(): array
    {
        return PriceWorkExclusion::query()->with(['excludedBy:id,name', 'catalogItem:id,price'])->get()->keyBy('catalog_item_id')->all();
    }

    /** Сколько исключённых сейчас в расчёте (остальные и без исключения не попали бы в список). */
    #[Computed]
    public function excludedCount(): int
    {
        return count(array_filter($this->calc['rows'], fn ($r) => isset($this->exclusions[$r['cid']])));
    }

    /** «Исключить из списка»: работать с ценой этих позиций не нужно. @param  list<int>  $cids */
    public function exclude(array $cids, ?string $comment = null): void
    {
        abort_unless(auth()->user()?->hasAnyRole(Index::ROLES), 403);
        $cids = array_values(array_intersect(array_map('intval', $cids), array_column($this->calc['rows'], 'cid')));
        if ($cids === []) {
            return;
        }
        $n = app(MarketPriceWork::class)->exclude($cids, $comment, auth()->user());
        $this->forgetRows();
        $this->dispatch('price-work-excluded', cids: $cids);
        $this->dispatch('toast', message: 'Исключено из списка: '.$n.' поз. Вернуть — «Исключённые».', type: 'success');
    }

    public function restore(int $cid): void
    {
        abort_unless(auth()->user()?->hasAnyRole(Index::ROLES), 403);
        app(MarketPriceWork::class)->restore($cid);
        $this->forgetRows();
        $this->dispatch('toast', message: 'Позиция вернулась в список.', type: 'success');
    }

    public function toggleExcluded(): void
    {
        $this->showExcluded = ! $this->showExcluded;
        $this->shown = self::PAGE;
    }

    private function forgetRows(): void
    {
        unset($this->exclusions, $this->excludedCount, $this->rows, $this->cards, $this->chart, $this->markets);
    }

    public function setSupplyGroup(string $code): void
    {
        $this->supplyGroup = in_array($code, SupplyGroup::codes(), true) && $this->supplyGroup !== $code ? $code : '';
        $this->shown = self::PAGE;
    }

    /** @return array<int, list<string>> позиция => коды групп из карточки (по всем позициям в работе) */
    #[Computed]
    public function supplyGroups(): array
    {
        return app(SupplyGroupService::class)->groupsFor(array_column($this->calc['rows'], 'cid'));
    }

    /** @return array<string, int> группа => позиций в работе (без фильтра по группе) */
    #[Computed]
    public function supplyGroupCounts(): array
    {
        $out = array_fill_keys(SupplyGroup::codes(), 0);
        foreach ($this->calc['rows'] as $r) {
            if (isset($this->exclusions[$r['cid']]) !== $this->showExcluded) {
                continue;
            }
            foreach ($this->supplyGroups[$r['cid']] ?? [] as $code) {
                if (isset($out[$code])) {
                    $out[$code]++;
                }
            }
        }

        return array_filter($out);
    }

    /**
     * Из карточки товара по показанным позициям: группы (Китай, Россия, Европа…) и последняя закупка 1С — от неё
     * рассчитана цена каталога (заказчик, 10.12.2026).
     *
     * @return array<int, array{groups: list<string>, last: ?CatalogSupplierPrice}>
     */
    #[Computed]
    public function cards(): array
    {
        $cids = array_column(array_slice($this->rows, 0, $this->shown), 'cid');
        if ($cids === []) {
            return [];
        }
        $groups = $this->supplyGroups;
        $last = CatalogSupplierPrice::query()->whereIn('catalog_item_id', $cids)->where('kind', CatalogSupplierPrice::KIND_LAST)
            ->orderBy('priced_at')->get()->keyBy('catalog_item_id');
        $out = [];
        foreach ($cids as $cid) {
            $out[$cid] = ['groups' => array_values(array_filter(array_map(fn ($c) => SupplyGroup::label($c), $groups[$cid] ?? []))), 'last' => $last[$cid] ?? null];
        }

        return $out;
    }

    /** Раскрыть / свернуть цены рынка позиции прямо в списке (заказчик, 10.12.2026). */
    public function toggleMarket(int $cid): void
    {
        $this->openMarkets = in_array($cid, $this->openMarkets, true)
            ? array_values(array_diff($this->openMarkets, [$cid]))
            : [...$this->openMarkets, $cid];
    }

    /**
     * Цены рынка раскрытых позиций — тот же блок, что в карточке товара и на странице IQOT (IqotMarket).
     *
     * @return array<int, array{market: array, mon: ?IqotMonitoringItem, pos: ?IqotPosition}>
     */
    #[Computed]
    public function markets(): array
    {
        $cids = array_values(array_intersect($this->openMarkets, array_column($this->calc['rows'], 'cid')));
        if ($cids === []) {
            return [];
        }
        $cats = CatalogItem::query()->whereIn('id', $cids)->get()->keyBy('id');
        $mons = IqotMonitoringItem::query()->whereIn('catalog_item_id', $cids)->get()->keyBy('catalog_item_id');
        $poss = IqotPosition::query()->whereIn('catalog_item_id', $cids)->whereNotNull('report')->get()->keyBy('catalog_item_id');
        $out = [];
        foreach ($cids as $cid) {
            if (! ($cat = $cats[$cid] ?? null)) {
                continue;
            }
            $pos = $poss[$cid] ?? null;
            $pos?->setRelation('catalogItem', $cat);
            $out[$cid] = ['market' => IqotMarket::for($cat, $pos, $mons[$cid] ?? null), 'mon' => $mons[$cid] ?? null, 'pos' => $pos];
        }

        return $out;
    }

    /**
     * Отметки «Не тот товар» по источникам раскрытых позиций — как на странице IQOT (Index::feedbackMap).
     *
     * @return array<string, array{sources: array<string, IqotMonitoringFeedback>, doubtful: ?IqotMonitoringFeedback}>
     */
    #[Computed]
    public function feedbackMap(): array
    {
        $refs = collect($this->markets)->map(fn ($m) => $m['mon']?->client_ref)->filter()->values()->all();
        $out = [];
        foreach ($refs === [] ? [] : IqotMonitoringFeedback::query()->whereIn('client_ref', $refs)->orderBy('id')->get() as $fb) {
            $out[$fb->client_ref] ??= ['sources' => [], 'doubtful' => null];
            if ($fb->source_id !== null) {
                $out[$fb->client_ref]['sources'][$fb->source_id] = $fb;
            } elseif ($fb->verdict === IqotMonitoringFeedback::VERDICT_DOUBTFUL) {
                $out[$fb->client_ref]['doubtful'] = $fb;
            }
        }

        return $out;
    }

    /** «Не тот товар» по источнику цены мониторинга — в IQOT на перепроверку, как на странице IQOT. */
    public function markWrongProduct(int $monId, string $sourceId, string $comment = ''): void
    {
        $this->feedback(fn (IqotFeedbackService $s, IqotMonitoringItem $mon) => $s->markWrongProduct($mon, $sourceId, $comment, auth()->user()), $monId,
            'Отмечено: не тот товар. IQOT перепроверит, у нас цена уже не учитывается.');
    }

    /** «Цена неактуальна»: товар тот, цена уже другая — в IQOT на перепроверку, у нас из расчёта сразу. */
    public function markWrongPrice(int $monId, string $sourceId, string $comment = ''): void
    {
        $this->feedback(fn (IqotFeedbackService $s, IqotMonitoringItem $mon) => $s->markWrongPrice($mon, $sourceId, $comment, auth()->user()), $monId,
            'Отмечено: цена неактуальна. IQOT перепроверит, у нас цена уже не учитывается.');
    }

    public function undoMark(int $monId, string $sourceId): void
    {
        $this->feedback(fn (IqotFeedbackService $s, IqotMonitoringItem $mon) => $s->undo($mon, $sourceId, auth()->user()), $monId,
            'Отметка отменена — цена снова учитывается.');
    }

    private function feedback(\Closure $action, int $monId, string $done): void
    {
        abort_unless(auth()->user()?->hasAnyRole(Index::ROLES), 403);
        try {
            $fb = $action(app(IqotFeedbackService::class), IqotMonitoringItem::query()->findOrFail($monId));
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }
        unset($this->markets, $this->feedbackMap);
        $this->dispatch('toast', message: $fb->error === null ? $done : 'Не отправлено: '.$fb->error, type: $fb->error === null ? 'success' : 'error');
    }

    #[Computed]
    public function chart(): array
    {
        return app(MarketPriceWork::class)->chart($this->calc, $this->group === 'all' ? ['in', 'ord'] : [$this->group], $this->rows);
    }

    /** «Запросить в QuoteParts»: отмеченные позиции — в панель «Запрос поставщикам». @param  list<int>  $cids */
    public function ask(array $cids): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        $cids = array_values(array_filter(array_map('intval', $cids), fn ($id) => $id > 0));
        if ($cids !== []) {
            $this->dispatch('qp-price-request', cids: $cids)->to(PriceRequest::class);
        }
    }

    /** Запрос ушёл: даты «запрошено» — заново, отметки снимаются (в шаблоне). */
    #[On('qp-price-request-sent')]
    public function requestSent(): void
    {
        Cache::forget('iqot:price-work:asked');
        unset($this->asked, $this->rows, $this->chart);
        $this->dispatch('price-work-sent');
    }

    public function render()
    {
        return view('livewire.iqot.price-work');
    }
}
