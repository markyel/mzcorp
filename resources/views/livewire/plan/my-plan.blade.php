{{-- «Мой план» (Livewire Plan\MyPlan): следующий шаг по каждой открытой заявке, одной последовательностью.
     Макет заказчика (01.12.2026, Claude Design «Мой план — макет»): десктоп — шаги по порядку слева, текущий шаг
     справа; телефон — одна колонка, листание стрелками и свайпом, главное действие внизу, «Ещё» — шторкой.
     Стили телефона — блоком <style> (прод не пересобирает Tailwind). --}}
@php
    $b = $this->board;
    $now = $b['now'];
    $show = $this->show;
    $M = \App\Services\Plan\PlanMarkService::class;
    $order = $b['order'];
    $total = count($order);
    $pos = $now ? $this->position() : 0;
    $rows = collect($now ? [$now] : [])->merge($b['next'])->keyBy('request_id');
    $days = function (?string $since) {
        if (! $since) return null;
        $h = (int) \Illuminate\Support\Carbon::parse($since)->diffInHours(now(), false);
        return $h < 24 ? 0 : intdiv($h, 24);
    };
    $age = fn (?string $since) => ($d = $days($since)) === null ? null : ($d === 0 ? 'сегодня' : $d.' дн.');
    // Давно ждёт — жёлтым (неделя), очень давно — красным (две недели).
    $ageChip = fn (?string $since) => ($d = $days($since)) >= 14 ? 'chip chip-over' : ($d >= 7 ? 'chip chip-attn' : 'chip chip-neutral');
    $groups = [
        'waiting' => ['Ход не за нами — ждём ответа', 'клиента или поставщика; напомнит, когда придёт время'],
        'started' => ['Сделано, система проверяет', 'закроются сами, когда появится результат'],
        'postponed' => ['Отложено', 'вернутся в план в указанное время'],
        'offline' => ['Сделано вне системы', 'скрыты до следующего события по заявке'],
        'wrong' => ['Отправлено РОПу как неверное', 'РОП разберёт'],
    ];
    $chev = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
    $menu = 'position: absolute; top: 40px; left: 0; z-index: 20; min-width: 240px; background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: var(--shadow-md); padding: 4px;';
    $menuItem = 'display: block; width: 100%; text-align: left; padding: 8px 10px; font-size: 13px; border-radius: 6px; background: none; border: 0; cursor: pointer;';
