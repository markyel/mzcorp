{{-- «Календари» → «С заказом» (Livewire CalendarGift\Orders): счета, список на склад, отправленное складом. --}}
@php
    $rows = $this->rows;
    $invoices = $this->invoices;
    $suggestions = $this->suggestions;
    $withInvoice = $rows->whereNotNull('invoice_number');
    $office = $withInvoice->filter(fn ($r) => $r->shipsFromOffice() && ! $r->warehouse_told_at)->sortBy('invoice_number')->values();
    $toTell = $withInvoice->whereNull('warehouse_told_at')->reject(fn ($r) => $r->shipsFromOffice())->sortBy('invoice_number')->values();
    $told = $withInvoice->whereNotNull('warehouse_told_at')->sortBy('invoice_number')->values();
    $noInvoice = $rows->whereNull('invoice_number')->sortBy(fn ($r) => (isset($suggestions[$r->id]) ? ($suggestions[$r->id][0]['sure'] ? '0' : '1') : '2').sprintf('%09d', $r->id))->values();
    $paid = fn ($r) => in_array($invoices->get((string) $r->invoice_number)?->status?->value, ['paid', 'partially_paid'], true);
    $lines = $toTell->map(fn ($r) => ['id' => $r->id, 'on' => $paid($r), 'text' => \App\Services\CalendarGift\CalendarWarehouse::text(collect([$r]))])->values();
    $card = 'border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface); overflow: hidden;';
    $head = 'display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 14px; font-size: 13px; font-weight: 600; background: var(--bg-surface-2); border-bottom: 1px solid var(--border);';
    $line = 'display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 8px 14px; font-size: 13px;';
    $input = 'height: 28px; padding: 0 8px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px; background-color: var(--bg-surface);';
