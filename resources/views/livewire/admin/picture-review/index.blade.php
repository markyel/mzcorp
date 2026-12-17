<div style="display: flex; flex-direction: column; gap: 14px;">
    @php
        use App\Enums\StepLayer;
        use App\Enums\StepVerb;
        use App\Models\PictureReviewCase as ReviewCase;
        use App\Services\Request\Picture\StepOutcomeService;

        $case = $this->current;
        $sourceTone = [ReviewCase::FEEDBACK => 'chip-warn', ReviewCase::OTHER => 'chip-info', ReviewCase::LOSS => 'chip-warn', ReviewCase::RANDOM => 'chip-neutral'];
        $verdictTone = [ReviewCase::RIGHT => 'chip-ok', ReviewCase::WRONG => 'chip-warn', ReviewCase::UNSEEN => 'chip-neutral'];
        $tabBtn = fn (bool $on) => 'padding: 5px 14px; border: 0; cursor: pointer; font-size: 12.5px; '.($on ? 'background: var(--fg-1); color: var(--bg-surface);' : 'background: var(--bg-surface); color: var(--fg-2);');
        $parties = ['client' => 'Клиент', 'other' => 'Другой адрес', 'we_client' => 'Мы → клиенту', 'we_supplier' => 'Мы → поставщику', 'supplier' => 'Поставщик', 'auto' => 'Автописьмо'];
        $partyColor = ['client' => 'var(--sky-700)', 'we_client' => 'var(--fg-1)', 'supplier' => '#8a5a00', 'we_supplier' => '#8a5a00'];
        $when = fn (?string $at) => $at ? \Illuminate\Support\Carbon::parse($at)->format('d.m H:i') : '';
    @endphp

    <div class="ds-card">
        <div class="ds-card-header" style="flex-wrap: wrap; gap: 8px;">
            <h3>Разбор шагов</h3>
            <span style="font-size: 12px; color: var(--fg-3);">верно ли система выбирает следующий шаг по заявке</span>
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
        @if($cmp['total'] || $cmp['checked'])
            <div class="ds-card">
                <div class="ds-card-header"><h3>Нынешняя и новая система на одних случаях</h3></div>
                <div class="ds-card-body" style="display: flex; flex-wrap: wrap; gap: 8px 32px; font-size: 13px; color: var(--fg-2);">
                    <span>Шаг нынешней системы верен: <b class="mono" style="color: var(--fg-1);">{{ $share($cmp['live'], $cmp['total']) }}</b></span>
                    <span>Шаг новой верен: <b class="mono" style="color: var(--fg-1);">{{ $share($cmp['reading'], $cmp['total']) }}</b></span>
                    <span>Ответы новой по письмам верны: <b class="mono" style="color: var(--fg-1);">{{ $share(max(0, $cmp['answers'] - $cmp['wrong']), $cmp['answers']) }}</b></span>
                    <span style="color: var(--fg-3);">случаев с шагом — {{ $cmp['total'] }}, с проверенным чтением — {{ $cmp['checked'] }}</span>
                </div>
            </div>
        @endif
        <div style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start;">
            <div class="ds-card" style="flex: 1 1 380px; min-width: 0;">
                <div class="ds-card-header"><h3>Доля верных шагов по неделям</h3></div>
                <div class="ds-card-body">
                    <p style="font-size: 12.5px; color: var(--fg-3); margin: 0 0 8px;">Только по случайной выборке: остальные случаи отобраны как подозрительные. Пока за неделю меньше 20 вердиктов, доля скачет — смотрите на несколько недель.</p>
                    <table style="width: 100%; font-size: 13px;">
                        <thead><tr style="color: var(--fg-3); text-align: left;"><th style="padding: 4px 0; font-weight: 500;">Неделя с</th><th style="text-align: right; font-weight: 500;">Верно</th><th style="text-align: right; font-weight: 500;">Вердиктов</th><th style="text-align: right; font-weight: 500;">Не понять</th></tr></thead>
                        <tbody>
                            @forelse($this->weeks as $w)
                                <tr style="border-top: 1px solid var(--border-subtle);">
                                    <td style="padding: 5px 0;">{{ $w['from']->format('d.m.Y') }}</td>
                                    <td class="mono" style="text-align: right; font-weight: 600;">{{ $w['total'] ? round(100 * $w['right'] / $w['total']).'%' : '—' }}</td>
                                    <td class="mono" style="text-align: right;">{{ $w['total'] }}</td>
                                    <td class="mono" style="text-align: right; color: var(--fg-3);">{{ $w['unseen'] ?: '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" style="padding: 10px 0; color: var(--fg-3);">Вердиктов по случайной выборке ещё нет.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="ds-card" style="flex: 1 1 480px; min-width: 0;">
                <div class="ds-card-header"><h3>Частые ошибки за 30 дней</h3></div>
                <div class="ds-card-body">
                    <table style="width: 100%; font-size: 13px;">
                        <thead><tr style="color: var(--fg-3); text-align: left;"><th style="padding: 4px 0; font-weight: 500;">Система советует</th><th style="font-weight: 500;">Верно</th><th style="font-weight: 500;">Где ошибка</th><th style="text-align: right; font-weight: 500;">Раз</th></tr></thead>
                        <tbody>
                            @forelse($this->mistakes as $m)
                                <tr style="border-top: 1px solid var(--border-subtle);"><td style="padding: 5px 8px 5px 0;">{{ $m['was'] }}</td><td style="padding-right: 8px;">{{ $m['correct'] }}</td><td>{{ $m['layer'] }}</td><td class="mono" style="text-align: right;">{{ $m['count'] }}</td></tr>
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
                        <span style="display: block; font-size: 13px; color: var(--fg-1); margin-top: 3px;">{{ $c->live_verb }}</span>
                        <span style="display: block; font-size: 12px; color: var(--fg-3);">{{ $c->request?->assignedUser?->name ?? 'не назначен' }}@if($tab === 'done') · {{ $c->reviewer?->name }}, {{ $c->reviewed_at?->format('d.m') }}@endif</span>
                    </button>
                @empty
                    <div style="padding: 24px 14px; font-size: 13px; color: var(--fg-3); text-align: center;">{{ $tab === 'done' ? 'Разобранных случаев ещё нет.' : 'Очередь разобрана. Новые случаи появятся утром.' }}</div>
                @endforelse
            </div>

            {{-- Случай --}}
            @if($case && $this->details)
                @php
                    $d = $this->details;
                    $rec = $case->recommended_at?->format('Y-m-d H:i');
                    $marked = false;
                    $active = collect($d['positions'])->where('active', true);
                @endphp
                <div style="flex: 3 1 560px; min-width: 0; display: flex; flex-direction: column; gap: 14px;" wire:key="detail-{{ $case->id }}">
                    <div class="ds-card" style="border-color: var(--accent);">
                        <div class="ds-card-header" style="flex-wrap: wrap; gap: 8px;">
                            <a href="{{ route('requests.show', $case->request_id) }}" target="_blank" class="mono text-sky-700 hover:underline" style="font-size: 13px;">{{ $case->request?->internal_code }}</a>
                            <span style="font-size: 12.5px; color: var(--fg-2);">{{ $case->request?->client_name }} · {{ $case->request?->status?->label() }} · {{ $case->request?->assignedUser?->name ?? 'не назначен' }}</span>
                        </div>
                        <div class="ds-card-body" style="display: flex; flex-direction: column; gap: 6px;">
                            <div style="font-size: 12px; color: var(--fg-3);">Система посоветовала {{ $case->recommended_at?->format('d.m в H:i') }}</div>
                            <div style="font-size: 16px; font-weight: 600; color: var(--fg-1);">{{ $case->live_verb }}</div>
                            @if($case->basis)<div style="font-size: 13px; color: var(--fg-2); white-space: pre-line; line-height: 1.5;">{{ $case->basis }}</div>@endif
                            @if($case->feedback)
                                <div style="font-size: 13px; padding: 8px 10px; border-radius: 8px; background: #fdf0d5; color: #6b4600;">{{ $case->feedback->user?->name }}: {{ $case->feedback->comment }}</div>
                            @endif
                            <div style="font-size: 13px; color: var(--fg-2);">
                                <b>После совета:</b>
                                @forelse(array_slice($d['after'], 0, 6) as $e)
                                    <span style="display: block; overflow-wrap: anywhere;">{{ $when($e['at']) }} — {{ StepOutcomeService::TYPES[$e['type']] ?? $e['type'] }}@if($e['text'] !== ''): <span style="color: var(--fg-3);">{{ \Illuminate\Support\Str::limit($e['text'], 90) }}</span>@endif</span>
                                @empty
                                    <span style="color: var(--fg-3);">ничего не происходило</span>
                                @endforelse
                            </div>
                        </div>
                    </div>

                    @includeWhen($case->reading && $case->reading_step, 'livewire.admin.picture-review.reading')

                    {{-- Вердикт --}}
                    <div class="ds-card">
                        <div class="ds-card-header"><h3>Шаг «{{ $case->live_verb }}» был верным на тот момент?</h3></div>
                        <div class="ds-card-body" x-data="{ v: @js($case->verdict ?? ''), correct: @js($case->correct_verb?->value ?? ''), layer: @js($case->layer?->value ?? ''), note: @js($case->note ?? '') }"
                             style="display: flex; flex-direction: column; gap: 10px;">
                            <div style="display: flex; flex-wrap: wrap; gap: 8px;">
                                @foreach(ReviewCase::VERDICTS as $key => $label)
                                    <button type="button" class="btn" x-on:click="v = @js($key)" :style="v === @js($key) ? { background: 'var(--sky-50)', borderColor: 'var(--sky-500)', color: 'var(--sky-700)' } : {}">{{ \Illuminate\Support\Str::ucfirst($label) }}</button>
                                @endforeach
                            </div>
                            <div x-show="v === 'wrong'" x-cloak><div style="display: flex; flex-wrap: wrap; gap: 12px;">
                                <label style="flex: 1 1 260px; font-size: 12.5px; color: var(--fg-2); display: flex; flex-direction: column; gap: 4px;">Какой шаг был верным
                                    <select x-model="correct" style="height: 36px; padding: 0 8px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13.5px; background-color: var(--bg-surface); color: var(--fg-1);">
                                        <option value="">— выберите —</option>
                                        @foreach(StepVerb::groups() as $group => $verbs)
                                            <optgroup label="{{ $group }}">@foreach($verbs as $verb)<option value="{{ $verb->value }}">{{ $verb->label() }}</option>@endforeach</optgroup>
                                        @endforeach
                                    </select>
                                </label>
                                <div style="flex: 1 1 260px; font-size: 12.5px; color: var(--fg-2);">Где ошибка
                                    <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px;">
                                        @foreach([StepLayer::Fact->value => ['Данные', 'статус, документ, оплата или подбор в системе неверны'], StepLayer::Reading->value => ['Чтение письма', 'система не так поняла, что написал клиент'], StepLayer::Rule->value => ['Правило', 'всё понято верно, но шаг из этого выбран не тот']] as $key => [$label, $hint])
                                            <button type="button" x-on:click="layer = @js($key)" title="{{ $hint }}" :style="layer === @js($key) ? { background: 'var(--sky-50)', borderColor: 'var(--sky-500)', color: 'var(--sky-700)' } : {}"
                                                    style="padding: 7px 12px; border: 1px solid var(--border-strong); border-radius: 8px; background: var(--bg-surface); font-size: 13px; cursor: pointer;">{{ $label }}</button>
                                        @endforeach
                                    </div>
                                    <div style="font-size: 12px; color: var(--fg-3); margin-top: 4px; min-height: 18px;" x-text="({ fact: 'Статус, документ, оплата или подбор в системе неверны', reading: 'Система не так поняла, что написал клиент', rule: 'Всё понято верно, но шаг из этого выбран не тот' })[layer] ?? ''"></div>
                                </div>
                            </div></div>
                            <textarea x-model="note" rows="2" maxlength="2000" placeholder="Заметка, если нужна" style="width: 100%; padding: 8px 10px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13.5px; background-color: var(--bg-surface); color: var(--fg-1);"></textarea>
                            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                                <button type="button" class="btn btn-primary" style="height: 36px;" :disabled="v === '' || (v === 'wrong' && (correct === '' || layer === ''))" wire:loading.attr="disabled" wire:target="decide"
                                        x-on:click="$wire.decide({{ $case->id }}, v, correct, layer, note)">{{ $case->verdict ? 'Исправить вердикт' : 'Записать' }}</button>
                                @if($case->verdict)<span style="font-size: 12px; color: var(--fg-3);">{{ $case->reviewer?->name }}, {{ $case->reviewed_at?->format('d.m H:i') }}</span>@endif
                            </div>
                        </div>
                    </div>

                    {{-- Позиции --}}
                    <div class="ds-card" x-data="{ open: {{ $active->count() <= 5 ? 'true' : 'false' }} }">
                        <button type="button" class="ds-card-header" x-on:click="open = ! open" style="width: 100%; background: none; border: 0; cursor: pointer; text-align: left;">
                            <h3>Позиции · {{ $active->count() }}</h3><span class="flex-1"></span><span style="font-size: 12px; color: var(--fg-3);" x-text="open ? 'свернуть' : 'показать'"></span>
                        </button>
                        <div class="ds-card-body" x-show="open" x-cloak style="padding-top: 0; font-size: 13px;">
                            @forelse($active->sortBy('n') as $p)
                                <div style="display: grid; grid-template-columns: 26px minmax(0, 1fr); gap: 8px; padding: 5px 0; border-top: 1px solid var(--border-subtle);">
                                    <span style="color: var(--fg-3);">{{ $p['n'] }}</span>
                                    <span style="overflow-wrap: anywhere;">{{ $p['name'] }}@if($p['catalog']['sku'] ?? null)<span class="mono" style="color: var(--fg-3);"> · {{ $p['catalog']['sku'] }}</span>@endif
                                        <span style="display: block; font-size: 12px; color: var(--fg-3);">{{ $p['state_label'] }}</span></span>
                                </div>
                            @empty
                                <span style="color: var(--fg-3);">Позиций нет.</span>
                            @endforelse
                        </div>
                    </div>

                    {{-- Переписка: до совета и после --}}
                    <div class="ds-card">
                        <div class="ds-card-header"><h3>Переписка · {{ count($d['letters']) }}</h3></div>
                        <div class="ds-card-body" style="padding-top: 0;">
                            @foreach($d['letters'] as $l)
                                @if(! $marked && $rec && (string) $l['at'] > $rec)
                                    @php $marked = true; @endphp
                                    <div style="display: flex; align-items: center; gap: 10px; margin: 10px 0; font-size: 12px; color: var(--accent); font-weight: 600;"><span style="flex: 1; height: 1px; background: var(--accent);"></span>совет системы {{ $case->recommended_at->format('d.m H:i') }}<span style="flex: 1; height: 1px; background: var(--accent);"></span></div>
                                @endif
                                <div style="padding: 9px 0; border-top: 1px solid var(--border-subtle);" wire:key="l-{{ $case->id }}-{{ $l['id'] }}">
                                    <div style="font-size: 12px; color: var(--fg-3);"><b style="color: {{ $partyColor[$l['who']] ?? 'var(--fg-3)' }};">{{ $parties[$l['who']] ?? $l['who'] }}</b> · {{ $when($l['at']) }} · {{ $l['channel'] ?? 'почта' }}</div>
                                    @if($l['who'] === 'auto')
                                        <div style="font-size: 12.5px; color: var(--fg-3);">{{ \Illuminate\Support\Str::limit((string) $l['subject'], 120) }}</div>
                                    @else
                                        <div style="font-size: 13.5px; color: var(--fg-1); line-height: 1.5; overflow-wrap: anywhere;">{{ trim((string) $l['snippet']) !== '' ? preg_replace('/ \[(?:client|manager|live|request|text)\]$/', '', (string) $l['snippet']) : '(без текста)' }}</div>
                                    @endif
                                    @if($l['attachments']->isNotEmpty())
                                        <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px;">
                                            @foreach($l['attachments'] as $att)
                                                @include('partials.file-link', ['url' => route('attachments.preview', $att), 'name' => $att->display_filename, 'mime' => $att->mime_type, 'fileDl' => route('attachments.download', $att)])
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                            @if(! $marked)
                                <div style="display: flex; align-items: center; gap: 10px; margin: 10px 0 2px; font-size: 12px; color: var(--accent); font-weight: 600;"><span style="flex: 1; height: 1px; background: var(--accent);"></span>совет системы {{ $case->recommended_at?->format('d.m H:i') }} — после него писем не было<span style="flex: 1; height: 1px; background: var(--accent);"></span></div>
                            @endif
                        </div>
                    </div>
                </div>
            @endif
        </div>
    @endif
</div>