@endphp
<div class="mp-root" x-data="{ list: false, sheet: false, more: false, wrongOpen: false }" :data-list="list ? '1' : '0'"
     style="display: flex; flex-direction: column; gap: 16px;">
    <style>
        /* mp-only-m / mp-only-d — только телефон / только десктоп. Не вешать на элементы с x-show: !important перебьёт скрытие. */
        .mp-only-m { display: none !important; }
        .mp-row:hover { background: var(--bg-hover) !important; }
        .mp-menu-item:hover { background: var(--bg-hover) !important; }
        @media (max-width: 767px) {
            .mp-only-m { display: revert !important; }
            .mp-only-d { display: none !important; }
            /* Телефон: левая панель разделов съедает пятую часть экрана — на странице плана её нет. */
            body:has(.mp-root) main.grid { grid-template-columns: minmax(0, 1fr) !important; }
            body:has(.mp-root) main.grid > aside { display: none !important; }
            .mp-page { padding: 10px 10px 0 !important; }
            .mp-root { padding-bottom: 96px; gap: 12px !important; }
            .mp-grid { display: block !important; }
            .mp-queue { max-width: none !important; display: none !important; }
            .mp-root[data-list="1"] .mp-queue { display: block !important; }
            .mp-root[data-list="1"] .mp-main, .mp-root[data-list="1"] .mp-bar { display: none !important; }
            .mp-title { font-size: 20px !important; }
            .mp-hint p { font-size: 15px !important; }
            /* Блоки о заявке свёрнуты до заголовка; нажатие по заголовку раскрывает. */
            .mp-acc .ds-card-header { cursor: pointer; min-height: 52px; box-sizing: border-box; }
            .mp-acc .ds-card-header::after { content: '▾'; margin-left: auto; color: var(--fg-3); font-size: 14px; }
            .mp-acc[data-open="0"] .ds-card-body { display: none; }
            .mp-acc[data-open="0"] .ds-card-header { border-bottom: 0; }
            .mp-acc[data-open="1"] .ds-card-header::after { content: '▴'; }
            .mp-row { padding: 12px 14px !important; }
        }
    </style>

    {{-- Шапка --}}
    <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
        <h1 style="font-size: 20px; font-weight: 600; margin: 0;">Мой план</h1>
        @if($this->canChoose())
            <select wire:model.live="managerId" aria-label="Чей план"
                    style="height: 32px; padding: 0 30px 0 8px; border: 1px solid var(--border-strong); border-radius: 6px; font-size: 13px; background-color: var(--bg-surface); max-width: 220px;">
                <option value="">Мои заявки</option>
                @foreach($this->managers as $u)
                    <option value="{{ $u->id }}">{{ $u->name }}</option>
                @endforeach
            </select>
        @endif
        <span style="flex: 1;"></span>
        <span class="mp-only-d" style="font-size: 13px; color: var(--fg-2);">
            пройдено <b style="color: var(--emerald-700, #047857);">{{ $b['passed'] }}</b> · осталось <b style="color: var(--fg-1);">{{ $total }}</b>
        </span>
        @if($total > 0)
            <button type="button" class="mp-only-m" x-on:click="list = ! list"
                    style="height: 36px; padding: 0 12px; border: 0; border-radius: 999px; background: var(--neutral-100); font-size: 13px; font-weight: 600; color: var(--fg-1); cursor: pointer;">
                <span x-show="! list">Все шаги · {{ $total }}</span><span x-show="list" x-cloak>← К шагу</span>
            </button>
        @endif
    </div>

    <div class="mp-grid" style="display: flex; gap: 16px; align-items: flex-start;">

        {{-- Шаги по порядку --}}
        <aside class="ds-card mp-queue" style="flex: 0 0 340px; max-width: 360px; min-width: 0; overflow: hidden;">
            <div class="ds-card-header" style="padding: 12px 14px;">
                <h3>Шаги по порядку</h3>
                <span style="flex: 1;"></span>
                <span style="font-size: 12px; color: var(--fg-3);">важное сверху</span>
            </div>
            @forelse($order as $i => $id)
                @php $r = $rows[$id]; $isNow = $now && $id === $now['request_id'] && $show === null; @endphp
                <button type="button" wire:key="q-{{ $id }}" wire:click="pick({{ $id }})" x-on:click="list = false"
                        @if($i >= 12 && ! $isNow) x-show="more" x-cloak @endif
                        class="{{ $isNow ? '' : 'mp-row' }}"
                        style="display: grid; grid-template-columns: 26px minmax(0, 1fr); gap: 2px 8px; width: 100%; text-align: left; padding: 10px 14px 10px {{ $isNow ? '12px' : '14px' }}; border: 0; {{ $i > 0 ? 'border-top: 1px solid var(--border-subtle);' : '' }} {{ $isNow ? 'border-left: 2px solid var(--sky-500); background: var(--bg-selected);' : 'background: var(--bg-surface);' }} cursor: pointer;">
                    <span style="font-size: 12px; color: {{ $isNow ? 'var(--sky-700)' : 'var(--fg-3)' }}; padding-top: 2px; font-feature-settings: 'tnum';">{{ $i + 1 }}</span>
                    <span style="min-width: 0;">
                        <span style="display: flex; gap: 6px; align-items: center;">
                            <span style="font-size: 13px; font-weight: 600; color: var(--fg-1); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ $r['verb'] ?: $r['action'] }}</span>
                            <span style="flex: 1;"></span>
                            @if($r['stale'])<span class="chip chip-neutral" title="По заявке было событие — шаг пересчитывается">обновляется</span>
                            @elseif($age($r['since']))<span class="{{ $ageChip($r['since']) }}">{{ $age($r['since']) }}</span>@endif
                        </span>
                        @php $obj = trim(\Illuminate\Support\Str::after($r['action'], ':')); @endphp
                        @if($obj !== '' && $obj !== $r['action'])
                            <span style="display: block; font-size: 12.5px; color: var(--fg-2); margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ $obj }}</span>
                        @endif
                        <span style="display: block; font-size: 12px; color: var(--fg-3); margin-top: 3px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><span class="mono">{{ $r['code'] }}</span> · {{ $r['client'] }}</span>
                    </span>
                </button>
            @empty
                <div style="padding: 16px 14px; font-size: 13px; color: var(--fg-3);">Шагов нет — всё сделано.</div>
            @endforelse
            @if($total > 12)
                <button type="button" x-on:click="more = ! more"
                        style="width: 100%; height: 40px; border: 0; border-top: 1px solid var(--border-subtle); background: var(--bg-surface); font-size: 12.5px; font-weight: 500; color: var(--sky-700); cursor: pointer;">
                    <span x-show="! more">Показать ещё {{ $total - 12 }}</span><span x-show="more" x-cloak>Свернуть</span>
                </button>
            @endif
            <div style="border-top: 1px solid var(--border); padding: 4px 14px 6px;">
                @foreach($groups as $g => [$title])
                    @continue($b[$g] === [])
                    <button type="button" wire:click="showGroup('{{ $g }}')" x-on:click="list = false"
                            style="display: flex; justify-content: space-between; gap: 10px; width: 100%; padding: 8px 0; border: 0; background: none; font-size: 12.5px; text-align: left; cursor: pointer; color: {{ $show === $g ? 'var(--fg-1)' : 'var(--fg-2)' }}; font-weight: {{ $show === $g ? 600 : 400 }};">
                        <span>{{ $title }}</span><span style="font-feature-settings: 'tnum';">{{ count($b[$g]) }}</span>
                    </button>
                @endforeach
            </div>
        </aside>

        {{-- Справа: текущий шаг или выбранная группа --}}
        <section class="mp-main" style="flex: 1 1 0; min-width: 0; display: flex; flex-direction: column; gap: 16px;">
            @if($show !== null)
                <div class="ds-card">
                    <div class="ds-card-header" style="flex-wrap: wrap;">
                        <button type="button" class="btn" wire:click="showGroup(null)">← К текущему шагу</button>
                        <h3>{{ $groups[$show][0] }}</h3>
                        <span class="chip chip-neutral">{{ count($b[$show]) }}</span>
                        <span style="font-size: 12px; color: var(--fg-3);">{{ $groups[$show][1] }}</span>
                    </div>
                    @forelse($b[$show] as $r)
                        <div wire:key="{{ $show }}-{{ $r['request_id'] }}" style="display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 14px; padding: 10px 18px; border-top: 1px solid var(--border-subtle); font-size: 13px;">
                            <div style="min-width: 0;">
                                <div style="color: var(--fg-1); font-weight: 500;">{{ $r['action'] }}</div>
                                <div style="color: var(--fg-3); font-size: 12px; margin-top: 2px;">
                                    @if($r['mark'])
                                        {{ $r['mark']['reason'] ?? '' }}@if($r['mark']['until']) · до {{ $r['mark']['until']->timezone(config('app.timezone'))->format('d.m H:i') }}@endif
                                    @else
                                        {{ $r['comment'] !== '' ? $r['comment'] : $r['basis'] }}
                                    @endif
                                </div>
                                <div style="font-size: 12px; color: var(--fg-3); margin-top: 3px;">
                                    <a href="{{ route('requests.show', $r['request_id']) }}" class="mono" style="color: var(--sky-700); font-weight: 600;">{{ $r['code'] }}</a> · {{ $r['client'] }}
                                </div>
                            </div>
                            <div>@if($age($r['since']))<span class="{{ $ageChip($r['since']) }}">{{ $age($r['since']) }}</span>@endif</div>
                        </div>
                    @empty
                        <div style="padding: 16px 18px; font-size: 13px; color: var(--fg-3);">Пусто.</div>
                    @endforelse
                </div>
            @elseif($now === null)
                <div class="ds-card" style="padding: 28px; text-align: center; color: var(--fg-2); font-size: 14px;">
                    Все шаги пройдены. Хорошая работа.
                </div>
            @else
                <article class="ds-card" wire:key="now-{{ $now['request_id'] }}" style="border-color: var(--border-strong); box-shadow: var(--shadow-md);"
                         x-data="{ sx: null, sy: 0 }"
                         x-on:touchstart.passive="sx = $event.touches[0].clientX; sy = $event.touches[0].clientY"
                         x-on:touchend="if (sx !== null) { const dx = $event.changedTouches[0].clientX - sx, dy = $event.changedTouches[0].clientY - sy; if (Math.abs(dx) > 70 && Math.abs(dx) > 2 * Math.abs(dy)) $wire.step(dx < 0 ? 1 : -1); sx = null; }">
                    <div style="display: flex; align-items: center; gap: 8px; padding: 8px 12px 8px 18px; border-bottom: 1px solid var(--border-subtle); flex-wrap: wrap;">
                        <button type="button" class="mp-only-m" wire:click="step(-1)" aria-label="Предыдущий шаг" @disabled($pos <= 1)
                                style="width: 44px; height: 44px; border: 0; background: none; font-size: 22px; color: {{ $pos <= 1 ? 'var(--border-strong)' : 'var(--fg-1)' }}; cursor: pointer;">‹</button>
                        <span style="font-size: 13px; color: var(--fg-3);">Шаг <b style="color: var(--fg-1);">{{ $pos }}</b> из {{ $total }}</span>
                        @if($now['stale'])<span class="chip chip-neutral" title="По заявке было событие — шаг пересчитывается">обновляется</span>@endif
                        @if(($now['mark']['kind'] ?? null) === 'postponed')<span class="chip chip-paused">отложено {{ $now['mark']['reason'] }}</span>@endif
                        @if($now['delegated'])<span class="chip chip-neutral" title="Заявка коллеги, вы её замещаете">замещаете</span>@endif
                        @if($age($now['since']))<span class="{{ $ageChip($now['since']) }}">ждёт {{ $age($now['since']) === 'сегодня' ? 'с сегодня' : $age($now['since']) }}</span>@endif
                        <span style="flex: 1;"></span>
                        <button type="button" class="btn mp-only-d" wire:click="step(-1)" aria-label="Предыдущий шаг" @disabled($pos <= 1) style="width: 32px; padding: 0;">‹</button>
                        <button type="button" class="btn mp-only-d" wire:click="step(1)" @disabled($pos >= $total)>Следующий ›</button>
                        <button type="button" class="mp-only-m" wire:click="step(1)" aria-label="Следующий шаг" @disabled($pos >= $total)
                                style="width: 44px; height: 44px; border: 0; background: none; font-size: 22px; color: {{ $pos >= $total ? 'var(--border-strong)' : 'var(--fg-1)' }}; cursor: pointer;">›</button>
                    </div>

                    <div style="padding: 16px 18px 18px; display: flex; flex-direction: column; gap: 12px;">
                        <h2 class="mp-title" style="margin: 0; font-size: 22px; line-height: 1.3; font-weight: 600; color: var(--fg-1); overflow-wrap: anywhere;">{{ $now['action'] }}</h2>
                        <div style="display: flex; gap: 6px 10px; align-items: center; flex-wrap: wrap; font-size: 13px;">
                            <a href="{{ route('requests.show', $now['request_id']) }}" class="mono" style="color: var(--sky-700); font-weight: 600;">{{ $now['code'] }}</a>
                            <span style="color: var(--fg-2); overflow-wrap: anywhere;">{{ $now['client'] }}</span>
                            @if($now['status'])<span class="chip chip-neutral">{{ $now['status'] }}</span>@endif
                        </div>
                        <div class="mp-hint" style="padding: 12px 14px; border-radius: 8px; background: var(--sky-50);">
                            <div style="font-size: 12.5px; font-weight: 600; color: var(--sky-700); margin-bottom: 4px;">Что сделать</div>
                            @if($now['comment'] !== '')
                                <p style="margin: 0; font-size: 14.5px; line-height: 1.55; color: var(--fg-1); overflow-wrap: anywhere;">{{ $now['comment'] }}</p>
                            @else
                                <p style="margin: 0; font-size: 14px; line-height: 1.55; color: var(--fg-2); overflow-wrap: anywhere;">{{ $now['basis'] }}@if(! $now['described']) <span style="color: var(--fg-3);">· подсказка готовится</span>@endif</p>
                            @endif
                        </div>

                        {{-- Действия на десктопе; на телефоне — нижняя панель и шторка «Ещё». --}}
                        <div class="mp-only-d" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                            <a href="{{ $now['url'] }}" wire:click.prevent="go({{ $now['request_id'] }})" class="btn btn-primary"
                               style="height: 38px; padding: 0 18px; font-size: 14px; font-weight: 600;">{{ $now['button'] }}</a>
                            @foreach([
                                ['Сделал вне системы', 'Шаг скроется до следующего события', 'offline', $M::OFFLINE_REASONS],
                                ['Отложить', 'Понизить приоритет', 'postpone', $M::POSTPONE],
                            ] as [$label, $head, $method, $options])
                                <div x-data="{ open: false }" style="position: relative;" x-on:click.outside="open = false">
                                    <button type="button" class="btn" style="height: 38px;" x-on:click="open = ! open">{{ $label }} {!! $chev !!}</button>
                                    <div x-show="open" x-cloak style="{{ $menu }}">
                                        <div style="padding: 6px 10px; font-size: 12px; color: var(--fg-3);">{{ $head }}</div>
                                        @foreach($options as $key => $text)
                                            <button type="button" class="mp-menu-item" x-on:click="open = false" wire:click="{{ $method }}({{ $now['request_id'] }}, @js($now['step_key']), @js($key))"
                                                    style="{{ $menuItem }}">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                            <span style="flex: 1;"></span>
                            <div x-data="{ open: false }" style="position: relative;" x-on:click.outside="open = false">
                                <button type="button" class="btn btn-ghost" style="height: 38px; color: var(--fg-3);" x-on:click="open = ! open">Шаг неверный</button>
                                <div x-show="open" x-cloak style="{{ $menu }} left: auto; right: 0; min-width: 270px;">
                                    <div style="padding: 6px 10px; font-size: 12px; color: var(--fg-3);">Что не так — уйдёт РОПу</div>
                                    @foreach($M::WRONG_REASONS as $key => $text)
                                        <button type="button" class="mp-menu-item" x-on:click="open = false" wire:click="wrong({{ $now['request_id'] }}, @js($now['step_key']), @js($key), @js($now['action']))"
                                                style="{{ $menuItem }}">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                        <div style="font-size: 12.5px; color: var(--fg-3);">
                            <span class="mp-only-d">Откроется заявка, сверху будет полоса плана. </span>Шаг закроется сам, когда система увидит результат.
                        </div>
                    </div>
                </article>

                {{-- По заявке шага — рассказ, позиции, сводка, файлы: решить шаг, не открывая заявку. На телефоне свёрнуты. --}}
                <div wire:key="now-info-{{ $now['request_id'] }}" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap: 16px; align-items: start;">
                    <div style="min-width: 0; display: flex; flex-direction: column; gap: 12px;">
                        <div class="mp-acc" x-data="{ open: false }" :data-open="open ? '1' : '0'" x-on:click="if ($event.target.closest('.ds-card-header')) open = ! open">
                            @include('livewire.requests.partials.request-story')
                        </div>
                        @if($this->requestPicture)
                            @include('livewire.plan.partials.request-positions')
                        @endif
                    </div>
                    <div style="min-width: 0; display: flex; flex-direction: column; gap: 12px;">
                        @if($this->requestPicture)
                            <div class="mp-acc" x-data="{ open: false }" :data-open="open ? '1' : '0'" x-on:click="if ($event.target.closest('.ds-card-header')) open = ! open">
                                @include('livewire.requests.partials.picture-summary')
                            </div>
                        @endif
                        <div class="mp-acc" x-data="{ open: false }" :data-open="open ? '1' : '0'" x-on:click="if ($event.target.closest('.ds-card-header')) open = ! open">
                            @include('livewire.plan.partials.request-files')
                        </div>
                    </div>
                </div>
            @endif
        </section>
    </div>

    {{-- Телефон: главное действие под рукой и «Ещё» — шторкой снизу. --}}
    @if($now !== null && $show === null)
        <div class="mp-only-m mp-bar" style="position: fixed; left: 0; right: 0; bottom: 0; z-index: 40; padding: 10px 12px calc(12px + env(safe-area-inset-bottom)); background: var(--bg-surface); border-top: 1px solid var(--border); box-shadow: 0 -4px 12px -6px rgba(15,18,23,.12);">
            <div style="display: flex; gap: 8px;">
                <a href="{{ $now['url'] }}" wire:click.prevent="go({{ $now['request_id'] }})"
                   style="flex: 1; height: 52px; display: flex; align-items: center; justify-content: center; border-radius: 12px; background: var(--accent); color: var(--fg-on-accent); font-size: 16px; font-weight: 600; text-decoration: none;">{{ $now['button'] }}</a>
                <button type="button" x-on:click="sheet = true; wrongOpen = false" aria-label="Ещё: сделал вне системы, отложить, неверно"
                        style="width: 52px; height: 52px; flex-shrink: 0; border: 1px solid var(--border-strong); border-radius: 12px; background: var(--bg-surface); font-size: 20px; color: var(--fg-1); cursor: pointer;">⋯</button>
            </div>
        </div>

        {{-- Без mp-only-m: её display !important перебил бы x-show; открывается только с телефона. --}}
        <div x-show="sheet" x-cloak style="position: fixed; inset: 0; z-index: 70;">
            <div x-on:click="sheet = false" style="position: absolute; inset: 0; background: var(--bg-scrim, rgba(15,18,23,.4));"></div>
            <div role="dialog" aria-label="Что с этим шагом" style="position: absolute; left: 0; right: 0; bottom: 0; max-height: 88vh; overflow-y: auto; background: var(--bg-surface); border-radius: 16px 16px 0 0; padding: 8px 0 calc(16px + env(safe-area-inset-bottom));">
                <div style="display: flex; justify-content: center; padding: 2px 0 6px;"><span style="width: 36px; height: 4px; border-radius: 2px; background: var(--border-strong);"></span></div>
                <div style="padding: 4px 16px 8px;">
                    <div style="font-size: 17px; font-weight: 600;">Что с этим шагом?</div>
                    <div style="font-size: 13px; color: var(--fg-3); margin-top: 2px;">{{ $now['code'] }} · {{ $now['client'] }}</div>
                </div>
                <div style="padding: 10px 16px 4px; font-size: 12.5px; font-weight: 600; color: var(--fg-3);">Уже сделал, но не через систему</div>
                @foreach($M::OFFLINE_REASONS as $key => $text)
                    <button type="button" x-on:click="sheet = false" wire:click="offline({{ $now['request_id'] }}, @js($now['step_key']), @js($key))"
                            style="display: block; width: 100%; min-height: 52px; padding: 0 16px; border: 0; border-top: 1px solid var(--border-subtle); background: none; text-align: left; font-size: 15px; color: var(--fg-1); cursor: pointer;">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                @endforeach
                <div style="padding: 14px 16px 6px; font-size: 12.5px; font-weight: 600; color: var(--fg-3); border-top: 1px solid var(--border-subtle);">Отложить</div>
                <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; padding: 2px 16px 12px;">
                    @foreach($M::POSTPONE as $key => $text)
                        <button type="button" x-on:click="sheet = false" wire:click="postpone({{ $now['request_id'] }}, @js($now['step_key']), @js($key))"
                                style="height: 52px; border: 1px solid var(--border-strong); border-radius: 12px; background: var(--bg-surface); font-size: 14.5px; color: var(--fg-1); cursor: pointer;">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                    @endforeach
                </div>
                <button type="button" x-on:click="wrongOpen = ! wrongOpen"
                        style="display: block; width: 100%; min-height: 52px; padding: 6px 16px; border: 0; border-top: 1px solid var(--border-subtle); background: none; text-align: left; font-size: 15px; color: var(--red-700, #b91c1c); cursor: pointer;">
                    Шаг неверный<span style="display: block; font-size: 12.5px; color: var(--fg-3); margin-top: 1px;">выберите причину — уйдёт РОПу на разбор</span>
                </button>
                <div x-show="wrongOpen" x-cloak>
                    @foreach($M::WRONG_REASONS as $key => $text)
                        <button type="button" x-on:click="sheet = false" wire:click="wrong({{ $now['request_id'] }}, @js($now['step_key']), @js($key), @js($now['action']))"
                                style="display: block; width: 100%; min-height: 48px; padding: 0 16px 0 28px; border: 0; border-top: 1px solid var(--border-subtle); background: var(--bg-surface-2); text-align: left; font-size: 14.5px; color: var(--fg-1); cursor: pointer;">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                    @endforeach
                </div>
                <div style="padding: 10px 16px 0;">
                    <button type="button" x-on:click="sheet = false"
                            style="width: 100%; height: 48px; border: 0; border-radius: 12px; background: var(--bg-surface-2); font-size: 15px; color: var(--fg-1); cursor: pointer;">Отмена</button>
                </div>
            </div>
        </div>
    @endif
</div>
