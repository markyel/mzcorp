{{-- «Календари» → «Остатки» (Livewire CalendarGift\Stock). --}}
@php
    $card = 'border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface); overflow: hidden;';
    $head = 'padding: 8px 14px; font-size: 13px; font-weight: 600; background: var(--bg-surface-2); border-bottom: 1px solid var(--border);';
    $line = 'display: flex; align-items: center; gap: 12px; padding: 8px 14px; font-size: 13px;';
    $field = 'height: 32px; padding: 0 10px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px; background-color: var(--bg-surface);';
    $num = 'width: 104px; text-align: right; font-variant-numeric: tabular-nums;';
    $fromOffice = $plan['pickup'] + $plan['officeOrders'];
    $free = $balance['total'] - $fromOffice - $plan['orders'];
    $afterAll = $balance['office'] - $fromOffice;
    $tiles = [
        ['Осталось всего', $balance['total'], 'из '.$balance['received'].', выдано '.$balance['issued'].($balance['lost'] ? ', списано '.$balance['lost'] : '')],
        ['В офисе', $balance['office'], $balance['office'] < 0 ? 'выдали больше, чем привезли по записям, — внесите привоз' : 'на самовывоз ждут '.$plan['pickup'].($plan['officeOrders'] ? ', с заказами из офиса '.$plan['officeOrders'] : '')],
        ['На складе', $balance['warehouse'], 'поедут с заказами '.$plan['orders']],
        ['Свободно', $free, $free < 0 ? 'записавшихся больше, чем календарей' : 'никому не обещаны'],
    ];
