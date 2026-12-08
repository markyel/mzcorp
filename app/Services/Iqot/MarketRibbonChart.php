<?php

namespace App\Services\Iqot;

/**
 * Лента «Позиция в рынке» (08.12.2026, макеты G4 / F4): одна плавная линия от самой дешёвой позиции к самой дорогой —
 * линейно (по диагонали) или по кругу (спиралью). У линии две стороны со своей толщиной: в наличии и под заказ;
 * толщина — сколько позиций с такой ценой (сглаженная плотность, масштаб общий). Цвет — зона.
 *
 * Шкала — в единицах рынка: полоса медианы ±10% = [−1, +1], мин. / макс. цена мониторинга = ±3; за границами рынка
 * сжата логарифмически, иначе хвост (до ×140 к максимуму) растягивает ленту в нить. Зона позиции по этой шкале
 * совпадает с IqotMarketPositionService::zone.
 */
class MarketRibbonChart
{
    /** Цвета зон: [в наличии, под заказ]. */
    public const COLORS = [
        IqotMarketPositionService::ZONE_FAR_BELOW => ['#184f95', '#9dbbe4'],
        IqotMarketPositionService::ZONE_BELOW => ['#5598e7', '#c4dbf7'],
        IqotMarketPositionService::ZONE_MARKET => ['#1f7a4d', '#a9dcc0'],
        IqotMarketPositionService::ZONE_ABOVE => ['#f2957f', '#fbd5cb'],
        IqotMarketPositionService::ZONE_FAR_ABOVE => ['#a81f1f', '#e7a9a9'],
    ];

    /** Видимая шкала (сжатые единицы) и ширина ядра сглаживания. */
    private const D_MIN = -5.4;

    private const D_MAX = 7.8;

    private const BANDWIDTH = 0.28;

    /** Точек пути не больше — при росте мониторинга лента не тяжелеет. */
    private const MAX_POINTS = 420;

    /** Подписи шкалы: [сжатая позиция, текст, главная]. */
    public const TICKS = [
        [7.39, 'макс. ×5', false], [5.2, 'макс. ×2', false], [3, 'макс. рынка', true], [0, 'медиана', true],
        [-3, 'мин. рынка', true],
    ];

    /**
     * Положение нашей цены в единицах рынка: внутри полосы медианы — от −1 до +1, между полосой и мин. / макс. —
     * от ±1 до ±3, за границей — +1 на каждые 25% сверх максимума (ниже минимума).
     *
     * @param  array{our_net: float, median: float, min: float, max: float}  $i
     */
    public static function position(array $i): float
    {
        $band = (float) config('services.iqot.monitoring.market_band_pct', 10) / 100;
        $our = (float) $i['our_net'];
        $med = (float) $i['median'];
        $r = $our / $med;
        if (abs(round($r - 1, 6)) <= $band) {
            // Ровно +10% (110 / 100) — ещё «в рынке»: без ограничения округление давало 1,0000000000000009.
            return max(-1.0, min(1.0, ($r - 1) / $band));
        }
        if ($our > $i['max']) {
            return 3 + ($our / $i['max'] - 1) / 0.25;
        }
        if ($our < $i['min']) {
            return -3 - (1 - $our / $i['min']) / 0.25;
        }
        if ($r > 1) {
            $lo = (1 + $band) * $med;

            return 1 + 2 * ($our - $lo) / max(0.01, $i['max'] - $lo);
        }
        $hi = (1 - $band) * $med;

        return -1 - 2 * ($hi - $our) / max(0.01, $hi - $i['min']);
    }

    /** Сжатие за границами рынка (|p| > 3): логарифм. */
    public static function display(float $p): float
    {
        return abs($p) <= 3 ? $p : ($p <=> 0) * (3 + 2 * log(1 + (abs($p) - 3) / 2));
    }

    public static function zoneOf(float $p): string
    {
        return match (true) {
            $p > 3 => IqotMarketPositionService::ZONE_FAR_ABOVE,
            $p > 1 => IqotMarketPositionService::ZONE_ABOVE,
            $p >= -1 => IqotMarketPositionService::ZONE_MARKET,
            $p >= -3 => IqotMarketPositionService::ZONE_BELOW,
            default => IqotMarketPositionService::ZONE_FAR_BELOW,
        };
    }

