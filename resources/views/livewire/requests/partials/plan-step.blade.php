{{-- Рекомендуемый шаг по заявке (тот же, что в «Моём плане») — над «Сводкой». Detail::planStep / planStart / planOffline / planWrong. --}}
@php
    $ps = $this->planStep;
    $M = \App\Services\Plan\PlanMarkService::class;
    $markKind = $ps['mark']['kind'] ?? null;
@endphp
@if($ps)
    <div class="ds-card" wire:key="plan-step-{{ $ps['step_key'] }}" style="min-width: 0; overflow-wrap: anywhere; {{ $ps['acts'] && ! $markKind ? 'border-color: var(--accent);' : '' }}">
        <div class="ds-card-header">
            <h3>Рекомендуемый шаг</h3>
            <span class="flex-1"></span>
            @if($ps['stale'])
                <span class="chip chip-neutral">обновляется</span>
            @elseif($markKind === 'started')
                <span class="chip chip-info">в работе — ждём результата</span>
            @elseif($markKind === 'offline')
                <span class="chip chip-neutral">{{ $ps['mark']['reason'] }}</span>
            @elseif($markKind === 'wrong')
                <span class="chip chip-warn">отмечено неверным</span>
            @elseif($markKind === 'postponed')
                <span class="chip chip-neutral">отложено</span>
            @elseif(! $ps['acts'])
                <span class="chip chip-neutral">ход не за нами</span>
            @endif
        </div>
        {{-- Шаг устарел (событие после сборки картины) или комментарий ещё пишется — блок сам перепроверяет раз в 15 с,
             чтобы прежний совет не висел рядом с новым статусом, пока страницу не перезагрузят (MZ2026-03503). --}}
        @if($ps['stale'] || ($ps['acts'] && ! $ps['described']))
            <div wire:poll.15s style="display: none"></div>
        @endif
        @if($ps['stale'])
        <div class="ds-card-body" style="font-size: 13px; color: var(--fg-2);">
            Заявка изменилась — шаг пересчитывается, обычно за несколько секунд. Блок обновится сам.
        </div>
        @else
        <div class="ds-card-body" style="display: flex; flex-direction: column; gap: 8px;">
            <div style="font-size: 14px; font-weight: 600; color: var(--fg-1);">{{ $ps['action'] }}</div>
            @if($ps['verb'] === 'Проверить позиции и подбор')@include('livewire.requests.partials.items-check')@endif
            @if($ps['comment'] !== '')
                <div style="font-size: 13px; color: var(--fg-1); line-height: 1.45;">{{ $ps['comment'] }}</div>
            @elseif($ps['acts'] && ! $ps['described'])
                <div style="font-size: 12px; color: var(--fg-3);">Комментарий готовится…</div>
            @endif
            {{-- Основание: по позициям — строками по этапам (готово к КП / опознать / ждём клиента), иначе одной фразой. --}}
            @if(str_contains($ps['basis'], "\n"))
                <div style="font-size: 12.5px; color: var(--fg-2); white-space: pre-line; line-height: 1.5;">{{ $ps['basis'] }}</div>
            @elseif($ps['basis'] !== '')
                <div style="font-size: 12px; color: var(--fg-3);">Почему: {{ $ps['basis'] }}</div>
            @endif
            @if($ps['acts'] && ! in_array($markKind, ['started', 'offline', 'wrong'], true))
                <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                    <button type="button" class="btn btn-sm btn-primary" wire:click="planStart(@js($ps['step_key']), @js($ps['tab']))">{{ $ps['button'] }}</button>
                    <div x-data="{ open: false }" style="position: relative;" x-on:click.outside="open = false">
                        <button type="button" class="btn btn-sm" x-on:click="open = ! open">Сделал вне системы</button>
                        <div x-show="open" x-cloak style="position: absolute; top: 30px; right: 0; z-index: 20; min-width: 210px; background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: var(--shadow-md); padding: 4px;">
                            @foreach($M::OFFLINE_REASONS as $key => $text)
                                <button type="button" x-on:click="open = false" wire:click="planOffline(@js($ps['step_key']), @js($key))"
                                        style="display: block; width: 100%; text-align: left; padding: 6px 10px; font-size: 13px; border-radius: 6px; background: none; border: 0; cursor: pointer;"
                                        onmouseover="this.style.background='var(--bg-hover)'" onmouseout="this.style.background='none'">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                            @endforeach
                        </div>
                    </div>
                    <div x-data="{ open: false }" style="position: relative;" x-on:click.outside="open = false">
                        <button type="button" class="btn btn-sm" x-on:click="open = ! open">Неверно</button>
                        <div x-show="open" x-cloak style="position: absolute; top: 30px; right: 0; z-index: 20; width: min(400px, 90vw); background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: var(--shadow-md); padding: 4px;">
                            @include('livewire.plan.partials.wrong-form', [
                                'wrongSubmit' => '$wire.planWrong('.\Illuminate\Support\Js::from($ps['step_key']).', reason, '.\Illuminate\Support\Js::from($ps['action']).', text, correct)',
                                'wrongDone' => 'open = false',
                            ])
                        </div>
                    </div>
                </div>
            @endif
            {{-- «Ждать клиента», а надо действовать — тоже ошибка шага: кнопка и там, где ход не за нами. --}}
            @if(! $ps['acts'] && $markKind !== 'wrong')
                <div x-data="{ open: false }" style="position: relative; align-self: flex-start;" x-on:click.outside="open = false">
                    <button type="button" class="btn btn-sm btn-ghost" style="color: var(--fg-3);" x-on:click="open = ! open">Шаг неверный</button>
                    <div x-show="open" x-cloak style="position: absolute; top: 30px; left: 0; z-index: 20; width: min(400px, 90vw); background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: var(--shadow-md); padding: 4px;">
                        @include('livewire.plan.partials.wrong-form', [
                            'wrongSubmit' => '$wire.planWrong('.\Illuminate\Support\Js::from($ps['step_key']).', reason, '.\Illuminate\Support\Js::from($ps['action']).', text, correct)',
                            'wrongDone' => 'open = false',
                        ])
                    </div>
                </div>
            @endif
            {{-- Остальные наши действия по заявке — каждое со своей кнопкой (вкладка карточки). --}}
            @include('livewire.plan.partials.also-actions', ['alsoList' => $ps['also'] ?? [], 'alsoInCard' => true])
        </div>
        @endif
    </div>
@endif
