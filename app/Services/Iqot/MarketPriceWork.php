<?php

namespace App\Services\Iqot;

use App\Models\CatalogItem;
use App\Models\PriceWorkExclusion;
use App\Models\QuotePartsRfq;
use App\Models\User;

/**
 * «Работа с ценами» (/dashboard/iqot/prices, 10.12.2026, макет «Работа с ценами»): позиции, которые недобирают продаж из-за
 * цены выше рынка. Средний win-rate (доля наших КП, дошедших до продажи) — линия; тенденция доли продаж от положения цены
 * КП в рынке (MarketSalesChart) — своя у наличия и у заказа. В работу — позиция, у которой выше рынка и цена каталога,
 * и цены в наших КП, а тенденция при такой цене ниже среднего. Дешевле рынка с низким win-rate — причина не в цене
 * (качество дешёвого товара, срок): искать поставщиков ещё дешевле смысла нет — такие сюда не попадают (заказчик).
 *
 * «Упущено сделок» = КП по позиции × (средний win-rate − тенденция при её цене в КП).
 * «Проверьте рынок» — наша цена в doubtful_ratio раз и больше выше медианы: в мониторинге, вероятно, другой товар.
 */
class MarketPriceWork
{
    /** Позиция с меньшим числом КП — не вывод о продажах. */
    public const MIN_KP = 3;

    /** Окно «уже запрашивали в QuoteParts». */
    public const ASKED_DAYS = 60;

    /** «Скрыть запрошенные» — за столько дней. */
    public const FRESH_DAYS = 30;

    /**
     * @param  list<array>  $items  позиции сводки (IqotMarketPositionService::summary()['items'])
     * @param  list<array{cid: int, p: float, sold: bool, in: bool}>  $pairs  MarketSalesChart::pairs()
     * @param  array<int, true>  $exclude  позиции без учёта (корректировка тенденции)
     * @return array{avg: float, fit: array, range: array, rows: list<array>, discounted: int, excluded: int}
     */
    public function build(array $items, array $pairs, array $exclude = []): array
    {
        $pairs = array_values(array_filter($pairs, fn ($p) => ! isset($exclude[$p['cid']])));
        $out = ['avg' => 0.0, 'fit' => [], 'range' => [], 'rows' => [], 'discounted' => 0, 'excluded' => count($exclude)];
        if (count($pairs) < 20) {
            return $out;
        }
        $out['avg'] = count(array_filter($pairs, fn ($p) => $p['sold'])) / count($pairs);
        foreach (['in' => true, 'ord' => false] as $g => $in) {
            $grp = array_values(array_filter($pairs, fn ($p) => $p['in'] === $in));
            if (count($grp) < 10) {
                continue;
            }
            $ds = array_map(fn ($p) => self::d($p['p']), $grp);
            $out['fit'][$g] = MarketSalesChart::logisticFit($ds, array_map(fn ($p) => $p['sold'] ? 1 : 0, $grp));
            sort($ds);
            $out['range'][$g] = [$ds[(int) floor(count($ds) * 0.03)], $ds[(int) floor(count($ds) * 0.97)]];
        }

        $by = [];
        foreach ($pairs as $p) {
            $by[$p['cid']][] = $p;
        }
        $ratio = (float) config('services.iqot.monitoring.doubtful_ratio', 3);
        $vat = 1 + (float) app_setting('tax.vat_percent', config('services.tax.vat_percent', 22)) / 100;
        foreach ($items as $i) {
            $cid = (int) $i['catalog_item_id'];
            $ps = $by[$cid] ?? [];
            $g = $i['in_stock'] ? 'in' : 'ord';
            if (isset($exclude[$cid]) || count($ps) < self::MIN_KP || ! isset($out['fit'][$g]) || MarketRibbonChart::position($i) <= 1) {
                continue;
            }
            $pKp = self::median(array_column($ps, 'p'));
            // Каталог выше рынка, а в КП уже дают рыночную цену — дело не в цене.
            if ($pKp <= 1) {
                $out['discounted']++;

                continue;
            }
            $trend = self::at($out['fit'][$g], self::d($pKp));
            if ($trend >= $out['avg']) {
                continue;
            }
            $sold = count(array_filter($ps, fn ($p) => $p['sold']));
            $purchase = isset($i['purchase']) && $i['purchase'] > 0 ? (float) $i['purchase'] / $vat : null;
            $out['rows'][] = [
                'cid' => $cid, 'sku' => $i['sku'], 'name' => $i['name'], 'in' => (bool) $i['in_stock'],
                'our' => (float) $i['our_net'], 'median' => (float) $i['median'], 'max' => (float) $i['max'], 'offers' => (int) $i['offers'],
                'purchase' => $purchase, 'purchase_above' => $purchase !== null && $purchase > (float) $i['median'],
                'kp' => count($ps), 'sold' => $sold, 'kp_zone' => MarketRibbonChart::zoneOf($pKp), 'd_kp' => self::d($pKp),
                'trend' => $trend, 'lost' => count($ps) * ($out['avg'] - $trend),
                'check_market' => $ratio > 1 && (float) $i['median'] > 0 && (float) $i['our_net'] >= $ratio * (float) $i['median'],
            ];
        }
        usort($out['rows'], fn ($a, $b) => $b['lost'] <=> $a['lost']);

        return $out;
    }