    /**
     * Геометрия обеих лент по позициям сводки (IqotMarketPositionService::summary()['items']).
     *
     * @param  list<array{in_stock: bool, our_net: float, median: float, min: float, max: float}>  $items
     * @return array{empty: bool, linear: array, radial: array}
     */
    public function build(array $items): array
    {
        $pts = [];
        foreach ($items as $i) {
            if ($i['median'] > 0 && $i['max'] > 0 && $i['min'] > 0) {
                $p = self::position($i);
                $pts[] = ['p' => $p, 'd' => $this->clamp(self::display($p)), 'in' => (bool) $i['in_stock']];
            }
        }
        if (count($pts) < 2) {
            return ['empty' => true, 'linear' => [], 'radial' => []];
        }
        usort($pts, fn ($a, $b) => $a['p'] <=> $b['p']);

        // Плотность по сторонам — на сетке шкалы, в точках пути — линейной интерполяцией.
        $grid = range(self::D_MIN, self::D_MAX, 0.05);
        $dens = ['in' => $this->kde(array_column(array_filter($pts, fn ($x) => $x['in']), 'd'), $grid),
            'ord' => $this->kde(array_column(array_filter($pts, fn ($x) => ! $x['in']), 'd'), $grid)];
        $n = count($pts);
        $step = max(1, (int) ceil($n / self::MAX_POINTS));
        $path = [];
        for ($k = 0; $k < $n; $k += $step) {
            $path[] = ['share' => ($k + 0.5) / $n, 'p' => $pts[$k]['p'], 'd' => $pts[$k]['d'],
                'in' => $this->at($dens['in'], $grid, $pts[$k]['d']), 'ord' => $this->at($dens['ord'], $grid, $pts[$k]['d'])];
        }
        $last = $pts[$n - 1];
        if (end($path)['share'] < 1 - 0.5 / $n) {
            $path[] = ['share' => 1 - 0.5 / $n, 'p' => $last['p'], 'd' => $last['d'],
                'in' => $this->at($dens['in'], $grid, $last['d']), 'ord' => $this->at($dens['ord'], $grid, $last['d'])];
        }
        $maxDen = max(1e-9, max(max($dens['in']), max($dens['ord'])));

        return ['empty' => false, 'linear' => $this->linear($path, $maxDen), 'radial' => $this->radial($path, $maxDen),
            'ranges' => $this->ranges($items)];
    }

    /**
     * Гаммы зон для ленты «по ценам»: у каждой из пяти зон своя (08.12.2026: при трёх «скорее выше» сливалась с
     * «сильно выше»), светлее — дешевле товар; 5 ступеней, соседние проверены на различимость.
     */
    public const RANGE_RAMP = [
        IqotMarketPositionService::ZONE_FAR_BELOW => ['#e2ecfa', '#93b9ec', '#4f8ad8', '#1d559e', '#0c2c58'],
        IqotMarketPositionService::ZONE_BELOW => ['#e4f6fa', '#86cde0', '#3497b8', '#176580', '#073648'],
        IqotMarketPositionService::ZONE_MARKET => ['#dcf1e6', '#83c9a5', '#3f9a6c', '#185f3d', '#062a19'],
        IqotMarketPositionService::ZONE_ABOVE => ['#fdece0', '#f6ab7d', '#d9622a', '#9a4116', '#552406'],
        IqotMarketPositionService::ZONE_FAR_ABOVE => ['#fde4dc', '#f29a86', '#d9563f', '#982520', '#520b0b'],
    ];

