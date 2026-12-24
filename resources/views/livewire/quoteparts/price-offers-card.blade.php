{{-- Карточка заявки → «Поставщики»: предложения поставщиков по позициям заявки — тот же блок позиции, что в «Актуализации
     цен» (_po-item: «Закупаем здесь» / «Уточнить» / «Игнорировать», комментарий для 1С, последняя закупка, переписка под
     строкой). Нижняя полоса — та же, что в «Актуализации цен», и выгружает тем же путём (PriceOffers::cardBar / exportCard);
     вместо списка «+ В выгрузку» — все позиции заявки с выбранным поставщиком, поэтому «+ В выгрузку» в шапке позиции нет. --}}
@php
    $cardItems = $this->cardItems;
@endphp
<div class="pa" style="gap: 0">
    @include('livewire.quoteparts._po-styles')
    @if($cardItems->isNotEmpty())
        <div style="overflow-x: auto">
            <div style="min-width: 860px">
                <div class="pa-grid pa-colhead">
                    <span>Поставщик · ответ</span><span style="text-align: right">Цена</span><span>Условия</span><span>Комментарий для 1С</span><span style="text-align: right">Решение</span>
                </div>
                @foreach($cardItems as $it)
                    @include('livewire.quoteparts._po-item', ['it' => $it, 'section' => $this->cardSection($it)])
                @endforeach
            </div>
        </div>

        @if($canExport)
            @php $cb = $this->cardBar; $n = $cb['chosen']->count(); $cnt = $n ? ' · '.$n : ''; @endphp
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
                @endif
                <button type="button" wire:click="finishCard" wire:loading.attr="disabled" @disabled($n === 0) class="pa-bar-btn is-secondary"
                        wire:confirm="Завершить сбор цен по {{ $n }} поз.? Уйдут из «Актуализации цен» и вернутся, если придёт новое предложение. В заявке цены останутся."
                        title="Убрать позиции с выбранным поставщиком из «Актуализации цен», без выгрузки. В заявке цены останутся.">Завершить сбор цен{{ $cnt }}</button>
                <button type="button" wire:click="exportCard(false, true)" wire:loading.attr="disabled" @disabled($n === 0) class="pa-bar-btn is-secondary"
                        title="Выгрузить в 1С позиции заявки с выбранным поставщиком — как в «Актуализации цен»: все цены позиции, выбранная — «закупаем здесь». Плюс сопроводительный файл. Сбор цен продолжается.">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>Выгрузить в 1С{{ $cnt }}</button>
                <button type="button" wire:click="exportCard(true, true)" wire:loading.attr="disabled" @disabled($n === 0) class="pa-bar-btn is-primary"
                        wire:confirm="Выгрузить {{ $n }} поз. в 1С и завершить сбор цен? Уйдут из «Актуализации цен» и вернутся, если придёт новое предложение."
                        title="Выгрузить в 1С и убрать позиции из «Актуализации цен». В заявке цены останутся.">Выгрузить и завершить сбор цен{{ $cnt }}</button>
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
