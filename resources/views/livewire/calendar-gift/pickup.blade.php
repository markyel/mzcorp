{{-- «Календари» → «Самовывоз» (Livewire CalendarGift\Pickup). --}}
@php($rows = $this->rows)
@php($th = 'padding: 8px 10px; text-align: left; font-weight: 500;')
@php($td = 'padding: 8px 10px; vertical-align: top;')
<div style="display: flex; flex-direction: column; gap: 12px;">
    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 13px;">
        <span style="color: var(--fg-2);">{{ $started ? 'Новых записавшихся бот сразу спрашивает, когда они приедут.' : 'Календари готовы — сообщите об этом: бот спросит у каждого день и пришлёт код получения.' }}</span>
        <span style="flex: 1;"></span>
        @if($this->manages() && $this->toNotify > 0)
            @php($scarce = $office !== null && $office < $this->toNotify)
            @if($scarce)<span style="color: var(--red-700);">В офисе только {{ max(0, $office) }} шт.</span>@endif
            <button type="button" wire:click="notify" wire:loading.attr="disabled" wire:confirm="Отправить в мессенджер сообщение «календарь готов» — {{ $this->toNotify }} получателям?{{ $scarce ? ' В офисе только '.max(0, $office).' шт.' : '' }}" class="btn btn-primary">Сообщить о готовности · {{ $this->toNotify }}</button>
        @endif
    </div>
    @if($note)<div role="status" class="chip chip-info" style="align-self: flex-start; font-size: 13px; padding: 5px 10px; white-space: normal;">{{ $note }}</div>@endif
    <div style="overflow-x: auto; border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface);">
        <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
            <thead><tr style="color: var(--fg-3); font-size: 12px; border-bottom: 1px solid var(--border-strong);">
                <th style="{{ $th }}">Получатель</th><th style="{{ $th }}">Контакт</th><th style="{{ $th }}">Состояние</th><th style="{{ $th }}">День</th><th style="{{ $th }}">Код</th><th></th>
            </tr></thead>
            <tbody>
            @forelse($rows as $r)
                <tr wire:key="pu-{{ $r->id }}-{{ $r->pickup_date?->format('Ymd') }}" style="border-top: 1px solid var(--border-subtle);">
                    <td style="{{ $td }}"><div style="font-weight: 600;">{{ $r->contact_name }}</div><div style="color: var(--fg-2);">{{ $r->company_name }}</div></td>
                    <td style="{{ $td }}">{{ $r->phone }}<div style="color: var(--fg-3);">{{ $r->channel?->label() ?? $r->sourceLabel() }}</div></td>
                    <td style="{{ $td }}">
                        @if($r->isHere())<span class="chip chip-ok">приехал в {{ $r->arrived_at->format('H:i') }}</span>
                        @elseif($r->pickup_date && $r->pickup_date->isToday())<span class="chip chip-info">ждём сегодня</span>
                        @elseif($r->pickup_date && $r->pickup_date->isPast())<span class="chip chip-warn">не приехал</span>
                        @elseif($r->pickup_date)<span class="chip chip-info">назначен день</span>
                        @elseif($r->notified_at)<span class="chip chip-neutral">сообщили {{ $r->notified_at->format('d.m') }}, день не выбран</span>
                        @elseif(! $r->messenger_chat_id)<span class="chip chip-warn">нет мессенджера — {{ str_contains((string) $r->phone, '@') ? 'напишите на почту' : 'позвоните' }}</span>
                        @elseif(! $r->notice_failed_at)<span class="chip chip-neutral">ещё не сообщали</span>@endif
                        @if($r->notice_failed_at)<span class="chip chip-danger">сообщение не дошло — позвоните</span>@endif
                        @if(! $r->messenger_chat_id && ! $r->notified_at)<div style="margin-top: 6px;"><button type="button" wire:click="toldPersonally({{ $r->id }})" wire:loading.attr="disabled" class="btn btn-sm">Отметить, что сообщили</button></div>@endif
                        @if($r->messenger_chat_id)<div style="margin-top: 6px;"><button type="button" wire:click="notifyOne({{ $r->id }})" wire:loading.attr="disabled" wire:confirm="Написать в {{ $r->channel?->label() }}, что календарь готов: {{ $r->contact_name }}?" class="btn btn-sm">{{ $r->notified_at ? 'Сообщить ещё раз' : 'Сообщить о готовности' }}</button></div>@endif
                    </td>
                    <td style="{{ $td }}"><input type="date" value="{{ $r->pickup_date?->format('Y-m-d') }}" wire:change="setDay({{ $r->id }}, $event.target.value)" aria-label="День самовывоза: {{ $r->contact_name }}"
                        style="height: 28px; padding: 0 6px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px;"></td>
                    <td style="{{ $td }} font-variant-numeric: tabular-nums; white-space: nowrap;">{{ $r->pickup_code ?? '—' }}@if($r->code_sent_at) <span style="font-size: 12px; color: var(--fg-3);">отправлен {{ $r->code_sent_at->format($r->code_sent_at->isToday() ? 'в H:i' : 'd.m') }}</span>@endif
                        @if($r->messenger_chat_id)<div style="margin-top: 6px;"><button type="button" wire:click="sendCode({{ $r->id }})" wire:loading.attr="disabled" wire:confirm="Отправить в {{ $r->channel?->label() }} код выдачи: {{ $r->contact_name }}?" class="btn btn-sm">{{ $r->code_sent_at ? 'Отправить код ещё раз' : 'Отправить код' }}</button></div>@endif</td>
                    <td style="{{ $td }} text-align: right;"><button type="button" wire:click="issue({{ $r->id }})" wire:confirm="Выдать календарь: {{ $r->contact_name }}?" class="btn btn-sm">Выдать</button></td>
                </tr>
            @empty
                <tr><td colspan="6" style="padding: 24px; text-align: center; color: var(--fg-3);">Все самовывозы выданы.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