    /**
     * Лента «по ценам» (08.12.2026, макет G5): путь и толщина — как у линейной, но внутри — слои по диапазонам цены
     * каталога (от центра наружу — от дешёвых к дорогим), снаружи — штрихованная кайма «закупка уже дороже рынка»
     * (закупочная без НДС выше медианы рынка больше чем на полосу медианы). Цвет — зона, светлота — диапазон.
     * Плюс таблица по диапазонам: доля выше рынка, из неё — закупка дороже, медиана наценки ниже / в рынке / выше.
     *
     * @param  list<array{our_net: float, median: float, min: float, max: float, price?: float, purchase?: ?float}>  $items
     */
    private function ranges(array $items): array
    {
        $bounds = array_values(array_filter((array) config('services.iqot.monitoring.price_ranges', [1000, 4000, 25000, 100000]), fn ($b) => $b > 0));
        sort($bounds);
        $R = count($bounds) + 1;
        $vat = 1 + (float) app_setting('tax.vat_percent', config('services.tax.vat_percent', 22)) / 100;
        $band = (float) config('services.iqot.monitoring.market_band_pct', 10) / 100;

        $pts = [];
        foreach ($items as $i) {
            if (! ($i['median'] > 0 && $i['max'] > 0 && $i['min'] > 0)) {
                continue;
            }
            $price = (float) ($i['price'] ?? 0);
            $purchase = isset($i['purchase']) && $i['purchase'] > 0 ? (float) $i['purchase'] : null;
            $r = count(array_filter($bounds, fn ($b) => $price >= $b));
            $p = self::position($i);
            $pts[] = ['p' => $p, 'd' => $this->clamp(self::display($p)), 'r' => $r,
                'cost' => $purchase !== null && $purchase / $vat > (1 + $band) * $i['median'],
                'mk' => $purchase !== null ? $price / $purchase : null];
        }
        if (count($pts) < 2) {
            return [];
        }
        usort($pts, fn ($a, $b) => $a['p'] <=> $b['p']);

        // Подгруппа g = диапазон × 2 + (закупка дороже ? 1 : 0); порядок слоёв: обычные по диапазонам, снаружи — кайма.
        $grid = range(self::D_MIN, self::D_MAX, 0.05);
        $dens = [];
        for ($g = 0; $g < 2 * $R; $g++) {
            $dens[$g] = $this->kde(array_column(array_filter($pts, fn ($x) => $x['r'] * 2 + ($x['cost'] ? 1 : 0) === $g), 'd'), $grid);
        }
        $order = array_merge(range(0, 2 * $R - 2, 2), range(1, 2 * $R - 1, 2));
        $n = count($pts);
        $step = max(1, (int) ceil($n / self::MAX_POINTS));
        $path = [];
        for ($k = 0; $k < $n; $k += $step) {
            $cum = [0.0];
            foreach ($order as $g) {
                $cum[] = end($cum) + $this->at($dens[$g], $grid, $pts[$k]['d']);
            }
            $path[] = ['share' => ($k + 0.5) / $n, 'p' => $pts[$k]['p'], 'd' => $pts[$k]['d'], 'cum' => $cum];
        }

        [$lw, $pw, $ph, $top] = [50, 560, 470, 20];
        $x = fn (float $d) => $lw + ($d - self::D_MIN) / (self::D_MAX - self::D_MIN) * $pw;
        $xy = array_map(fn ($pp) => [$x($pp['d']), $top + $ph * $pp['share']], $path);
        $maxTot = max(1e-9, max(array_map(fn ($pp) => end($pp['cum']), $path)));
        $kpx = 62 / ($maxTot / 2);
        $shade = fn (int $r) => $R === 1 ? 2 : (int) round($r * 4 / ($R - 1));
        $family = fn (float $p) => self::zoneOf($p);   // пять зон, у каждой своя гамма

        // Нормаль — по соседям в окне ±8 точек: края ровнее.
        $m = count($xy);
        $f = fn (float $v) => sprintf('%.1f', $v);
        $norm = [];
        for ($j = 0; $j < $m; $j++) {
            $a = $xy[max(0, $j - 8)]; $b = $xy[min($m - 1, $j + 8)];
            $len = max(1e-6, hypot($b[0] - $a[0], $b[1] - $a[1]));
            $norm[$j] = [-($b[1] - $a[1]) / $len, ($b[0] - $a[0]) / $len];
        }
        $shapes = [];
        $start = 0;
        for ($j = 1; $j <= $m; $j++) {
            if ($j < $m && $family($path[$j]['p']) === $family($path[$start]['p'])) {
                continue;
            }
            $fam = $family($path[$start]['p']);
            $end = min($m - 1, $j);
            foreach ($order as $k => $g) {
                $tone = $shade(intdiv($g, 2));
                foreach ([1, -1] as $side) {
                    $outer = []; $inner = [];
                    for ($q = $start; $q <= $end; $q++) {
                        $lo = $path[$q]['cum'][$k] / 2 * $kpx; $hi = $path[$q]['cum'][$k + 1] / 2 * $kpx;
                        $outer[] = $f($xy[$q][0] + $side * $norm[$q][0] * $hi).' '.$f($xy[$q][1] + $side * $norm[$q][1] * $hi);
                        $inner[] = $f($xy[$q][0] + $side * $norm[$q][0] * $lo).' '.$f($xy[$q][1] + $side * $norm[$q][1] * $lo);
                    }
                    $shapes[] = ['d' => 'M '.implode(' L ', $outer).' L '.implode(' L ', array_reverse($inner)).' Z',
                        'fill' => self::RANGE_RAMP[$fam][$tone], 'hatch' => $g % 2 === 1 ? ($tone >= 3 ? 'w' : 'k') : null];
                }
            }
            $start = $j;
        }

        // Подписи диапазонов и таблица.
        $money = fn (float $v) => number_format($v, 0, ',', ' ');
        $labels = [];
        for ($r = 0; $r < $R; $r++) {
            $labels[] = match (true) {
                $r === 0 => 'до '.$money($bounds[0]).' ₽',
                $r === $R - 1 => 'от '.$money($bounds[$R - 2]).' ₽',
                default => $money($bounds[$r - 1]).' – '.$money($bounds[$r]).' ₽',
            };
        }
        $med = function (array $a): ?float {
            $a = array_values(array_filter($a, fn ($v) => $v !== null));
            sort($a);
            $c = count($a);

            return $c ? ($c % 2 ? $a[intdiv($c, 2)] : ($a[$c / 2 - 1] + $a[$c / 2]) / 2) : null;
        };
        $rows = [];
        for ($r = 0; $r < $R; $r++) {
            $rr = array_filter($pts, fn ($x) => $x['r'] === $r);
            $above = array_filter($rr, fn ($x) => $x['p'] > 1);
            $rows[] = [
                'label' => $labels[$r], 'shades' => array_map(fn ($ramp) => $ramp[$shade($r)], array_values(self::RANGE_RAMP)),
                'n' => count($rr), 'above_pct' => count($rr) ? round(count($above) / count($rr) * 100) : 0,
                'above' => count($above), 'cost' => count(array_filter($above, fn ($x) => $x['cost'])),
                'mk' => [$med(array_column(array_filter($rr, fn ($x) => $x['p'] < -1), 'mk')),
                    $med(array_column(array_filter($rr, fn ($x) => abs($x['p']) <= 1), 'mk')), $med(array_column($above, 'mk'))],
            ];
        }

        return [
            'width' => $lw + $pw + 20, 'height' => $top + $ph + 34, 'shapes' => $shapes,
            'band' => [$x(-1), $x(1)], 'median' => $x(0), 'bounds' => [$x(-3), $x(3)], 'top' => $top, 'bottom' => $top + $ph,
            'ticks' => array_map(fn ($t) => [$x($t[0]), $t[1], $t[2]], self::TICKS),
            'shares' => array_map(fn ($q) => [$top + $ph * $q / 100, $q.'%'], [0, 25, 50, 75, 100]),
            'axisX' => $lw, 'rows' => $rows,
        ];
    }

