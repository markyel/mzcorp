{{-- Карточка заявки → «Поставщики»: предложения поставщиков по позициям заявки — тот же блок позиции, что в «Актуализации
     цен» (_po-item: «Закупаем здесь» / «Уточнить» / «Игнорировать», комментарий для 1С, последняя закупка, переписка под
     строкой). Нижняя полоса — та же, что в «Актуализации цен», и выгружает тем же путём (PriceOffers::cardBar / exportCard);
     вместо списка «+ В выгрузку» — все позиции заявки с выбранным поставщиком, поэтому «+ В выгрузку» в шапке позиции нет.
     Кнопки — только для того, что ещё не сделано (25.12.2026): всё выгружено и завершено — красной кнопки нет. --}}
@php
    $cardItems = $this->cardItems;
@endphp
<div class="pa" style="gap: 0">
    @include('livewire.quoteparts._po-styles')
    @if($cardItems->isNotEmpty())
        {{-- Все позиции свёрнуты (25.12.2026). Раскрытые помнит страница; шапка колонок и ширина под них — когда есть что показывать. --}}
        @php $foldKeys = $cardItems->map(fn ($it) => $it['sku'].($this->cardSection($it) === 'closed' ? ':closed' : ''))->values()->all(); @endphp
        <div x-data="{ shown: {}, flip(k) { this.shown[k] = ! this.shown[k] }, any(keys) { return keys.some(k => this.shown[k]) }, all(keys, on) { keys.forEach(k => this.shown[k] = on) } }">
        @if(count($foldKeys) > 1)
            <div style="display: flex; justify-content: flex-end; padding: 6px 16px; border-bottom: 1px solid var(--border)">
                <button type="button" class="pa-btn pa-btn-link" style="height: 22px" x-on:click="all(@js($foldKeys), ! any(@js($foldKeys)))" x-text="any(@js($foldKeys)) ? 'Свернуть все' : 'Развернуть все'">Развернуть все</button>
            </div>
        @endif
        <div style="overflow-x: auto">
            <div x-bind:style="any(@js($foldKeys)) ? 'min-width: 860px' : ''">
                <div class="pa-grid pa-colhead" x-show="any(@js($foldKeys))" x-cloak>
                    <span>Поставщик · ответ</span><span style="text-align: right">Цена</span><span>Условия</span><span>Комментарий для 1С</span><span style="text-align: right">Решение</span>
                </div>
                @foreach($cardItems as $it)
                    @include('livewire.quoteparts._po-item', ['it' => $it, 'section' => $this->cardSection($it)])
                @endforeach
            </div>
        </div>
        </div>

        @if($canExport)
            @php $cb = $this->cardBar; $n = $cb['chosen']->count(); $nExport = $cb['export']->count(); $nFinish = $cb['finish']->count();
                $nBoth = $cb['export']->concat($cb['finish'])->unique('sku')->count(); $cnt = fn (int $k) => $k ? ' · '.$k : ''; @endphp
            {{-- Сопроводительный файл скачивается следом за файлом для 1С (PriceOffers::exportPositions). --}}
            <div class="pa-bar" x-data x-on:qp-export-go.window="$wire.exportCard($event.detail.finish)" x-on:qp-companion-download.window="setTimeout(() => { const a = document.createElement('a'); a.href = $event.detail.url; a.download = ''; document.body.appendChild(a); a.click(); a.remove(); }, 800)">
                <div style="display: flex; flex-direction: column; gap: 6px; min-width: 220px">
                    <span style="font-size: 13px"><b class="tnum">Выбрано {{ $n }} из {{ $cb['total'] }}</b> <span style="color: var(--fg-3)">· поставщик выбран{{ $n > 0 ? ' · на ≈ '.number_format($cb['sum'], 0, ',', ' ').' ₽' : '' }}</span></span>
                    <div class="pa-progress"><div style="width: {{ $cb['total'] > 0 ? round($n / $cb['total'] * 100) : 0 }}%"></div></div>
                </div>
                <div style="flex: 1"></div>
                @if($exportNote)
                    <span style="display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 500; color: var(--status-ok-fg)">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>{{ $exportNote }}
                        @if($companionExportId)<a href="{{ route('quoteparts.price-exports.companion', $companionExportId) }}" style="color: var(--accent); text-decoration: underline">сопроводительный файл</a>@endif</span>
                @elseif($n > 0 && $nExport === 0)
                    <span style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 500; color: var(--status-ok-fg)">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>Выгружено в 1С{{ $cb['exported_at'] ? ' '.$cb['exported_at']->timezone(config('app.timezone'))->format('d.m H:i') : '' }}{{ $nFinish === 0 ? ', сбор цен завершён' : '' }}</span>
                @endif
                @if($cb['idle'])<span style="font-size: 13px; color: var(--fg-3)">Сбор цен завершён</span>@endif
                @if($n > 0 && $nExport === 0)
                    <button type="button" wire:click="exportCard(false, true)" wire:loading.attr="disabled" class="pa-btn pa-btn-link" style="align-self: center"
                            title="Скачать файл для 1С снова — все выбранные позиции заявки">Выгрузить ещё раз</button>
                @endif
                @if(($n === 0 && ! $cb['idle']) || $nFinish > 0)
                <button type="button" wire:click="finishCard" wire:loading.attr="disabled" @disabled($n === 0) class="pa-bar-btn {{ $n > 0 && $nExport === 0 ? 'is-primary' : 'is-secondary' }}"
                        wire:confirm="Завершить сбор цен по {{ $nFinish }} поз.? Уйдут из «Актуализации цен» и вернутся, если придёт новое предложение. В заявке цены останутся."
                        title="Убрать позиции с выбранным поставщиком из «Актуализации цен», без выгрузки. В заявке цены останутся.">Завершить сбор цен{{ $cnt($nFinish) }}</button>
                @endif
                @if(($n === 0 && ! $cb['idle']) || $nExport > 0)
                {{-- Все невыгруженные уже завершены (завершили без выгрузки или сменили выбор) — выгрузка обновляет и итог позиции. --}}
                <button type="button" wire:click="exportCard({{ $n > 0 && $nFinish === 0 ? 'true' : 'false' }}, true)" wire:loading.attr="disabled" @disabled($n === 0) class="pa-bar-btn is-secondary"
                        title="Выгрузить в 1С позиции заявки с выбранным поставщиком — как в «Актуализации цен»: все цены позиции, выбранная — «закупаем здесь». Плюс сопроводительный файл.{{ $nFinish > 0 ? ' Сбор цен продолжается.' : '' }}">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>Выгрузить в 1С{{ $cnt($nExport) }}</button>
                @endif
                @if(($n === 0 && ! $cb['idle']) || ($nExport > 0 && $nFinish > 0))
                <button type="button" wire:click="exportCard(true, true)" wire:loading.attr="disabled" @disabled($n === 0) class="pa-bar-btn is-primary"
                        wire:confirm="Выгрузить {{ $nBoth }} поз. в 1С и завершить сбор цен? Уйдут из «Актуализации цен» и вернутся, если придёт новое предложение."
                        title="Выгрузить в 1С и убрать позиции из «Актуализации цен». В заявке цены останутся.">Выгрузить и завершить сбор цен{{ $cnt($nBoth) }}</button>
                @endif
            </div>
        @endif
    @endif

    {{-- Окно переписки с поставщиком — своим компонентом: открытие не пересчитывает страницу. --}}
    <livewire:quote-parts.supplier-thread wire:key="po-supplier-thread" />
    {{-- Окна «Внести цену поставщика» и «Перенести предложение» — своим компонентом: поиск в них не перерисовывает страницу. --}}
    @if(\App\Livewire\QuoteParts\PriceRequest::canSend())
        <livewire:quote-parts.offer-dialog wire:key="po-offer-dialog" />
        {{-- «Поставщик для 1С» за ценой агента: подтвердили — выгрузка продолжается. --}}
        <livewire:quote-parts.export-suppliers wire:key="po-export-suppliers" />
    @endif
</div>
