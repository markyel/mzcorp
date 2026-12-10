<?php

namespace App\Livewire\Iqot;

use App\Services\Iqot\IqotMarketPositionService;
use App\Services\Iqot\MarketRibbonChart;
use App\Services\Iqot\MarketSalesChart;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Позиция в рынке» (/dashboard/iqot/market): доли прайса на мониторинге IQOT по зонам относительно рынка — в наличии
 * и под заказ; по клику на зону — её позиции. Расчёт — IqotMarketPositionService. Доступ — как у раздела IQOT.
 */
class MarketPosition extends Component
{
    /** Позиций выбранной зоны в списке — самые далёкие от медианы первыми. */
    public const LIST_LIMIT = 300;

    #[Url(as: 'zone', except: '')]
    public string $zone = '';

    #[Url(as: 'stock', except: IqotMarketPositionService::STOCK_ALL)]
    public string $stock = IqotMarketPositionService::STOCK_ALL;

    /** Вид «Продажи»: без позиций, отправленных в IQOT на перепроверку (рынок, похоже, не тот). */
    #[Url(as: 'adjust', except: true)]
    public bool $adjust = true;

    public function mount(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(Index::ROLES), 403, 'Раздел «IQOT» доступен РОПу, директорату, снабжению и админам.');
    }

    public function pick(string $stock, string $zone): void
    {
        $this->stock = array_key_exists($stock, IqotMarketPositionService::STOCKS) ? $stock : IqotMarketPositionService::STOCK_ALL;
        $this->zone = array_key_exists($zone, IqotMarketPositionService::ZONES) && $this->zone !== $zone ? $zone : '';
    }

    #[Computed]
    public function summary(): array
    {
        return app(IqotMarketPositionService::class)->summary();
    }

    /**
     * Лента (линейная / круговая, MarketRibbonChart). Считается по всем позициям — кэш до следующей синхронизации цен.
     */
    #[Computed]
    public function ribbon(): array
    {
        $s = $this->summary;
        $key = 'iqot:market-ribbon:v3:'.md5(($s['synced_at'] ?? '').'|'.$s['with_market'].'|'.$s['band_pct'].'|t'.\App\Services\Iqot\SellerTwins::version());

        return Cache::remember($key, now()->addHours(2), fn () => app(MarketRibbonChart::class)->build($s['items']));
    }

    /**
     * Вид «Продажи» (MarketSalesChart): лента + КП и продажи по цене КП. Пары КП меняются за день — кэш до синхронизации
     * цен и не дольше двух часов.
     */
    #[Computed]
    public function sales(): array
    {
        $s = $this->summary;
        $key = 'iqot:market-sales:v1:'.md5(($s['synced_at'] ?? '').'|'.$s['with_market'].'|'.($this->adjust ? 1 : 0).'|t'.\App\Services\Iqot\SellerTwins::version());

        return Cache::remember($key, now()->addHours(2), function () use ($s) {
            $chart = app(MarketSalesChart::class);

            return $chart->build($s['items'], $chart->pairs($s['items']), $this->adjust ? MarketSalesChart::rechecked() : []);
        });
    }

    /** @return list<array<string, mixed>> */
    #[Computed]
    public function listed(): array
    {
        if ($this->zone === '') {
            return [];
        }
        $items = array_filter($this->summary['items'], fn ($i) => $i['zone'] === $this->zone
            && match ($this->stock) {
                IqotMarketPositionService::STOCK_IN => $i['in_stock'],
                IqotMarketPositionService::STOCK_ORDER => ! $i['in_stock'],
                default => true,
            });
        usort($items, fn ($a, $b) => abs($b['delta_pct']) <=> abs($a['delta_pct']));

        return array_slice($items, 0, self::LIST_LIMIT);
    }

    public function render()
    {
        return view('livewire.iqot.market-position');
    }
}