    /** Линейная: сверху вниз — доля ассортимента, слева направо — цена. */
    private function linear(array $path, float $maxDen): array
    {
        [$lw, $pw, $ph, $top] = [50, 560, 470, 20];
        $x = fn (float $d) => $lw + ($d - self::D_MIN) / (self::D_MAX - self::D_MIN) * $pw;
        $xy = fn (array $pp) => [$x($pp['d']), $top + $ph * $pp['share']];

        return [
            'width' => $lw + $pw + 20, 'height' => $top + $ph + 34,
            'shapes' => $this->ribbon($path, $xy, 68 / $maxDen),
            'band' => [$x(-1), $x(1)], 'median' => $x(0), 'bounds' => [$x(-3), $x(3)], 'top' => $top, 'bottom' => $top + $ph,
            'ticks' => array_map(fn ($t) => [$x($t[0]), $t[1], $t[2]], self::TICKS),
            'shares' => array_map(fn ($q) => [$top + $ph * $q / 100, $q.'%'], [0, 25, 50, 75, 100]),
            'axisX' => $lw,
        ];
    }

    /** Круговая: по кругу от верха по часовой — доля ассортимента, радиус — цена. */
    private function radial(array $path, float $maxDen): array
    {
        [$cx, $cy, $r0, $u] = [280, 280, 118, 17];
        $rad = fn (float $d) => $r0 + $d * $u;
        $xy = function (array $pp) use ($cx, $cy, $rad) {
            $a = -M_PI / 2 + 2 * M_PI * $pp['share'];

            return [$cx + $rad($pp['d']) * cos($a), $cy + $rad($pp['d']) * sin($a)];
        };

        return [
            'size' => 560, 'cx' => $cx, 'cy' => $cy,
            'shapes' => $this->ribbon($path, $xy, 52 / $maxDen),
            'band' => [$rad(-1), $rad(1)], 'median' => $rad(0), 'bounds' => [$rad(-3), $rad(3)],
            'labels' => [[$cy - $rad(3), 'макс. рынка'], [$cy - $rad(0), 'медиана'], [$cy - $rad(-3), 'мин. рынка']],
        ];
    }

