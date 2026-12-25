@php
    use App\Enums\RequestStatus;

    // Phase 1.10: chip-цвет берётся через RequestStatus::chipClass()
    // (универсал на все 14 статусов). Старый $chipClass-массив оставлен
    // для backward-compat — если где-то в шаблоне ссылается.
    // Палитра status-chip → цвет (реальные статусы).
    // Богатая таксономия (КП-отправлено, счёт-выставлен, refresh-цен,
    // пауза до DD.MM, просрочено NЧ NМ) — Phase 2-4 state-machine.
    $chipClass = [
        RequestStatus::Pending->value  => 'chip-paused',
        RequestStatus::New->value      => 'chip-attn',
        RequestStatus::Assigned->value => 'chip-info',
    ];

    $statusLabel = [
        RequestStatus::Pending->value  => 'В обработке',
        RequestStatus::New->value      => 'Нераспределена',
        // Assigned не появляется как group-key (объединён с InProgress
        // в Pool::render). Override больше не нужен.
    ];

    $disabledTitle = 'Доступно в Phase 2';
@endphp

{{--
    Layout: rail (72px) + list nav (240px) + main.
    Topbar (~48px) приходит от x-app-layout, поэтому min-h берём от
    100vh - topbar. Internal scroll вне shell — основная страница
    скроллится естественно.
--}}
<div class="grid"
     style="grid-template-columns: 72px 240px 1fr; min-height: calc(100vh - var(--topbar-h));">

    {{-- ============== RAIL ============== --}}
    <x-left-rail active="requests" />

    {{-- ============== LIST NAV ============== --}}
    <aside class="border-r border-[var(--border)] bg-[var(--bg-sidebar)] overflow-y-auto flex flex-col">
        <div class="px-4 pt-3 pb-2 flex items-center justify-between">
            <h2 class="m-0 font-semibold text-[13px] text-[var(--fg-1)]">Заявки</h2>
            <span class="text-[11.5px] text-[var(--fg-4)] cursor-not-allowed" title="{{ $disabledTitle }}">+ Очередь</span>
        </div>

        @php
            // «Реальные» queries — только то, что мы умеем фильтровать сейчас.
            // Phase 2 saved views (KONE/Schindler / возраст ≥ 7 дн / крупные клиенты) —
            // dimmed-state, чтобы видеть структуру UI, но без обмана.
            $myQueries = [
                ['label' => 'Мои в работе', 'count' => $totals['mine_open'], 'scope' => 'mine', 'status' => '', 'pill' => false],
            ];
            $teamQueries = [];
            if ($this->canSeeAll) {
                // 'unassigned' — спец-флаг: applyView применит whereNull('assigned_user_id')
                // + сбросит bucket='all' (чтобы paused/closed unassigned тоже показались).
                $teamQueries[] = ['label' => 'Нераспределённые', 'count' => $totals['unassigned'], 'scope' => 'all', 'status' => '', 'unassigned' => true, 'pill' => false];
                $teamQueries[] = ['label' => 'Все открытые',     'count' => $totals['all_open'],   'scope' => 'all', 'status' => '', 'unassigned' => false, 'pill' => false];
            }

            // Detect active query — точное совпадение scope+status+unassigned.
            $isActive = function (array $q) use ($effectiveScope, $status) {
                // В режиме «Делегированные» обычные виды (Мои / Команда) не активны.
                if ($this->delegatedOnly ?? false) {
                    return false;
                }
                $unassignedActive = (bool) ($this->unassignedOnly ?? false);
                $unassignedThis = (bool) ($q['unassigned'] ?? false);
                return $q['scope'] === $effectiveScope
                    && $q['status'] === $status
                    && $unassignedActive === $unassignedThis;
            };
        @endphp

        @php
            $renderQuery = function (array $q, bool $active) use ($disabledTitle) {
                $base = 'flex items-center gap-2 px-2 py-1.5 rounded-md text-[12.5px] cursor-pointer';
                $cls = $active
                    ? "$base bg-[var(--bg-surface)] text-[var(--fg-1)] font-medium"
                    : "$base text-[var(--fg-2)] hover:bg-[var(--bg-hover)]";
                if ($active) {
                    $cls .= ' shadow-[inset_2px_0_0_var(--accent)]';
                }
                return $cls;
            };
        @endphp

        <div class="px-2 pb-2">
            <div class="text-[10.5px] font-semibold uppercase tracking-wider text-[var(--fg-3)] px-2 pt-2 pb-1.5">
                Мои · {{ \Illuminate\Support\Str::limit(auth()->user()->name, 16, '…') }}
            </div>
            @foreach($myQueries as $q)
                @php $active = $isActive($q); @endphp
                <a href="#" wire:click.prevent="applyView('{{ $q['scope'] }}', '{{ $q['status'] }}')"
                   class="{{ $renderQuery($q, $active) }}">
                    <span class="w-3.5 text-center text-[var(--fg-3)]">●</span>
                    <span class="flex-1">{{ $q['label'] }}</span>
                    <span class="font-mono text-[11.5px] {{ $active ? 'text-[var(--fg-1)]' : 'text-[var(--fg-3)]' }}">{{ $q['count'] }}</span>
                </a>
            @endforeach

            {{-- Делегированные: заявки, временно открытые мне коллегой через
                 активную delegation (на время его отсутствия). Пункт виден только
                 при наличии таковых (или когда фильтр активен). Клик → showDelegated. --}}
            @php
                $delegatedCount = (int) ($totals['delegated_mine'] ?? 0);
                $delegatedActive = (bool) ($this->delegatedOnly ?? false);
            @endphp
            @if($delegatedCount > 0 || $delegatedActive)
                <a href="#" wire:click.prevent="showDelegated"
                   class="{{ $renderQuery(['scope' => 'mine', 'status' => ''], $delegatedActive) }}">
                    <span class="w-3.5 text-center">↺</span>
                    <span class="flex-1">Делегированные</span>
                    <span class="font-mono text-[11.5px] {{ $delegatedCount > 0 ? 'px-1.5 rounded-full bg-sky-100 text-sky-800' : ($delegatedActive ? 'text-[var(--fg-1)]' : 'text-[var(--fg-3)]') }}">{{ $delegatedCount }}</span>
                </a>
            @endif

            {{-- Постпродажа: closed_won заявки с непрочитанным постпродажным
                 письмом (вопрос сроков / сертификатов / закрывающих документов).
                 Заявка остаётся закрытой; алерт снимается при открытии карточки.
                 Bucket=postsale → setBucket. Показываем всегда (секция пула),
                 amber-pill когда есть непрочитанные. --}}
            @php
                $postSaleActive = $bucket === 'postsale';
                $postSaleCount = (int) ($totals['postsale_mine'] ?? 0);
            @endphp
            <a href="#" wire:click.prevent="setBucket('postsale')"
               class="{{ $renderQuery(['scope' => 'mine', 'status' => ''], $postSaleActive) }}">
                <span class="w-3.5 text-center">🛒</span>
                <span class="flex-1">Постпродажа</span>
                @if($postSaleCount > 0)
                    <span class="font-mono text-[11.5px] px-1.5 rounded-full bg-amber-100 text-amber-800">{{ $postSaleCount }}</span>
                @else
                    <span class="font-mono text-[11.5px] {{ $postSaleActive ? 'text-[var(--fg-1)]' : 'text-[var(--fg-3)]' }}">0</span>
                @endif
            </a>

            {{-- Phase 2 placeholder queries (статус-производные) --}}
            @foreach([
                ['icon' => '⌛', 'label' => 'Жду клиента'],
                ['icon' => '⏸', 'label' => 'На паузе'],
                ['icon' => '✓', 'label' => 'КП отправлено'],
                ['icon' => '₽', 'label' => 'Счёт выставлен'],
            ] as $q)
                <div class="flex items-center gap-2 px-2 py-1.5 rounded-md text-[12.5px] text-[var(--fg-4)] cursor-not-allowed opacity-70"
                     title="{{ $disabledTitle }}">
                    <span class="w-3.5 text-center">{{ $q['icon'] }}</span>
                    <span class="flex-1">{{ $q['label'] }}</span>
                    <span class="font-mono text-[11.5px]">—</span>
                </div>
            @endforeach
        </div>

        @if(! empty($teamQueries))
            <div class="px-2 pb-2">
                <div class="text-[10.5px] font-semibold uppercase tracking-wider text-[var(--fg-3)] px-2 pt-2 pb-1.5">
                    Команда
                </div>
                @foreach($teamQueries as $q)
                    @php
                        $active = $isActive($q);
                        $unassignedArg = ($q['unassigned'] ?? false) ? 'true' : 'false';
                    @endphp
                    <a href="#" wire:click.prevent="applyView('{{ $q['scope'] }}', '{{ $q['status'] }}', {{ $unassignedArg }})"
                       class="{{ $renderQuery($q, $active) }}">
                        <span class="w-3.5 text-center text-[var(--fg-3)]">⊕</span>
                        <span class="flex-1">{{ $q['label'] }}</span>
                        <span class="font-mono text-[11.5px] {{ $active ? 'text-[var(--fg-1)]' : 'text-[var(--fg-3)]' }}">{{ $q['count'] ?? '—' }}</span>
                    </a>
                @endforeach

                @foreach([
                    ['icon' => '⚑', 'label' => 'Просрочено по SLA'],
                    ['icon' => '↻', 'label' => 'Refresh цен ждут'],
                ] as $q)
                    <div class="flex items-center gap-2 px-2 py-1.5 rounded-md text-[12.5px] text-[var(--fg-4)] cursor-not-allowed opacity-70"
                         title="{{ $disabledTitle }}">
                        <span class="w-3.5 text-center">{{ $q['icon'] }}</span>
                        <span class="flex-1">{{ $q['label'] }}</span>
                        <span class="font-mono text-[11.5px]">—</span>
                    </div>
                @endforeach

                {{-- Менеджеры команды: клик по имени → фильтр пула по
                     конкретному менеджеру (setManagerFilter). Показываем
                     количество открытых заявок справа. Подсветка accent —
                     если фильтр активен на этом менеджере. --}}
                @php $_managers = $this->availableManagers; @endphp
                @if($_managers->isNotEmpty())
                    <div class="text-[10.5px] font-semibold uppercase tracking-wider text-[var(--fg-3)] px-2 pt-2 pb-1.5">
                        Менеджеры
                    </div>
                    @foreach($_managers as $_mgr)
                        @php
                            $_mgrActiveNav = $this->assignedUserId === (int) $_mgr['id'];
                            $_mgrCount = $managerOpenCounts[(int) $_mgr['id']] ?? 0;
                        @endphp
                        <a href="#" wire:click.prevent="setManagerFilter({{ (int) $_mgr['id'] }})"
                           class="flex items-center gap-2 px-2 py-1.5 rounded-md text-[12.5px] {{ $_mgrActiveNav ? 'bg-[var(--bg-surface)] text-[var(--fg-1)] font-medium shadow-[inset_2px_0_0_var(--accent)]' : 'text-[var(--fg-2)] hover:bg-[var(--bg-hover)] hover:text-[var(--fg-1)]' }}">
                            <span class="w-3.5 text-center {{ $_mgrActiveNav ? 'text-[var(--accent)]' : 'text-[var(--fg-3)]' }}">{{ $_mgrActiveNav ? '●' : '○' }}</span>
                            <span class="flex-1 truncate">{{ $_mgr['name'] }}</span>
                            <span class="font-mono text-[11.5px] {{ $_mgrActiveNav ? 'text-[var(--fg-1)]' : 'text-[var(--fg-3)]' }}">{{ $_mgrCount }}</span>
                        </a>
                    @endforeach
                @endif
            </div>
        @endif

        <div class="px-2 pb-2">
            <div class="text-[10.5px] font-semibold uppercase tracking-wider text-[var(--fg-3)] px-2 pt-2 pb-1.5">
                Сохранённые виды
            </div>
            @foreach([
                'Крупные клиенты',
                'KONE / Schindler',
                'МЛЗ + ЩЛЗ',
                'Возраст ≥ 7 дн',
            ] as $label)
                <div class="flex items-center gap-2 px-2 py-1.5 rounded-md text-[12.5px] text-[var(--fg-4)] cursor-not-allowed opacity-70"
                     title="{{ $disabledTitle }}">
                    <span class="w-3.5 text-center">★</span>
                    <span class="flex-1">{{ $label }}</span>
                    <span class="font-mono text-[11.5px]">—</span>
                </div>
            @endforeach
            <div class="flex items-center gap-2 px-2 py-1.5 rounded-md text-[12.5px] text-[var(--fg-4)] cursor-not-allowed opacity-70"
                 title="{{ $disabledTitle }}">
                <span class="w-3.5 text-center">+</span>
                <span class="flex-1">Сохранить текущий вид…</span>
            </div>
        </div>

        {{-- Автозакрытые: ссылка в самом низу сайдбара. Виден только
             привилегированным ролям, считаем за последние 30 дней. Уходим
             со страницы Pool на отдельный экран с таблицей+«↻ Восстановить».
             mt-auto не используем — aside имеет overflow-y-auto и mt-auto
             в нём не прижимает к низу видимой области, прижимает к низу
             прокручиваемого контента. Простой border-t + следующий блок. --}}
        @if(! is_null($totals['auto_closed'] ?? null))
            <div class="px-2 py-3 mt-3 border-t border-[var(--border)]">
                <a href="{{ route('requests.auto-closed') }}"
                   class="flex items-center gap-2 px-2 py-1.5 rounded-md text-[12.5px] text-[var(--fg-2)] hover:bg-[var(--bg-hover)] hover:text-[var(--fg-1)]"
                   title="Заявки, автоматически закрытые системой (parser_no_content). Можно восстановить.">
                    <span class="w-3.5 text-center text-[var(--fg-3)]">↺</span>
                    <span class="flex-1">Автозакрытые</span>
                    @if($totals['auto_closed'] > 0)
                        <span class="font-mono text-[11.5px] px-1.5 rounded-full bg-amber-100 text-amber-800">{{ $totals['auto_closed'] }}</span>
                    @else
                        <span class="font-mono text-[11.5px] text-[var(--fg-3)]">0</span>
                    @endif
                </a>
            </div>
        @endif
    </aside>

    {{-- ============== MAIN ============== --}}
    <section class="bg-[var(--bg-surface)] flex flex-col min-w-0">

        {{-- PAGE HEADER --}}
        <div class="px-5 pt-3.5 pb-2 border-b border-[var(--border-subtle)] flex items-end gap-4">
            <div class="min-w-0">
                <div class="text-[11.5px] font-medium uppercase tracking-wider text-[var(--fg-3)] mb-1">
                    Заявки · {{ $effectiveScope === 'mine' ? 'Мои' : 'Команда' }} ·
                    @if($status === '')
                        Все
                    @else
                        {{ $statusLabel[$status] ?? $status }}
                    @endif
                </div>
                <h1 class="m-0 text-[20px] font-semibold leading-tight text-[var(--fg-1)] flex items-center gap-2.5">
                    @if($position !== '')
                        <span>{{ $effectiveScope === 'mine' ? 'Мои заявки' : 'Заявки' }} с позицией <span class="font-mono">{{ $position }}</span></span>
                    @elseif($effectiveScope === 'mine' && $status === '')
                        Мои заявки
                    @elseif($effectiveScope === 'all' && $status === '')
                        Все открытые заявки
                    @elseif($effectiveScope === 'all' && $status === RequestStatus::New->value)
                        Нераспределённые
                    @else
                        Заявки
                    @endif
                    <span class="text-[14px] font-medium text-[var(--fg-3)] tnum">· {{ $total }}</span>
                    @if($position !== '')
                        <button type="button" wire:click="clearPosition" class="text-[12px] font-medium text-[var(--accent)]" title="Снять отбор по позиции — вернуться к обычному списку заявок">✕ все заявки</button>
                    @endif
                </h1>
                @if($position !== '' && $this->positionName)
                    <div class="text-[12.5px] text-[var(--fg-2)] mt-1">{{ $this->positionName }}</div>
                @endif
                <div class="text-[12.5px] text-[var(--fg-3)] mt-1">
                    обновлено {{ now()->format('H:i') }} ·
                    <span class="text-[var(--fg-4)]" title="{{ $disabledTitle }}">автообновление —</span> ·
                    <span class="text-[var(--fg-4)]" title="{{ $disabledTitle }}">сумма в работе —</span>
                </div>
            </div>
            <div class="flex-1"></div>

            {{-- Search вынесен в topbar (navigation.blade.php). Здесь —
                 синхронизатор: если URL-param ?q изменился, Livewire подхватит. --}}

            <button class="btn" disabled title="{{ $disabledTitle }}">Экспорт CSV</button>

            {{-- View segmented control: only Таблица is real --}}
            <div class="flex bg-[var(--bg-app)] border border-[var(--border)] rounded-md p-0.5">
                <button class="h-6 px-2.5 rounded text-[12px] font-medium bg-[var(--bg-surface)] text-[var(--fg-1)] shadow-sm">Таблица</button>
                <button class="h-6 px-2.5 rounded text-[12px] font-medium text-[var(--fg-4)] cursor-not-allowed" title="{{ $disabledTitle }}">Канбан</button>
                <button class="h-6 px-2.5 rounded text-[12px] font-medium text-[var(--fg-4)] cursor-not-allowed" title="{{ $disabledTitle }}">Календарь</button>
            </div>
        </div>

        {{-- FILTERS BAR --}}
        <div class="px-5 py-2.5 border-b border-[var(--border)] bg-[var(--bg-surface-2)] text-[12.5px] flex items-center gap-2 flex-wrap">

            {{-- Строка 2 (order:2): назначено · менеджер · сортировка · № 1С · тип клиента --}}
            <div class="w-full flex items-center gap-2 flex-wrap" style="order:2">

            {{-- Scope filter (если can see all) --}}
            @if($this->canSeeAll)
                <span class="inline-flex items-center gap-1.5 h-[26px] px-2.5 border border-[var(--border-strong)] rounded-md bg-[var(--bg-surface)] text-[var(--fg-2)]">
                    Назначено:
                    <button wire:click="$set('scope', 'mine')"
                            class="font-medium {{ $effectiveScope === 'mine' ? 'text-[var(--accent)]' : 'text-[var(--fg-2)] hover:text-[var(--fg-1)]' }}">Мои ({{ $totals['mine'] }})</button>
                    <span class="text-[var(--fg-4)]">·</span>
                    <button wire:click="$set('scope', 'all')"
                            class="font-medium {{ $effectiveScope === 'all' ? 'text-[var(--accent)]' : 'text-[var(--fg-2)] hover:text-[var(--fg-1)]' }}">Команда ({{ $totals['all'] }})</button>
                </span>

                {{-- Фильтр по конкретному менеджеру (доступен canSeeAll).
                     Alpine dropdown, выбор через wire:click setManagerFilter.
                     При активном фильтре — chip подсвечивается accent-цветом
                     и показывает имя выбранного. ✕ сбрасывает. --}}
                @php
                    $_mgrActive = $this->assignedUserId !== null;
                    $_mgrSelectedName = $this->selectedManagerName;
                @endphp
                <span x-data="{ open: false }" @click.outside="open = false"
                      class="relative inline-flex items-center">
                    <button type="button" @click="open = !open"
                            class="inline-flex items-center gap-1.5 h-[26px] px-2.5 rounded-md whitespace-nowrap font-medium border
                                   {{ $_mgrActive
                                      ? 'bg-[var(--accent)] text-fg-on-accent border-[var(--accent)]'
                                      : 'bg-[var(--bg-surface)] text-[var(--fg-2)] border-[var(--border-strong)] hover:text-[var(--fg-1)]' }}"
                            title="Фильтр заявок по конкретному менеджеру">
                        Менеджер:
                        <span class="font-semibold">{{ $_mgrSelectedName ?? 'все' }}</span>
                        <span class="text-[10px] opacity-70">▾</span>
                    </button>
                    @if($_mgrActive)
                        <button type="button"
                                wire:click="setManagerFilter(null)"
                                class="ml-1 inline-flex items-center justify-center w-[18px] h-[18px] rounded-sm text-[var(--fg-3)] hover:text-[var(--red-600)] hover:bg-[var(--bg-surface-2)]"
                                title="Сбросить фильтр менеджера">✕</button>
                    @endif

                    <div x-show="open" x-cloak x-transition.origin.top.left
                         class="absolute left-0 top-full mt-1 z-30 min-w-[220px] max-h-[320px] overflow-y-auto py-1 bg-[var(--bg-surface)] border border-[var(--border-strong)] rounded-md shadow-lg text-left text-[12.5px]">
                        <button type="button"
                                @click="open = false"
                                wire:click="setManagerFilter(null)"
                                class="block w-full text-left px-3 py-1.5 hover:bg-[var(--bg-surface-2)] {{ ! $_mgrActive ? 'text-[var(--accent)] font-semibold' : 'text-[var(--fg-1)]' }}">
                            Все менеджеры
                            @if(! $_mgrActive)<span class="float-right text-[var(--accent)]">✓</span>@endif
                        </button>
                        <div class="my-1 border-t border-[var(--border-subtle)]"></div>
                        @foreach($this->availableManagers as $_mgr)
                            <button type="button"
                                    @click="open = false"
                                    wire:click="setManagerFilter({{ (int) $_mgr['id'] }})"
                                    class="block w-full text-left px-3 py-1.5 hover:bg-[var(--bg-surface-2)] {{ $this->assignedUserId === (int) $_mgr['id'] ? 'text-[var(--accent)] font-semibold' : 'text-[var(--fg-1)]' }}">
                                {{ $_mgr['name'] }}
                                @if($this->assignedUserId === (int) $_mgr['id'])
                                    <span class="float-right text-[var(--accent)]">✓</span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                </span>
            @endif

            {{-- Сортировка пула — доступна ВСЕМ ролям (вкл. менеджера).
                 У менеджера scope всегда «мои», меняется только порядок. --}}
                @php
                    $_sortLabels = [
                        'attention'    => 'По вниманию',
                        'created_desc' => 'Сначала новые',
                        'created_asc'  => 'Сначала старые',
                    ];
                    $_currentSortLabel = $_sortLabels[$sort] ?? 'По вниманию';
                @endphp
                <span x-data="{ open: false }" @click.outside="open = false"
                      class="relative inline-flex items-center">
                    <button type="button" @click="open = !open"
                            class="inline-flex items-center gap-1.5 h-[26px] px-2.5 rounded-md whitespace-nowrap font-medium border bg-[var(--bg-surface)] text-[var(--fg-2)] border-[var(--border-strong)] hover:text-[var(--fg-1)]"
                            title="Сортировка пула">
                        Сортировка:
                        <span class="font-semibold">{{ $_currentSortLabel }}</span>
                        <span class="text-[10px] opacity-70">▾</span>
                    </button>
                    <div x-show="open" x-cloak x-transition.origin.top.left
                         class="absolute left-0 top-full mt-1 z-30 min-w-[200px] py-1 bg-[var(--bg-surface)] border border-[var(--border-strong)] rounded-md shadow-lg text-left text-[12.5px]">
                        @foreach($_sortLabels as $_sk => $_sv)
                            <button type="button"
                                    @click="open = false"
                                    wire:click="setSort('{{ $_sk }}')"
                                    class="block w-full text-left px-3 py-1.5 hover:bg-[var(--bg-surface-2)] {{ $sort === $_sk ? 'text-[var(--accent)] font-semibold' : 'text-[var(--fg-1)]' }}">
                                {{ $_sv }}
                                @if($sort === $_sk)<span class="float-right text-[var(--accent)]">✓</span>@endif
                            </button>
                        @endforeach
                    </div>
                </span>

                {{-- Контроль номера 1С: фильтр по наличию (правило: у каждой
                     заявки должен быть номер заявки/КП из 1С). --}}
                <select wire:model.live="oneCFilter"
                        class="h-[26px] pl-2 pr-7 rounded-md border bg-[var(--bg-surface)] text-[var(--fg-2)] {{ $oneCFilter === 'missing' ? 'border-amber-400 text-amber-800' : 'border-[var(--border-strong)]' }} text-[12px] font-medium outline-none focus:border-sky-500"
                        title="Фильтр по номеру заявки/КП из 1С">
                    <option value="">№ 1С: все</option>
                    <option value="missing">⚠ без номера 1С</option>
                    <option value="present">с номером 1С</option>
                </select>

                {{-- Тип клиента: перекуп (reseller_emails) / не перекуп --}}
                <select wire:model.live="resellerFilter"
                        class="h-[26px] pl-2 pr-7 rounded-md border bg-[var(--bg-surface)] text-[var(--fg-2)] {{ $resellerFilter !== '' ? 'border-sky-400 text-sky-800' : 'border-[var(--border-strong)]' }} text-[12px] font-medium outline-none focus:border-sky-500"
                        title="Фильтр по типу клиента (перепродавец)">
                    <option value="">Тип клиента: все</option>
                    <option value="reseller">Перекуп</option>
                    <option value="not_reseller">Не перекуп</option>
                </select>

                {{-- Диапазон по дате появления заявки (created_at, MSK) --}}
                <span class="inline-flex items-center gap-1.5 h-[26px] px-2.5 rounded-md border {{ ($dateFrom !== '' || $dateTo !== '') ? 'border-sky-400 text-sky-800' : 'border-[var(--border-strong)] text-[var(--fg-2)]' }} bg-[var(--bg-surface)]"
                      title="Диапазон по дате появления заявки">
                    <span class="text-[11px] text-[var(--fg-3)]">Появление:</span>
                    <input type="date" wire:model.live="dateFrom" max="{{ $dateTo ?: '' }}"
                           class="h-[20px] bg-transparent text-[12px] outline-none border-0 p-0">
                    <span class="text-[var(--fg-4)]">—</span>
                    <input type="date" wire:model.live="dateTo" min="{{ $dateFrom ?: '' }}"
                           class="h-[20px] bg-transparent text-[12px] outline-none border-0 p-0">
                    @if($dateFrom !== '' || $dateTo !== '')
                        <button type="button" wire:click="clearDateRange"
                                class="ml-0.5 inline-flex items-center justify-center w-[16px] h-[16px] rounded-sm text-[var(--fg-3)] hover:text-[var(--red-600)]"
                                title="Сбросить даты">✕</button>
                    @endif
                </span>
            </div>{{-- /строка 2 (контролы) --}}

            {{-- Строка 1 (order:1): bucket-chips (группа статусов) --}}
            <div class="w-full flex items-center gap-2 flex-wrap" style="order:1">

            {{-- Phase 1.10: bucket-chips (группа статусов). Phase 1.11
                 добавляет «Просрочено» — flat-list заявок с просроченным
                 attention_required_at; кнопка красная если счётчик > 0. --}}
            @php
                $bucketChips = [
                    'active'   => ['label' => 'Активные',    'count' => $bucketCounts['active']],
                    'overdue'  => ['label' => 'Просрочено',  'count' => $bucketCounts['overdue'] ?? 0],
                    'silence'  => ['label' => '🤫 Клиент молчит', 'count' => $bucketCounts['silence'] ?? 0],                    'paused'   => ['label' => 'На паузе',    'count' => $bucketCounts['paused']],
                    'closed'   => ['label' => 'Закрытые',    'count' => $bucketCounts['closed']],
                    'refused'  => ['label' => '🚫 Наш отказ', 'count' => $bucketCounts['refused'] ?? 0],
                    'abandoned'=> ['label' => '🕳 Заброшенные', 'count' => $bucketCounts['abandoned'] ?? 0, 'title' => 'Заявки в работе, где МЫ перестали отвечать клиенту: клиент ответил последним, а мы молчим больше 5 дней'],
                    'postsale' => ['label' => '🛒 Постпродажа', 'count' => $bucketCounts['postsale'] ?? 0],
                    'all'      => ['label' => 'Все',         'count' => $bucketCounts['all']],
                ];
            @endphp
            @foreach($bucketChips as $key => $meta)
                @php
                    $on = $bucket === $key;
                    // overdue → red highlight, postsale/silence → amber highlight when >0.
                    $isOverdueChip = $key === 'overdue';
                    $isPostSaleChip = $key === 'postsale' || $key === 'silence';
                    $overdueAttn = $isOverdueChip && $meta['count'] > 0;
                    $postSaleAttn = $isPostSaleChip && $meta['count'] > 0;
                @endphp
                <button wire:click="setBucket('{{ $key }}')"
                        @if(!empty($meta['title'])) title="{{ $meta['title'] }}" @endif
                        class="inline-flex items-center gap-1.5 h-[26px] px-2.5 rounded-md whitespace-nowrap font-medium
                               {{ $on
                                  ? ($overdueAttn ? 'bg-[var(--red-600)] text-white' : ($postSaleAttn ? 'bg-[var(--amber-600)] text-white' : 'bg-[var(--accent)] text-fg-on-accent'))
                                  : ($overdueAttn
                                        ? 'bg-[var(--red-50)] border border-[var(--red-300)] text-[var(--red-700)] hover:bg-[var(--red-100)]'
                                        : ($postSaleAttn
                                            ? 'bg-[var(--amber-50)] border border-[var(--amber-300)] text-[var(--amber-700)] hover:bg-[var(--amber-100)]'
                                            : 'bg-[var(--bg-surface)] border border-[var(--border-strong)] text-[var(--fg-2)] hover:text-[var(--fg-1)]')) }}">
                    <span>{{ $meta['label'] }}</span>
                    <span class="font-mono text-[11px] {{ $on ? 'opacity-90' : 'opacity-75' }}">{{ $meta['count'] }}</span>
                </button>
            @endforeach
            </div>{{-- /строка 1 (bucket-chips) --}}

            {{-- Строка 3 (order:3): уточняющие статус-chips --}}
            <div class="w-full flex items-center gap-2 flex-wrap" style="order:3">

            {{-- Уточняющие status-chips внутри текущего bucket'а. Для
                 bucket=postsale не показываем — статус всегда closed_won,
                 а statusCounts считал бы ВСЕ закрытые-success (не только
                 с постпродажным письмом), что вводит в заблуждение. --}}
            @if(! in_array($bucket, ['postsale', 'refused', 'abandoned'], true))
            <span class="text-[var(--fg-4)] mx-1">·</span>

            <button wire:click="$set('status', '')"
                    class="inline-flex items-center gap-1.5 h-[26px] px-2.5 rounded-md whitespace-nowrap
                           {{ $status === ''
                              ? 'bg-[var(--sky-50)] border border-[var(--sky-500)] text-[var(--sky-700)]'
                              : 'bg-[var(--bg-surface)] border border-[var(--border-strong)] text-[var(--fg-2)] hover:text-[var(--fg-1)]' }}">
                Любой статус
            </button>
            @foreach($bucketStatuses as $sv)
                {{-- «Ждут КП · цены есть» — не статус, а срез статусов до КП с
                     ценами; по смыслу стоит перед «Согласован / ждёт счёт». --}}
                @if($sv === \App\Enums\RequestStatus::AwaitingInvoice->value && $pricedAll > 0)
                    @php $pricedOn = $status === \App\Livewire\Requests\Pool::PRICED_STATUS; @endphp
                    <button wire:click="setPricedCoverage('')"
                            title="КП ещё не выдано, а цены по позициям уже актуальны — очередь на выдачу КП. Дольше всех ждущие сверху"
                            class="inline-flex items-center gap-1.5 h-[26px] px-2.5 rounded-md whitespace-nowrap
                                   {{ $pricedOn
                                      ? 'bg-[var(--sky-50)] border border-[var(--sky-500)] text-[var(--sky-700)]'
                                      : 'bg-[var(--bg-surface)] border border-[var(--border-strong)] text-[var(--fg-2)] hover:text-[var(--fg-1)]' }}">
                        <span>Ждут КП · цены есть</span>
                        <span class="font-mono text-[11px] opacity-75">{{ $pricedAll }}</span>
                    </button>
                    @if($pricedOn)
                        @foreach(['full' => 'полностью', 'partial' => 'частично'] as $cov => $covLabel)
                            <button wire:click="setPricedCoverage('{{ $pricedCoverage === $cov ? '' : $cov }}')"
                                    class="inline-flex items-center gap-1.5 h-[22px] px-2 rounded-md whitespace-nowrap text-[12px]
                                           {{ $pricedCoverage === $cov
                                              ? 'bg-[var(--sky-500)] text-white'
                                              : 'bg-[var(--sky-50)] text-[var(--sky-700)] hover:bg-[var(--sky-100)]' }}">
                                {{ $covLabel }}
                                <span class="font-mono text-[11px] opacity-80">{{ $pricedCounts[$cov] ?? 0 }}</span>
                            </button>
                        @endforeach
                        <button wire:click="$set('status', '')" class="text-[var(--fg-3)] text-[14px] leading-none px-1" title="Снять фильтр">×</button>
                    @endif
                @endif
                @php
                    $enum = \App\Enums\RequestStatus::tryFrom($sv);
                    if (! $enum) continue;
                    $cnt = $statusCounts[$sv] ?? 0;
                    if ($cnt === 0) continue; // не показываем пустые
                    $on = $status === $sv;
                @endphp
                <button wire:click="$set('status', '{{ $sv }}')"
                        class="inline-flex items-center gap-1.5 h-[26px] px-2.5 rounded-md whitespace-nowrap
                               {{ $on
                                  ? 'bg-[var(--sky-50)] border border-[var(--sky-500)] text-[var(--sky-700)]'
                                  : 'bg-[var(--bg-surface)] border border-[var(--border-strong)] text-[var(--fg-2)] hover:text-[var(--fg-1)]' }}">
                    <span>{{ $enum->label() }}</span>
                    <span class="font-mono text-[11px] opacity-75">{{ $cnt }}</span>
                    @if($on)<span class="text-[var(--fg-3)] text-[14px] leading-none">×</span>@endif
                </button>
            @endforeach
            @endif

            {{-- Phase 2 disabled chips --}}
            @foreach(['Бренд', 'Возраст ≤ 30 дн', 'Сумма ≥ 10 000 ₽'] as $label)
                <span class="inline-flex items-center gap-1.5 h-[26px] px-2.5 border border-dashed border-[var(--border-strong)] rounded-md bg-[var(--bg-surface)] text-[var(--fg-4)] cursor-not-allowed"
                      title="{{ $disabledTitle }}">{{ $label }}</span>
            @endforeach
            <span class="inline-flex items-center gap-1.5 h-[26px] px-2.5 border border-dashed border-[var(--border-strong)] rounded-md bg-[var(--bg-surface)] text-[var(--fg-4)] cursor-not-allowed"
                  title="{{ $disabledTitle }}">+ фильтр</span>

            <div class="flex-1"></div>

            <span class="text-[11.5px] text-[var(--fg-3)] inline-flex items-center gap-1.5">
                Группировка: <b class="font-medium text-[var(--fg-1)]">по статусу</b>
            </span>
            <span class="text-[11.5px] text-[var(--fg-3)] inline-flex items-center gap-1.5">
                Сортировка: <b class="font-medium text-[var(--fg-1)]">свежие ↓</b>
            </span>
            </div>{{-- /строка 3 (статус-chips) --}}
        </div>

        {{-- BULK BAR — Phase 2 placeholder. Без selection. --}}
        <div class="px-5 py-2 border-b border-[var(--border)] bg-[var(--bg-surface-2)] text-[12.5px] text-[var(--fg-4)] flex items-center gap-2.5"
             title="{{ $disabledTitle }}">
            <span class="font-semibold">Множественный выбор</span>
            <span class="opacity-70">· назначить менеджера / refresh цен / пауза / закрыть как не наша тема</span>
            <span class="flex-1"></span>
            <span class="text-[11px] uppercase tracking-wider opacity-70">Phase 2</span>
        </div>

        {{-- TABLE.
             overflow-anchor:none — отключаем scroll anchoring браузера. Без
             него при infinite-scroll догрузке (новые строки вставляются перед
             sentinel'ом) браузер удерживает «якорь» в зоне видимости и
             доскролливает вниз на высоту добавленного → пользователя выкидывает
             в конец списка, а новые строки оказываются выше. С none — scrollTop
             сохраняется, новые строки появляются ниже, листаем дальше вниз. --}}
        <div class="flex-1 overflow-auto" style="overflow-anchor: none;">
            @if($total === 0)
                <div class="p-12 text-center text-[var(--fg-3)]">
                    @if($bucket === 'postsale')
                        Нет постпродажных писем по оформленным заказам.
                    @elseif($position !== '')
                        Заявок с позицией {{ $position }} здесь нет.
                    @elseif($effectiveScope === 'mine' && $search === '' && $status === '')
                        Все заявки разобраны. Хорошая работа.
                    @else
                        Под фильтр ничего не попало.
                    @endif
                </div>
            @else
                {{-- THEAD (sticky) — 2026-05-21 redesign:
                     описание получает приоритет (1fr). Сумма скрыта (пусто
                     до Phase 3), сложность переехала в код-ячейку иконкой,
                     статус+событие объединены в одну колонку. --}}
                <div wire:key="pool-thead" class="sticky top-0 bg-[var(--bg-surface)] border-b border-[var(--border-strong)] z-[2] grid items-center px-5 h-[32px] gap-x-3
                            text-[11px] font-semibold uppercase tracking-wider text-[var(--fg-3)]"
                     style="grid-template-columns: 24px 130px 170px minmax(280px,1fr) 200px 150px 80px 32px;">
                    <span></span>
                    <span>код</span>
                    <span>клиент</span>
                    <span>заявка</span>
                    <span>статус&nbsp;/&nbsp;событие</span>
                    <span>менеджер</span>
                    <span class="text-right">возраст</span>
                    <span></span>
                </div>

                {{-- Плоский список без группировки по статусу (группировка
                     путала оператора). Реальный статус — чипом в каждой строке;
                     порядок задаёт дропдаун сортировки. --}}
                @foreach($rows as $req)
                        @php
                            $href = route('requests.show', $req);

                            // Короткий формат возраста: «Nм / Nч / Nд» (как в макете),
                            // вместо ru-локали Carbon «1 ч. назад».
                            $age = '—';
                            $ageDays = 0;
                            if ($req->created_at) {
                                $secs = (int) abs(now()->diffInSeconds($req->created_at, false));
                                $ageDays = (int) floor($secs / 86400);
                                $age = $secs < 60 ? $secs . 'с'
                                    : ($secs < 3600 ? (int) floor($secs / 60) . 'м'
                                    : ($secs < 86400 ? (int) floor($secs / 3600) . 'ч'
                                    : $ageDays . 'д'));
                            }
                            $ageColor = $ageDays >= 7 ? 'text-[var(--red-700)]' : ($ageDays >= 3 ? 'text-[var(--amber-700)]' : 'text-[var(--fg-3)]');

                            // Title cell: t1 — имя первой позиции (если items распарсены),
                            // иначе subject. t2 — компактная контекстная строка
                            // «N поз. · бренд» БЕЗ дублирования subject (он уже в t1
                            // когда items нет, или сам по себе шумит).
                            $firstItem = $req->items->first();
                            $titleT1 = \Illuminate\Support\Str::limit(
                                $firstItem?->parsed_name ?: ($req->subject ?: '(без темы)'),
                                90,
                                '…'
                            );
                            $titleT2parts = [];
                            if ($req->items_count > 0) {
                                $titleT2parts[] = $req->items_count . ' поз.';
                            }
                            if ($firstItem?->parsed_brand) {
                                $titleT2parts[] = $firstItem->parsed_brand;
                            }
                            // Subject в t2 только если items есть (иначе t1 = subject уже).
                            if ($firstItem && $req->subject) {
                                $titleT2parts[] = \Illuminate\Support\Str::limit($req->subject, 50, '…');
                            }
                            $titleT2 = implode(' · ', $titleT2parts);

                            // Sticky-шильдик. AssignmentService пишет reason'ы двух форматов:
                            //   - plain 'auto_sticky' (старые 165 backfill-записей)
                            //   - 'auto_sticky:{"kind":"catalog|client|text","linked":[...]}'
                            // Сравнение по str_starts_with покрывает оба варианта, kind вытаскиваем
                            // из JSON-suffix для tooltip'а и иконки.
                            $stickyReason = $req->latestAssignment?->reason ?? '';
                            $isSticky = str_starts_with($stickyReason, 'auto_sticky');
                            $stickyKind = null;
                            $stickyLinked = [];
                            if ($isSticky && str_contains($stickyReason, ':')) {
                                $stickyPayload = json_decode(substr($stickyReason, strlen('auto_sticky:')), true);
                                if (is_array($stickyPayload)) {
                                    $stickyKind = $stickyPayload['kind'] ?? null;
                                    $stickyLinked = is_array($stickyPayload['linked'] ?? null) ? $stickyPayload['linked'] : [];
                                }
                            }
                            // Иконка + tooltip по типу sticky. Старые plain-reason'ы без kind
                            // рендерятся нейтрально как «sticky».
                            $stickyIcon = match ($stickyKind) {
                                'catalog' => '📦',
                                'client' => '👤',
                                'text' => '🔤',
                                default => '',
                            };
                            $stickyTitle = match ($stickyKind) {
                                'catalog' => 'Sticky по каталогу: тот же товар уже у этого менеджера',
                                'client' => 'Sticky по клиенту: у менеджера открыта заявка от того же email',
                                'text' => 'Sticky по тексту: совпало название/артикул позиции',
                                default => 'Sticky-привязка к менеджеру',
                            };
                            if (! empty($stickyLinked)) {
                                $stickyTitle .= ' · ' . count($stickyLinked) . ' связ. заяв.';
                            }
                            $attachCount = $req->emailMessage?->attachments_count ?? 0;

                            // Phase 1.11 + minimize 2026-05-21:
                            // attention badge + tint. ClientReplied — info (amber),
                            // не алярм: «есть новости», менеджер ещё не открыл.
                            // Snimaется в Detail::mount → onManagerOpened.
                            // SlaBreach / PostponedResume — red, реальная просрочка.
                            $attnReason = $req->attention_reason; // AttentionReason|null
                            $attnAt = $req->attention_required_at;
                            $isClientReplied = $attnReason === \App\Enums\AttentionReason::ClientReplied;
                            $isFreshAssignment = $attnReason === \App\Enums\AttentionReason::FreshAssignment;
                            $isManualFlag = $attnReason === \App\Enums\AttentionReason::Manual;
                            $isSupplierReplied = $attnReason === \App\Enums\AttentionReason::SupplierReplied;
                            $isPricesActualized = $attnReason === \App\Enums\AttentionReason::PricesActualized;
                            $isAllSuppliersRefused = $attnReason === \App\Enums\AttentionReason::AllSuppliersRefused;
                            $isPartialPriceReady = $attnReason === \App\Enums\AttentionReason::PartialQuotePriceReady;
                            // «Клиент молчит» — просрочка не по вине менеджера (мяч
                            // у клиента после КП / уточнения / счёта). Янтарная
                            // пометка ТОЛЬКО когда дедлайн истёк (level=1); до этого
                            // (level=0, «через N») строка нейтральна, как раньше.
                            $isClientSilence = $attnReason === \App\Enums\AttentionReason::AwaitingClient
                                && $req->attention_level === 1;
                            // info-флаги — это «есть новости» / «новая» / «🚩 пометка»
                            // / «клиент молчит», НЕ просрочка по нашей вине. Красным
                            // фоном не подсвечиваем, «просрочено N» текстом не пишем.
                            $isInfoFlag = $isClientReplied || $isFreshAssignment || $isManualFlag || $isSupplierReplied || $isPricesActualized || $isAllSuppliersRefused || $isPartialPriceReady || $isClientSilence;
                            $isOverdueAlarm = $req->attention_level === 1 && ! $isInfoFlag;
                            $attnText = null;
                            if ($isClientReplied) {
                                $attnText = 'есть ответ';
                            } elseif ($isFreshAssignment) {
                                $attnText = 'новая';
                            } elseif ($isSupplierReplied) {
                                $attnText = 'ответ поставщика';
                            } elseif ($isPricesActualized) {
                                $attnText = '💰 цены готовы';
                            } elseif ($isPartialPriceReady) {
                                $attnText = 'можно дослать КП';
                            } elseif ($isAllSuppliersRefused) {
                                $attnText = '🚫 отказ поставщиков';
                            } elseif ($isManualFlag) {
                                $attnText = '🚩 пометка';
                            } elseif ($attnAt) {
                                $diffSecs = (int) now()->diffInSeconds($attnAt, false);
                                $absSecs = abs($diffSecs);
                                $unit = $absSecs < 3600 ? (int) max(1, floor($absSecs / 60)) . 'м'
                                    : ($absSecs < 86400 ? (int) max(1, floor($absSecs / 3600)) . 'ч'
                                    : (int) max(1, floor($absSecs / 86400)) . 'д');
                                // «Клиент молчит» — вместо «просрочено» пишем «молчит N»
                                // (акцент на бездействии клиента, не менеджера).
                                $attnText = $diffSecs < 0
                                    ? ($isClientSilence ? '🤫 молчит ' . $unit : 'просрочено ' . $unit)
                                    : 'через ' . $unit;
                            }

                            $managerName = $req->assignedUser?->name;
                            $managerInitials = $managerName
                                ? collect(preg_split('/\s+/u', trim($managerName)))
                                    ->filter()
                                    ->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))
                                    ->take(2)
                                    ->implode('')
                                : '?';
                            $clientLine1 = $req->client_name ?: $req->client_email;
                            $clientLine2 = $req->client_name ? $req->client_email : null;

                            // Источник заявки — общий или личный ящик, в который
                            // пришло seed-письмо. Видно через Request → emailMessage
                            // → mailbox (type Shared/Personal). Foundation §1:
                            // общий поток (info@/mail@/sales@) vs прямые письма
                            // на личный ящик менеджера. Для секретаря и РОПа —
                            // быстрый сигнал, по какому каналу пришло.
                            $sourceMailbox = $req->emailMessage?->mailbox;
                            $sourceLabel = null;
                            $sourceTooltip = null;
                            if ($sourceMailbox) {
                                if ($sourceMailbox->type === \App\Enums\MailboxType::Shared) {
                                    $local = strstr((string) $sourceMailbox->email, '@', true);
                                    $sourceLabel = ($local !== false && $local !== '')
                                        ? $local . '@'
                                        : (string) $sourceMailbox->email;
                                    $sourceTooltip = 'Общий ящик: ' . $sourceMailbox->email;
                                } else {
                                    $sourceLabel = 'личный';
                                    $sourceTooltip = 'Личный ящик: ' . $sourceMailbox->email;
                                    if ($sourceMailbox->owner?->name) {
                                        $sourceTooltip .= ' · ' . $sourceMailbox->owner->name;
                                    }
                                }
                            }
                        @endphp

                        @php
                            // 2026-05-21 redesign: считаем сложность здесь же,
                            // чтобы вынести иконку в код-ячейку (рядом с
                            // internal_code + датой). Раньше сложность жила
                            // в отдельной колонке chip'ом с label+score —
                            // теперь это компактная цветная точка с tooltip.
                            $cLevel = $req->complexity_level;
                            $cScore = (int) ($req->complexity_score ?? 0);
                            $cTooltip = null;
                            $cDotColor = null;
                            if ($cLevel) {
                                $pathCounts = [];
                                foreach ($req->items as $it) {
                                    if (! $it->is_active) continue;
                                    $p = $it->match_path?->value ?? 'manual';
                                    $pathCounts[$p] = ($pathCounts[$p] ?? 0) + 1;
                                }
                                $totalActive = array_sum($pathCounts);
                                $tooltipParts = [
                                    $cLevel->shortLabel() . ' · score ' . $cScore,
                                    'Позиций: ' . $totalActive,
                                ];
                                foreach (\App\Enums\MatchPath::cases() as $mp) {
                                    $n = $pathCounts[$mp->value] ?? 0;
                                    if ($n > 0) {
                                        $tooltipParts[] = $mp->label() . ': ' . $n;
                                    }
                                }
                                $cTooltip = implode("\n", $tooltipParts);
                                $cDotColor = match ($cLevel->value) {
                                    'easy' => 'var(--fg-4)',
                                    'normal' => 'var(--sky-600)',
                                    'hard' => 'var(--amber-600)',
                                    'very_hard' => 'var(--red-600)',
                                };
                            }
                            // Дата + время получения заявки. Время добавлено по запросу
                            // 2026-05-28 (РОПу/директору важно понимать, в какой момент дня
                            // пришло письмо — утренний поток vs вечерний).
                            $createdShort = $req->created_at?->format('d.m.y H:i');
                        @endphp

                        <a href="{{ $href }}" wire:key="req-{{ $req->id }}"
                           class="grid items-center px-5 min-h-[44px] gap-x-3 border-b border-[var(--border-subtle)] text-[12.5px] hover:bg-[var(--bg-hover)] transition-colors
                                  {{ $isOverdueAlarm ? 'bg-[var(--red-50)] hover:bg-[var(--red-100)] border-l-2 border-l-[var(--red-500)] pl-[18px]' : ($isInfoFlag ? 'bg-[var(--amber-50)] hover:bg-[var(--amber-100)] border-l-2 border-l-[var(--amber-500)] pl-[18px]' : '') }}"
                           style="grid-template-columns: 24px 130px 170px minmax(280px,1fr) 200px 150px 80px 32px;">

                            {{-- checkbox (Phase 2) --}}
                            <span class="w-3.5 h-3.5 border border-[var(--border-strong)] rounded-[3px] bg-[var(--bg-surface)] opacity-50"
                                  title="{{ $disabledTitle }}"></span>

                            {{-- code + complexity dot + дата (2026-05-21) --}}
                            <span class="min-w-0 overflow-hidden">
                                <div class="flex items-center gap-1.5">
                                    @if($cLevel)
                                        <span class="inline-block w-2 h-2 rounded-full flex-shrink-0"
                                              style="background: {{ $cDotColor }};"
                                              title="{{ $cTooltip }}"></span>
                                    @else
                                        <span class="inline-block w-2 h-2 rounded-full flex-shrink-0 border border-dashed border-[var(--border-strong)]"
                                              title="Сложность не рассчитана"></span>
                                    @endif
                                    <span class="font-mono text-[12px] text-[var(--accent)] truncate">{{ $req->internal_code }}</span>
                                </div>
                                @if($createdShort)
                                    <div class="text-[10.5px] text-[var(--fg-4)] font-mono mt-0.5 pl-[14px]">{{ $createdShort }}</div>
                                @endif
                                @if($req->onec_number)
                                    <div class="text-[10px] text-emerald-700 font-mono mt-0.5 pl-[14px] whitespace-nowrap truncate"
                                         title="Номер заявки/КП в 1С">1С: {{ $req->onec_number }}</div>
                                @else
                                    <div class="text-[10px] text-amber-700 font-mono mt-0.5 pl-[14px] whitespace-nowrap"
                                         title="У заявки не указан номер заявки/КП из 1С — заполните в шапке заявки">⚠ нет № 1С</div>
                                @endif
                            </span>

                            {{-- client (перемещён до title — 2026-05-21) + источник --}}
                            <span class="min-w-0 overflow-hidden">
                                <div class="font-medium text-[var(--fg-1)] truncate">{{ $clientLine1 ?: '—' }}</div>
                                @if($clientLine2)
                                    <div class="text-[11.5px] text-[var(--fg-3)] mt-0.5 truncate">{{ $clientLine2 }}</div>
                                @endif
                                @if($sourceLabel)
                                    <div class="text-[10.5px] text-[var(--fg-4)] mt-0.5 truncate font-mono"
                                         title="{{ $sourceTooltip }}">
                                        ← {{ $sourceLabel }}
                                    </div>
                                @endif
                            </span>

                            {{-- title (t1 + badges, t2) — основная колонка, 1fr --}}
                            <span class="pr-2 overflow-hidden min-w-0">
                                <div class="font-medium text-[var(--fg-1)] truncate flex items-center gap-1.5">
                                    <span class="truncate">{{ $titleT1 }}</span>
                                    @if($isSticky)
                                        <span class="inline-flex items-center gap-0.5 font-semibold text-[10px] uppercase tracking-wider px-1.5 py-0.5 rounded-[3px] bg-[var(--violet-50)] text-[var(--violet-700)] flex-shrink-0"
                                              title="{{ $stickyTitle }}">{{ $stickyIcon }} sticky</span>
                                    @endif
                                    @if($attachCount > 0)
                                        <span class="inline-flex items-center gap-0.5 font-semibold text-[10px] px-1.5 py-0.5 rounded-[3px] bg-[var(--neutral-100)] text-[var(--fg-2)] flex-shrink-0">📎 {{ $attachCount }}</span>
                                    @endif
                                    {{-- Для price-refresh (цены актуализированы / отказ поставщиков)
                                         бейдж не дублируем — есть отдельный pill ниже. --}}
                                    @if($attnReason && ($attnAt || $isClientReplied) && ! $isPricesActualized && ! $isAllSuppliersRefused)
                                        <span class="inline-flex items-center gap-0.5 font-semibold text-[10px] px-1.5 py-0.5 rounded-[3px] flex-shrink-0
                                                     {{ $isOverdueAlarm
                                                         ? 'bg-[var(--red-100)] text-[var(--red-700)]'
                                                         : ($isClientReplied
                                                             ? 'bg-[var(--amber-100)] text-[var(--amber-800)]'
                                                             : 'bg-[var(--amber-50)] text-[var(--amber-700)]') }}"
                                              title="{{ $attnReason->label() }}{{ $attnAt ? ' · ' . $attnAt->format('d.m.Y H:i') : '' }}">
                                            {{ $attnReason->icon() }} {{ $attnText }}
                                        </span>
                                    @endif
                                </div>
                                @if($titleT2 !== '')
                                    <div class="text-[11.5px] text-[var(--fg-3)] mt-0.5 truncate">{{ $titleT2 }}</div>
                                @endif
                            </span>

                            {{-- статус + событие (объединено 2026-05-21):
                                 статус (chip) сверху, тип события (с иконкой) снизу.
                                 Если событие отсутствует — рендерим только статус. --}}
                            @php
                                $actType = $req->last_activity_type;
                                $actAt = $req->last_activity_at;
                                $actAccent = $actType && $actType->requiresAttention();
                            @endphp
                            @php
                                // displayedStatusBadge — composite: milestone (peak) ИЛИ
                                // activity-overlay «ход за нами» (📨 Клиент ответил).
                                // См. Request::getDisplayedStatusBadgeAttribute.
                                $badge = $req->displayedStatusBadge;
                                $badgeDiverged = $badge['label'] !== $req->status->label();
                            @endphp
                            <span class="min-w-0 overflow-hidden">
                                <div class="flex items-center">
                                    <span class="chip {{ $badge['chipClass'] }}"
                                          @if($badgeDiverged)
                                              title="Operational: {{ $req->status->label() }}"
                                          @endif>
                                        <span class="dot"></span>{{ $badge['icon'] ? $badge['icon'].' ' : '' }}{{ $badge['label'] }}
                                    </span>
                                </div>
                                {{-- Для закрытых заявок (успех/потеря) — дата и время
                                     закрытия (как в карточке). --}}
                                @if($req->status->isTerminal() && $req->closed_at)
                                    <div class="text-[11px] mt-0.5 text-[var(--fg-3)] tnum" title="Дата закрытия">
                                        {{ $req->closed_at->format('d.m.Y H:i') }}
                                    </div>
                                @endif
                                {{-- Успех по оплате: отметка + дата оплаты (по оплаченному
                                     счёту). Показываем только для closed_won с оплатой. --}}
                                @if($req->status === RequestStatus::ClosedWon)
                                    @php
                                        $paidInv = $req->invoices->first();
                                        $paidAt = $paidInv?->paid_at ?? $paidInv?->partially_paid_at;
                                    @endphp
                                    @if($paidAt)
                                        <div class="text-[11px] mt-0.5 text-emerald-700 font-medium tnum"
                                             title="Оплата по счёту{{ $paidInv->status->value === 'partially_paid' ? ' · частичная' : '' }}">
                                            💰 Оплачено {{ $paidAt->format('d.m.Y') }}{{ $paidInv->status->value === 'partially_paid' ? ' (частично)' : '' }}
                                        </div>
                                    @endif
                                @endif
                                {{-- Не рендерим activity-строку если она дублирует
                                     статус-чип (например status=Invoiced +
                                     activity=InvoiceSent → оба «Счёт отправлен»).
                                     См. RequestActivityType::isRedundantWithStatus. --}}
                                @php
                                    // price-refresh события не показываем строкой — их несёт pill ниже.
                                    $actIsPriceRefresh = in_array($actType, [
                                        \App\Enums\RequestActivityType::PricesActualized,
                                        \App\Enums\RequestActivityType::AllSuppliersRefused,
                                    ], true);
                                @endphp
                                @if($actType && !$actType->isRedundantWithStatus($req->status) && ! $actIsPriceRefresh)
                                    <div class="text-[11px] mt-0.5 truncate {{ $actAccent ? 'text-[var(--amber-800)]' : 'text-[var(--fg-3)]' }}"
                                         title="{{ $actType->label() }}{{ $actAt ? ' · ' . $actAt->format('d.m.Y H:i') : '' }}">
                                        <span>{{ $actType->icon() }}</span>
                                        <span>{{ $actType->label() }}</span>
                                    </div>
                                @endif
                                {{-- Статус обновления цен (Фаза 3.5) — отдельный pill. --}}
                                @if($req->price_refresh_state)
                                    <div class="mt-0.5">
                                        <span class="chip {{ $req->price_refresh_state->chipClass() }} text-[10.5px]"
                                              title="Обновление цен: {{ $req->price_refresh_state->label() }}">
                                            {{ $req->price_refresh_state->icon() }} {{ $req->price_refresh_state->label() }}
                                        </span>
                                    </div>
                                @endif
                            </span>

                            {{-- manager + (optional) acting badge --}}
                            @php
                                $authId = auth()->id();
                                $activeDelegation = $req->relationLoaded('activeDelegations')
                                    ? $req->activeDelegations->first()
                                    : null;
                                $iAmActing = $activeDelegation && $activeDelegation->acting_user_id === $authId;
                            @endphp
                            <span class="inline-flex items-center gap-1.5 min-w-0">
                                @if($managerName)
                                    @php $mAvatar = $req->assignedUser?->avatarUrl('neutral'); @endphp
                                    @if($mAvatar)
                                        <img src="{{ $mAvatar }}" alt="" class="w-[22px] h-[22px] rounded-full flex-shrink-0" style="object-fit:cover;">
                                    @else
                                        <span class="w-[22px] h-[22px] rounded-full bg-[var(--neutral-200)] text-[var(--fg-2)] font-semibold text-[10px] leading-[22px] text-center flex-shrink-0">{{ $managerInitials }}</span>
                                    @endif
                                    <span class="text-[var(--fg-2)] truncate">{{ $managerName }}</span>
                                @else
                                    <span class="w-[22px] h-[22px] rounded-full bg-[var(--bg-app)] border border-dashed border-[var(--border-strong)] text-[var(--fg-3)] font-semibold text-[10px] leading-[20px] text-center flex-shrink-0">?</span>
                                    <span class="text-[var(--fg-3)] truncate">не назначено</span>
                                @endif
                                @if($iAmActing)
                                    <span class="inline-flex items-center px-1.5 rounded-sm bg-amber-50 text-amber-700 font-semibold text-[10.5px] flex-shrink-0"
                                          title="Заявка открыта вам на время отсутствия {{ $activeDelegation->originalUser?->name ?? $managerName }}">
                                        ↺ открыто мне
                                    </span>
                                @elseif($activeDelegation && $activeDelegation->actingUser?->name)
                                    {{-- РОП / владелец видят, КОМУ делегирована заявка. --}}
                                    <span class="inline-flex items-center gap-0.5 px-1.5 rounded-sm bg-sky-50 text-sky-700 font-medium text-[10.5px] flex-shrink-0 min-w-0"
                                          title="Делегирована (временно открыта) менеджеру {{ $activeDelegation->actingUser->name }} на время отсутствия {{ $managerName }}">
                                        <span class="flex-shrink-0">↺</span>
                                        <span class="truncate max-w-[110px]">{{ $activeDelegation->actingUser->name }}</span>
                                    </span>
                                @endif
                            </span>

                            {{-- возраст --}}
                            <span class="text-right font-mono text-[12px] {{ $ageColor }}">{{ $age ?: '—' }}</span>

                            {{-- ⋯ menu (Phase 2) --}}
                            <span class="text-center text-[var(--fg-4)] font-bold tracking-widest cursor-not-allowed"
                                  title="{{ $disabledTitle }}">···</span>
                        </a>
                    @endforeach

                    {{-- Sentinel infinite-scroll: при попадании в зону видимости
                         (с упреждением 300px) догружаем следующую порцию через
                         x-intersect → $wire.loadMore(). Пока идёт догрузка —
                         спиннер; когда всё загружено — sentinel не рендерится. --}}
                    @if($hasMore)
                        <div wire:key="pool-load-more"
                             x-data="{
                                 keepScrollLoadMore() {
                                     // Найти реальный скролл-контейнер (внутренний overflow
                                     // или окно) и ВОССТАНОВИТЬ scrollTop после догрузки.
                                     // Иначе при долистывании в самый низ браузерный
                                     // momentum/anchor выкидывает в конец нового списка,
                                     // и новые строки оказываются выше экрана.
                                     let s = this.$el.parentElement;
                                     while (s && !((['auto','scroll'].includes(getComputedStyle(s).overflowY)) && s.scrollHeight > s.clientHeight)) s = s.parentElement;
                                     s = s || document.scrollingElement || document.documentElement;
                                     const y = s.scrollTop;
                                     this.$wire.loadMore().then(() => requestAnimationFrame(() => { s.scrollTop = y; }));
                                 }
                             }"
                             x-intersect.margin.300px="keepScrollLoadMore()"
                             class="h-[44px] flex items-center justify-center text-[11.5px] text-[var(--fg-3)]">
                            <span wire:loading.remove wire:target="loadMore">Прокрутите вниз — загрузится ещё</span>
                            <span wire:loading wire:target="loadMore" class="flex items-center gap-2">
                                <span class="inline-block w-3.5 h-3.5 border-2 border-[var(--fg-4)] border-t-transparent rounded-full animate-spin"></span>
                                Загрузка…
                            </span>
                        </div>
                    @endif
            @endif
        </div>

        {{-- FOOTER --}}
        @if($total > 0)
            <div class="h-[36px] flex items-center gap-3.5 px-5 border-t border-[var(--border)] bg-[var(--bg-surface-2)] font-medium text-[11.5px] text-[var(--fg-3)] tnum">
                <span>Показано {{ $rows->count() }} из {{ $total }}</span>
                <span class="text-[var(--border-strong)]">·</span>
                <span class="text-[var(--fg-4)]" title="{{ $disabledTitle }}">выделено —</span>
                <span class="flex-1"></span>
            </div>
        @endif
    </section>
</div>
