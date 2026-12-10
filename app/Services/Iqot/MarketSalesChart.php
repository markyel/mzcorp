<?php

namespace App\Services\Iqot;

use App\Models\IqotMonitoringFeedback;
use Illuminate\Support\Facades\DB;

/**
 * «Позиция в рынке» → вид «Продажи» (10.12.2026, макет «Позиция в рынке и продажи»): на ленту G4 (ассортимент по цене
 * каталога, MarketRibbonChart) ложатся пары «заявка × позиция» из наших КП — по ЦЕНЕ КП относительно рынка. Контур —
 * сколько раз предлагали, сердцевина — сколько продано: сторона наличия (золото) и заказа (фиолетовый). Ниже — доля
 * КП, дошедших до продажи: тенденция (логистическая, монотонная), сглаженные данные и зоны с диапазоном 95% (Уилсон).
 *
 * Пара: последний КП по позиции в заявке, цена без НДС. Продано — позиция в счёте этой заявки, счёт оплачен (1С) или
 * заявка закрыта как выполненная (постоплата). Рынок — сегодняшний мониторинг IQOT, наличие — сегодняшний склад.
 * «Корректировка тенденции» — без позиций, отправленных в IQOT на перепроверку как сомнительные (рынок, похоже, не тот).
 */
class MarketSalesChart
{
    public const COLOR_IN = '#c4930f';

    public const COLOR_ORD = '#7c3aed';

    /** Ширина сглаживания: продажи на ленте — шире ленты, доля (отношение двух кривых) — ещё шире (макет 10.12.2026). */
    private const H_SALES = 0.42;

    private const H_CONV = 0.65;

    /** Точка зоны — от стольких КП. */
    public const ZONE_MIN_KP = 20;

    /**
     * Пары «заявка × позиция» по позициям сводки.
     *
     * @param  list<array{catalog_item_id: int, in_stock: bool, median: float, min: float, max: float}>  $items
     * @return list<array{cid: int, p: float, sold: bool, in: bool}>
     */
    public function pairs(array $items): array
    {
        $byId = [];
        foreach ($items as $i) {
            $byId[(int) $i['catalog_item_id']] = $i;
        }
        if ($byId === []) {
            return [];
        }
        $vat = 1 + (float) app_setting('tax.vat_percent', config('services.tax.vat_percent', 22)) / 100;
        $rub = fn ($w) => $w->whereNull('q.currency')->orWhereRaw("upper(q.currency) = 'RUB'");
        $kp = DB::table('outbound_quote_items as l')->join('outbound_quotes as q', 'q.id', '=', 'l.outbound_quote_id')
            ->whereIn('l.matched_catalog_item_id', array_keys($byId))->whereIn('q.document_type', ['outbound_quotation_full', 'outbound_quotation_partial'])
            ->where('l.unit_price', '>', 0)->where($rub)->orderBy('q.created_at')->orderBy('l.id')
            ->get(['l.matched_catalog_item_id as cid', 'q.request_id', 'l.unit_price', 'q.prices_include_vat']);
        $last = [];
        foreach ($kp as $r) {
            $last[$r->request_id.'|'.$r->cid] = $r;
        }
        $invoiced = DB::table('outbound_quote_items as l')->join('outbound_quotes as q', 'q.id', '=', 'l.outbound_quote_id')
            ->where('q.document_type', 'outbound_invoice')->whereIn('l.matched_catalog_item_id', array_keys($byId))
            ->get(['q.request_id', 'l.matched_catalog_item_id as cid'])->mapWithKeys(fn ($x) => [$x->request_id.'|'.$x->cid => true])->all();
        $sold = DB::table('requests')->where('status', 'closed_won')->pluck('id')
            ->merge(DB::table('invoices')->whereNotNull('paid_at')->pluck('request_id'))->flip()->all();

        $out = [];
        foreach ($last as $key => $r) {
            $i = $byId[(int) $r->cid];
            $net = $r->prices_include_vat === true ? (float) $r->unit_price / $vat : (float) $r->unit_price;
            $out[] = ['cid' => (int) $r->cid, 'in' => (bool) $i['in_stock'], 'sold' => isset($invoiced[$key]) && isset($sold[$r->request_id]),
                'p' => MarketRibbonChart::position(['our_net' => $net, 'median' => $i['median'], 'min' => $i['min'], 'max' => $i['max']])];
        }

        return $out;
    }

