@php
    use Illuminate\Support\Str;

    $users = $this->users;
    // Набор вкладок и счётчики собираются в компоненте из RoleEnum
    // (Index::filterChips) — здесь список НЕ дублируем, иначе новая роль
    // снова не появится во вкладках.
    $filterChips = $this->filterChips;
@endphp

<div>
    {{-- Toolbar: filter chips + search + create button --}}
    <div class="flex items-center gap-2 flex-wrap mb-3">
        @foreach($filterChips as $chip)
            @php $active = $filter === $chip['key']; @endphp
            <button type="button"
                    wire:click="$set('filter', '{{ $chip['key'] }}')"
                    class="inline-flex items-center gap-1.5 px-2.5 h-[26px] rounded-md text-[12px] font-medium border transition-colors
                           {{ $active
                               ? 'bg-[var(--accent)] text-[var(--fg-on-accent)] border-[var(--accent)]'
                               : 'bg-[var(--bg-surface)] text-[var(--fg-2)] border-[var(--border)] hover:bg-[var(--bg-hover)]' }}">
                {{ $chip['label'] }}
                @if($chip['count'] !== null)
                    <span class="text-[10.5px] font-semibold {{ $active ? 'opacity-80' : 'text-[var(--fg-3)]' }}">{{ $chip['count'] }}</span>
                @endif
            </button>
        @endforeach

        <span class="flex-1"></span>

        <input type="search" wire:model.live.debounce.300ms="search"
               placeholder="Поиск по имени или email"
               class="h-[30px] px-2.5 border border-[var(--border)] rounded-md bg-[var(--bg-app)] text-[13px] outline-none focus:border-[var(--sky-500)] w-[260px]">

        <a href="{{ route('managers.create') }}" class="btn btn-primary btn-sm">+ Новый пользователь</a>
    </div>

    {{-- Table --}}
    <div class="ds-card">
        <table class="w-full text-[13px]">
            <thead>
                <tr class="text-[10.5px] uppercase tracking-wider text-fg-3 font-semibold border-b border-border-subtle">
                    <th class="px-4 py-2 text-left">Имя · email</th>
                    <th class="px-4 py-2 text-left">Роль</th>
                    <th class="px-4 py-2 text-left">Личный ящик</th>
                    <th class="px-4 py-2 text-left">Статус</th>
                    <th class="px-4 py-2 text-right">Действия</th>
                </tr>
            </thead>
            <tbody>
                @forelse($users as $u)
                    @php
                        $roleNames = $u->roles->pluck('name')->all();
                        // Подпись роли — из RoleEnum::label(), без ручного match:
                        // он молча давал «—» для ролей, добавленных позже (кейс
                        // «Снабжение»).
                        $roleLabel = collect($roleNames)
                            ->map(fn ($n) => \App\Enums\Role::tryFrom($n)?->label())
                            ->filter()
                            ->implode(', ') ?: '—';
                        $personal = $u->ownedMailboxes->first();
                        // Личный ящик подключается только для ролей-исполнителей
                        // (manager / head_of_sales). У director / secretary /
                        // admin отсутствие ящика — это норма (Mailbox::scopeSyncable
                        // их исключает, sync не работает), показываем отдельной
                        // меткой чтобы не путать с «забыли подключить».
                        $canHaveMailbox = $u->hasAnyRole(\App\Enums\Role::mailboxSyncRoles());
                        $personalChip = match (true) {
                            ! $canHaveMailbox && ! $personal => ['не для этой роли', 'text-fg-4'],
                            ! $canHaveMailbox && $personal => ['не должен синкаться', 'text-amber-700'],
                            ! $personal => ['—', 'text-fg-3'],
                            ! $personal->is_active => ['отвязан', 'text-amber-700'],
                            $personal->last_error_at && (! $personal->last_synced_at || $personal->last_error_at > $personal->last_synced_at) => ['ошибка sync', 'text-red-700'],
                            // Ящик на тот же адрес, что и логин, — просто «подключён»: адрес уже виден под именем
                            // (двойной адрес раздувал таблицу шире карточки).
                            mb_strtolower($personal->email) === mb_strtolower($u->email) => ['подключён', 'text-emerald-700'],
                            default => [$personal->email, 'text-emerald-700'],
                        };
                        $isArchived = $u->archived_at !== null;
                        $initials = collect(preg_split('/\s+/u', trim($u->name)))
                            ->filter()
                            ->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))
                            ->take(2)
                            ->implode('');
                    @endphp
                    <tr wire:key="user-{{ $u->id }}" class="border-b border-border-subtle last:border-b-0 hover:bg-hover">
                        <td class="px-4 py-2">
                            <div style="display: flex; align-items: flex-start; gap: 10px;">
                                <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-neutral-200 text-fg-2 text-[10px] font-semibold" style="flex-shrink: 0; margin-top: 1px;">{{ $initials ?: '?' }}</span>
                                <div style="min-width: 0;">
                                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px;">
                                        <span class="text-fg-1 font-medium" style="white-space: nowrap;">{{ $u->name }}</span>
                                        {{-- Потолок сложности из карточки: РОПу видно, кто сейчас
                                             получает только простой поток (ManagerComplexityGate). --}}
                                        @if($u->only_internal_sku_requests)
                                            <span class="chip chip-info" title="В свободном распределении получает только заявки, где все позиции — M-артикулы">только M-артикулы</span>
                                        @elseif($u->max_complexity_level)
                                            <span class="chip chip-info" title="В свободном распределении получает заявки не сложнее указанного уровня">не сложнее: {{ mb_strtolower($u->max_complexity_level->label()) }}</span>
                                        @endif
                                        {{-- Личный график (WorkingHoursService): общий поток — только в эти часы. --}}
                                        @if($u->work_start && $u->work_end)
                                            <span class="chip chip-neutral" title="Личные рабочие часы: общий поток с info приходит только в это время">{{ $u->work_start }}–{{ $u->work_end }}</span>
                                        @endif
                                    </div>
                                    <div class="mono text-fg-3 text-[11.5px]" style="margin-top: 1px;">{{ $u->email }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-2">{{ $roleLabel }}</td>
                        <td class="px-4 py-2 mono text-[12px] {{ $personalChip[1] }}">{{ $personalChip[0] }}</td>
                        <td class="px-4 py-2">
                            @if($isArchived)
                                <span class="chip chip-paused"><span class="dot"></span>в архиве</span>
                            @elseif($u->intake_paused)
                                <span class="chip chip-info" title="Заявки не приходят, пока не нажать «Начать приём заявок»">
                                    <span class="dot"></span>ещё не приступил
                                </span>
                            @elseif($u->isUnavailable())
                                <span class="chip chip-warn" title="{{ $u->unavailable_reason }}">
                                    <span class="dot"></span>недоступен до {{ $u->unavailable_until->format('d.m.Y') }}
                                </span>
                            @elseif($u->isUnavailabilityPlanned())
                                <span class="chip chip-info" title="{{ $u->unavailable_reason }}">
                                    <span class="dot"></span>план: {{ $u->unavailable_from->format('d.m') }} – {{ $u->unavailable_until->format('d.m.Y') }}
                                </span>
                            @else
                                <span class="chip chip-ok"><span class="dot"></span>активен</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right" style="white-space: nowrap;">
                            <div class="inline-flex items-center gap-1.5">
                                <a href="{{ route('managers.edit', $u) }}" class="btn btn-sm">Изменить</a>
                                @if($isArchived)
                                    <button type="button" wire:click="restore({{ $u->id }})"
                                            wire:confirm="Восстановить «{{ $u->name }}»?"
                                            class="btn btn-sm">Восстановить</button>
                                @else
                                    @if($u->hasAnyRole(\App\Enums\Role::requestHandlerRoles()))
                                        @if($u->intake_paused)
                                            <button type="button" wire:click="markAvailable({{ $u->id }})"
                                                    wire:confirm="«{{ $u->name }}» начнёт получать заявки прямо сейчас. Включить приём?"
                                                    class="btn btn-sm btn-primary">Начать приём заявок</button>
                                        @elseif($u->isUnavailable() || $u->isUnavailabilityPlanned())
                                            <button type="button" wire:click="markAvailable({{ $u->id }})"
                                                    wire:confirm="Снять «недоступен» / отменить план с «{{ $u->name }}» прямо сейчас? Менеджер снова попадёт в round-robin, активные delegation'ы закроются."
                                                    class="btn btn-sm">{{ $u->isUnavailable() ? 'Доступен' : 'Отменить план' }}</button>
                                        @else
                                            <button type="button"
                                                    wire:click="$dispatch('open-unavailability', { userId: {{ $u->id }} })"
                                                    class="btn btn-sm" title="Отпуск / командировка / больничный">⏸ Недоступен…</button>
                                        @endif
                                    @endif
                                    {{-- Уход насовсем: заявки переходят другим, делегирования закрываются, учётка в архив. --}}
                                    <button type="button"
                                            wire:click="$dispatch('open-offboard', { userId: {{ $u->id }} })"
                                            class="btn btn-sm btn-danger"
                                            title="Сотрудник ушёл: передать его заявки другим и отключить учётку">Отключить…</button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-fg-3 text-sm">
                            @if($search !== '')
                                Никого не нашли по запросу «{{ $search }}».
                            @else
                                В этом списке никого нет.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($users->hasPages())
        <div class="mt-3">{{ $users->links() }}</div>
    @endif

    {{-- Foundation Фаза 2: модалка «недоступен» — single-instance per page. --}}
    <livewire:admin.managers.unavailability-dialog wire:key="unavail-dialog" />
    <livewire:admin.managers.offboard-dialog wire:key="offboard-dialog" />
</div>
