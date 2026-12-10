<div class="space-y-4">
    @php
        $map = \App\Services\Iqot\SellerTwins::map();
        $items = $this->domainItems;
        $show = fn (string $d) => \App\Services\Iqot\IqotMarket::readableDomain($d);
        $chip = 'display:inline-flex;align-items:center;gap:6px;font-size:12px;padding:1px 4px 1px 9px;border-radius:99px;background:#eef0f4;color:#3f4651';
    @endphp

    <div class="ds-card">
        <div class="ds-card-header">
            <h3>IQOT · сайты-близнецы</h3>
            <a href="{{ route('iqot.index', ['src' => 'monitoring']) }}" class="btn btn-sm ml-auto" wire:navigate>← Мониторинг позиций</a>
        </div>
        <div class="px-4 pb-3 text-[13px] text-fg-2" style="max-width:900px">
            Одна компания часто торгует через несколько сайтов с одними ценами. В ценах рынка такие сайты — одна компания:
            в лучшую цену, медиану и наше место идёт одна её цена, самая низкая. Остальные видны серым с отметкой «близнец».
        </div>
    </div>

    {{-- Группы --}}
    <div class="ds-card">
        <div class="ds-card-header"><h3>Группы · {{ $this->groups->count() }}</h3></div>
        <div class="px-4 pb-4 space-y-3">
            @forelse($this->groups as $g)
                <div class="rounded-md border border-border-subtle px-3 py-2.5" wire:key="tw-g-{{ $g->id }}">
                    <div style="display:flex;flex-wrap:wrap;gap:6px 12px;align-items:baseline">
                        <span class="font-semibold text-fg-1">{{ $g->name }}</span>
                        @if($g->note)<span class="text-[12.5px] text-fg-3">{{ $g->note }}</span>@endif
                        <span class="text-[12px] text-fg-4">{{ $g->createdBy?->name }} · {{ $g->created_at->format('d.m.Y') }}</span>
                        <button type="button" wire:click="deleteGroup({{ $g->id }})" wire:confirm="Удалить группу «{{ $g->name }}»? Её сайты снова будут считаться разными компаниями."
                                class="btn btn-xs ml-auto">Удалить группу</button>
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px">
                        @foreach($g->domains as $d)
                            <span style="{{ $chip }}" wire:key="tw-d-{{ $d->id }}" title="Цены на {{ $items[$d->domain] ?? 0 }} поз. мониторинга">
                                <a href="https://{{ $d->domain }}" target="_blank" rel="noopener noreferrer" class="text-sky-700 hover:underline">{{ $show($d->domain) }}</a>
                                <span class="text-fg-4">{{ $items[$d->domain] ?? 0 }}</span>
                                <button type="button" wire:click="detach({{ $d->id }})" title="Убрать из группы" style="background:none;border:0;padding:0 4px;cursor:pointer;color:#9aa1ab">✕</button>
                            </span>
                        @endforeach
                        <span style="display:inline-flex;gap:6px;align-items:center">
                            <input type="text" wire:model="addDomain.{{ $g->id }}" wire:keydown.enter="attach({{ $g->id }})" placeholder="ещё сайт, например otis.su"
                                   class="text-[12px]" style="width:200px;padding:2px 8px;border:1px solid #d4d4d8;border-radius:6px">
                            <button type="button" wire:click="attach({{ $g->id }})" class="btn btn-xs">Добавить</button>
                        </span>
                    </div>
                    @error('addDomain.'.$g->id)<div class="text-[12px] text-red-700 mt-1">{{ $message }}</div>@enderror
                </div>
            @empty
                <div class="text-fg-3 text-[13px]">Групп пока нет.</div>
            @endforelse

            {{-- Новая группа --}}
            <div class="rounded-md border border-dashed border-border px-3 py-2.5 space-y-2">
                <div class="text-[13px] font-medium text-fg-1">Новая группа</div>
                <div style="display:flex;flex-wrap:wrap;gap:8px">
                    <input type="text" wire:model="newName" placeholder="Компания, например «Евразия-лифт»" class="text-[12.5px]" style="flex:1 1 200px;padding:4px 8px;border:1px solid #d4d4d8;border-radius:6px">
                    <input type="text" wire:model="newNote" placeholder="Примечание: телефон, ИНН…" class="text-[12.5px]" style="flex:1 1 200px;padding:4px 8px;border:1px solid #d4d4d8;border-radius:6px">
                </div>
                <textarea wire:model="newDomains" rows="2" placeholder="Сайты через пробел или с новой строки: kone.su thyssen.su sematic.su"
                          class="text-[12.5px] w-full" style="padding:4px 8px;border:1px solid #d4d4d8;border-radius:6px"></textarea>
                @error('newName')<div class="text-[12px] text-red-700">{{ $message }}</div>@enderror
                @error('newDomains')<div class="text-[12px] text-red-700">{{ $message }}</div>@enderror
                <button type="button" wire:click="createGroup" class="btn btn-sm btn-primary">Создать группу</button>
            </div>
        </div>
    </div>

    {{-- Подсказки --}}
    <div class="ds-card">
        <div class="ds-card-header">
            <h3>Похожи на один сайт · {{ $this->hints->count() }}</h3>
            <button type="button" wire:click="scan" class="btn btn-sm ml-auto" wire:loading.attr="disabled">Найти сейчас</button>
        </div>
        <div class="px-4 pb-4">
            <div class="text-[12.5px] text-fg-3 mb-2">
                Пары сайтов, у которых по общим позициям мониторинга цены совпадают до рубля (от {{ \App\Services\Iqot\SellerTwins::HINT_MIN_SHARED }} общих позиций
                и {{ round(\App\Services\Iqot\SellerTwins::HINT_MIN_EQUAL * 100) }}% совпадений). У настоящих конкурентов так почти не бывает. Ищем раз в сутки; объединяем только по вашему решению.
            </div>
            @if($this->hints->isEmpty())
                <div class="text-fg-3 text-[13px] py-3">Новых подсказок нет.</div>
            @else
                <table class="w-full text-[12.5px]">
                    <thead>
                        <tr class="text-fg-3 text-left">
                            <th class="py-1.5 pr-3 font-medium">Сайты</th>
                            <th class="py-1.5 px-3 font-medium text-right">Общих позиций</th>
                            <th class="py-1.5 px-3 font-medium text-right">Цена совпадает</th>
                            <th class="py-1.5 pl-3 font-medium"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($this->hints as $h)
                            <tr class="border-t border-border-subtle" wire:key="tw-h-{{ $h->id }}">
                                <td class="py-2 pr-3">
                                    @foreach([$h->domain_a, $h->domain_b] as $d)
                                        <span class="text-fg-1">{{ $show($d) }}</span>@if(isset($map[$d]))<span class="text-fg-4 text-[11.5px]"> ({{ $map[$d]['name'] }})</span>@endif{{ $loop->first ? ' · ' : '' }}
                                    @endforeach
                                </td>
                                <td class="py-2 px-3 text-right mono">{{ $h->shared }}</td>
                                <td class="py-2 px-3 text-right mono">{{ $h->equal }} <span class="text-fg-4">· {{ round(100 * $h->equal / max(1, $h->shared)) }}%</span></td>
                                <td class="py-2 pl-3 text-right whitespace-nowrap">
                                    <button type="button" wire:click="merge({{ $h->id }})" class="btn btn-xs btn-primary">Объединить</button>
                                    <button type="button" wire:click="reject({{ $h->id }})" class="btn btn-xs">Разные компании</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</div>
