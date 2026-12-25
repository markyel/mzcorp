{{-- «Календарь в подарок» — список получателей (Livewire CalendarGift\Recipients). --}}
@php
    $tz = config('app.timezone');
    $rows = $this->recipients;
    $c = $this->counts;
    $filters = ['active' => 'Все', 'new' => 'Записаны', 'sent' => 'Выданы', 'manager' => 'Без списка', 'cancelled' => 'Отменены'];
    $manages = $this->manages();
@endphp
<div style="display: flex; flex-direction: column; gap: 12px;">
    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
        <span class="chip {{ $open ? 'chip-ok' : 'chip-neutral' }}">{{ $open ? 'запись открыта' : 'запись закрыта' }}{{ $until ? ' · до '.\Illuminate\Support\Carbon::parse($until)->format('d.m.Y') : '' }}</span>
        <span style="font-size: 13px; color: var(--fg-3);">записались {{ $c['total'] }} · самовывоз {{ $c['pickup'] }} · с заказом {{ $c['with_order'] }} · выдано {{ $c['sent'] }}@if($c['outside']) · без списка {{ $c['outside'] }} шт.@endif @if($c['unsubscribed']) · <span style="color: var(--red-700);">отписались {{ $c['unsubscribed'] }}</span>@endif @if($c['cancelled'])· отменены {{ $c['cancelled'] }}@endif</span>
    </div>

    <div style="display: flex; flex-direction: column; gap: 6px; padding: 10px 12px; border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface-2); font-size: 13px;">
        <div style="color: var(--fg-2);">Ссылки для письма клиентам и поста в канале: бот попросит подписаться на канал, проверит подписку и спросит ФИО, организацию, контакт и способ получения: самовывоз из офиса или вместе с очередным заказом.</div>
        @foreach($this->links as $label => $url)
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;" x-data="{ copied: false }">
                <b style="width: 70px;">{{ $label }}</b>
                @if($url)
                    <code style="font-size: 12.5px;">{{ $url }}</code>
                    <button type="button" class="btn btn-xs" x-on:click="navigator.clipboard.writeText(@js($url)).then(() => { copied = true; setTimeout(() => copied = false, 1500) })" x-text="copied ? 'скопировано' : 'копировать'"></button>
                @else
                    <span style="color: var(--fg-3);">бот не подключён</span>
                @endif
            </div>
        @endforeach
    </div>

    @if($note)<div class="chip chip-ok" style="align-self: flex-start;">{{ $note }}</div>@endif

    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Имя, компания, телефон, адрес"
               style="height: 30px; padding: 0 10px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px; min-width: 260px;">
        @foreach($filters as $key => $label)
            <button type="button" wire:click="$set('statusFilter', '{{ $key }}')" class="chip {{ $statusFilter === $key ? 'chip-info' : 'chip-neutral' }}">{{ $label }}</button>
        @endforeach
        <span style="flex: 1"></span>
        @if($manages)
        <button type="button" wire:click="recheck" wire:loading.attr="disabled" class="btn btn-sm" title="Проверяется и само каждый день в 11:00: записался и отписался — заявка отменяется, бот пишет получателю">Проверить подписки</button>
        <a href="{{ route('calendar-gift.export') }}" class="btn btn-sm">Скачать Excel</a>
        @endif
    </div>

    <div style="overflow-x: auto; border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface);">
        <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
            <thead>
                <tr style="text-align: left; color: var(--fg-3); font-size: 12px; border-bottom: 1px solid var(--border-strong);">
                    <th style="padding: 8px 10px;">Получатель</th><th style="padding: 8px 10px;">Контакт</th><th style="padding: 8px 10px;">Получение</th>
                    <th style="padding: 8px 10px;">Канал</th><th style="padding: 8px 10px;">Подписка</th><th style="padding: 8px 10px;">Записался</th><th style="padding: 8px 10px;">Статус</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $r)
                    <tr wire:key="cg-{{ $r->id }}" style="border-top: 1px solid var(--border-subtle); vertical-align: top; {{ $r->status === 'cancelled' ? 'opacity: .55;' : '' }}">
                        <td style="padding: 8px 10px;">
                            <div style="font-weight: 600;">{{ $r->contact_name }}</div>
                            <div style="color: var(--fg-2);">{{ $r->company_name }}</div>
                            @if($r->organization)<a href="{{ route('clients.show', $r->organization_id) }}" style="font-size: 12px; color: var(--sky-700);">{{ $r->organization->name }}</a>@endif
                        </td>
                        <td style="padding: 8px 10px; white-space: nowrap;">{{ $r->phone }}</td>
                        <td style="padding: 8px 10px; max-width: 360px;">
                            <span class="chip {{ $r->delivery ? 'chip-info' : 'chip-warn' }}">{{ $r->deliveryLabel() }}</span>
                            @if($r->delivery === 'with_order' && $r->invoice_number)<div style="font-size: 12px; color: var(--fg-2);">счёт № {{ $r->invoice_number }}{{ $r->shipsFromOffice() ? ', уедет из офиса' : ($r->warehouse_told_at ? ', передан на склад' : '') }}</div>@endif
                            @if($r->pickup_date && ! $r->isIssued())<div style="font-size: 12px; color: var(--fg-2);">заберёт {{ $r->pickup_date->format('d.m') }}, код {{ $r->pickup_code }}</div>@endif
                            @if($r->note)<div style="font-size: 12px; color: var(--fg-3);">{{ $r->note }}</div>@endif
                            @if($r->address)<div style="font-size: 12px; color: var(--fg-3);">{{ $r->address }}</div>@endif
                        </td>
                        <td style="padding: 8px 10px;">{{ $r->channel?->label() ?? $r->sourceLabel() }}@if($r->createdBy)<div style="font-size: 12px; color: var(--fg-3);">{{ $r->createdBy->name }}</div>@endif</td>
                        <td style="padding: 8px 10px; white-space: nowrap;">
                            @if($r->channel)<span class="chip {{ $r->subscribed ? 'chip-ok' : 'chip-danger' }}">{{ $r->subscribed ? 'подписан' : 'отписался' }}</span>@else<span style="color: var(--fg-3);">—</span>@endif
                            @if($r->subscription_checked_at)<div style="font-size: 11.5px; color: var(--fg-3);">проверено {{ $r->subscription_checked_at->timezone($tz)->format('d.m H:i') }}</div>@endif
                        </td>
                        <td style="padding: 8px 10px; white-space: nowrap; color: var(--fg-3);">{{ $r->created_at?->timezone($tz)->format('d.m.Y H:i') }}</td>
                        <td style="padding: 8px 10px; white-space: nowrap;">
                            @if($manages)
                            <select wire:change="setStatus({{ $r->id }}, $event.target.value)" style="font-size: 12.5px; padding: 3px 28px 3px 8px; border: 1px solid var(--border-strong); border-radius: 6px;"
                                    title="«Выдан» — получателю уйдёт сообщение в бот">
                                @foreach(\App\Models\CalendarGiftRecipient::STATUSES as $key => $label)
                                    <option value="{{ $key }}" @selected($r->status === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @else
                                <span class="chip {{ $r->isIssued() ? 'chip-ok' : 'chip-neutral' }}">{{ $r->statusLabel() }}</span>
                            @endif
                            @if($r->sent_at)<div style="font-size: 12px; color: var(--fg-3);">{{ $r->sent_at->timezone($tz)->format('d.m.Y') }}{{ $r->quantity > 1 ? ', '.$r->quantity.' шт.' : '' }}{{ $r->issuedBy ? ' · '.$r->issuedBy->name : '' }}</div>@endif
                            @if($r->status === 'cancelled' && $r->cancel_reason)<div style="font-size: 11.5px; color: var(--fg-3);">{{ $r->cancelReasonLabel() }}{{ $r->cancelled_at ? ', '.$r->cancelled_at->timezone($tz)->format('d.m H:i') : '' }}</div>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" style="padding: 24px; text-align: center; color: var(--fg-3);">Пока никто не записался.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
