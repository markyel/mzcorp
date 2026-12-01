{{-- «Мой план» (Livewire Plan\MyPlan): следующий шаг по каждой открытой заявке, одной последовательностью. --}}
@php
    $b = $this->board;
    $now = $b['now'];
    $M = \App\Services\Plan\PlanMarkService::class;
    $age = function (?string $since) {
        if (! $since) return null;
        $h = (int) \Illuminate\Support\Carbon::parse($since)->diffInHours(now(), false);
        return $h < 24 ? 'сегодня' : intdiv($h, 24).' дн.';
    };
    $pct = $b['total'] > 0 ? round($b['passed'] / $b['total'] * 100) : 0;
@endphp
<div style="display: flex; flex-direction: column; gap: 14px;">
    <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
        <h1 style="font-size: 18px; font-weight: 600; margin: 0;">Мой план</h1>
        @if($this->canChoose())
            <select wire:model.live="managerId" style="height: 30px; padding: 0 8px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px;">
                <option value="">Мои заявки</option>
                @foreach($this->managers as $u)
                    <option value="{{ $u->id }}">{{ $u->name }}</option>
                @endforeach
            </select>
        @endif
        <span style="flex: 1"></span>
        <span style="font-size: 13px; color: var(--fg-3);">пройдено {{ $b['passed'] }} из {{ $b['total'] }}</span>
        <div style="width: 160px; height: 6px; border-radius: 3px; background: var(--border); overflow: hidden;">
            <div style="width: {{ $pct }}%; height: 100%; background: var(--accent);"></div>
        </div>
    </div>

    @if($now === null)
        <div class="ds-card" style="padding: 28px; text-align: center; color: var(--fg-2); font-size: 14px;">
            Все шаги пройдены. Хорошая работа.
        </div>
    @else
        <div class="ds-card" wire:key="now-{{ $now['request_id'] }}" style="border-color: var(--accent);">
            <div class="ds-card-header">
                <h3>Шаг 1 из {{ count($b['next']) + 1 }}</h3>
                <span class="chip chip-info">{{ $now['verb'] }}</span>
                @if($now['mark']['kind'] ?? null)<span class="chip chip-neutral">отложено {{ $now['mark']['reason'] }}</span>@endif
                @if($now['stale'])<span class="chip chip-neutral" title="По заявке было событие — шаг пересчитывается">обновляется</span>@endif
                @if($now['delegated'])<span class="chip chip-neutral" title="Заявка коллеги, вы её замещаете">замещаете</span>@endif
                <span style="flex: 1"></span>
                @if($age($now['since']))<span style="font-size: 12px; color: var(--fg-3);">ждёт {{ $age($now['since']) }}</span>@endif
            </div>
            <div style="padding: 14px 18px; display: flex; flex-direction: column; gap: 10px;">
                <div style="font-size: 17px; font-weight: 600; color: var(--fg-1);">{{ $now['action'] }}</div>
                <div style="display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; font-size: 13px;">
                    <a href="{{ route('requests.show', $now['request_id']) }}" class="mono" style="color: var(--sky-700); font-weight: 600;">{{ $now['code'] }}</a>
                    <span style="color: var(--fg-2);">{{ $now['client'] }}</span>
                    <span class="chip chip-neutral">{{ $now['status'] }}</span>
                </div>
                @if($now['comment'] !== '')
                    <div style="font-size: 14px; color: var(--fg-1); line-height: 1.5;">{{ $now['comment'] }}</div>
                @elseif(! $now['described'])
                    <div style="font-size: 13px; color: var(--fg-3);">Комментарий готовится · основание: {{ $now['basis'] }}</div>
                @endif
                <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                    <a href="{{ $now['url'] }}" target="_blank" rel="noopener" class="btn btn-primary"
                       wire:click="start({{ $now['request_id'] }}, @js($now['step_key']))">{{ $now['button'] }}</a>
                    @foreach([
                        ['Сделал вне системы', 'Шаг скроется до следующего события', 'offline', $M::OFFLINE_REASONS],
                        ['Отложить', 'Понизить приоритет', 'postpone', $M::POSTPONE],
                    ] as [$label, $head, $method, $options])
                        <div x-data="{ open: false }" style="position: relative;" x-on:click.outside="open = false">
                            <button type="button" class="btn" x-on:click="open = ! open">{{ $label }}</button>
                            <div x-show="open" x-cloak style="position: absolute; top: 34px; left: 0; z-index: 20; min-width: 230px; background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: var(--shadow-md); padding: 4px;">
                                <div style="padding: 6px 10px; font-size: 11.5px; color: var(--fg-3);">{{ $head }}</div>
                                @foreach($options as $key => $text)
                                    <button type="button" x-on:click="open = false" wire:click="{{ $method }}({{ $now['request_id'] }}, @js($now['step_key']), @js($key))"
                                            style="display: block; width: 100%; text-align: left; padding: 7px 10px; font-size: 13px; border-radius: 6px; background: none; border: 0; cursor: pointer;"
                                            onmouseover="this.style.background='var(--bg-hover)'" onmouseout="this.style.background='none'">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    <div x-data="{ open: false }" style="position: relative;" x-on:click.outside="open = false">
                        <button type="button" class="btn" x-on:click="open = ! open">Неверно</button>
                        <div x-show="open" x-cloak style="position: absolute; top: 34px; left: 0; z-index: 20; min-width: 260px; background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: var(--shadow-md); padding: 4px;">
                            <div style="padding: 6px 10px; font-size: 11.5px; color: var(--fg-3);">Что не так — уйдёт РОПу</div>
                            @foreach($M::WRONG_REASONS as $key => $text)
                                <button type="button" x-on:click="open = false" wire:click="wrong({{ $now['request_id'] }}, @js($now['step_key']), @js($key), @js($now['action']))"
                                        style="display: block; width: 100%; text-align: left; padding: 7px 10px; font-size: 13px; border-radius: 6px; background: none; border: 0; cursor: pointer;"
                                        onmouseover="this.style.background='var(--bg-hover)'" onmouseout="this.style.background='none'">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div style="font-size: 12px; color: var(--fg-3);">Шаг закроется сам, когда система увидит результат.</div>
            </div>
        </div>
        {{-- По заявке шага — рассказ и сводка, как в карточке: решить шаг, не открывая заявку (01.12.2026). --}}
        <div wire:key="now-info-{{ $now['request_id'] }}" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 360px), 1fr)); gap: 14px; align-items: start;">
            {{-- Слева — рассказ и позиции (свёрнуты), справа — сводка и файлы. --}}
            <div style="min-width: 0; display: flex; flex-direction: column; gap: 14px;">
                @include('livewire.requests.partials.request-story')
                @if($this->requestPicture)
                    @include('livewire.plan.partials.request-positions')
                @endif
            </div>
            <div style="min-width: 0; display: flex; flex-direction: column; gap: 14px;">
                @if($this->requestPicture)
                    @include('livewire.requests.partials.picture-summary')
                @endif
                @include('livewire.plan.partials.request-files')
            </div>
        </div>
    @endif

    @if($b['next'] !== [])
        <div class="ds-card">
            <div class="ds-card-header">
                <h3>Дальше</h3>
                <span class="chip chip-neutral">{{ count($b['next']) }}</span>
                <span style="flex: 1"></span>
                <span style="font-size: 12px; color: var(--fg-3);">клик по строке — сделать этот шаг сейчас</span>
            </div>
            <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                @foreach($b['next'] as $i => $r)
                    <tr wire:key="next-{{ $r['request_id'] }}" wire:click="pick({{ $r['request_id'] }})" style="border-top: 1px solid var(--border-subtle); cursor: pointer; vertical-align: top;"
                        onmouseover="this.style.background='var(--bg-hover)'" onmouseout="this.style.background='none'">
                        <td style="padding: 8px 12px; width: 28px; color: var(--fg-3);">{{ $i + 2 }}</td>
                        <td style="padding: 8px 12px;">
                            <div style="font-weight: 600; color: var(--fg-1);">{{ $r['action'] }}</div>
                            <div style="color: var(--fg-2); margin-top: 2px;">{{ $r['comment'] !== '' ? $r['comment'] : $r['basis'] }}</div>
                        </td>
                        <td style="padding: 8px 12px; white-space: nowrap;">
                            <a href="{{ route('requests.show', $r['request_id']) }}" x-on:click.stop class="mono" style="color: var(--sky-700); font-weight: 600;">{{ $r['code'] }}</a>
                            <div style="font-size: 12px; color: var(--fg-3); max-width: 220px; overflow: hidden; text-overflow: ellipsis;">{{ $r['client'] }}</div>
                        </td>
                        <td style="padding: 8px 12px; white-space: nowrap; text-align: right;">
                            @if($r['stale'])<span class="chip chip-neutral" title="По заявке было событие — шаг пересчитывается">обновляется</span>@endif
                            @if(($r['mark']['kind'] ?? null) === 'postponed')<span class="chip chip-neutral">отложено</span>@endif
                            @if($age($r['since']))<span class="chip chip-neutral">{{ $age($r['since']) }}</span>@endif
                        </td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @foreach([
        ['waiting', 'Ждём клиента или поставщика', 'ход не за вами — напомнить, когда придёт время'],
        ['started', 'Ждут подтверждения системой', 'закроются сами, когда появится результат'],
        ['postponed', 'Отложено', 'вернутся в план в указанное время'],
        ['offline', 'Сделано вне системы', 'скрыты до следующего события по заявке'],
        ['wrong', 'Отмечено как неверное', 'передано РОПу на разбор'],
    ] as [$group, $title, $hint])
        @if($b[$group] !== [])
            <details class="ds-card" @if($group === 'started') open @endif>
                <summary class="ds-card-header" style="cursor: pointer; list-style: none;">
                    <h3>{{ $title }}</h3>
                    <span class="chip chip-neutral">{{ count($b[$group]) }}</span>
                    <span style="flex: 1"></span>
                    <span style="font-size: 12px; color: var(--fg-3);">{{ $hint }}</span>
                </summary>
                <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                    @foreach($b[$group] as $r)
                        <tr wire:key="{{ $group }}-{{ $r['request_id'] }}" style="border-top: 1px solid var(--border-subtle); vertical-align: top;">
                            <td style="padding: 8px 12px;">
                                <div style="color: var(--fg-1);">{{ $r['action'] }}</div>
                                <div style="color: var(--fg-3); font-size: 12px; margin-top: 2px;">
                                    @if($r['mark'])
                                        {{ $r['mark']['reason'] ?? '' }}@if($r['mark']['until']) · до {{ $r['mark']['until']->timezone(config('app.timezone'))->format('d.m H:i') }}@endif
                                    @else
                                        {{ $r['comment'] !== '' ? $r['comment'] : $r['basis'] }}
                                    @endif
                                </div>
                            </td>
                            <td style="padding: 8px 12px; white-space: nowrap;">
                                <a href="{{ route('requests.show', $r['request_id']) }}" class="mono" style="color: var(--sky-700); font-weight: 600;">{{ $r['code'] }}</a>
                                <div style="font-size: 12px; color: var(--fg-3); max-width: 220px; overflow: hidden; text-overflow: ellipsis;">{{ $r['client'] }}</div>
                            </td>
                            <td style="padding: 8px 12px; white-space: nowrap; text-align: right;">
                                @if($age($r['since']))<span class="chip chip-neutral">{{ $age($r['since']) }}</span>@endif
                            </td>
                        </tr>
                    @endforeach
                </table>
            </details>
        @endif
    @endforeach
</div>
