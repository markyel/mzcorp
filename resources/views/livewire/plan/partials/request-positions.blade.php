{{-- «Позиции» заявки шага в «Моём плане» (по картине заявки): что уже в КП, что нет — и из невыданных что опознано,
     что нет. Свёрнуто: открыть, когда шаг без него не понять. --}}
@php
    $all = collect($this->requestPicture['picture']['positions'] ?? []);
    $issued = ['quoted', 'quoted_probably', 'invoiced', 'invoiced_probably', 'paid'];
    $identified = ['matched', 'matched_noprice', 'chosen', 'supplier_price', 'waiting_supplier', 'ask_more'];
    $groups = [
        'Выдано в КП' => $all->where('active', true)->whereIn('state', $issued),
        'Не выдано · опознаны' => $all->where('active', true)->whereIn('state', $identified),
        'Не выдано · не опознаны' => $all->where('active', true)->where('state', 'unmatched'),
        'Без КП' => $all->where('active', true)->whereIn('state', ['resolved', 'deferred']),
        'Предложены, ждут решения' => $all->where('state', 'suggested'),
    ];
    $notIssued = $groups['Не выдано · опознаны']->count() + $groups['Не выдано · не опознаны']->count();
    $qty = fn ($p) => rtrim(rtrim(number_format((float) $p['qty'], 2, ',', ''), '0'), ',').' '.$p['unit'];
@endphp
@if($all->isNotEmpty())
    <div class="ds-card" style="min-width: 0;" x-data="{ open: false }">
        <button type="button" class="ds-card-header" x-on:click="open = ! open" style="width: 100%; background: none; border: 0; cursor: pointer; text-align: left;">
            <h3>Позиции</h3>
            <span style="font-size: 13px; color: var(--fg-2);">
                {{ $groups['Выдано в КП']->count() }} в КП · не выдано {{ $notIssued }}
                @if($notIssued) (опознано {{ $groups['Не выдано · опознаны']->count() }}, не опознано {{ $groups['Не выдано · не опознаны']->count() }})@endif
            </span>
            <span class="flex-1"></span>
            <span style="font-size: 12px; color: var(--fg-3);" x-text="open ? 'свернуть' : 'показать'"></span>
        </button>
        <div x-show="open" x-cloak class="ds-card-body" style="padding-top: 4px; font-size: 13px;">
            @foreach($groups as $title => $list)
                @continue($list->isEmpty())
                <div style="padding: 8px 0 4px; font-size: 12px; font-weight: 600; color: var(--fg-3);">{{ $title }} · {{ $list->count() }}</div>
                @foreach($list->sortBy('n') as $p)
                    <div style="display: grid; grid-template-columns: 28px minmax(0, 1fr) auto; gap: 8px; padding: 4px 0; border-top: 1px solid var(--border-subtle); align-items: baseline;">
                        <span style="color: var(--fg-3);">{{ $p['n'] }}</span>
                        <span style="min-width: 0; overflow-wrap: anywhere;">
                            {{ $p['name'] }}
                            @if($p['catalog']['sku'] ?? null)<span class="mono" style="color: var(--fg-3);"> · {{ $p['catalog']['sku'] }}</span>@elseif($p['article'])<span class="mono" style="color: var(--fg-3);"> · {{ $p['article'] }}</span>@endif
                            <span style="display: block; font-size: 12px; color: var(--fg-3);">{{ $p['state_label'] }}</span>
                        </span>
                        <span style="white-space: nowrap; color: var(--fg-2);">{{ $qty($p) }}</span>
                    </div>
                @endforeach
            @endforeach
        </div>
    </div>
@endif
