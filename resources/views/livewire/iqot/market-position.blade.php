<div class="space-y-4">
    @php
        $s = $this->summary;
        $zones = \App\Services\Iqot\IqotMarketPositionService::ZONES;
        $stocks = \App\Services\Iqot\IqotMarketPositionService::STOCKS;
        $band = rtrim(rtrim(number_format($s['band_pct'], 1, ',', ''), '0'), ',');
        // Расходящаяся шкала: синий — дешевле рынка, серый — в рынке, красный — дороже (проверена на различимость
        // соседних зон, в т.ч. при дальтонизме). Подписи внутри — тёмным или белым по фону.
        $fill = ['far_below' => '#184f95', 'below' => '#5598e7', 'market' => '#dcdad3', 'above' => '#ea6f55', 'far_above' => '#a81f1f'];
        $ink = ['far_below' => '#ffffff', 'below' => '#111827', 'market' => '#111827', 'above' => '#111827', 'far_above' => '#ffffff'];
        $hint = [
            'far_below' => 'дешевле самой низкой цены мониторинга',
            'below' => 'ниже медианы больше чем на '.$band.'%, но в границах мониторинга',
            'market' => 'медиана рынка ± '.$band.'%',
            'above' => 'выше медианы больше чем на '.$band.'%, но в границах мониторинга',
            'far_above' => 'дороже самой высокой цены мониторинга',
        ];
        $num = fn ($v) => number_format((float) $v, 0, ',', ' ');
        $money = fn ($v) => number_format((float) $v, 2, ',', ' ');
        $pct = fn ($c, $t) => $t > 0 ? $c / $t * 100 : 0;
        $pctText = fn ($c, $t) => $t > 0 ? number_format($c / $t * 100, $c / $t * 100 < 10 ? 1 : 0, ',', '') . '%' : '—';

        // Полосы центрируются по середине зоны «в рынке»: слева то, что дешевле, справа — дороже. Масштаб общий —
        // длина отрезка сравнима между строками.
        $rows = [];
        $maxSide = 1;
        foreach ($stocks as $key => $label) {
            $t = $s['totals'][$key];
            $p = array_map(fn ($c) => $pct($c, $t), $s['counts'][$key]);
            $left = $p['far_below'] + $p['below'] + $p['market'] / 2;
            $right = $p['market'] / 2 + $p['above'] + $p['far_above'];
            $maxSide = max($maxSide, $left, $right);
            $rows[$key] = ['label' => $label, 'total' => $t, 'p' => $p, 'left' => $left, 'right' => $right];
        }
        $scale = 49 / $maxSide;
    @endphp

    {{-- Шапка --}}
    <div class="ds-card">
        <div class="ds-card-header">
            <h3>IQOT · позиция в рынке</h3>
            <a href="{{ route('iqot.index', ['src' => 'monitoring']) }}" class="btn btn-sm ml-auto" wire:navigate>← Мониторинг позиций</a>
        </div>
        <div class="px-4 pb-3 flex items-center gap-x-5 gap-y-1.5 flex-wrap text-[12px]">
            <span class="text-fg-3">В прайсе: <span class="text-fg-1 mono font-semibold">{{ $num($s['price_list']) }}</span> поз.</span>
            <span class="text-fg-3">На мониторинге: <span class="text-fg-1 mono font-semibold">{{ $num($s['monitored']) }}</span></span>
            <span class="text-fg-3" title="Есть наша цена и хотя бы одна цена рынка">С ценами рынка: <span class="text-fg-1 mono font-semibold">{{ $num($s['with_market']) }}</span>
                @if($s['price_list'] > 0)<span class="text-fg-4">· {{ $pctText($s['with_market'], $s['price_list']) }} прайса</span>@endif</span>
            @if($s['synced_at'])<span class="text-fg-4">цены рынка на {{ $s['synced_at'] }}</span>@endif
            <span class="text-fg-4">Сравнение без НДС</span>
        </div>
    </div>

    {{-- График --}}
    <div class="ds-card">
        <div class="ds-card-header"><h3>Где наш прайс относительно рынка</h3></div>
        <div class="px-4 pb-4">
            @if($s['with_market'] === 0)
                <div class="text-fg-3 text-[13px] py-6 text-center">Нет позиций с ценами рынка — мониторинг ещё не собрал цены.</div>
            @else
                {{-- Легенда: зоны слева направо, с определением --}}
                <div style="display:flex;flex-wrap:wrap;gap:6px 18px;margin-bottom:14px" class="text-[12px]">
                    @foreach($zones as $z => $label)
                        <span style="display:inline-flex;align-items:center;gap:6px" title="{{ $hint[$z] }}">
                            <span style="width:12px;height:12px;border-radius:3px;background:{{ $fill[$z] }};display:inline-block"></span>
                            <span class="text-fg-1">{{ $label }}</span>
                            <span class="text-fg-4">— {{ $hint[$z] }}</span>
                        </span>
                    @endforeach
                </div>

                {{-- Полосы: строка = весь прайс / в наличии / под заказ --}}
                <div style="display:grid;grid-template-columns:170px minmax(0,1fr) 70px;gap:12px 14px;align-items:center">
                    <div></div>
                    <div class="text-[11px] text-fg-4" style="display:flex;justify-content:space-between">
                        <span>← дешевле рынка</span><span>в рынке</span><span>дороже рынка →</span>
                    </div>
                    <div class="text-[11px] text-fg-4 text-right">позиций</div>

                    @foreach($rows as $key => $row)
                        <div class="text-[13px] text-fg-1 {{ $key === 'all' ? 'font-semibold' : '' }}">{{ $row['label'] }}</div>
                        <div style="position:relative;height:34px">
                            {{-- Ось: середина зоны «в рынке» --}}
                            <div style="position:absolute;left:50%;top:-4px;bottom:-4px;border-left:1px dashed #a8a29e"></div>
                            @if($row['total'] > 0)
                                <div style="position:absolute;top:0;bottom:0;left:{{ 50 - $row['left'] * $scale }}%;width:{{ ($row['left'] + $row['right']) * $scale }}%;display:flex;gap:2px;border-radius:4px;overflow:hidden">
                                    @foreach($zones as $z => $label)
                                        @php $c = $s['counts'][$key][$z]; @endphp
                                        @if($c > 0)
                                            <button type="button" wire:click="pick('{{ $key }}', '{{ $z }}')"
                                                    title="{{ $row['label'] }} · {{ $label }}: {{ $num($c) }} поз. ({{ $pctText($c, $row['total']) }}) — {{ $hint[$z] }}. Нажмите — список позиций"
                                                    style="flex:{{ $row['p'][$z] }} 1 0;min-width:3px;background:{{ $fill[$z] }};color:{{ $ink[$z] }};border:0;padding:0;cursor:pointer;font-size:11.5px;font-weight:600;overflow:hidden;white-space:nowrap;{{ $zone === $z && $stock === $key ? 'outline:2px solid #111827;outline-offset:-2px' : '' }}">
                                                @if($row['p'][$z] * $scale >= 5){{ $pctText($c, $row['total']) }}@endif
                                            </button>
                                        @endif
                                    @endforeach
                                </div>
                            @else
                                <div class="text-[12px] text-fg-4" style="position:absolute;left:52%;top:8px">нет данных</div>
                            @endif
                        </div>
                        <div class="text-right mono text-[12.5px] text-fg-2">{{ $num($row['total']) }}</div>
                    @endforeach
                </div>
                <div class="text-[11.5px] text-fg-4 mt-3">Доли — от позиций строки с ценами рынка. Нажмите на отрезок или число в таблице — ниже откроется список позиций.</div>
            @endif
        </div>
    </div>

    {{-- Таблица: те же числа --}}
    @if($s['with_market'] > 0)
        <div class="ds-card">
            <div class="ds-card-header"><h3>По зонам</h3></div>
            <div class="px-4 pb-4 overflow-x-auto">
                <table class="w-full text-[12.5px]">
                    <thead>
                        <tr class="text-fg-3 text-left">
                            <th class="py-1.5 pr-3 font-medium">Зона</th>
                            @foreach($stocks as $key => $label)
                                <th class="py-1.5 px-3 font-medium text-right">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($zones as $z => $label)
                            <tr class="border-t border-border-subtle">
                                <td class="py-1.5 pr-3 text-fg-1">
                                    <span style="width:10px;height:10px;border-radius:3px;background:{{ $fill[$z] }};display:inline-block;margin-right:6px;vertical-align:-1px"></span>{{ $label }}
                                </td>
                                @foreach($stocks as $key => $_)
                                    @php $c = $s['counts'][$key][$z]; $sel = $zone === $z && $stock === $key; @endphp
                                    <td class="py-1.5 px-3 text-right mono">
                                        <button type="button" wire:click="pick('{{ $key }}', '{{ $z }}')" @disabled($c === 0)
                                                class="{{ $sel ? 'text-sky-700 font-semibold' : 'text-fg-1' }}" style="background:none;border:0;padding:0;cursor:{{ $c ? 'pointer' : 'default' }}">
                                            {{ $num($c) }} <span class="text-fg-4">· {{ $pctText($c, $s['totals'][$key]) }}</span>
                                        </button>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                        <tr class="border-t border-border">
                            <td class="py-1.5 pr-3 text-fg-2 font-medium">Всего с ценами рынка</td>
                            @foreach($stocks as $key => $_)
                                <td class="py-1.5 px-3 text-right mono font-semibold">{{ $num($s['totals'][$key]) }}</td>
                            @endforeach
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Позиции выбранной зоны --}}
    @if($zone !== '')
        @php
            $listed = $this->listed;
            $zoneTotal = $s['counts'][$stock][$zone] ?? 0;
        @endphp
        <div class="ds-card">
            <div class="ds-card-header">
                <h3>
                    <span style="width:10px;height:10px;border-radius:3px;background:{{ $fill[$zone] }};display:inline-block;margin-right:6px"></span>{{ $zones[$zone] }} · {{ mb_strtolower($stocks[$stock]) }}
                </h3>
                <span class="text-[12px] text-fg-3 ml-2">{{ $num($zoneTotal) }} поз.@if($zoneTotal > count($listed)), показаны {{ count($listed) }} самых далёких от медианы@endif</span>
                <button type="button" wire:click="$set('zone', '')" class="btn btn-sm ml-auto">Скрыть</button>
            </div>
            <div class="px-4 pb-4 overflow-x-auto">
                <table class="w-full text-[12.5px]">
                    <thead>
                        <tr class="text-fg-3 text-left">
                            <th class="py-1.5 pr-3 font-medium">Артикул</th>
                            <th class="py-1.5 pr-3 font-medium">Наименование</th>
                            <th class="py-1.5 px-3 font-medium">Склад</th>
                            <th class="py-1.5 px-3 font-medium text-right">Наша цена</th>
                            <th class="py-1.5 px-3 font-medium text-right">Медиана рынка</th>
                            <th class="py-1.5 px-3 font-medium text-right">Рынок мин – макс</th>
                            <th class="py-1.5 px-3 font-medium text-right">Цен</th>
                            <th class="py-1.5 pl-3 font-medium text-right">К медиане</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($listed as $it)
                            <tr class="border-t border-border-subtle" wire:key="mp-{{ $it['catalog_item_id'] }}">
                                <td class="py-1.5 pr-3 mono whitespace-nowrap">
                                    <a href="{{ route('iqot.index', ['src' => 'monitoring', 'q' => $it['sku']]) }}" class="text-sky-700 hover:underline" title="Цены рынка по позиции в разделе IQOT">{{ $it['sku'] }}</a>
                                </td>
                                <td class="py-1.5 pr-3 text-fg-1" style="min-width:260px">{{ $it['name'] }}</td>
                                <td class="py-1.5 px-3 whitespace-nowrap {{ $it['in_stock'] ? 'text-emerald-700' : 'text-fg-3' }}">{{ $it['in_stock'] ? 'в наличии' : 'под заказ' }}</td>
                                <td class="py-1.5 px-3 text-right mono whitespace-nowrap">{{ $money($it['our_net']) }}</td>
                                <td class="py-1.5 px-3 text-right mono whitespace-nowrap">{{ $money($it['median']) }}</td>
                                <td class="py-1.5 px-3 text-right mono whitespace-nowrap text-fg-3">{{ $money($it['min']) }} – {{ $money($it['max']) }}</td>
                                <td class="py-1.5 px-3 text-right mono text-fg-3">{{ $it['offers'] }}</td>
                                <td class="py-1.5 pl-3 text-right mono whitespace-nowrap font-semibold text-fg-1">
                                    {{ $it['delta_pct'] > 0 ? '+' : ($it['delta_pct'] < 0 ? '−' : '') }}{{ number_format(abs($it['delta_pct']), 1, ',', '') }}%
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="text-[11.5px] text-fg-4 mt-2">Цены без НДС, ₽. «К медиане» — насколько наша цена выше (+) или ниже (−) медианы рынка.</div>
            </div>
        </div>
    @endif
</div>
