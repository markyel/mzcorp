<div class="space-y-4" x-data="{ edit: null, g: '', k: '', note: '' }">
    @php
        $groups = \App\Services\Analytics\LossReviewService::GROUPS;
        $kinds = \App\Services\Analytics\LossReviewService::KINDS;
        $tone = [
            'system_error' => ['#fdf0d5', '#8a5a00'], 'honest_refusal' => ['#eef0f4', '#3f4651'], 'client_declined' => ['#eef0f4', '#3f4651'],
            'client_silent' => ['#e8f1fb', '#1d5a96'], 'possible_underwork' => ['#fde8d8', '#a14a10'], 'underwork' => ['#fbeaea', '#c62a2a'], 'other' => ['#f1f1f4', '#6b6f80'],
        ];
        $chip = fn (string $text, string $bg = '#eef0f4', string $fg = '#3f4651') => '<span style="display:inline-block;font-size:11px;font-weight:500;line-height:18px;padding:0 7px;border-radius:99px;white-space:nowrap;background:'.$bg.';color:'.$fg.'">'.e($text).'</span>';
        $segBtn = fn (bool $on) => 'padding:4px 12px;border:0;cursor:pointer;'.($on ? 'background:#1b1e23;color:#ffffff' : 'background:#ffffff;color:#3f4651');
        $all = $this->reviews;
        $counts = $this->groupCounts;
        $total = array_sum($counts);
        $canEdit = $this->canEdit();
        $systemKinds = ['remainder', 'duplicate', 'post_sale', 'supplier', 'spam', 'empty', 'not_request', 'off_topic'];
    @endphp

    <div class="ds-card">
        <div class="ds-card-header">
            <h3>Потери без КП</h3>
            <span class="text-[12px] text-fg-3 ml-2">заявки, закрытые потерей, без КП и без номера 1С</span>
            <span class="flex-1"></span>
            <a href="{{ route('analytics.index') }}" wire:navigate class="text-[12px] text-sky-700 hover:underline font-medium">← Аналитика по менеджерам</a>
        </div>
        <div class="px-4 pb-3 space-y-3">
            <div class="text-[13px] text-fg-2" style="max-width:900px">
                Каждая заявка разложена правилами по данным: причина закрытия, что мы писали клиенту, подобраны ли позиции. «Недоработка» и «Можно было
                дать КП» — повод разобрать с менеджером; «Ошибка системы» — заявки, которых не должно было быть, по ним правим алгоритмы.
                Группу можно поправить — правка сохраняется.
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:10px 16px;align-items:center" class="text-[12.5px]">
                <div style="display:inline-flex;border:1px solid #e4e4e7;border-radius:6px;overflow:hidden">
                    @foreach(\App\Livewire\Analytics\Losses::PERIODS as $p => $label)
                        <button type="button" wire:click="setPeriod('{{ $p }}')" class="text-[12px]" style="{{ $segBtn($period === $p) }}{{ $loop->first ? '' : ';border-left:1px solid #e4e4e7' }}">{{ $label }}</button>
                    @endforeach
                </div>
                <div style="display:inline-flex;border:1px solid #e4e4e7;border-radius:6px;overflow:hidden">
                    <button type="button" wire:click="setTab('list')" class="text-[12px]" style="{{ $segBtn($tab === 'list') }}">Все потери</button>
                    <button type="button" wire:click="setTab('journal')" class="text-[12px]" style="{{ $segBtn($tab === 'journal') }};border-left:1px solid #e4e4e7">Ошибки системы · {{ $counts['system_error'] }}</button>
                </div>
                <button type="button" wire:click="recompute" class="btn btn-sm" title="Пересчитать группы по правилам за 30 дней; правки руководителя остаются">Пересчитать</button>
                <span wire:loading class="text-fg-4">считаем…</span>
            </div>
        </div>
    </div>

    {{-- Итоги по группам --}}
    <div class="ds-card">
        <div class="px-4 py-3" style="display:flex;flex-wrap:wrap;gap:8px">
            @foreach($groups as $g => $label)
                @php [$bg, $fg] = $tone[$g]; $on = $group === $g; @endphp
                <button type="button" wire:click="setGroup('{{ $g }}')"
                        style="text-align:left;padding:8px 12px;border-radius:8px;cursor:pointer;min-width:140px;border:1px solid {{ $on ? $fg : '#e4e4e7' }};background:{{ $on ? $bg : '#ffffff' }}">
                    <div class="mono font-semibold" style="font-size:20px;line-height:1.2;color:{{ $fg }}">{{ $counts[$g] }}</div>
                    <div class="text-[12px] text-fg-2">{{ $label }}</div>
                    <div class="text-[11px] text-fg-4">{{ $total ? round(100 * $counts[$g] / $total) : 0 }}%</div>
                </button>
            @endforeach
        </div>
    </div>

    @if($tab === 'journal')
        {{-- Журнал ошибок системы: что завело лишнюю заявку и сколько раз --}}
        <div class="ds-card">
            <div class="ds-card-header"><h3>Ошибки системы по видам</h3></div>
            <div class="px-4 pb-3" style="display:flex;flex-wrap:wrap;gap:6px">
                @forelse($this->journal as $k => $n)
                    {!! $chip(($kinds[$k] ?? $k).' · '.$n, '#fdf0d5', '#8a5a00') !!}
                @empty
                    <span class="text-fg-4 text-[12.5px]">За период ошибок системы нет.</span>
                @endforelse
            </div>
        </div>
    @else
        {{-- По менеджерам --}}
        <div class="ds-card">
            <div class="ds-card-header"><h3>По менеджерам</h3><span class="text-[12px] text-fg-3 ml-2">нажмите на менеджера — список ниже только по нему</span></div>
            <div class="px-4 pb-3 overflow-x-auto">
                <table class="w-full text-[12.5px]">
                    <thead><tr class="text-fg-3 text-left">
                        <th class="py-1.5 pr-3 font-medium">Менеджер</th>
                        @foreach($groups as $g => $label)<th class="py-1.5 px-2 font-medium text-right" style="white-space:nowrap">{{ $label }}</th>@endforeach
                        <th class="py-1.5 pl-2 font-medium text-right">Всего</th>
                    </tr></thead>
                    <tbody>
                        @foreach($this->byManager as $id => $m)
                            <tr class="border-t border-border-subtle" style="{{ $manager === (string) $id ? 'background:#fff8e6' : '' }}">
                                <td class="py-1.5 pr-3"><button type="button" wire:click="setManager('{{ $id }}')" class="text-sky-700 hover:underline" style="background:none;border:0;padding:0;cursor:pointer;font-family:inherit">{{ $m['name'] }}</button></td>
                                @foreach($groups as $g => $label)
                                    <td class="py-1.5 px-2 text-right mono" style="{{ in_array($g, ['underwork', 'possible_underwork'], true) && $m['groups'][$g] > 0 ? 'color:'.$tone[$g][1].';font-weight:600' : '' }}">{{ $m['groups'][$g] ?: '—' }}</td>
                                @endforeach
                                <td class="py-1.5 pl-2 text-right mono">{{ $m['total'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Список --}}
    <div class="ds-card">
        <div class="ds-card-header">
            <h3>{{ $tab === 'journal' ? 'Ошибки системы' : ($group !== '' ? $groups[$group] : 'Все потери без КП') }} · {{ $this->shown->count() }}</h3>
            @if($manager !== '' || $group !== '')
                <button type="button" wire:click="clearFilters" class="btn btn-sm ml-3">Сбросить фильтр</button>
            @endif
        </div>
        <div class="px-4 pb-4 overflow-x-auto">
            <table class="w-full text-[12.5px]">
                <thead><tr class="text-fg-3 text-left">
                    <th class="py-1.5 pr-3 font-medium">Заявка</th>
                    <th class="py-1.5 px-2 font-medium">Закрыта</th>
                    <th class="py-1.5 px-2 font-medium">Группа · почему</th>
                    <th class="py-1.5 pl-2 font-medium">Клиент писал · мы писали</th>
                </tr></thead>
                <tbody>
                    @forelse($this->shown as $r)
                        @php
                            $req = $r->request;
                            $g = $r->group();
                            [$bg, $fg] = $tone[$g] ?? $tone['other'];
                            $f = (array) $r->facts;
                            $reasonLabel = \App\Enums\ClosedLostReason::tryFrom((string) ($f['reason'] ?? ''))?->label() ?? ($f['reason'] ?? '—');
                        @endphp
                        <tr class="border-t border-border-subtle align-top" wire:key="loss-{{ $r->id }}">
                            <td class="py-2 pr-3" style="min-width:200px;max-width:280px">
                                <a href="{{ route('requests.show', $r->request_id) }}" class="mono text-sky-700 hover:underline" wire:navigate>{{ $req?->internal_code }}</a>
                                <div class="text-fg-1" style="overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical">{{ $req?->subject }}</div>
                                <div class="text-fg-4">{{ $req?->client_name ?: $req?->client_email }}{{ $req?->messenger_chat_id ? ' · бот' : '' }}</div>
                                <div class="text-fg-3">{{ $r->manager?->name ?? 'не назначен' }} · позиций {{ $f['items'] ?? 0 }}@if(($f['matched'] ?? 0) > 0), подобрано {{ $f['matched'] }}@endif</div>
                            </td>
                            <td class="py-2 px-2 whitespace-nowrap">
                                {{ $r->closed_at?->format('d.m H:i') }}
                                <div class="text-fg-2">{{ $reasonLabel }}</div>
                                <div class="text-fg-4">{{ ($f['closed_by_user'] ?? null) === null ? 'закрыла система' : 'закрыл менеджер' }}</div>
                            </td>
                            <td class="py-2 px-2" style="min-width:240px;max-width:340px">
                                {!! $chip($groups[$g] ?? $g, $bg, $fg) !!}
                                @if($r->kind() && $r->kind() !== 'other')<span class="text-fg-3"> · {{ $kinds[$r->kind()] ?? $r->kind() }}</span>@endif
                                @if($r->manual_group)
                                    <div class="text-[11.5px]" style="color:#8a5a00;margin-top:2px">Поправил{{ $r->manualBy ? ' '.$r->manualBy->name : 'и' }} {{ $r->manual_at?->format('d.m') }}@if($r->manual_note): «{{ $r->manual_note }}»@endif · правила: {{ $groups[$r->auto_group] ?? $r->auto_group }}</div>
                                @endif
                                <ul class="text-fg-2" style="margin:3px 0 0 16px;list-style:disc">
                                    @foreach((array) $r->reasons as $why)<li>{{ $why }}</li>@endforeach
                                </ul>
                                @if($canEdit)
                                    <div style="margin-top:4px">
                                        <button type="button" x-show="edit !== {{ $r->request_id }}" class="text-[12px] text-fg-3 hover:underline" style="background:none;border:0;padding:0;cursor:pointer"
                                                @click="edit = {{ $r->request_id }}; g = @js($r->manual_group ?? ''); k = @js($r->manual_kind ?? ''); note = @js($r->manual_note ?? '')">поправить группу</button>
                                        <div x-show="edit === {{ $r->request_id }}" x-cloak style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                                            <select x-model="g" class="text-[12px]" style="padding:3px 6px;border:1px solid #d4d4d8;border-radius:6px">
                                                <option value="">по правилам: {{ $groups[$r->auto_group] ?? $r->auto_group }}</option>
                                                @foreach($groups as $gk => $gl)<option value="{{ $gk }}">{{ $gl }}</option>@endforeach
                                            </select>
                                            <select x-model="k" x-show="g === 'system_error'" class="text-[12px]" style="padding:3px 6px;border:1px solid #d4d4d8;border-radius:6px">
                                                <option value="">вид ошибки…</option>
                                                @foreach($systemKinds as $sk)<option value="{{ $sk }}">{{ $kinds[$sk] }}</option>@endforeach
                                            </select>
                                            <input type="text" x-model="note" placeholder="Почему (необязательно)" maxlength="500" class="text-[12px]"
                                                   style="flex:1 1 160px;min-width:0;padding:3px 8px;border:1px solid #d4d4d8;border-radius:6px">
                                            <button type="button" class="btn btn-xs" @click="$wire.override({{ $r->request_id }}, g, k, note); edit = null">Сохранить</button>
                                            <button type="button" class="btn btn-xs" @click="edit = null">Отмена</button>
                                        </div>
                                    </div>
                                @endif
                            </td>
                            <td class="py-2 pl-2" style="min-width:220px;max-width:380px">
                                @if(! empty($f['client_first']))<div class="text-fg-1" style="overflow:hidden;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical"><span class="text-fg-4">Клиент:</span> {{ $f['client_first'] }}</div>@endif
                                <div class="text-fg-2" style="margin-top:3px;overflow:hidden;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical"><span class="text-fg-4">Мы:</span> {{ $f['our_last'] ?? 'ничего, кроме автоответа' }}</div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-6 text-center text-fg-3 text-[13px]">Нет заявок по этим фильтрам.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
