{{-- «Календари» → «Выдача» (Livewire CalendarGift\Issue). --}}
@php
    $found = $this->found;
    $mates = $this->mates;
    $today = $this->today;
    $done = $this->issuedToday;
    $field = 'height: 32px; padding: 0 10px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px; width: 100%; background-color: var(--bg-surface);';
    $label = 'display: flex; flex-direction: column; gap: 4px; font-size: 13px; color: var(--fg-2);';
    $card = 'border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface); overflow: hidden;';
    $head = 'padding: 8px 14px; font-size: 13px; font-weight: 600; background: var(--bg-surface-2); border-bottom: 1px solid var(--border);';
@endphp
<div wire:poll.20s.visible style="display: flex; flex-direction: column; gap: 14px;">
    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
        <input type="search" wire:model.live.debounce.250ms="search" autofocus x-on:focus="$el.select()" autocomplete="off" aria-label="Код получения" placeholder="Код получения"
               style="height: 44px; width: 280px; max-width: 100%; padding: 0 14px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 20px; font-variant-numeric: tabular-nums; background: var(--bg-surface);">
        <span style="font-size: 13px; color: var(--fg-3);">Код не помнит — имя, компания или телефон</span>
        <span style="flex: 1;"></span>
        <button type="button" wire:click="$toggle('giving')" class="btn">{{ $giving ? 'Закрыть анкету' : 'Выдать без списка' }}</button>
    </div>

    @if($note)<div role="status" class="chip chip-info" style="align-self: flex-start; font-size: 13px; padding: 5px 10px; white-space: normal;">{{ $note }}</div>@endif

    @if(mb_strlen(trim($search)) >= 2)
        <div style="{{ $card }}">
            @forelse($found as $r)
                <div wire:key="found-{{ $r->id }}" style="{{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">@include('livewire.calendar-gift._person', ['r' => $r, 'big' => $found->count() === 1])</div>
            @empty
                <div style="padding: 16px; font-size: 13px; color: var(--fg-2);">Никого не нашли. Проверьте код или найдите по имени или компании. Клиента нет в списке — пусть запишется в боте по QR-коду или выдайте без списка.</div>
            @endforelse
            @if($mates->isNotEmpty())
                <div style="{{ $head }} border-top: 1px solid var(--border);">Та же компания или контакт</div>
                @foreach($mates as $r)
                    <div wire:key="mate-{{ $r->id }}" style="{{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">@include('livewire.calendar-gift._person', ['r' => $r, 'big' => false])</div>
                @endforeach
            @endif
        </div>
    @endif

    @if($giving)
        <form wire:submit="give" style="{{ $card }} overflow: visible;">
            <div style="{{ $head }}">Календарь без списка</div>
            <div style="padding: 14px; display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; align-items: start;">
                <label style="{{ $label }}">Клиент
                    <input type="text" wire:model.live.debounce.300ms="company" autocomplete="off" placeholder="Название или ИНН" style="{{ $field }}">
                    @error('company')<span style="color: var(--red-700);">{{ $message }}</span>@enderror
                    @if($organizationId)<span style="color: var(--fg-3);">из раздела «Клиенты»</span>@endif
                </label>
                <label style="{{ $label }}">Кому отдали
                    <input type="text" wire:model="contactName" autocomplete="off" placeholder="Имя, должность" style="{{ $field }}">
                    @error('contactName')<span style="color: var(--red-700);">{{ $message }}</span>@enderror
                </label>
                <label style="{{ $label }}">Телефон или e-mail
                    <input type="text" wire:model="contact" autocomplete="off" style="{{ $field }}">
                </label>
                <label style="{{ $label }}">Сколько календарей
                    <input type="number" min="1" max="100" wire:model="giveQuantity" style="{{ $field }}">
                    @error('giveQuantity')<span style="color: var(--red-700);">{{ $message }}</span>@enderror
                </label>
                @if($this->organizations->isNotEmpty())
                    <div style="grid-column: 1 / -1; display: flex; gap: 6px; flex-wrap: wrap;">
                        @foreach($this->organizations as $org)
                            <button type="button" wire:key="org-{{ $org->id }}" wire:click="pickOrganization({{ $org->id }})" class="btn btn-sm">{{ $org->name }}@if($org->inn)<span style="color: var(--fg-3);">{{ $org->inn }}</span>@endif</button>
                        @endforeach
                    </div>
                @endif
                @if($this->alreadyListed->isNotEmpty())
                    <div style="grid-column: 1 / -1; font-size: 13px; color: var(--amber-700, var(--fg-1));">
                        Уже в списке от этого клиента: @foreach($this->alreadyListed as $r){{ $r->contact_name }} — {{ $r->isIssued() ? 'выдан '.$r->sent_at?->format('d.m').', '.$r->quantity.' шт.' : 'ждёт' }}{{ $loop->last ? '.' : '; ' }}@endforeach
                        @if($this->alreadyListed->contains(fn ($r) => ! $r->isIssued())) Если отдаёте ему — найдите его выше и выдайте по записи. @endif
                    </div>
                @endif
                <label style="{{ $label }} grid-column: 1 / -1;">Комментарий
                    <input type="text" wire:model="comment" autocomplete="off" style="{{ $field }}">
                </label>
                <div style="grid-column: 1 / -1; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; font-size: 13px;">
                    <label style="display: flex; align-items: center; gap: 6px;"><input type="radio" wire:model.live="how" value="now"> Отдан сейчас</label>
                    <label style="display: flex; align-items: center; gap: 6px;"><input type="radio" wire:model.live="how" value="order"> Поедет с заказом</label>
                    @if($how === 'order')
                        <label style="display: flex; align-items: center; gap: 6px;">Счёт № <input type="text" inputmode="numeric" wire:model="invoice" style="{{ $field }} width: 110px;"></label>
                        <label style="display: flex; align-items: center; gap: 6px;"><input type="checkbox" wire:model="fromOffice"> Заказ уедет из офиса</label>
                        @error('invoice')<span style="color: var(--red-700);">{{ $message }}</span>@enderror
                    @endif
                    <span style="flex: 1;"></span>
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="give">{{ $how === 'order' ? 'Записать' : 'Записать выдачу' }}</button>
                </div>
            </div>
        </form>
    @endif

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 460px), 1fr)); gap: 14px; align-items: start;">
        <div style="{{ $card }}">
            <div style="{{ $head }}">Сегодня ждём <span style="font-weight: 400; color: var(--fg-3);">{{ $today->count() }}</span></div>
            @forelse($today as $r)
                <div wire:key="today-{{ $r->id }}" style="{{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">@include('livewire.calendar-gift._person', ['r' => $r, 'big' => false])</div>
            @empty
                <div style="padding: 14px; font-size: 13px; color: var(--fg-3);">На сегодня никто не записан.</div>
            @endforelse
        </div>
        <div style="{{ $card }}">
            <div style="{{ $head }}">Выдано сегодня <span style="font-weight: 400; color: var(--fg-3);">{{ $done->sum('quantity') }} шт.</span></div>
            @forelse($done as $r)
                <div wire:key="done-{{ $r->id }}" style="display: flex; gap: 12px; padding: 8px 14px; font-size: 13px; {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">
                    <span style="color: var(--fg-3); font-variant-numeric: tabular-nums;">{{ $r->sent_at->format('H:i') }}</span>
                    <span style="flex: 1; min-width: 0; overflow-wrap: anywhere;"><b>{{ $r->contact_name }}</b>, {{ $r->company_name }}<span style="color: var(--fg-3);"> · {{ $r->wentWithOrder() ? 'с заказом '.($r->issued_from === 'warehouse' ? 'со склада' : 'из офиса').($r->invoice_number ? ', счёт № '.$r->invoice_number : '') : ($r->source === 'bot' ? 'в офисе' : 'без списка') }}{{ $r->issuedBy ? ' · '.$r->issuedBy->name : '' }}</span></span>
                    <span style="white-space: nowrap;">{{ $r->quantity }} шт.</span>
                </div>
            @empty
                <div style="padding: 14px; font-size: 13px; color: var(--fg-3);">Сегодня ещё не выдавали.</div>
            @endforelse
        </div>
    </div>
</div>
