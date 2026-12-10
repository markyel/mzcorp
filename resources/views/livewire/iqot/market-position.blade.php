<div class="space-y-4">
    @php
        $s = $this->summary;
        $zones = \App\Services\Iqot\IqotMarketPositionService::ZONES;
        $stocks = \App\Services\Iqot\IqotMarketPositionService::STOCKS;
        $band = rtrim(rtrim(number_format($s['band_pct'], 1, ',', ''), '0'), ',');
        // Цвета зон — схема «в рынке — зелёный» (08.12.2026): синий — дешевле, красный — дороже; насыщенный — в наличии,
        // светлый — под заказ (MarketRibbonChart::COLORS). Подписи на цвете — тёмным или белым по фону.
        $fill = array_map(fn ($c) => $c[0], \App\Services\Iqot\MarketRibbonChart::COLORS);
        $light = array_map(fn ($c) => $c[1], \App\Services\Iqot\MarketRibbonChart::COLORS);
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

    @endphp

    {{-- Шапка --}}
    <div class="ds-card">
        <div class="ds-card-header">
            <h3>IQOT · позиция в рынке</h3>
            <a href="{{ route('iqot.prices') }}" class="btn btn-sm ml-auto" wire:navigate title="Позиции, которые недобирают продаж из-за цены выше рынка">Работа с ценами</a>
            <a href="{{ route('iqot.index', ['src' => 'monitoring']) }}" class="btn btn-sm ml-2" wire:navigate>← Мониторинг позиций</a>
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

    {{-- Лента (08.12.2026, макеты G4 / F4): от самой дешёвой позиции к самой дорогой; толщина сторон — сколько позиций
         с такой ценой (в наличии / под заказ), цвет — зона. Переключатель — линейная / круговая (MarketRibbonChart). --}}
    @php $rb = $this->ribbon; @endphp
    <div class="ds-card" x-data="{ view: 'linear' }">
        <div class="ds-card-header">
            <h3>Где наш прайс относительно рынка</h3>
            @if(! $rb['empty'])
                <div class="ml-auto" style="display:inline-flex;border:1px solid var(--border,#e4e4e7);border-radius:6px;overflow:hidden">
                    <button type="button" @click="view = 'linear'" class="text-[12px]"
                            :style="'padding:4px 12px;border:0;cursor:pointer;' + (view === 'linear' ? 'background:#1b1e23;color:#ffffff' : 'background:#ffffff;color:#3f4651')">Линейная</button>
                    <button type="button" @click="view = 'radial'" class="text-[12px]"
                            :style="'padding:4px 12px;border:0;border-left:1px solid #e4e4e7;cursor:pointer;' + (view === 'radial' ? 'background:#1b1e23;color:#ffffff' : 'background:#ffffff;color:#3f4651')">Круговая</button>
                    @if(! empty($rb['ranges']))
                        <button type="button" @click="view = 'ranges'" class="text-[12px]" title="Слои по диапазонам цены каталога и закупка дороже рынка"
                                :style="'padding:4px 12px;border:0;border-left:1px solid #e4e4e7;cursor:pointer;' + (view === 'ranges' ? 'background:#1b1e23;color:#ffffff' : 'background:#ffffff;color:#3f4651')">По ценам</button>
                    @endif
                    <button type="button" @click="view = 'sales'" class="text-[12px]" title="Наши КП и продажи по цене КП относительно рынка"
                            :style="'padding:4px 12px;border:0;border-left:1px solid #e4e4e7;cursor:pointer;' + (view === 'sales' ? 'background:#1b1e23;color:#ffffff' : 'background:#ffffff;color:#3f4651')">Продажи</button>
                </div>
            @endif
        </div>
        <div class="px-4 pb-4">
            @if($rb['empty'])
                <div class="text-fg-3 text-[13px] py-6 text-center">Нет позиций с ценами рынка — мониторинг ещё не собрал цены.</div>
            @else
                @php
                    $lin = $rb['linear'];
                    $rad = $rb['radial'];
                    $nIn = $s['totals']['in_stock'];
                    $nOrd = $s['totals']['to_order'];
                    $rg = $rb['ranges'] ?? [];
                    $sl = $this->sales;
                    [$sIn, $sOrd] = [\App\Services\Iqot\MarketSalesChart::COLOR_IN, \App\Services\Iqot\MarketSalesChart::COLOR_ORD];
                @endphp
                <div x-show="view !== 'sales'" style="display:flex;flex-wrap:wrap;gap:6px 20px;margin-bottom:12px" class="text-[12px] text-fg-2">
                    <span x-show="view !== 'ranges'" style="display:inline-flex;align-items:center;gap:6px">на примере «в рынке»:</span>
                    <span x-show="view !== 'ranges'" style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:{{ $fill['market'] }}"></span>в наличии · {{ $num($nIn) }}</span>
                    <span x-show="view !== 'ranges'" style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:{{ $light['market'] }}"></span>под заказ · {{ $num($nOrd) }}</span>
                    <span x-show="view === 'ranges'" x-cloak>светлее — дешевле товар, темнее — дороже; штрих — закупка дороже рынка</span>
                    <span>толщина — сколько позиций с такой ценой</span>
                    <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;border-top:2px solid #1f7a4d"></span>медиана ± {{ $band }}%</span>
                    <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;border-top:2px dashed #3f4651"></span>мин. и макс. цена мониторинга</span>
                </div>
                @if(! $sl['empty'])
                    <div x-show="view === 'sales'" x-cloak style="display:flex;flex-wrap:wrap;gap:6px 20px;margin-bottom:12px" class="text-[12px] text-fg-2">
                        <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:{{ $fill['market'] }};opacity:.35"></span>ассортимент · {{ $num($sl['items']) }} поз.</span>
                        <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border:1.5px dashed #1b1e23;border-radius:2px"></span>КП · {{ $num($sl['pairs']) }}</span>
                        <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:{{ $sIn }}"></span>продано из наличия</span>
                        <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:{{ $sOrd }}"></span>продано под заказ</span>
                        <span>положение — цена КП без НДС относительно рынка</span>
                    </div>
                @endif
                <div style="display:flex;flex-wrap:wrap;gap:24px;align-items:center">
                    {{-- Линейная: сверху вниз — доля ассортимента, слева направо — цена относительно рынка --}}
                    <svg x-show="view === 'linear'" width="{{ $lin['width'] }}" height="{{ $lin['height'] }}" viewBox="0 0 {{ $lin['width'] }} {{ $lin['height'] }}"
                         role="img" aria-label="Лента по всем позициям: доля ассортимента и цена относительно рынка, в наличии и под заказ"
                         style="max-width:100%;height:auto;flex-shrink:0;font-family:inherit">
                        @foreach($lin['band'] as $bx)
                            <line x1="{{ $bx }}" y1="{{ $lin['top'] }}" x2="{{ $bx }}" y2="{{ $lin['bottom'] }}" stroke="#1f7a4d" stroke-width="1.2"></line>
                        @endforeach
                        <line x1="{{ $lin['median'] }}" y1="{{ $lin['top'] }}" x2="{{ $lin['median'] }}" y2="{{ $lin['bottom'] }}" stroke="#1f7a4d" stroke-width="1" stroke-dasharray="2 3"></line>
                        @foreach($lin['bounds'] as $bx)
                            <line x1="{{ $bx }}" y1="{{ $lin['top'] }}" x2="{{ $bx }}" y2="{{ $lin['bottom'] }}" stroke="#3f4651" stroke-width="1.2" stroke-dasharray="6 4"></line>
                        @endforeach
                        @foreach($lin['shapes'] as $sh)
                            <path d="{{ $sh['d'] }}" fill="{{ $sh['fill'] }}" @if(isset($sh['stroke'])) stroke="{{ $sh['stroke'] }}" stroke-width="1" @else stroke="{{ $sh['fill'] }}" stroke-width="0.5" @endif></path>
                        @endforeach
                        @foreach($lin['shares'] as [$yy, $txt])
                            <text x="{{ $lin['axisX'] - 10 }}" y="{{ $yy }}" text-anchor="end" dominant-baseline="central" font-size="12" fill="#5d6470">{{ $txt }}</text>
                        @endforeach
                        <line x1="{{ $lin['axisX'] }}" y1="{{ $lin['bottom'] + 6 }}" x2="{{ $lin['width'] - 20 }}" y2="{{ $lin['bottom'] + 6 }}" stroke="#9aa1ab"></line>
                        @foreach($lin['ticks'] as [$tx, $txt, $main])
                            <text x="{{ $tx }}" y="{{ $lin['bottom'] + 24 }}" text-anchor="middle" font-size="12" font-weight="{{ $main ? 600 : 400 }}" fill="{{ $main ? '#1b1e23' : '#5d6470' }}">{{ $txt }}</text>
                        @endforeach
                    </svg>
                    {{-- Круговая: по кругу от верха по часовой — доля ассортимента, радиус — цена --}}
                    <svg x-show="view === 'radial'" x-cloak width="{{ $rad['size'] }}" height="{{ $rad['size'] }}" viewBox="0 0 {{ $rad['size'] }} {{ $rad['size'] }}"
                         role="img" aria-label="Круговая лента по всем позициям: доля ассортимента по кругу, цена относительно рынка — радиус"
                         style="max-width:100%;height:auto;flex-shrink:0;font-family:inherit">
                        @foreach($rad['band'] as $r)
                            <circle cx="{{ $rad['cx'] }}" cy="{{ $rad['cy'] }}" r="{{ $r }}" fill="none" stroke="#1f7a4d" stroke-width="1.2"></circle>
                        @endforeach
                        <circle cx="{{ $rad['cx'] }}" cy="{{ $rad['cy'] }}" r="{{ $rad['median'] }}" fill="none" stroke="#1f7a4d" stroke-width="1" stroke-dasharray="2 3"></circle>
                        @foreach($rad['bounds'] as $r)
                            <circle cx="{{ $rad['cx'] }}" cy="{{ $rad['cy'] }}" r="{{ $r }}" fill="none" stroke="#3f4651" stroke-width="1.2" stroke-dasharray="6 4"></circle>
                        @endforeach
                        @foreach($rad['shapes'] as $sh)
                            <path d="{{ $sh['d'] }}" fill="{{ $sh['fill'] }}" @if(isset($sh['stroke'])) stroke="{{ $sh['stroke'] }}" stroke-width="1" @else stroke="{{ $sh['fill'] }}" stroke-width="0.5" @endif></path>
                        @endforeach
                        @foreach($rad['labels'] as [$ly, $txt])
                            <rect x="{{ $rad['cx'] - 40 }}" y="{{ $ly - 9 }}" width="80" height="18" rx="4" fill="#ffffff" opacity="0.94"></rect>
                            <text x="{{ $rad['cx'] }}" y="{{ $ly }}" text-anchor="middle" dominant-baseline="central" font-size="12" font-weight="600" fill="#1b1e23">{{ $txt }}</text>
                        @endforeach
                    </svg>
                    {{-- По ценам (макет G5): слои по диапазонам цены каталога, снаружи штрихованная кайма — закупка дороже рынка --}}
                    @if($rg)
                        <svg x-show="view === 'ranges'" x-cloak width="{{ $rg['width'] }}" height="{{ $rg['height'] }}" viewBox="0 0 {{ $rg['width'] }} {{ $rg['height'] }}"
                             role="img" aria-label="Лента по всем позициям со слоями по диапазонам цены и долей позиций, у которых закупка дороже рынка"
                             style="max-width:100%;height:auto;flex-shrink:0;font-family:inherit">
                            <defs>
                                <pattern id="mp-hatch-w" patternUnits="userSpaceOnUse" width="4.5" height="4.5" patternTransform="rotate(45)"><line x1="0" y1="0" x2="0" y2="4.5" stroke="#ffffff" stroke-width="1.6" opacity="0.9"></line></pattern>
                                <pattern id="mp-hatch-k" patternUnits="userSpaceOnUse" width="4.5" height="4.5" patternTransform="rotate(45)"><line x1="0" y1="0" x2="0" y2="4.5" stroke="#1b1e23" stroke-width="1.3" opacity="0.7"></line></pattern>
                            </defs>
                            @foreach($rg['band'] as $bx)
                                <line x1="{{ $bx }}" y1="{{ $rg['top'] }}" x2="{{ $bx }}" y2="{{ $rg['bottom'] }}" stroke="#1f7a4d" stroke-width="1.2"></line>
                            @endforeach
                            <line x1="{{ $rg['median'] }}" y1="{{ $rg['top'] }}" x2="{{ $rg['median'] }}" y2="{{ $rg['bottom'] }}" stroke="#1f7a4d" stroke-width="1" stroke-dasharray="2 3"></line>
                            @foreach($rg['bounds'] as $bx)
                                <line x1="{{ $bx }}" y1="{{ $rg['top'] }}" x2="{{ $bx }}" y2="{{ $rg['bottom'] }}" stroke="#3f4651" stroke-width="1.2" stroke-dasharray="6 4"></line>
                            @endforeach
                            @foreach($rg['shapes'] as $sh)
                                <path d="{{ $sh['d'] }}" fill="{{ $sh['fill'] }}" stroke="{{ $sh['fill'] }}" stroke-width="0.4"></path>
                                @if($sh['hatch'])
                                    <path d="{{ $sh['d'] }}" fill="url(#mp-hatch-{{ $sh['hatch'] }})"></path>
                                @endif
                            @endforeach
                            @foreach($rg['shares'] as [$yy, $txt])
                                <text x="{{ $rg['axisX'] - 10 }}" y="{{ $yy }}" text-anchor="end" dominant-baseline="central" font-size="12" fill="#5d6470">{{ $txt }}</text>
                            @endforeach
                            <line x1="{{ $rg['axisX'] }}" y1="{{ $rg['bottom'] + 6 }}" x2="{{ $rg['width'] - 20 }}" y2="{{ $rg['bottom'] + 6 }}" stroke="#9aa1ab"></line>
                            @foreach($rg['ticks'] as [$tx, $txt, $main])
                                <text x="{{ $tx }}" y="{{ $rg['bottom'] + 24 }}" text-anchor="middle" font-size="12" font-weight="{{ $main ? 600 : 400 }}" fill="{{ $main ? '#1b1e23' : '#5d6470' }}">{{ $txt }}</text>
                            @endforeach
                        </svg>
                    @endif
                    {{-- Продажи (макет 10.12.2026): лента ассортимента бледно, поверх по цене КП — контур всех КП и проданное:
                         золото — из наличия (сторона наличия), фиолетовый — под заказ (MarketSalesChart). --}}
                    @if(! $sl['empty'])
                        @php $sv = $sl['linear']; @endphp
                        <svg x-show="view === 'sales'" x-cloak width="{{ $sv['width'] }}" height="{{ $sv['height'] }}" viewBox="0 0 {{ $sv['width'] }} {{ $sv['height'] }}"
                             role="img" aria-label="Лента ассортимента, поверх — наши КП и продажи по цене КП относительно рынка"
                             style="max-width:100%;height:auto;flex-shrink:0;font-family:inherit">
                            @foreach($sv['band'] as $bx)
                                <line x1="{{ $bx }}" y1="{{ $sv['top'] }}" x2="{{ $bx }}" y2="{{ $sv['bottom'] }}" stroke="#1f7a4d" stroke-width="1.2"></line>
                            @endforeach
                            <line x1="{{ $sv['median'] }}" y1="{{ $sv['top'] }}" x2="{{ $sv['median'] }}" y2="{{ $sv['bottom'] }}" stroke="#1f7a4d" stroke-width="1" stroke-dasharray="2 3"></line>
                            @foreach($sv['bounds'] as $bx)
                                <line x1="{{ $bx }}" y1="{{ $sv['top'] }}" x2="{{ $bx }}" y2="{{ $sv['bottom'] }}" stroke="#3f4651" stroke-width="1.2" stroke-dasharray="6 4"></line>
                            @endforeach
                            <g opacity="0.35">
                                @foreach($sv['shapes'] as $sh)
                                    @if(! isset($sh['stroke']))<path d="{{ $sh['d'] }}" fill="{{ $sh['fill'] }}" stroke="{{ $sh['fill'] }}" stroke-width="0.5"></path>@endif
                                @endforeach
                            </g>
                            @foreach($sl['overlay'] as $ov)
                                @if(isset($ov['stroke']))
                                    <path d="{{ $ov['d'] }}" fill="none" stroke="{{ $ov['stroke'] }}" stroke-width="1.3" stroke-dasharray="{{ $ov['dash'] }}"></path>
                                @else
                                    <path d="{{ $ov['d'] }}" fill="{{ $ov['fill'] }}" stroke="{{ $ov['fill'] }}" stroke-width="0.5" opacity="0.92"></path>
                                @endif
                            @endforeach
                            @foreach($sv['shares'] as [$yy, $txt])
                                <text x="{{ $sv['axisX'] - 10 }}" y="{{ $yy }}" text-anchor="end" dominant-baseline="central" font-size="12" fill="#5d6470">{{ $txt }}</text>
                            @endforeach
                            <line x1="{{ $sv['axisX'] }}" y1="{{ $sv['bottom'] + 6 }}" x2="{{ $sv['width'] - 20 }}" y2="{{ $sv['bottom'] + 6 }}" stroke="#9aa1ab"></line>
                            @foreach($sv['ticks'] as [$tx, $txt, $main])
                                <text x="{{ $tx }}" y="{{ $sv['bottom'] + 24 }}" text-anchor="middle" font-size="12" font-weight="{{ $main ? 600 : 400 }}" fill="{{ $main ? '#1b1e23' : '#5d6470' }}">{{ $txt }}</text>
                            @endforeach
                        </svg>
                    @endif
                    {{-- Справа от диаграммы, как в макете: доли зон (нажатие — список позиций ниже) и как читать. --}}
                    <div style="flex:1 1 420px;min-width:320px;display:flex;flex-direction:column;gap:14px">
                        @if($rg)
                            {{-- «По ценам»: легенда диапазонов и таблица по ним --}}
                            <div x-show="view === 'ranges'" x-cloak style="display:flex;flex-direction:column;gap:12px">
                                <table class="w-full text-[12.5px]">
                                    <thead>
                                        <tr class="text-fg-3 text-left">
                                            <th class="py-1.5 pr-3 font-medium" title="Образцы: сильно ниже · скорее ниже · в рынке · скорее выше · сильно выше">Цена каталога</th>
                                            <th class="py-1.5 pl-3 font-medium text-right">поз.</th>
                                            <th class="py-1.5 pl-3 font-medium text-right">выше рынка</th>
                                            <th class="py-1.5 pl-3 font-medium text-right" title="Закупочная цена уже дороже медианы рынка">закупка дороже</th>
                                            <th class="py-1.5 pl-3 font-medium text-right" title="Медиана наценки (цена каталога ÷ закупочная)">наценка: ниже · рынок · выше</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($rg['rows'] as $row)
                                            <tr class="border-t border-border-subtle">
                                                <td class="py-1.5 pr-3 text-fg-1 whitespace-nowrap">
                                                    <span style="display:inline-flex;gap:2px;margin-right:6px;vertical-align:-1px">
                                                        @foreach($row['shades'] as $sc)<span style="width:10px;height:10px;border-radius:2px;background:{{ $sc }}"></span>@endforeach
                                                    </span>{{ $row['label'] }}
                                                </td>
                                                <td class="py-1.5 pl-3 text-right mono">{{ $num($row['n']) }}</td>
                                                <td class="py-1.5 pl-3 text-right mono font-semibold">{{ $row['above_pct'] }}%</td>
                                                <td class="py-1.5 pl-3 text-right mono whitespace-nowrap">{{ $row['cost'] }} <span class="text-fg-4">из {{ $row['above'] }}</span></td>
                                                <td class="py-1.5 pl-3 text-right mono whitespace-nowrap">
                                                    @foreach($row['mk'] as $mi => $mv)
                                                        @if($mi > 0)<span class="text-fg-4"> · </span>@endif<span class="{{ $mi === 2 ? 'font-semibold' : '' }}">{{ $mv === null ? '—' : '×'.number_format($mv, 2, ',', '') }}</span>
                                                    @endforeach
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                                <div class="text-[12px] text-fg-2" style="display:flex;align-items:center;gap:8px">
                                    <span style="width:40px;height:12px;border-radius:2px;background:#982520;background-image:repeating-linear-gradient(45deg, rgba(255,255,255,.9) 0 1.5px, transparent 1.5px 4.5px)"></span>
                                    закупка уже дороже медианы рынка больше чем на {{ $band }}% — снаружи ленты
                                </div>
                            </div>
                        @endif
                        {{-- «Продажи»: корректировка тенденции и доля КП, дошедших до продажи, по зонам цены КП --}}
                        <div x-show="view === 'sales'" x-cloak style="display:flex;flex-direction:column;gap:12px">
                            <label class="text-[12.5px] text-fg-1" style="display:inline-flex;align-items:center;gap:8px;cursor:pointer"
                                   title="Без позиций, отправленных в IQOT на перепроверку как сомнительные: рынок по ним, похоже, найден не тот">
                                <input type="checkbox" wire:model.live="adjust"> Учитывать корректировку тенденции
                                <span wire:loading wire:target="adjust" class="text-fg-4">· считаем…</span>
                            </label>
                            @if($sl['empty'])
                                <div class="text-fg-3 text-[13px]">Нет наших КП по позициям с ценами рынка.</div>
                            @else
                                <table class="w-full text-[12.5px]">
                                    <thead>
                                        <tr class="text-fg-3 text-left">
                                            <th class="py-1.5 pr-3 font-medium">Цена КП</th>
                                            <th class="py-1.5 pl-3 font-medium text-right" title="Позиций прайса в зоне — по цене каталога">ассорт.</th>
                                            <th class="py-1.5 pl-3 font-medium text-right" title="Доля КП, по которым была продажа: счёт оплачен или заявка закрыта как выполненная">КП → продажа</th>
                                            <th class="py-1.5 pl-3 font-medium text-right" style="color:{{ $sIn }}">наличие</th>
                                            <th class="py-1.5 pl-3 font-medium text-right" style="color:{{ $sOrd }}">заказ</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($zones as $z => $label)
                                            @php $r = $sl['rows'][$z]; @endphp
                                            <tr class="border-t border-border-subtle">
                                                <td class="py-1.5 pr-3 text-fg-1" title="{{ $hint[$z] }}">
                                                    <span style="width:10px;height:10px;border-radius:3px;background:{{ $fill[$z] }};display:inline-block;margin-right:6px;vertical-align:-1px"></span>{{ $label }}
                                                </td>
                                                <td class="py-1.5 pl-3 text-right mono text-fg-3">{{ $num($r['items']) }}</td>
                                                @foreach(['all', 'in', 'ord'] as $g)
                                                    <td class="py-1.5 pl-3 text-right mono whitespace-nowrap {{ $g === 'all' ? 'font-semibold' : '' }}" title="продано {{ $r[$g][1] }} из {{ $r[$g][0] }} КП">
                                                        {{ $pctText($r[$g][1], $r[$g][0]) }} <span class="text-fg-4 font-normal">· {{ $num($r[$g][0]) }}</span>
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                        <table x-show="view === 'linear' || view === 'radial'" class="w-full text-[12.5px]">
                            <thead>
                                <tr class="text-fg-3 text-left">
                                    <th class="py-1.5 pr-3 font-medium">Доля позиций в зоне</th>
                                    @foreach(['all' => 'Всего', 'in_stock' => 'В наличии', 'to_order' => 'Под заказ'] as $key => $label)
                                        <th class="py-1.5 pl-3 font-medium text-right">{{ $label }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($zones as $z => $label)
                                    <tr class="border-t border-border-subtle">
                                        <td class="py-1.5 pr-3 text-fg-1" title="{{ $hint[$z] }}">
                                            <span style="width:10px;height:10px;border-radius:3px;background:{{ $fill[$z] }};display:inline-block;margin-right:6px;vertical-align:-1px"></span>{{ $label }}
                                        </td>
                                        @foreach($stocks as $key => $_)
                                            @php $c = $s['counts'][$key][$z]; $sel = $zone === $z && $stock === $key; @endphp
                                            <td class="py-1.5 pl-3 text-right mono whitespace-nowrap">
                                                <button type="button" wire:click="pick('{{ $key }}', '{{ $z }}')" @disabled($c === 0)
                                                        title="{{ $num($c) }} поз. — нажмите, чтобы открыть список"
                                                        class="{{ $sel ? 'text-sky-700 font-semibold' : 'text-fg-1' }}" style="background:none;border:0;padding:0;cursor:{{ $c ? 'pointer' : 'default' }}">
                                                    {{ $pctText($c, $s['totals'][$key]) }} <span class="text-fg-4">· {{ $num($c) }}</span>
                                                </button>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                                <tr class="border-t border-border">
                                    <td class="py-1.5 pr-3 text-fg-2 font-medium">Всего с ценами рынка</td>
                                    @foreach($stocks as $key => $_)
                                        <td class="py-1.5 pl-3 text-right mono font-semibold">{{ $num($s['totals'][$key]) }}</td>
                                    @endforeach
                                </tr>
                            </tbody>
                        </table>
                        <div class="text-[13px] text-fg-2">
                            <div x-show="view === 'linear'">Лента идёт от самой дешёвой позиции (вверху) к самой дорогой (внизу), слева направо — цена относительно рынка.</div>
                            <div x-show="view === 'radial'" x-cloak>Лента идёт спиралью от центра (самые дешёвые) наружу (самые дорогие); радиус — цена относительно рынка. Внутрь — в наличии, наружу — под заказ.</div>
                            <div x-show="view === 'sales'" x-cloak>Бледная лента — ассортимент, как в линейной. Поверх — наши КП с начала данных по цене КП без НДС: пунктир — сколько КП с такой ценой, внутри — сколько из них продано. Продажа — позиция в счёте, счёт оплачен или заявка закрыта как выполненная (постоплата). Рынок — сегодняшний мониторинг.</div>
                            <div x-show="view === 'ranges'" x-cloak>Как линейная, но внутри ленты — слои по цене каталога: от центра наружу — от дешёвых товаров к дорогим. Снаружи штрихованная кайма — позиции, которые уже на закупке дороже рынка: их не продать в рынок и без наценки.</div>
                            <div x-show="view !== 'sales'" style="margin-top:8px">Где лента толще — там больше позиций с такой ценой. Цвет — зона: синий дешевле рынка, зелёный в рынке, красный дороже.</div>
                            <div style="margin-top:8px" class="text-fg-3"><span x-show="view === 'linear' || view === 'radial'">Нажмите на долю в таблице — ниже откроется список позиций. </span>За границами рынка шкала сжата: позиции, которые дороже максимума в десятки раз, иначе растянули бы ленту.</div>
                        </div>
                    </div>
                </div>
                @if(! $sl['empty'])
                    @php $cv = $sl['conv']; @endphp
                    <div x-show="view === 'sales'" x-cloak style="margin-top:18px">
                        <div class="text-[13px] text-fg-1 font-medium" style="margin-bottom:4px">Сколько КП доходит до продажи — по цене КП относительно рынка</div>
                        <div class="text-[12px] text-fg-3" style="margin-bottom:6px">Толстая линия — тенденция, бледная — сглаженные данные, точки — зоны (от {{ \App\Services\Iqot\MarketSalesChart::ZONE_MIN_KP }} КП) с диапазоном 95%: где он широкий, КП мало для вывода.</div>
                        <svg width="{{ $cv['width'] }}" height="{{ $cv['height'] }}" viewBox="0 0 {{ $cv['width'] }} {{ $cv['height'] }}" role="img"
                             aria-label="Доля КП, дошедших до продажи, по цене КП относительно рынка: из наличия и под заказ" style="max-width:100%;height:auto;font-family:inherit">
                            <rect x="{{ $cv['band'][0] }}" y="{{ $cv['top'] }}" width="{{ $cv['band'][1] - $cv['band'][0] }}" height="{{ $cv['bottom'] - $cv['top'] }}" fill="#1f7a4d" opacity="0.07"></rect>
                            @foreach($cv['grid'] as [$gy, $gt])
                                <line x1="50" y1="{{ $gy }}" x2="{{ $cv['width'] - 20 }}" y2="{{ $gy }}" stroke="#e4e4e7"></line>
                                <text x="40" y="{{ $gy }}" text-anchor="end" dominant-baseline="central" font-size="11" fill="#5d6470">{{ $gt }}</text>
                            @endforeach
                            @foreach($cv['bounds'] as [$bx, $bt])
                                <line x1="{{ $bx }}" y1="{{ $cv['top'] }}" x2="{{ $bx }}" y2="{{ $cv['bottom'] }}" stroke="#3f4651" stroke-width="1" stroke-dasharray="{{ $bt === 'медиана' ? '2 3' : '6 4' }}"></line>
                                <text x="{{ $bx }}" y="{{ $cv['bottom'] + 16 }}" text-anchor="middle" font-size="11" fill="#5d6470">{{ $bt }}</text>
                            @endforeach
                            @foreach($cv['lines'] as $ln)
                                <polyline points="{{ $ln['points'] }}" fill="none" stroke="{{ $ln['color'] }}" stroke-width="{{ $ln['width'] }}" opacity="{{ $ln['opacity'] }}" stroke-linejoin="round" stroke-linecap="round"></polyline>
                            @endforeach
                            @foreach($cv['points'] as $pt)
                                <line x1="{{ $pt['x'] }}" y1="{{ $pt['y1'] }}" x2="{{ $pt['x'] }}" y2="{{ $pt['y2'] }}" stroke="{{ $pt['color'] }}" stroke-width="1.2" opacity="0.6"></line>
                                <circle cx="{{ $pt['x'] }}" cy="{{ $pt['y'] }}" r="3.5" fill="#ffffff" stroke="{{ $pt['color'] }}" stroke-width="1.8"></circle>
                                <text x="{{ $pt['lx'] }}" y="{{ $pt['y'] }}" text-anchor="{{ $pt['anchor'] }}" dominant-baseline="central" font-size="11" font-weight="600" fill="{{ $pt['color'] }}">{{ $pt['label'] }}</text>
                            @endforeach
                        </svg>
                    </div>
                @endif
            @endif
        </div>
    </div>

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