    /** Позиции, отправленные в IQOT на перепроверку как сомнительные (без ошибки отправки). @return array<int, true> */
    public static function rechecked(): array
    {
        return IqotMonitoringFeedback::query()->where('verdict', IqotMonitoringFeedback::VERDICT_DOUBTFUL)->whereNull('error')
            ->whereNotNull('catalog_item_id')->pluck('catalog_item_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /**
     * Вид «Продажи»: лента ассортимента + наложение продаж, доля КП → продажа, таблица зон.
     *
     * @param  list<array>  $items  позиции сводки (IqotMarketPositionService::summary()['items'])
     * @param  list<array>  $pairs  пары КП (pairs())
     * @param  array<int, true>  $exclude  позиции без учёта (корректировка тенденции)
     */
    public function build(array $items, array $pairs, array $exclude = []): array
    {
        $items = array_values(array_filter($items, fn ($i) => ! isset($exclude[(int) $i['catalog_item_id']]) && $i['median'] > 0 && $i['max'] > 0 && $i['min'] > 0));
        $pairs = array_values(array_filter($pairs, fn ($x) => ! isset($exclude[$x['cid']])));
        if (count($items) < 2 || count($pairs) < 2) {
            return ['empty' => true];
        }
        $base = app(MarketRibbonChart::class)->build($items);
        if ($base['empty']) {
            return ['empty' => true];
        }

        [$lw, $pw, $ph, $top] = [50, 560, 470, 20];
        $x = fn (float $d) => $lw + ($d - MarketRibbonChart::D_MIN) / (MarketRibbonChart::D_MAX - MarketRibbonChart::D_MIN) * $pw;
        $grid = range(MarketRibbonChart::D_MIN, MarketRibbonChart::D_MAX, 0.05);

        // Путь ленты — позиции от дешёвых к дорогим; y для любой цены — по нему.
        $path = array_map(fn ($i) => self::clamp(MarketRibbonChart::display(MarketRibbonChart::position($i))), $items);
        sort($path);
        $n = count($path);
        $yAt = function (float $d) use ($path, $n, $top, $ph): float {
            if ($d <= $path[0]) {
                return $top + $ph * 0.5 / $n;
            }
            if ($d >= $path[$n - 1]) {
                return $top + $ph * ($n - 0.5) / $n;
            }
            [$lo, $hi] = [0, $n - 1];
            while ($hi - $lo > 1) {
                $m = intdiv($lo + $hi, 2);
                $path[$m] <= $d ? $lo = $m : $hi = $m;
            }
            $t = ($d - $path[$lo]) / max(1e-9, $path[$hi] - $path[$lo]);

            return $top + $ph * (($lo + 0.5) + $t * ($hi - $lo)) / $n;
        };

        // Масштаб: ассортимент — как в G4 (пик стороны = 68 px); контур всех КП — пик = полной толщине ленты.
        $dIn = $this->kde(array_map(fn ($i) => self::d($i), array_filter($items, fn ($i) => $i['in_stock'])), $grid, MarketRibbonChart::BANDWIDTH);
        $dOrd = $this->kde(array_map(fn ($i) => self::d($i), array_filter($items, fn ($i) => ! $i['in_stock'])), $grid, MarketRibbonChart::BANDWIDTH);
        $maxA = max(1e-9, max(max($dIn), max($dOrd)));
        $ka = 68 / $maxA;
        $pd = fn (callable $f) => array_map(fn ($p) => self::clamp(MarketRibbonChart::display($p['p'])), array_filter($pairs, $f));
        $kp = $this->kde($pd(fn () => true), $grid, self::H_SALES);
        $kk = ($maxA * 2) / max(1e-9, max($kp)) * $ka;
        $soldIn = $this->kde($pd(fn ($p) => $p['sold'] && $p['in']), $grid, self::H_SALES);
        $soldOrd = $this->kde($pd(fn ($p) => $p['sold'] && ! $p['in']), $grid, self::H_SALES);

        $ds = [];
        for ($d = MarketRibbonChart::D_MIN + 0.05; $d <= MarketRibbonChart::D_MAX - 0.05; $d += 0.04) {
            $ds[] = $d;
        }
        $pts = array_map(fn ($d) => [$x($d), $yAt($d)], $ds);
        $norm = self::normals($pts, 4);
        $f = fn (float $v) => sprintf('%.1f', $v);
        $band = function (array $dens, float $k, int $side) use ($ds, $pts, $norm, $grid, $f): string {
            $a = []; $b = [];
            foreach ($ds as $i => $d) {
                $w = $this->at($dens, $grid, $d) * $k;
                [$lo, $hi] = $side === 0 ? [-$w / 2, $w / 2] : [0.0, $side * $w];
                $a[] = $f($pts[$i][0] + $norm[$i][0] * $hi).' '.$f($pts[$i][1] + $norm[$i][1] * $hi);
                $b[] = $f($pts[$i][0] + $norm[$i][0] * $lo).' '.$f($pts[$i][1] + $norm[$i][1] * $lo);
            }

            return 'M '.implode(' L ', $a).' L '.implode(' L ', array_reverse($b)).' Z';
        };
        $overlay = [
            ['d' => $band($kp, $kk, 0), 'fill' => 'none', 'stroke' => '#1b1e23', 'dash' => '4 3'],
            ['d' => $band($soldIn, $kk / 2, 1), 'fill' => self::COLOR_IN],
            ['d' => $band($soldOrd, $kk / 2, -1), 'fill' => self::COLOR_ORD],
        ];

        return ['empty' => false, 'linear' => $base['linear'], 'overlay' => $overlay, 'conv' => $this->conversion($pairs, $x, $grid),
            'rows' => self::zoneRows($items, $pairs), 'items' => count($items), 'pairs' => count($pairs)];
    }

    /** Доля КП → продажа по положению цены КП: тенденция, сглаженные данные, зоны с диапазоном. */
    private function conversion(array $pairs, \Closure $x, array $grid): array
    {
        [$t, $h, $vmax] = [14, 128, 0.35];
        $y = fn (float $v) => $t + $h * (1 - min($vmax, max(0.0, $v)) / $vmax);
        $f = fn (float $v) => sprintf('%.1f', $v);
        $out = ['width' => 630, 'height' => 180, 'top' => $t, 'bottom' => $t + $h, 'band' => [$x(-1), $x(1)],
            'bounds' => [[$x(-3), 'мин. рынка'], [$x(0), 'медиана'], [$x(3), 'макс. рынка']],
            'grid' => array_map(fn ($v) => [$y($v), round($v * 100).'%'], [0, 0.1, 0.2, 0.3]), 'lines' => [], 'points' => []];
        foreach ([[true, self::COLOR_IN, -1], [false, self::COLOR_ORD, 1]] as [$in, $color, $dx]) {
            $grp = array_values(array_filter($pairs, fn ($p) => $p['in'] === $in));
            if (count($grp) < 10) {
                continue;
            }
            $xs = array_map(fn ($p) => self::clamp(MarketRibbonChart::display($p['p'])), $grp);
            $ys = array_map(fn ($p) => $p['sold'] ? 1 : 0, $grp);
            // Сглаженные данные — бледно, где КП достаточно.
            $kpD = $this->kde($xs, $grid, self::H_CONV);
            $soldD = $this->kde(array_values(array_filter($xs, fn ($_, $k) => $ys[$k] === 1, ARRAY_FILTER_USE_BOTH)), $grid, self::H_CONV);
            $mk = max($kpD);
            $seg = []; $segs = [];
            for ($d = MarketRibbonChart::D_MIN + 0.05; $d <= MarketRibbonChart::D_MAX - 0.05; $d += 0.04) {
                $k = $this->at($kpD, $grid, $d);
                if ($k < 0.15 * $mk) {
                    if ($seg) { $segs[] = $seg; $seg = []; }

                    continue;
                }
                $seg[] = $f($x($d)).','.$f($y($this->at($soldD, $grid, $d) / $k));
            }
            if ($seg) {
                $segs[] = $seg;
            }
            foreach ($segs as $s) {
                $out['lines'][] = ['points' => implode(' ', $s), 'color' => $color, 'width' => 1, 'opacity' => 0.35];
            }
            // Тенденция — в пределах 3–97% цен КП группы.
            $fn = self::logistic($xs, $ys);
            $sorted = $xs;
            sort($sorted);
            [$lo, $hi] = [$sorted[(int) floor(count($sorted) * 0.03)], $sorted[(int) floor(count($sorted) * 0.97)]];
            $tl = [];
            for ($d = $lo; $d <= $hi; $d += 0.05) {
                $tl[] = $f($x($d)).','.$f($y($fn($d)));
            }
            $out['lines'][] = ['points' => implode(' ', $tl), 'color' => $color, 'width' => 2.6, 'opacity' => 1];
            // Зоны.
            foreach (array_keys(IqotMarketPositionService::ZONES) as $z) {
                $zp = array_values(array_filter($grp, fn ($p) => MarketRibbonChart::zoneOf($p['p']) === $z));
                if (count($zp) < self::ZONE_MIN_KP) {
                    continue;
                }
                $k = count(array_filter($zp, fn ($p) => $p['sold']));
                $cx = $x(array_sum(array_map(fn ($p) => self::clamp(MarketRibbonChart::display($p['p'])), $zp)) / count($zp)) + $dx * 5;
                [$wl, $wu] = self::wilson($k, count($zp));
                $out['points'][] = ['x' => $cx, 'y' => $y($k / count($zp)), 'y1' => $y($wu), 'y2' => $y($wl), 'color' => $color,
                    'label' => round(100 * $k / count($zp)).'%', 'lx' => $cx + $dx * 8, 'anchor' => $dx < 0 ? 'end' : 'start'];
            }
        }

        return $out;
    }

    /** Таблица зон: ассортимент (по цене каталога), КП и продано (по цене КП) — всего, наличие, заказ. */
    private static function zoneRows(array $items, array $pairs): array
    {
        $rows = [];
        foreach (array_keys(IqotMarketPositionService::ZONES) as $z) {
            $rows[$z] = ['items' => 0, 'all' => [0, 0], 'in' => [0, 0], 'ord' => [0, 0]];
        }
        foreach ($items as $i) {
            $rows[$i['zone']]['items']++;
        }
        foreach ($pairs as $p) {
            $z = MarketRibbonChart::zoneOf($p['p']);
            foreach (['all', $p['in'] ? 'in' : 'ord'] as $k) {
                $rows[$z][$k][0]++;
                $rows[$z][$k][1] += $p['sold'] ? 1 : 0;
            }
        }

        return $rows;
    }

    /** Доля продаж от положения цены: логистическая регрессия (Ньютон). @return \Closure(float): float */
    public static function logistic(array $xs, array $ys): \Closure
    {
        [$a, $b] = self::logisticFit($xs, $ys);

        return fn (float $xv) => 1 / (1 + exp(-($a + $b * $xv)));
    }

    /** Коэффициенты логистической тенденции — их можно кэшировать (раздел «Работа с ценами»). @return array{0: float, 1: float} */
    public static function logisticFit(array $xs, array $ys): array
    {
        $s = array_sum($ys);
        [$a, $b] = [log(($s + 0.5) / (count($ys) - $s + 0.5)), 0.0];
        for ($it = 0; $it < 50; $it++) {
            [$g0, $g1, $h00, $h01, $h11] = [0.0, 0.0, 0.0, 0.0, 0.0];
            foreach ($xs as $i => $xv) {
                $p = 1 / (1 + exp(-($a + $b * $xv)));
                $w = $p * (1 - $p);
                $e = $ys[$i] - $p;
                $g0 += $e; $g1 += $e * $xv; $h00 += $w; $h01 += $w * $xv; $h11 += $w * $xv * $xv;
            }
            $det = $h00 * $h11 - $h01 * $h01;
            if (abs($det) < 1e-12) {
                break;
            }
            $da = ($h11 * $g0 - $h01 * $g1) / $det;
            $db = ($h00 * $g1 - $h01 * $g0) / $det;
            $a += $da;
            $b += $db;
            if (abs($da) + abs($db) < 1e-9) {
                break;
            }
        }

        return [$a, $b];
    }

    /** Диапазон 95% доли k из n (Уилсон). @return array{0: float, 1: float} */
    public static function wilson(int $k, int $n): array
    {
        $z = 1.96;
        $p = $k / $n;
        $den = 1 + $z * $z / $n;
        $c = ($p + $z * $z / (2 * $n)) / $den;
        $h = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;

        return [max(0.0, $c - $h), min(1.0, $c + $h)];
    }

    private static function d(array $i): float
    {
        return self::clamp(MarketRibbonChart::display(MarketRibbonChart::position($i)));
    }

    private static function clamp(float $d): float
    {
        return max(MarketRibbonChart::D_MIN + 0.05, min(MarketRibbonChart::D_MAX - 0.05, $d));
    }

    private static function normals(array $pts, int $w): array
    {
        $m = count($pts);
        $out = [];
        for ($j = 0; $j < $m; $j++) {
            $a = $pts[max(0, $j - $w)]; $b = $pts[min($m - 1, $j + $w)];
            $len = max(1e-6, hypot($b[0] - $a[0], $b[1] - $a[1]));
            $out[$j] = [-($b[1] - $a[1]) / $len, ($b[0] - $a[0]) / $len];
        }

        return $out;
    }

    private function kde(array $xs, array $grid, float $h): array
    {
        $out = [];
        foreach ($grid as $g) {
            $s = 0.0;
            foreach ($xs as $xv) {
                $z = ($g - $xv) / $h;
                if ($z > -4 && $z < 4) {
                    $s += exp(-0.5 * $z * $z);
                }
            }
            $out[] = $s / ($h * sqrt(2 * M_PI));
        }

        return $out;
    }

    private function at(array $dens, array $grid, float $d): float
    {
        $pos = ($d - $grid[0]) / 0.05;
        $i = max(0, min(count($grid) - 2, (int) floor($pos)));
        $t = max(0.0, min(1.0, $pos - $i));

        return $dens[$i] + ($dens[$i + 1] - $dens[$i]) * $t;
    }
}
