<div class="space-y-4" x-data="{ sel: [], exNote: '', exOpen: null }" @price-work-sent.window="sel = []"
     @price-work-excluded.window="sel = sel.filter(i => ! $event.detail.cids.includes(i)); exNote = ''; exOpen = null">
    @php
        $c = $this->calc;
        $rows = $this->rows;
        $shownRows = array_slice($rows, 0, $this->shown);
        $ch = $this->chart;
        $asked = $this->asked;
        $cards = $this->cards;
        $markets = $this->markets;
        $exclusions = $this->exclusions;
        $zones = \App\Services\Iqot\IqotMarketPositionService::ZONES;
        [$cIn, $cOrd] = [\App\Services\Iqot\MarketSalesChart::COLOR_IN, \App\Services\Iqot\MarketSalesChart::COLOR_ORD];
        $num = fn ($v) => number_format((float) $v, 0, ',', ' ');
        $pct1 = fn ($v) => number_format($v * 100, 1, ',', '');
        $kp = array_sum(array_column($rows, 'kp'));
        $sold = array_sum(array_column($rows, 'sold'));
        $lost = array_sum(array_column($rows, 'lost'));
        $dear = count(array_filter($rows, fn ($r) => $r['purchase_above']));
        $noPurchase = count(array_filter($rows, fn ($r) => $r['purchase'] === null));
        $check = count(array_filter($rows, fn ($r) => $r['check_market']));
        $rechecked = $this->adjust ? $c['excluded'] : count(\App\Services\Iqot\MarketSalesChart::rechecked());
        // «Выбрать все показанные» — без «проверьте рынок»: сначала рынок, потом поставщики.
        $pickable = array_values(array_map(fn ($r) => $r['cid'], array_filter($shownRows, fn ($r) => ! $r['check_market'])));
        $segBtn = fn (bool $on) => 'padding:4px 12px;border:0;cursor:pointer;'.($on ? 'background:#1b1e23;color:#ffffff' : 'background:#ffffff;color:#3f4651');
    @endphp

    {{-- Шапка и фильтры --}}
    <div class="ds-card">
        <div class="ds-card-header">
            <h3>IQOT · работа с ценами</h3>
            <a href="{{ route('iqot.market') }}" class="btn btn-sm ml-auto" wire:navigate>← Позиция в рынке</a>
        </div>
        <div class="px-4 pb-3 space-y-3">
            <div class="text-[13px] text-fg-2" style="max-width:900px">
                Позиции, которые недобирают продаж из-за цены выше рынка. Линия — средний win-rate: доля наших КП, дошедших до продажи.
                В список попадает позиция, у которой и цена каталога, и цены в наших КП выше рынка, а тенденция при такой цене ниже среднего.
                Дешевле рынка с низким win-rate — причина не в цене, таких здесь нет.
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:10px 20px;align-items:center" class="text-[12.5px]">
                <div style="display:inline-flex;border:1px solid #e4e4e7;border-radius:6px;overflow:hidden">
                    @foreach(\App\Livewire\Iqot\PriceWork::GROUPS as $g => $label)
                        <button type="button" wire:click="setGroup('{{ $g }}')" class="text-[12px]"
                                style="{{ $segBtn($group === $g) }}{{ $loop->first ? '' : ';border-left:1px solid #e4e4e7' }}">{{ $label }}</button>
                    @endforeach
                </div>
                @if($this->supplyGroupCounts !== [])
                    <div style="display:inline-flex;border:1px solid #e4e4e7;border-radius:6px;overflow:hidden" title="Группа товара из карточки">
                        <button type="button" wire:click="setSupplyGroup('')" class="text-[12px]" style="{{ $segBtn($supplyGroup === '') }}">Все группы</button>
                        @foreach($this->supplyGroupCounts as $code => $n)
                            <button type="button" wire:click="setSupplyGroup('{{ $code }}')" class="text-[12px]"
                                    style="{{ $segBtn($supplyGroup === $code) }};border-left:1px solid #e4e4e7">{{ \App\Models\SupplyGroup::label($code) }} <span style="opacity:.6">{{ $n }}</span></button>
                        @endforeach
                    </div>
                @endif
                <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer" class="text-fg-1"
                       title="Без позиций, отправленных в IQOT на перепроверку как сомнительные: рынок по ним, похоже, найден не тот">
                    <input type="checkbox" wire:model.live="adjust"> Учитывать корректировку тенденции
                </label>
                <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer" class="text-fg-1">
                    <input type="checkbox" wire:model.live="fresh"> Скрыть запрошенные в QuoteParts за {{ \App\Services\Iqot\MarketPriceWork::FRESH_DAYS }} дней
                </label>
                <span wire:loading class="text-fg-4">считаем…</span>
                <span class="text-fg-4">{{ $this->adjust ? 'Без '.$rechecked.' поз. на перепроверке в IQOT.' : 'С позициями на перепроверке в IQOT ('.$rechecked.').' }}</span>
            </div>
        </div>
    </div>

    @if($c['avg'] <= 0)
        <div class="ds-card"><div class="px-4 py-6 text-center text-fg-3 text-[13px]">Мало КП по позициям с ценами рынка — считать не из чего.</div></div>
    @else
        {{-- График и итоги --}}
        <div class="ds-card">
            <div class="px-4 py-4" style="display:flex;flex-wrap:wrap;gap:24px;align-items:flex-start">
                <div style="flex:0 1 auto;max-width:100%">
                    <div class="text-[13px] text-fg-1 font-medium" style="margin-bottom:6px">Доля КП, дошедших до продажи, и средний win-rate</div>
                    <svg width="{{ $ch['width'] }}" height="{{ $ch['height'] }}" viewBox="0 0 {{ $ch['width'] }} {{ $ch['height'] }}" role="img"
                         aria-label="Тенденция доли продаж по положению цены КП, средний win-rate и область потерь выше рынка" style="max-width:100%;height:auto;font-family:inherit">
                        <rect x="{{ $ch['band'][0] }}" y="{{ $ch['top'] }}" width="{{ $ch['band'][1] - $ch['band'][0] }}" height="{{ $ch['bottom'] - $ch['top'] }}" fill="#1f7a4d" opacity="0.08"></rect>
                        @foreach($ch['grid'] as [$gy, $gt])
                            <line x1="{{ $ch['left'] }}" y1="{{ $gy }}" x2="{{ $ch['right'] }}" y2="{{ $gy }}" stroke="#eceef2"></line>
                            <text x="{{ $ch['left'] - 8 }}" y="{{ $gy }}" text-anchor="end" dominant-baseline="central" font-size="11" fill="#9aa1ab">{{ $gt }}</text>
                        @endforeach
                        @foreach($ch['bounds'] as [$bx, $bt, $main])
                            <line x1="{{ $bx }}" y1="{{ $ch['top'] }}" x2="{{ $bx }}" y2="{{ $ch['bottom'] }}" stroke="{{ $main ? '#9aa1ab' : '#e4e4e7' }}" stroke-dasharray="{{ $main ? '' : '3 4' }}"></line>
                            <text x="{{ $bx }}" y="{{ $ch['bottom'] + 16 }}" text-anchor="middle" font-size="11" fill="#5d6470">{{ $bt }}</text>
                        @endforeach
                        @foreach($ch['losses'] as $d)
                            <path d="{{ $d }}" fill="#c62a2a" opacity="0.13"></path>
                        @endforeach
                        <line x1="{{ $ch['left'] }}" y1="{{ $ch['avg_y'] }}" x2="{{ $ch['right'] }}" y2="{{ $ch['avg_y'] }}" stroke="#1b1e23" stroke-width="1.4" stroke-dasharray="6 4"></line>
                        <text x="{{ $ch['left'] + 6 }}" y="{{ $ch['avg_y'] - 6 }}" font-size="11.5" font-weight="600" fill="#1b1e23">средний win-rate {{ $pct1($ch['avg']) }}%</text>
                        @foreach($ch['lines'] as $ln)
                            <polyline points="{{ $ln['points'] }}" fill="none" stroke="{{ $ln['color'] }}" stroke-width="2.6" stroke-linecap="round"></polyline>
                        @endforeach
                        @foreach($ch['ticks'] as $tk)
                            <line x1="{{ $tk['x'] }}" y1="{{ $ch['bottom'] }}" x2="{{ $tk['x'] }}" y2="{{ $ch['bottom'] - $tk['h'] }}" stroke="{{ $tk['color'] }}" stroke-width="1.2" opacity="0.7"></line>
                        @endforeach
                        <text x="{{ $ch['right'] }}" y="{{ $ch['bottom'] + 34 }}" text-anchor="end" font-size="10.5" fill="#9aa1ab">положение цены КП относительно рынка →</text>
                    </svg>
                    <div style="display:flex;flex-wrap:wrap;gap:6px 18px;margin-top:6px" class="text-[12px] text-fg-2">
                        @if($group !== 'ord')<span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:{{ $cIn }}"></span>в наличии</span>@endif
                        @if($group !== 'in')<span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:{{ $cOrd }}"></span>под заказ</span>@endif
                        <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:18px;height:10px;border-radius:2px;background:#c62a2a;opacity:.3"></span>потери выше рынка</span>
                        <span class="text-fg-3">риски внизу — позиции списка по цене в КП, выше — больше упущено</span>
                    </div>
                </div>
                <div style="flex:1 1 300px;min-width:260px;display:flex;flex-direction:column;gap:12px">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
                        @foreach([[count($rows), $showExcluded ? 'исключено из списка' : 'позиций в работу'], ['≈ '.$num($lost), 'упущено сделок'], [$num($kp), 'КП по ним'], [($kp ? round(100 * $sold / $kp) : 0).'%', 'win-rate по ним']] as [$v, $l])
                            <div><div class="mono font-semibold text-fg-1" style="font-size:22px;line-height:1.2">{{ $v }}</div><div class="text-[12px] text-fg-3">{{ $l }}</div></div>
                        @endforeach
                    </div>
                    <div class="text-[12.5px] text-fg-2">
                        Закупка дороже медианы рынка — <b>{{ $dear }}</b>: нужен поставщик дешевле. Закупка ниже — <b>{{ count($rows) - $dear - $noPurchase }}</b>: цену можно снизить наценкой.@if($noPurchase) Без закупочной цены — {{ $noPurchase }}.@endif
                        @if($check)<br>«Проверьте рынок» — <b>{{ $check }}</b>: наша цена в {{ rtrim(rtrim(number_format((float) config('services.iqot.monitoring.doubtful_ratio', 3), 1, ',', ''), '0'), ',') }} раза и больше выше медианы, в мониторинге, вероятно, другой товар.@endif
                    </div>
                    <div class="text-[12px] text-fg-3">Ещё {{ $c['discounted'] }} поз. с ценой каталога выше рынка не вошли: в КП по ним уже дают рыночную цену.</div>
                    <div class="text-[12px] text-fg-3"><b class="text-fg-2">Упущено сделок</b> — КП по позиции × (средний win-rate − тенденция при её цене в КП). Продажа — позиция в счёте, счёт оплачен или заявка закрыта как выполненная.</div>
                </div>
            </div>
        </div>

        {{-- Позиции --}}
        <div class="ds-card">
            <div class="ds-card-header">
                <h3>{{ $showExcluded ? 'Исключённые из списка' : 'Позиции в работу' }} · {{ count($rows) }}</h3>
                <button type="button" wire:click="toggleExcluded" class="btn btn-sm ml-3"
                        title="Позиции, по которым работать с ценой не нужно: кто, когда и почему исключил">{{ $showExcluded ? '← К позициям в работу' : 'Исключённые · '.$this->excludedCount }}</button>
                <label class="ml-auto text-[12.5px] text-fg-2" style="display:inline-flex;align-items:center;gap:8px;cursor:pointer" title="Кроме «проверьте рынок»">
                    <input type="checkbox" @change="const ids = @js($pickable); sel = $event.target.checked ? [...new Set([...sel, ...ids])] : sel.filter(i => ! ids.includes(i))"> Выбрать показанные
                </label>
            </div>
            <div class="px-4 pb-4 overflow-x-auto">
                @if($rows === [])
                    <div class="text-fg-3 text-[13px] py-6 text-center">Нет позиций по этим фильтрам.</div>
                @else
                    {{-- Без горизонтальной прокрутки (заказчик, 10.12.2026): 8 колонок — смежное в одной ячейке. --}}
                    @php
                        $chip = fn (string $text, string $bg = '#eef0f4', string $fg = '#3f4651') => '<span style="display:inline-block;font-size:11px;font-weight:500;line-height:18px;padding:0 7px;border-radius:99px;white-space:nowrap;font-family:inherit;background:'.$bg.';color:'.$fg.'">'.e($text).'</span>';
                    @endphp
                    <table class="w-full text-[12.5px]">
                        <thead>
                            <tr class="text-fg-3 text-left">
                                <th class="py-1.5 pr-2 font-medium" style="width:24px"></th>
                                <th class="py-1.5 pr-3 font-medium">Позиция</th>
                                <th class="py-1.5 px-2 font-medium text-right" title="Цена каталога без НДС и где цены наших КП относительно рынка">Цена · в КП</th>
                                <th class="py-1.5 px-2 font-medium text-right">Рынок</th>
                                <th class="py-1.5 px-2 font-medium" title="Закупка без НДС; ниже — последняя закупка в 1С, от неё рассчитана цена каталога">Закупка · цена рассчитана от</th>
                                <th class="py-1.5 px-2 font-medium text-right" title="Продано из КП, win-rate и тенденция при цене в КП">Продажи</th>
                                <th class="py-1.5 px-2 font-medium text-right" title="КП × (средний win-rate − тенденция при цене в КП)">Упущено</th>
                                <th class="py-1.5 pl-2 font-medium text-right" title="Последний запрос поставщикам через QuoteParts">QP</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($shownRows as $r)
                                @php $delta = $r['median'] > 0 ? $r['our'] / $r['median'] - 1 : 0; $a = $asked[$r['sku']] ?? null; $card = $cards[$r['cid']] ?? ['groups' => [], 'last' => null]; $isOpen = in_array($r['cid'], $openMarkets, true); $last = $card['last']; @endphp
                                <tr class="border-t border-border-subtle align-top" wire:key="pw-{{ $r['cid'] }}" :style="sel.includes({{ $r['cid'] }}) ? 'background:#fff8e6' : ''">
                                    <td class="py-2 pr-2"><input type="checkbox" value="{{ $r['cid'] }}" x-model.number="sel" aria-label="Выбрать {{ $r['sku'] }}"></td>
                                    <td class="py-2 pr-3" style="min-width:220px">
                                        <a href="{{ route('iqot.index', ['src' => 'monitoring', 'q' => $r['sku']]) }}" class="mono text-sky-700 hover:underline" title="Цены рынка по позиции в разделе IQOT">{{ $r['sku'] }}</a>
                                        <span class="text-fg-1">{{ $r['name'] }}</span>
                                        <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:3px">
                                            {!! $r['in'] ? $chip('в наличии', '#e6f2eb', '#1f7a4d') : $chip('под заказ') !!}
                                            @foreach($card['groups'] as $gl){!! $chip($gl, '#eef1fb', '#33427a') !!}@endforeach
                                            @if($r['check_market'])
                                                <span title="Наша цена в {{ number_format($r['our'] / $r['median'], 1, ',', '') }} раза выше медианы рынка — вероятно, в мониторинге другой товар или другая комплектность. Сначала проверьте рынок.">{!! $chip('проверьте рынок', '#fdf0d5', '#8a5a00') !!}</span>
                                            @endif
                                        </div>
                                        @if($ex = $exclusions[$r['cid']] ?? null)
                                            {{-- Исключена: кто, когда, почему; цена каталога с тех пор изменилась — повод пересмотреть. --}}
                                            <div class="text-[12px] text-fg-2" style="margin-top:4px">
                                                Исключил{{ $ex->excludedBy ? ' '.$ex->excludedBy->name : 'и' }} {{ $ex->created_at->format('d.m.Y') }}@if($ex->comment): «{{ $ex->comment }}»@endif
                                                @if($ex->catalog_price !== null && $ex->catalogItem && abs((float) $ex->catalogItem->price - (float) $ex->catalog_price) >= 0.01)
                                                    <span title="Цена каталога была {{ $num($ex->catalog_price) }} ₽, сейчас {{ $num($ex->catalogItem->price) }} ₽ (с НДС)">{!! $chip('цена изменилась', '#fdf0d5', '#8a5a00') !!}</span>
                                                @endif
                                                <button type="button" wire:click="restore({{ $r['cid'] }})" class="btn btn-xs ml-1">Вернуть</button>
                                            </div>
                                        @else
                                            <div style="margin-top:4px">
                                                <button type="button" x-show="exOpen !== {{ $r['cid'] }}" @click="exOpen = {{ $r['cid'] }}; exNote = ''" class="text-[12px] text-fg-3 hover:underline"
                                                        style="background:none;border:0;padding:0;cursor:pointer" title="Работать с ценой этой позиции не нужно">исключить из списка</button>
                                                <div x-show="exOpen === {{ $r['cid'] }}" x-cloak style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                                                    <input type="text" x-model="exNote" placeholder="Почему не нужно (необязательно)" maxlength="1000"
                                                           class="text-[12px]" style="flex:1 1 180px;min-width:0;padding:3px 8px;border:1px solid #d4d4d8;border-radius:6px"
                                                           @keydown.enter.prevent="$wire.exclude([{{ $r['cid'] }}], exNote)" @keydown.escape="exOpen = null">
                                                    <button type="button" class="btn btn-xs" @click="$wire.exclude([{{ $r['cid'] }}], exNote)">Исключить</button>
                                                    <button type="button" class="btn btn-xs" @click="exOpen = null">Отмена</button>
                                                </div>
                                            </div>
                                        @endif
                                    </td>
                                    <td class="py-2 px-2 text-right whitespace-nowrap">
                                        <span class="mono">{{ $num($r['our']) }} ₽</span>
                                        <div class="text-fg-4 mono">+{{ number_format($delta * 100, 0, ',', ' ') }}% к медиане</div>
                                        <div style="margin-top:2px" title="Где цены наших КП по позиции относительно рынка">{!! $r['kp_zone'] === 'far_above' ? $chip('КП: '.$zones[$r['kp_zone']], '#fbeaea', '#c62a2a') : $chip('КП: '.$zones[$r['kp_zone']]) !!}</div>
                                    </td>
                                    <td class="py-2 px-2 text-right mono whitespace-nowrap">{{ $num($r['median']) }} ₽
                                        <div><button type="button" wire:click="toggleMarket({{ $r['cid'] }})" class="text-sky-700 hover:underline" style="background:none;border:0;padding:0;cursor:pointer"
                                                     title="Цены конкурентов по позиции — здесь же, под строкой">{{ $isOpen ? '▾' : '▸' }} {{ $r['offers'] }} цен</button></div>
                                        <div class="text-fg-4">макс. {{ $num($r['max']) }} ₽</div></td>
                                    <td class="py-2 px-2" style="min-width:170px;max-width:240px">
                                        @if($r['purchase'] === null)
                                            <span class="text-fg-4">закупки нет</span>
                                        @else
                                            <span class="mono whitespace-nowrap">{{ $num($r['purchase']) }} ₽</span>
                                            {!! $r['purchase_above'] ? $chip('дороже рынка', '#fbeaea', '#c62a2a') : $chip('ниже рынка', '#e6f2eb', '#1f7a4d') !!}
                                        @endif
                                        @if($last)
                                            <div class="text-fg-2" style="margin-top:2px;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical" title="{{ $last->supplier_name_1c }}">{{ $last->supplier_name_1c ?: '—' }}</div>
                                            <div class="text-fg-4 mono whitespace-nowrap">{{ $last->priced_at?->format('d.m.y') }} · {{ rtrim(rtrim(number_format((float) $last->price, 2, ',', ' '), '0'), ',') }} {{ $last->currency }}</div>
                                        @else
                                            <div class="text-fg-4">нет закупки в 1С</div>
                                        @endif
                                    </td>
                                    <td class="py-2 px-2 text-right mono whitespace-nowrap">{{ $r['sold'] }} из {{ $r['kp'] }}
                                        <div class="text-fg-1">{{ round(100 * $r['sold'] / $r['kp']) }}%</div>
                                        <div class="text-fg-4">тенд. {{ round(100 * $r['trend']) }}%</div></td>
                                    <td class="py-2 px-2 text-right mono whitespace-nowrap font-semibold" style="color:#c62a2a">{{ number_format($r['lost'], 1, ',', '') }}</td>
                                    <td class="py-2 pl-2 text-right whitespace-nowrap text-fg-3 mono" title="{{ $a ? 'Последний запрос поставщикам через QuoteParts' : 'За '.\App\Services\Iqot\MarketPriceWork::ASKED_DAYS.' дней не запрашивали' }}">{{ $a ? \Illuminate\Support\Carbon::parse($a)->format('d.m') : '—' }}</td>
                                </tr>
                                {{-- Цены конкурентов — тот же блок, что в карточке товара и на странице IQOT, с «Не тот товар». --}}
                                @if($isOpen && ($mk = $markets[$r['cid']] ?? null))
                                    <tr wire:key="pw-mk-{{ $r['cid'] }}" class="bg-surface-2">
                                        <td colspan="8" class="px-2 py-2.5">
                                            @include('livewire.iqot._market', ['market' => $mk['market'], 'mon' => $mk['mon'], 'pos' => $mk['pos'], 'canFlag' => true, 'fb' => $mk['mon'] ? ($this->feedbackMap[$mk['mon']->client_ref] ?? null) : null])
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                    @if(count($rows) > $this->shown)
                        <div class="mt-3"><button type="button" wire:click="showMore" class="btn btn-sm">Показать ещё · {{ count($rows) - $this->shown }}</button></div>
                    @endif
                @endif
            </div>
        </div>

        {{-- Выбор → панель «Запрос поставщикам» (как в разделе «QuoteParts») --}}
        <div x-show="sel.length" x-cloak style="position:sticky;bottom:0;z-index:30">
            <div class="ds-card" style="box-shadow:0 -6px 20px rgba(0,0,0,.08)">
                <div class="px-4 py-3" style="display:flex;flex-wrap:wrap;gap:10px 16px;align-items:center">
                    <span class="text-[13px] text-fg-1">Выбрано <b x-text="sel.length"></b> поз.</span>
                    <button type="button" class="btn btn-sm btn-primary" @click="$wire.ask(sel)">Запросить в QuoteParts</button>
                    <button type="button" class="btn btn-sm" @click="sel = []">Снять выбор</button>
                    @unless($showExcluded)
                        <span style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap">
                            <input type="text" x-model="exNote" placeholder="Почему не нужно (необязательно)" maxlength="1000" class="text-[12px]"
                                   style="width:240px;max-width:100%;padding:3px 8px;border:1px solid #d4d4d8;border-radius:6px">
                            <button type="button" class="btn btn-sm" @click="$wire.exclude(sel, exNote)" title="Работать с ценой выбранных позиций не нужно">Исключить выбранные</button>
                        </span>
                    @endunless
                </div>
            </div>
        </div>
    @endif

    @if(\App\Livewire\QuoteParts\PriceRequest::canSend())
        <livewire:quote-parts.price-request wire:key="pw-price-request" />
    @endif
</div>