    /**
     * Исключить позиции из списка: работать с их ценой не нужно. Повторное исключение обновляет комментарий и цену.
     *
     * @param  list<int>  $cids
     */
    public function exclude(array $cids, ?string $comment, User $by): int
    {
        $prices = CatalogItem::query()->whereIn('id', $cids)->pluck('price', 'id');
        $comment = trim((string) $comment) !== '' ? mb_substr(trim((string) $comment), 0, 1000) : null;
        foreach ($prices as $cid => $price) {
            PriceWorkExclusion::query()->updateOrCreate(['catalog_item_id' => (int) $cid],
                ['comment' => $comment, 'catalog_price' => $price, 'excluded_by_user_id' => $by->id]);
        }

        return $prices->count();
    }

    public function restore(int $cid): void
    {
        PriceWorkExclusion::query()->where('catalog_item_id', $cid)->delete();
    }

    /**
     * Когда позицию последний раз запрашивали у поставщиков через QuoteParts (окно ASKED_DAYS).
     *
     * @return array<string, string> M-артикул => Y-m-d
     */
    public static function askedDates(): array
    {
        $out = [];
        QuotePartsRfq::query()->where('created_at', '>=', now()->subDays(self::ASKED_DAYS))->orderBy('created_at')
            ->select(['id', 'created_at', 'snapshot'])->chunk(200, function ($rfqs) use (&$out) {
                foreach ($rfqs as $rfq) {
                    foreach ((array) ($rfq->snapshot['suppliers'] ?? []) as $s) {
                        foreach ((array) ($s['lines'] ?? []) as $line) {
                            if (! empty($line['code'])) {
                                $out[(string) $line['code']] = $rfq->created_at->toDateString();
                            }
                        }
                    }
                }
            });

        return $out;
    }

    /**
     * График: доля КП, дошедших до продажи, линия среднего, область потерь выше рынка, риски позиций списка.
     *
     * @param  list<string>  $groups  'in' / 'ord'
     * @param  list<array>  $rows  показанные позиции
     */
    public function chart(array $calc, array $groups, array $rows): array
    {
        [$lw, $pw, $t, $ph, $vmax] = [50, 600, 16, 190, 0.32];
        $x = fn (float $d) => $lw + ($d - MarketRibbonChart::D_MIN) / (MarketRibbonChart::D_MAX - MarketRibbonChart::D_MIN) * $pw;
        $y = fn (float $v) => $t + $ph * (1 - min($vmax, max(0.0, $v)) / $vmax);
        $f = fn (float $v) => sprintf('%.1f', $v);
        $colors = ['in' => MarketSalesChart::COLOR_IN, 'ord' => MarketSalesChart::COLOR_ORD];
        $out = ['width' => $lw + $pw + 20, 'height' => $t + $ph + 44, 'top' => $t, 'bottom' => $t + $ph, 'left' => $lw, 'right' => $lw + $pw,
            'band' => [$x(-1), $x(1)], 'avg_y' => $y($calc['avg']), 'avg' => $calc['avg'],
            'grid' => array_map(fn ($v) => [$y($v), round($v * 100).'%'], [0, 0.1, 0.2, 0.3]),
            'bounds' => [[$x(-3), 'мин. рынка', true], [$x(0), 'медиана', true], [$x(3), 'макс. рынка', true], [$x(5.2), 'макс. ×2', false]],
            'losses' => [], 'lines' => [], 'ticks' => []];
        foreach ($groups as $g) {
            if (! isset($calc['fit'][$g])) {
                continue;
            }
            [$lo, $hi] = $calc['range'][$g];
            $line = []; $top = []; $bottom = [];
            for ($d = $lo; $d <= $hi; $d += 0.05) {
                $v = self::at($calc['fit'][$g], $d);
                $line[] = $f($x($d)).','.$f($y($v));
                if ($d >= 1 && $v < $calc['avg']) {
                    $top[] = $f($x($d)).' '.$f($y($calc['avg']));
                    $bottom[] = $f($x($d)).' '.$f($y($v));
                }
            }
            $out['lines'][] = ['points' => implode(' ', $line), 'color' => $colors[$g]];
            if (count($top) > 1) {
                $out['losses'][] = 'M '.implode(' L ', $top).' L '.implode(' L ', array_reverse($bottom)).' Z';
            }
        }
        $max = max(1e-9, ...array_map(fn ($r) => $r['lost'], $rows ?: [['lost' => 1]]));
        foreach ($rows as $r) {
            $out['ticks'][] = ['x' => $x($r['d_kp']), 'h' => 4 + 14 * $r['lost'] / $max, 'color' => $colors[$r['in'] ? 'in' : 'ord']];
        }

        return $out;
    }

    /** @param  array{0: float, 1: float}  $fit */
    public static function at(array $fit, float $d): float
    {
        return 1 / (1 + exp(-($fit[0] + $fit[1] * $d)));
    }

    private static function d(float $p): float
    {
        return max(MarketRibbonChart::D_MIN + 0.05, min(MarketRibbonChart::D_MAX - 0.05, MarketRibbonChart::display($p)));
    }

    private static function median(array $v): float
    {
        sort($v);
        $n = count($v);

        return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }
}