@endphp
<div style="display: flex; flex-direction: column; gap: 14px;">
    @if($note)<div role="status" class="chip chip-info" style="align-self: flex-start; font-size: 13px; padding: 5px 10px; white-space: normal;">{{ $note }}</div>@endif

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 460px), 1fr)); gap: 14px; align-items: start;">
        {{-- Передать на склад: отмечены оплаченные, остальные — галочкой. --}}
        <div style="{{ $card }}" wire:key="tell-{{ md5($lines->toJson()) }}"
             x-data="{ rows: @js($lines), copied: false,
                       get picked() { return this.rows.filter(r => r.on) },
                       copy() { navigator.clipboard.writeText(this.picked.map(r => r.text).join('\n')).then(() => { this.copied = true; setTimeout(() => this.copied = false, 1500) }) } }">
            <div style="{{ $head }}">Передать на склад <span style="font-weight: 400; color: var(--fg-3);">{{ $toTell->count() }}</span>
                <span style="flex: 1;"></span>
                @if($toTell->isNotEmpty())
                    <button type="button" class="btn btn-sm" x-on:click="copy()" x-bind:disabled="! picked.length" x-text="copied ? 'Скопировано' : 'Скопировать список'">Скопировать список</button>
                    <button type="button" class="btn btn-sm btn-primary" x-on:click="$wire.markTold(picked.map(r => r.id))" x-bind:disabled="! picked.length" x-text="'Передано на склад · ' + picked.length">Передано на склад</button>
                @endif
            </div>
            @forelse($toTell as $i => $r)
                @php($inv = $invoices->get((string) $r->invoice_number))
                <div wire:key="tt-{{ $r->id }}" style="{{ $line }} {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">
                    <input type="checkbox" x-model="rows[{{ $i }}].on" aria-label="Передать: {{ $r->contact_name }}">
                    <span style="flex: 1 1 140px; min-width: 0; overflow-wrap: anywhere;"><b>№ {{ $r->invoice_number }}</b> · {{ $r->company_name }}, {{ $r->contact_name }}{{ $r->quantity > 1 ? ' · '.$r->quantity.' шт.' : '' }}
                        @if($inv && ($client = \App\Services\CalendarGift\CalendarInvoiceMatcher::client($inv)) && \App\Models\CalendarGiftRecipient::companyKey($client) !== \App\Models\CalendarGiftRecipient::companyKey($r->company_name))<span style="display: block; color: var(--fg-3);">счёт выставлен: {{ $client }}</span>@endif</span>
                    <span class="chip {{ $inv ? $inv->status->chipClass() : 'chip-danger' }}">{{ $inv ? mb_strtolower($inv->status->label()) : 'счёт не найден' }}</span>
                    <span style="display: flex; gap: 6px;">
                        <button type="button" wire:click="shipFrom({{ $r->id }}, true)" class="btn btn-sm">Уедет из офиса</button>
                        <button type="button" wire:click="setInvoice({{ $r->id }}, '')" class="btn btn-sm btn-ghost">Убрать счёт</button>
                    </span>
                </div>
            @empty
                <div style="padding: 14px; font-size: 13px; color: var(--fg-3);">Новых счетов для склада нет.</div>
            @endforelse
        </div>

        <div style="{{ $card }}">
            <div style="{{ $head }}">Отправлено с заказами</div>
            <div style="padding: 14px; display: flex; flex-direction: column; gap: 10px; font-size: 13px;">
                <div style="display: flex; gap: 14px; flex-wrap: wrap;">
                    <label style="display: flex; align-items: center; gap: 6px;"><input type="radio" wire:model="sentFrom" value="warehouse"> Со склада</label>
                    <label style="display: flex; align-items: center; gap: 6px;"><input type="radio" wire:model="sentFrom" value="office_order"> Из офиса</label>
                </div>
                <textarea wire:model="sentList" rows="4" aria-label="Список отправленных календарей" placeholder="По строке на счёт:&#10;13825 — 2 шт&#10;13826"
                          style="width: 100%; padding: 8px 10px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px; background: var(--bg-surface); resize: vertical;"></textarea>
                @if($previewing && $this->preview !== [])
                    <div style="border: 1px solid var(--border); border-radius: 6px;">
                        @foreach($this->preview as $row)
                            <div wire:key="pv-{{ $row['number'] }}" style="padding: 8px 10px; {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">
                                <div><b>№ {{ $row['number'] }}</b> · {{ $row['quantity'] }} шт.@if($row['client'])<span style="color: var(--fg-3);"> · {{ $row['client'] }}</span>@endif</div>
                                @if($row['issued'])<div style="color: var(--fg-3);">Уже внесён раньше.</div>
                                @elseif($row['lines'] !== [])
                                    <div style="color: var(--fg-2);">Закроем: {{ collect($row['lines'])->map(fn ($l) => $l['r']->contact_name.' ('.$l['quantity'].' шт.)')->implode(', ') }}.@if($row['left']) Ещё {{ $row['left'] }} по этому счёту останутся ждать.@endif</div>
                                @else
                                    <label style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap; color: var(--fg-2);">{{ $row['client'] ? 'Записи с этим счётом нет.' : 'Такого счёта в базе нет.' }}
                                        <select wire:model="choices.n{{ $row['number'] }}" style="{{ $input }} padding-right: 28px; max-width: 100%;">
                                            @foreach($row['options'] as $o)<option value="{{ $o->id }}">Закрыть запись: {{ $o->contact_name }}, {{ $o->company_name }}</option>@endforeach
                                            <option value="outside">Записать без списка</option>
                                            <option value="skip">Пропустить</option>
                                        </select>
                                    </label>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div style="display: flex; gap: 8px;">
                        <button type="button" wire:click="applySent" wire:loading.attr="disabled" class="btn btn-primary">Отметить отправленными</button>
                        <button type="button" wire:click="$set('previewing', false)" class="btn">Исправить список</button>
                    </div>
                @else
                    <button type="button" wire:click="check" wire:loading.attr="disabled" class="btn" style="align-self: flex-start;">Проверить список</button>
                @endif
            </div>
        </div>
    </div>

    @if($office->isNotEmpty())
        <div style="{{ $card }}">
            <div style="{{ $head }}">Отправим из офиса <span style="font-weight: 400; color: var(--fg-3);">{{ $office->count() }}</span></div>
            @foreach($office as $r)
                @php($inv = $invoices->get((string) $r->invoice_number))
                <div wire:key="of-{{ $r->id }}" style="{{ $line }} {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">
                    <span style="flex: 1 1 220px; min-width: 0; overflow-wrap: anywhere;"><b>№ {{ $r->invoice_number }}</b> · {{ $r->company_name }}, {{ $r->contact_name }}{{ $r->quantity > 1 ? ' · '.$r->quantity.' шт.' : '' }}</span>
                    <span class="chip {{ $inv ? $inv->status->chipClass() : 'chip-danger' }}">{{ $inv ? mb_strtolower($inv->status->label()) : 'счёт не найден' }}</span>
                    <button type="button" wire:click="shipFrom({{ $r->id }}, false)" class="btn btn-sm btn-ghost">Уедет со склада</button>
                    <button type="button" wire:click="sentFromOffice({{ $r->id }})" wire:loading.attr="disabled" wire:confirm="Заказ по счёту № {{ $r->invoice_number }} отправлен из офиса, календарь положили?" class="btn btn-sm">Отправлен</button>
                </div>
            @endforeach
        </div>
    @endif

    <div style="{{ $card }}">
        <div style="{{ $head }}">Ждём номер счёта <span style="font-weight: 400; color: var(--fg-3);">{{ $noInvoice->count() }}</span>
            <span style="font-weight: 400; color: var(--fg-3);">{{ $started ? 'новых записавшихся бот спрашивает сразу' : '' }}</span>
            <span style="flex: 1;"></span>
            @if($this->manages() && $this->toNotify > 0)
                <button type="button" wire:click="notify" wire:loading.attr="disabled" wire:confirm="Спросить в мессенджере номер счёта у {{ $this->toNotify }} получателей?" class="btn btn-sm btn-primary">Спросить номер счёта · {{ $this->toNotify }}</button>
            @endif
        </div>
        @forelse($noInvoice as $r)
            <div wire:key="ni-{{ $r->id }}" style="{{ $line }} {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">
                <span style="flex: 1 1 260px; min-width: 0; overflow-wrap: anywhere;"><b>{{ $r->contact_name }}</b>, {{ $r->company_name }}<span style="display: block; color: var(--fg-3);">{{ $r->phone }}{{ $r->phone ? ' · ' : '' }}{{ $r->channel?->label() ?? $r->sourceLabel() }}</span></span>
                <span style="flex: 1 1 300px; display: flex; gap: 6px; flex-wrap: wrap;">
                    @foreach($suggestions[$r->id] ?? [] as $s)
                        <button type="button" wire:click="setInvoice({{ $r->id }}, '{{ $s['invoice']->invoice_number }}')" class="btn btn-sm"
                                title="{{ \App\Services\CalendarGift\CalendarInvoiceMatcher::client($s['invoice']) }}">№ {{ $s['invoice']->invoice_number }} от {{ $s['invoice']->issued_at->format('d.m') }}<span style="color: var(--fg-3);">{{ mb_strtolower($s['invoice']->status->label()) }}{{ $s['sure'] ? '' : ', по названию' }}</span></button>
                    @endforeach
                </span>
                @if($r->notice_failed_at && ! $r->notified_at)<span class="chip chip-danger">сообщение не дошло</span>
                @elseif($r->notified_at)<span class="chip chip-neutral">спросили {{ $r->notified_at->format('d.m') }}</span>@endif
                <input type="text" inputmode="numeric" placeholder="Счёт №" aria-label="Номер счёта: {{ $r->contact_name }}" wire:change="setInvoice({{ $r->id }}, $event.target.value)" style="{{ $input }} width: 90px;">
            </div>
        @empty
            <div style="padding: 14px; font-size: 13px; color: var(--fg-3);">У всех указан счёт.</div>
        @endforelse
    </div>

    @if($told->isNotEmpty())
        <div style="{{ $card }}">
            <div style="{{ $head }}">На складе, ждём отправки <span style="font-weight: 400; color: var(--fg-3);">{{ $told->count() }}</span></div>
            @foreach($told as $r)
                <div wire:key="told-{{ $r->id }}" style="{{ $line }} {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">
                    <span style="flex: 1 1 260px; min-width: 0; overflow-wrap: anywhere;"><b>№ {{ $r->invoice_number }}</b> · {{ $r->company_name }}, {{ $r->contact_name }}{{ $r->quantity > 1 ? ' · '.$r->quantity.' шт.' : '' }}</span>
                    <span style="color: var(--fg-3);">передали {{ $r->warehouse_told_at->format('d.m') }}</span>
                    <button type="button" wire:click="untell({{ $r->id }})" class="btn btn-sm btn-ghost">Вернуть</button>
                </div>
            @endforeach
        </div>
    @endif
</div>
