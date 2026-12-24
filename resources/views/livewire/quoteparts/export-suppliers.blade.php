{{-- Окно «Поставщик для 1С»: кого указать в выгрузке за ценой агента (ExportSuppliers). Стили pa-* — из _po-styles страницы. --}}
<div>
    @if($groups !== [])
        @php $money = fn ($v) => number_format((float) $v, 2, ',', ' '); @endphp
        <div class="pa-modal" x-data x-on:keydown.escape.window="$wire.close()">
            <div class="pa-dialog" role="dialog" aria-modal="true" aria-label="Поставщик для 1С">
                <div class="pa-pop-head">
                    <h3>Поставщик для 1С</h3>
                    <button type="button" class="pa-pop-x" wire:click="close" title="Закрыть" aria-label="Закрыть">✕</button>
                </div>
                <div class="pa-note">Цену дал агент, а закупаем у поставщика, которого он назвал. В 1С уйдёт код выбранного поставщика, агент останется в комментарии.</div>

                @foreach($groups as $g)
                    <div wire:key="es-{{ $g['id'] }}" class="pa-field" style="gap: 6px; padding-top: 12px; border-top: 1px solid var(--border)">
                        <div style="font-size: 13px; color: var(--fg-1)"><b style="font-weight: 600">{{ $g['agent'] }}</b> → {!! $g['origin'] !== null ? '<b style="font-weight: 600">'.e($g['origin']).'</b>' : '<span style="color: var(--status-attn-fg)">поставщика агент не назвал</span>' !!}</div>
                        <div class="pa-meta">
                            @foreach($g['offers'] as $o)<span style="white-space: nowrap"><span class="mono">{{ $o['sku'] }}</span>{{ $o['price'] !== null ? ' · '.$money($o['price']).' '.$o['currency'] : '' }}{{ $o['chosen'] ? ' · закупаем' : '' }}</span>{{ $loop->last ? '' : ', ' }}@endforeach
                        </div>
                        <div class="pa-list" role="radiogroup" aria-label="Поставщик для {{ $g['origin'] ?? $g['agent'] }}" style="max-height: none">
                            @foreach(array_merge($g['suggestions'], [['key' => $g['agent_key'], 'name' => 'Оставить агента — '.$g['agent'], 'hint' => null]]) as $s)
                                @php $on = ($picked[$g['id']] ?? null) === $s['key']; @endphp
                                <button type="button" role="radio" aria-checked="{{ $on ? 'true' : 'false' }}" wire:key="es-{{ $g['id'] }}-{{ $s['key'] }}" wire:click="pick(@js($g['id']), @js($s['key']))"
                                        style="{{ $on ? 'background: var(--bg-selected); box-shadow: inset 3px 0 0 var(--sky-500)' : '' }}">
                                    <span style="display: inline-block; width: 16px; color: var(--sky-700)">{{ $on ? '●' : '○' }}</span>{{ $s['name'] }}@if($s['hint'])<span style="color: var(--fg-3)"> · {{ $s['hint'] }}</span>@endif
                                </button>
                            @endforeach
                        </div>
                        @if($searching === $g['id'])
                            <input type="search" class="pa-input" wire:model.live.debounce.300ms="term" x-init="$el.focus()" x-on:keydown.enter.prevent placeholder="Название, код 1С или e-mail" aria-label="Поиск поставщика" autocomplete="off">
                            @if(mb_strlen(trim($term)) >= \App\Services\Supplier\SupplierDirectorySearch::MIN_LENGTH)
                                <div class="pa-list">
                                    @forelse($this->found as $s)
                                        <button type="button" wire:key="es-f-{{ $s['key'] }}" wire:click="pick(@js($g['id']), @js($s['key']))"><b style="font-weight: 600">{{ $s['name'] }}</b>@if($s['hint'])<span style="color: var(--fg-3)"> · {{ $s['hint'] }}</span>@endif</button>
                                    @empty
                                        <div style="padding: 8px 10px; color: var(--fg-3)">В справочнике нет — сначала добавьте поставщика в «Поставщики».</div>
                                    @endforelse
                                </div>
                            @endif
                        @else
                            <button type="button" class="pa-link" wire:click="search(@js($g['id']))">Другой поставщик…</button>
                        @endif
                        @error($g['id'])<span class="pa-err">{{ $message }}</span>@enderror
                    </div>
                @endforeach

                <div style="display: flex; justify-content: flex-end; gap: 8px">
                    <button type="button" class="pa-bar-btn is-secondary" wire:click="close">Отмена</button>
                    <button type="button" class="pa-bar-btn is-primary" wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $finish === null ? 'Сохранить' : ($finish ? 'Подтвердить, выгрузить и завершить' : 'Подтвердить и выгрузить') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
