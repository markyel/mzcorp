{{-- Карточка получателя в «Выдаче»: кто, как связаться, что известно, выдача. $r, $big — найден по коду. --}}
@php($issued = $r->isIssued())
<div style="display: flex; align-items: center; gap: 16px; flex-wrap: wrap; padding: {{ ($big ?? false) ? '16px' : '10px 14px' }}; {{ $issued ? 'background: var(--bg-surface-2);' : '' }}">
    <div style="flex: 1 1 260px; min-width: 0;">
        <div style="font-size: {{ ($big ?? false) ? '18px' : '14px' }}; font-weight: 600; overflow-wrap: anywhere;">{{ $r->contact_name }}</div>
        <div style="font-size: 13px; color: var(--fg-2); overflow-wrap: anywhere;">{{ $r->company_name ?: 'Компания не указана' }}</div>
        <div style="font-size: 13px; color: var(--fg-3); overflow-wrap: anywhere;">{{ $r->phone }}{{ $r->phone ? ' · ' : '' }}{{ $r->channel?->label() ?? $r->sourceLabel() }}</div>
    </div>
    <div style="display: flex; flex-direction: column; gap: 4px; align-items: flex-start; font-size: 13px;">
        @if($issued)
            <span class="chip chip-ok">выдан {{ $r->sent_at?->format('d.m.Y H:i') }}</span>
            <span style="color: var(--fg-3);">{{ $r->quantity }} шт.{{ $r->issuedBy ? ' · '.$r->issuedBy->name : '' }}</span>
        @elseif($r->status === 'cancelled')
            <span class="chip chip-danger">отменён{{ $r->cancelReasonLabel() ? ': '.$r->cancelReasonLabel() : '' }}</span>
        @else
            @if($r->isHere())<span class="chip chip-ok">приехал в {{ $r->arrived_at->format('H:i') }}</span>
            @elseif($r->pickup_date)<span class="chip chip-info">заберёт {{ $r->pickup_date->isToday() ? 'сегодня' : $r->pickup_date->format('d.m') }}</span>@endif
            @if($r->delivery === 'with_order')<span class="chip {{ $r->warehouse_told_at ? 'chip-warn' : 'chip-neutral' }}">{{ $r->warehouse_told_at ? 'передан на склад, счёт № '.$r->invoice_number : 'с заказом'.($r->invoice_number ? ', счёт № '.$r->invoice_number : '') }}</span>@endif
            @if($r->same_contact ?? false)<span class="chip chip-warn">тот же контакт — вторая запись</span>@endif
        @endif
    </div>
    @if($r->status === 'new')
        <div style="display: flex; align-items: center; gap: 8px;">
            <label style="font-size: 13px; color: var(--fg-2); display: flex; align-items: center; gap: 6px;">
                <input type="number" min="1" max="100" wire:model="quantity.r{{ $r->id }}" placeholder="{{ $r->quantity }}" aria-label="Сколько календарей"
                       style="width: 58px; height: 30px; padding: 0 8px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px;"> шт.
            </label>
            <button type="button" wire:click="issue({{ $r->id }})" wire:loading.attr="disabled" wire:target="issue({{ $r->id }})"
                    @if($r->warehouse_told_at) wire:confirm="Этот календарь уже передан на склад с заказом. Всё равно выдать в офисе?" @endif
                    class="btn {{ ($big ?? false) ? 'btn-primary' : '' }}">Выдать</button>
        </div>
    @endif
</div>