@endphp
<div style="display: flex; flex-direction: column; gap: 14px;">
    @if($note)<div role="status" class="chip chip-info" style="align-self: flex-start; font-size: 13px; padding: 5px 10px; white-space: normal;">{{ $note }}</div>@endif

    @if($balance['kept'])
        <div style="{{ $card }} display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));">
            @foreach($tiles as [$title, $value, $hint])
                <div style="padding: 12px 14px;">
                    <div style="font-size: 13px; color: var(--fg-2);">{{ $title }}</div>
                    <div style="font-size: 24px; font-weight: 600; font-variant-numeric: tabular-nums; {{ $value < 0 ? 'color: var(--red-700);' : '' }}">{{ $value }}</div>
                    <div style="font-size: 12px; color: var(--fg-3);">{{ $hint }}</div>
                </div>
            @endforeach
        </div>
    @else
        <div style="{{ $card }} padding: 14px; font-size: 13px; color: var(--fg-2);">Остатки ещё не ведутся. Запишите тираж: «Пришли на склад» и сколько всего календарей.</div>
    @endif

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 460px), 1fr)); gap: 14px; align-items: start;">
        <div style="{{ $card }}">
            <div style="{{ $head }}">Хватит ли в офисе</div>
            @if($balance['kept'] && $plan['shortFrom'])
                <div style="{{ $line }} background: var(--red-50, transparent); color: var(--red-700); font-weight: 600;">Привезите {{ $plan['short'] }} шт. к {{ $plan['shortFrom']->format('d.m') }}: на назначенные дни не хватает.</div>
            @endif
            <div style="{{ $line }} font-size: 12px; color: var(--fg-3);"><span style="flex: 1;">День</span><span style="{{ $num }}">Приедут, шт.</span><span style="{{ $num }}">Останется</span></div>
            @foreach($plan['days'] as $d)
                <div wire:key="plan-{{ $d['day']->format('Ymd') }}" style="{{ $line }} border-top: 1px solid var(--border-subtle);">
                    <span style="flex: 1;">{{ \App\Services\CalendarGift\CalendarHandout::dayLabel($d['day']) }}</span>
                    <span style="{{ $num }} {{ $d['quantity'] ? 'font-weight: 600;' : 'color: var(--fg-3);' }}">{{ $d['quantity'] }}</span>
                    <span style="{{ $num }} {{ $balance['kept'] && $d['left'] < 0 ? 'color: var(--red-700); font-weight: 600;' : '' }}">{{ ! $balance['kept'] ? '—' : ($d['left'] < 0 ? 'не хватает '.abs($d['left']) : $d['left']) }}</span>
                </div>
            @endforeach
            <div style="{{ $line }} font-size: 12px; color: var(--fg-3); border-top: 1px solid var(--border);">Без дня — могут понадобиться когда угодно</div>
            @foreach(['Сообщили, день не выбрали' => $plan['noDay'], 'Не приехали в свой день' => $plan['late'], 'Ещё не сообщали' => $plan['notTold'], 'Поедут с заказами из офиса' => $plan['officeOrders']] as $title => $n)
                <div style="{{ $line }} border-top: 1px solid var(--border-subtle);"><span style="flex: 1;">{{ $title }}</span><span style="{{ $num }} {{ $n ? '' : 'color: var(--fg-3);' }}">{{ $n }}</span><span style="{{ $num }}"></span></div>
            @endforeach
            <div style="{{ $line }} border-top: 1px solid var(--border); font-weight: 600;"><span style="flex: 1;">Всего из офиса</span><span style="{{ $num }}">{{ $fromOffice }}</span>
                <span style="{{ $num }} {{ $balance['kept'] && $afterAll < 0 ? 'color: var(--red-700);' : '' }}">{{ ! $balance['kept'] ? '—' : ($afterAll < 0 ? 'не хватает '.abs($afterAll) : $afterAll) }}</span></div>
        </div>

        <div style="{{ $card }}">
            <div style="{{ $head }}">Движение календарей</div>
            @if($this->manages())
                <form wire:submit="record" style="padding: 12px 14px; display: flex; gap: 8px; flex-wrap: wrap; align-items: flex-start; border-bottom: 1px solid var(--border);">
                    <select wire:model="kind" aria-label="Что произошло" style="{{ $field }} padding-right: 28px;">
                        @foreach(\App\Models\CalendarGiftStockMove::KINDS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                    <input type="number" min="1" wire:model="quantity" placeholder="Сколько, шт." aria-label="Сколько штук" style="{{ $field }} width: 120px;">
                    <input type="date" wire:model="movedOn" max="{{ now()->toDateString() }}" aria-label="День" style="{{ $field }}">
                    <input type="text" wire:model="comment" autocomplete="off" placeholder="Комментарий" aria-label="Комментарий" style="{{ $field }} flex: 1; min-width: 140px;">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="record">Записать</button>
                    @foreach(['quantity', 'movedOn', 'comment', 'kind'] as $name)@error($name)<span style="flex-basis: 100%; font-size: 13px; color: var(--red-700);">{{ $message }}</span>@enderror @endforeach
                </form>
            @endif
            @forelse($this->moves as $m)
                <div wire:key="move-{{ $m->id }}" style="{{ $line }} {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }} {{ $m->cancelled_at ? 'color: var(--fg-3);' : '' }}">
                    <span style="color: var(--fg-3); font-variant-numeric: tabular-nums;">{{ $m->moved_on->format('d.m') }}</span>
                    <span style="flex: 1; min-width: 0; overflow-wrap: anywhere;"><span style="{{ $m->cancelled_at ? 'text-decoration: line-through;' : '' }}">{{ $m->label() }}</span><span style="color: var(--fg-3);">{{ $m->note ? ' · '.$m->note : '' }}{{ $m->user ? ' · '.$m->user->name : '' }}{{ $m->cancelled_at ? ' · отменено' : '' }}</span></span>
                    <span style="white-space: nowrap; font-variant-numeric: tabular-nums;">{{ $m->quantity }} шт.</span>
                    @if($this->manages() && ! $m->cancelled_at)<button type="button" wire:click="cancelMove({{ $m->id }})" wire:confirm="Отменить запись «{{ $m->label() }}, {{ $m->quantity }} шт.»?" class="btn btn-sm">Отменить</button>@endif
                </div>
            @empty
                <div style="padding: 14px; font-size: 13px; color: var(--fg-3);">Записей пока нет.</div>
            @endforelse
        </div>
    </div>
</div>
