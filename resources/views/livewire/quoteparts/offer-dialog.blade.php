{{-- Окна «Внести цену поставщика» и «Перенести предложение» (OfferDialog). Стили pa-* — из _po-styles страницы. --}}
<div>
    @if($mode !== null)
        @php $moving = $mode === 'move'; $o = $moving ? $this->offer : null; @endphp
        <div class="pa-modal" x-data x-on:keydown.escape.window="$wire.close()">
            <form class="pa-dialog" wire:submit="save" role="dialog" aria-modal="true" aria-label="{{ $moving ? 'Перенести предложение' : 'Внести цену поставщика' }}">
                <div class="pa-pop-head">
                    <h3>{{ $moving ? 'Перенести предложение на другую позицию' : 'Внести цену поставщика' }}</h3>
                    <button type="button" class="pa-pop-x" wire:click="close" title="Закрыть" aria-label="Закрыть">✕</button>
                </div>

                @if($moving && $o)
                    <div class="pa-note">
                        <b>{{ $o->supplier_name ?: $o->supplier_key }}</b> · {{ $o->exportPrice() !== null ? number_format($o->exportPrice(), 2, ',', ' ').' '.$o->currency : '—' }}
                        · {{ \App\Models\QuotePartsOffer::kindLabel($o->kind) }}{{ $o->offeredWhat() !== '' ? ' '.$o->offeredWhat() : '' }}<br>
                        Сейчас у позиции <span class="mono">{{ $o->catalogItem?->sku ?? $o->sku }}</span>{{ $o->catalogItem ? ' · '.$o->catalogItem->name : '' }}
                    </div>
                @elseif(! $moving)
                    <div class="pa-note">Без запроса через QuoteParts: поставщику ничего не отправляется. Цена встанет рядом с остальными предложениями позиции и пойдёт в выгрузку 1С.</div>
                @endif

                {{-- Позиция --}}
                <div class="pa-field">
                    <span>{{ $moving ? 'На какую позицию' : 'Позиция' }}</span>
                    @if($sku !== null)
                        <div class="pa-picked"><span><b class="mono">{{ $sku }}</b>{{ $positionName ? ' · '.$positionName : '' }}</span>
                            <button type="button" class="pa-link" style="align-self: center" wire:click="clearPosition">изменить</button></div>
                    @else
                        <input type="search" class="pa-input" wire:model.live.debounce.300ms="positionSearch" x-on:keydown.enter.prevent placeholder="M-артикул, артикул производителя или название" aria-label="Поиск позиции" autocomplete="off">
                        @if($this->requestPositions !== [])
                            <div class="pa-list">
                                @foreach($this->requestPositions as $rp)
                                    <button type="button" wire:key="od-r-{{ $rp['sku'] }}" wire:click="pickPosition(@js($rp['sku']))"><b class="mono">{{ $rp['sku'] }}</b> · {{ $rp['name'] }}</button>
                                @endforeach
                            </div>
                        @endif
                        @if(mb_strlen(trim($positionSearch)) >= 2)
                            <div class="pa-list">
                                @forelse($this->positionResults as $c)
                                    <button type="button" wire:key="od-c-{{ $c->id }}" wire:click="pickPosition(@js($c->sku))"><b class="mono">{{ $c->sku }}</b> · {{ $c->name }}@if($c->brand || $c->brand_article)<span style="color: var(--fg-3)"> · {{ trim($c->brand.' '.$c->brand_article) }}</span>@endif</button>
                                @empty
                                    <div style="padding: 8px 10px; color: var(--fg-3)">В каталоге не найдено.</div>
                                @endforelse
                            </div>
                        @endif
                    @endif
                    @error('sku')<span class="pa-err">{{ $message }}</span>@enderror
                </div>

                @unless($moving)
                    {{-- Поставщик --}}
                    <div class="pa-field">
                        <span>Поставщик</span>
                        @if($supplierKey !== null)
                            <div class="pa-picked"><b>{{ $supplierName }}</b><button type="button" class="pa-link" style="align-self: center" wire:click="clearSupplier">изменить</button></div>
                        @else
                            <input type="search" class="pa-input" wire:model.live.debounce.300ms="supplierSearch" x-on:keydown.enter.prevent placeholder="Название, код 1С или e-mail" aria-label="Поиск поставщика" autocomplete="off">
                            @if(mb_strlen(trim($supplierSearch)) >= 2)
                                <div class="pa-list">
                                    @forelse($this->supplierResults as $s)
                                        <button type="button" wire:key="od-s-{{ $s['key'] }}" wire:click="pickSupplier(@js($s['key']))"><b style="font-weight: 600">{{ $s['name'] }}</b>@if($s['hint'])<span style="color: var(--fg-3)"> · {{ $s['hint'] }}</span>@endif</button>
                                    @empty
                                        <div style="padding: 8px 10px; color: var(--fg-3)">В справочнике нет — сначала добавьте поставщика в «Поставщики».</div>
                                    @endforelse
                                </div>
                            @endif
                        @endif
                        @error('supplierKey')<span class="pa-err">{{ $message }}</span>@enderror
                    </div>

                    <div class="pa-fields">
                        <label class="pa-field"><span>Цена за единицу</span>
                            <input type="text" inputmode="decimal" class="pa-input" wire:model="price">
                            @error('price')<span class="pa-err">{{ $message }}</span>@enderror</label>
                        <label class="pa-field"><span>Валюта</span>
                            <select class="pa-input" wire:model="currency">@foreach(\App\Livewire\QuoteParts\OfferDialog::CURRENCIES as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach</select></label>
                        <label class="pa-field"><span>Откуда цена</span>
                            <select class="pa-input" wire:model="source">@foreach(\App\Models\QuotePartsOffer::ENTERED_SOURCES as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></label>
                    </div>
                @endunless

                <div class="pa-fields">
                    <label class="pa-field"><span>{{ $moving ? 'Для новой позиции это' : 'Что предлагает' }}</span>
                        <select class="pa-input" wire:model.live="kind">@foreach(\App\Models\QuotePartsOffer::KINDS as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></label>
                    @if(! $moving && $kind !== 'original')
                        <label class="pa-field"><span>Бренд</span><input type="text" class="pa-input" wire:model="brand" maxlength="100"></label>
                        <label class="pa-field"><span>Артикул</span><input type="text" class="pa-input" wire:model="partNumber" maxlength="100"></label>
                    @endif
                </div>

                @unless($moving)
                    <div class="pa-fields">
                        <label class="pa-field"><span>Дата цены</span><input type="date" class="pa-input" wire:model="priceDate" max="{{ now()->toDateString() }}">
                            @error('priceDate')<span class="pa-err">{{ $message }}</span>@enderror</label>
                        <label class="pa-field"><span>Действует до</span><input type="date" class="pa-input" wire:model="validUntil" min="{{ now()->toDateString() }}">
                            @error('validUntil')<span class="pa-err">{{ $message }}</span>@enderror</label>
                        <label class="pa-field"><span>Мин. партия</span><input type="text" inputmode="decimal" class="pa-input" wire:model="minQty" placeholder="1">
                            @error('minQty')<span class="pa-err">{{ $message }}</span>@enderror</label>
                        <label class="pa-field"><span>Поставка, дней</span><input type="text" inputmode="numeric" class="pa-input" wire:model="leadDays" placeholder="не обязательно">
                            @error('leadDays')<span class="pa-err">{{ $message }}</span>@enderror</label>
                    </div>
                    <label class="pa-field"><span>Примечание — попадёт в комментарий для 1С</span><input type="text" class="pa-input" wire:model="note" maxlength="1000" placeholder="не обязательно"></label>
                @endunless

                <div style="display: flex; justify-content: flex-end; gap: 8px">
                    <button type="button" class="pa-bar-btn is-secondary" wire:click="close">Отмена</button>
                    <button type="submit" class="pa-bar-btn is-primary" wire:loading.attr="disabled" wire:target="save">{{ $moving ? 'Перенести' : 'Внести цену' }}</button>
                </div>
            </form>
        </div>
    @endif
</div>