    /**
     * Лента вдоль пути: куски по зонам (сторона «в наличии» — слева по ходу, «под заказ» — справа), толщина — плотность,
     * нормаль — по соседним точкам. Последний элемент — линия цены по середине.
     *
     * @return list<array{d: string, fill: string, stroke?: string}>
     */
    private function ribbon(array $path, callable $xy, float $k): array
    {
        $pts = array_map($xy, $path);
        $m = count($pts);
        $f = fn (float $v) => sprintf('%.1f', $v);
        $norm = [];
        for ($j = 0; $j < $m; $j++) {
            $a = $pts[max(0, $j - 3)]; $b = $pts[min($m - 1, $j + 3)];
            $len = max(1e-6, hypot($b[0] - $a[0], $b[1] - $a[1]));
            $norm[$j] = [-($b[1] - $a[1]) / $len, ($b[0] - $a[0]) / $len];
        }
        $shapes = [];
        $start = 0;
        for ($j = 1; $j <= $m; $j++) {
            if ($j < $m && self::zoneOf($path[$j]['p']) === self::zoneOf($path[$start]['p'])) {
                continue;
            }
            [$cIn, $cOrd] = self::COLORS[self::zoneOf($path[$start]['p'])];
            $end = min($m - 1, $j);   // перекрытие на точку — без щелей между зонами
            foreach ([['in', 1, $cIn], ['ord', -1, $cOrd]] as [$side, $sg, $fill]) {
                $outer = []; $center = [];
                for ($q = $start; $q <= $end; $q++) {
                    $w = $path[$q][$side] * $k;
                    $outer[] = $f($pts[$q][0] + $sg * $norm[$q][0] * $w).' '.$f($pts[$q][1] + $sg * $norm[$q][1] * $w);
                    $center[] = $f($pts[$q][0]).' '.$f($pts[$q][1]);
                }
                $shapes[] = ['d' => 'M '.implode(' L ', $outer).' L '.implode(' L ', array_reverse($center)).' Z', 'fill' => $fill];
            }
            $start = $j;
        }
        $shapes[] = ['d' => 'M '.implode(' L ', array_map(fn ($p) => $f($p[0]).' '.$f($p[1]), $pts)), 'fill' => 'none', 'stroke' => '#ffffff'];

        return $shapes;
    }

    /** @return list<float> позиций на единицу шкалы в узлах сетки (ядро Гаусса) */
    private function kde(array $xs, array $grid): array
    {
        $h = self::BANDWIDTH;
        $out = [];
        foreach ($grid as $g) {
            $s = 0.0;
            foreach ($xs as $x) {
                $z = ($g - $x) / $h;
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

    private function clamp(float $d): float
    {
        return max(self::D_MIN + 0.05, min(self::D_MAX - 0.05, $d));
    }
}
