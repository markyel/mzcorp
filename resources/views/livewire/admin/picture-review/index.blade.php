<div style="display: flex; flex-direction: column; gap: 14px;">
    @php
        use App\Models\PictureReviewCase as ReviewCase;

        $case = $this->current;
        $sourceTone = [ReviewCase::FEEDBACK => 'chip-warn', ReviewCase::DIFFER => 'chip-warn', ReviewCase::UNCLEAR => 'chip-info', ReviewCase::OTHER => 'chip-info', ReviewCase::LOSS => 'chip-warn', ReviewCase::RANDOM => 'chip-neutral'];
        $verdictTone = [ReviewCase::RIGHT => 'chip-ok', ReviewCase::WRONG => 'chip-warn', ReviewCase::UNSEEN => 'chip-neutral'];
        $tabBtn = fn (bool $on) => 'padding: 5px 14px; border: 0; cursor: pointer; font-size: 12.5px; '.($on ? 'background: var(--fg-1); color: var(--bg-surface);' : 'background: var(--bg-surface); color: var(--fg-2);');
    @endphp

    <div class="ds-card">
        <div class="ds-card-header" style="flex-wrap: wrap; gap: 8px;">
            <h3>Разбор шагов</h3>
            <span style="font-size: 12px; color: var(--fg-3);">как новая система читала переписку и какой шаг выбирала — на шаги менеджеров пока не влияет</span>
            <span class="flex-1"></span>
            <div style="display: inline-flex; border: 1px solid var(--border-strong); border-radius: 6px; overflow: hidden;">
                <button type="button" wire:click="setTab('queue')" style="{{ $tabBtn($tab === 'queue') }}">На сегодня · {{ $this->queue->count() }}</button>
                <button type="button" wire:click="setTab('done')" style="{{ $tabBtn($tab === 'done') }} border-left: 1px solid var(--border-strong);">Разобрано</button>
                <button type="button" wire:click="setTab('stats')" style="{{ $tabBtn($tab === 'stats') }} border-left: 1px solid var(--border-strong);">Итоги</button>
            </div>
            <a href="{{ route('analytics.index') }}" wire:navigate class="text-sky-700 hover:underline" style="font-size: 12px; font-weight: 500;">← Аналитика</a>
        </div>
    </div>

    @if($tab === 'stats')
        @php $cmp = $this->comparison; $share = fn (int $n, int $all) => $all ? round(100 * $n / $all).'%' : '—'; @endphp
        @if($cmp['total'])
            <div class="ds-card">
                <div class="ds-card-header"><h3>Новая и нынешняя система на одних точках</h3></div>
                <div class="ds-card-body" style="display: flex; flex-wrap: wrap; gap: 8px 32px; font-size: 13px; color: var(--fg-2);">
                    <span>Шаг новой верен: <b class="mono" style="color: var(--fg-1);">{{ $share($cmp['reading'], $cmp['total']) }}</b></span>
                    <span>Письма поняты без ошибок: <b class="mono" style="color: var(--fg-1);">{{ $share($cmp['understood'], $cmp['total']) }}</b></span>
                    <span>Шаг нынешней на тот же момент верен: <b class="mono" style="color: var(--fg-1);">{{ $share($cmp['live'], $cmp['live_total']) }}</b></span>
                    <span style="color: var(--fg-3);">случайных заявок — {{ $cmp['cases'] }}, точек — {{ $cmp['total'] }}</span>
                </div>
            </div>
        @endif
        <div style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start;">
            <div class="ds-card" style="flex: 1 1 380px; min-width: 0;">
                <div class="ds-card-header"><h3>Доля верных шагов по неделям</h3></div>
                <div class="ds-card-body">
                    <p style="font-size: 12.5px; color: var(--fg-3); margin: 0 0 8px;">Шаги новой системы во всех точках лент случайной выборки: остальные заявки отобраны как подозрительные. Пока за неделю меньше 30 точек, доля скачет — смотрите на несколько недель.</p>
                    <table style="width: 100%; font-size: 13px;">
                        <thead><tr style="color: var(--fg-3); text-align: left;"><th style="padding: 4px 0; font-weight: 500;">Неделя с</th><th style="text-align: right; font-weight: 500;">Верно</th><th style="text-align: right; font-weight: 500;">Точек</th><th style="text-align: right; font-weight: 500;">Не понять</th></tr></thead>
                        <tbody>
                            @forelse($this->weeks as $w)
                                <tr style="border-top: 1px solid var(--border-subtle);">
                                    <td style="padding: 5px 0;">{{ $w['from']->format('d.m.Y') }}</td>
                                    <td class="mono" style="text-align: right; font-weight: 600;">{{ $w['total'] ? round(100 * $w['right'] / $w['total']).'%' : '—' }}</td>
                                    <td class="mono" style="text-align: right;">{{ $w['total'] }}</td>
                                    <td class="mono" style="text-align: right; color: var(--fg-3);">{{ $w['unseen'] ?: '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" style="padding: 10px 0; color: var(--fg-3);">Разобранных случайных заявок ещё нет.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="ds-card" style="flex: 1 1 480px; min-width: 0;">
                <div class="ds-card-header"><h3>Частые ошибки за 30 дней</h3></div>
                <div class="ds-card-body">
                    <table style="width: 100%; font-size: 13px;">
                        <thead><tr style="color: var(--fg-3); text-align: left;"><th style="padding: 4px 0; font-weight: 500;">Новая система выбрала</th><th style="font-weight: 500;">Верно</th><th style="font-weight: 500;">Что не так</th><th style="text-align: right; font-weight: 500;">Раз</th></tr></thead>
                        <tbody>
                            @forelse($this->mistakes as $m)
                                <tr style="border-top: 1px solid var(--border-subtle);"><td style="padding: 5px 8px 5px 0;">{{ $m['was'] }}</td><td style="padding-right: 8px;">{{ $m['correct'] }}</td><td>{{ $m['what'] }}</td><td class="mono" style="text-align: right;">{{ $m['count'] }}</td></tr>
                            @empty
                                <tr><td colspan="4" style="padding: 10px 0; color: var(--fg-3);">Ошибок пока не отмечено.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @else
        @php $list = $tab === 'done' ? $this->reviewed : $this->queue; @endphp
        <div style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start;">
            {{-- Список случаев --}}
            <div class="ds-card" style="flex: 1 1 270px; max-width: 340px; min-width: 0;">
                @forelse($list as $c)
                    @php $on = $caseId === $c->id; @endphp
                    <button type="button" wire:click="pick({{ $c->id }})" wire:key="case-{{ $c->id }}"
                            style="display: block; width: 100%; text-align: left; padding: 10px 14px; border: 0; border-top: {{ $loop->first ? '0' : '1px solid var(--border-subtle)' }}; cursor: pointer; background: {{ $on ? 'var(--sky-50)' : 'transparent' }}; box-shadow: {{ $on ? 'inset 3px 0 0 var(--sky-500)' : 'none' }};">
                        <span style="display: flex; gap: 6px; align-items: center; justify-content: space-between;">
                            <span class="mono" style="font-size: 12.5px; color: var(--fg-1);">{{ $c->request?->internal_code }}</span>
                            <span class="chip {{ $tab === 'done' ? ($verdictTone[$c->verdict] ?? 'chip-neutral') : ($sourceTone[$c->source] ?? 'chip-neutral') }}">{{ $tab === 'done' ? (ReviewCase::VERDICTS[$c->verdict] ?? $c->verdict) : (ReviewCase::SOURCES[$c->source] ?? $c->source) }}</span>
                        </span>
                        <span style="display: block; font-size: 13px; color: var(--fg-1); margin-top: 3px;">{{ $c->reading_step['verb'] ?? $c->live_verb }}</span>
                        <span style="display: block; font-size: 12px; color: var(--fg-3);">{{ $c->request?->assignedUser?->name ?? 'не назначен' }}@if($tab === 'done') · {{ $c->reviewer?->name }}, {{ $c->reviewed_at?->format('d.m') }}@endif</span>
                    </button>
                @empty
                    <div style="padding: 24px 14px; font-size: 13px; color: var(--fg-3); text-align: center;">{{ $tab === 'done' ? 'Разобранных случаев ещё нет.' : 'Очередь разобрана. Новые случаи появятся утром.' }}</div>
                @endforelse
            </div>

            {{-- Случай: лента --}}
            @if($case && $this->timeline)
                @include('livewire.admin.picture-review.timeline', ['case' => $case, 'tl' => $this->timeline])
            @endif
        </div>
    @endif
</div>
