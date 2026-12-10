<?php

namespace App\Livewire\Iqot;

use App\Livewire\QuoteParts\PriceRequest;
use App\Models\CatalogSupplierPrice;
use App\Models\SupplyGroup;
use App\Services\Catalog\SupplyGroupService;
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
        $key = 'iqot:price-work:v1:'.md5(($s['synced_at'] ?? '').'|'.$s['with_market'].'|'.($this->adjust ? 1 : 0));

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

        return array_values(array_filter($this->calc['rows'], fn ($r) => ($this->group === 'all' || ($this->group === 'in') === $r['in'])
            && ($this->supplyGroup === '' || in_array($this->supplyGroup, $this->supplyGroups[$r['cid']] ?? [], true))
            && (! $this->fresh || ($this->asked[$r['sku']] ?? '0000') < $since)));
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
        foreach ($this->supplyGroups as $codes) {
            foreach ($codes as $code) {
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
