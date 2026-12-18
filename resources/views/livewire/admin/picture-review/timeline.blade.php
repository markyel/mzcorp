{{-- Лента разбора: вся переписка по порядку, под письмом, после которого система перечитала заявку, — что она поняла нового и какой шаг выбрала.
     Молчание куратора у точки — «верно»; ошибку отмечает кнопкой у точки. Совет нынешней системы здесь не показываем. --}}
@php
    use App\Enums\StepVerb;
    use App\Models\PictureReviewCase as ReviewCase;
    use App\Services\Request\Picture\ReviewTimeline;
    use App\Services\Request\Reading\ReadingQuestions;

    $parties = ['client' => ['Клиент', 'var(--sky-700)'], 'other' => ['Другой адрес', 'var(--sky-700)'], 'we_client' => ['Мы → клиенту', 'var(--fg-1)'],
        'we_supplier' => ['Мы → поставщику', '#8a5a00'], 'supplier' => ['Поставщик', '#8a5a00'], 'auto' => ['Автоответ', 'var(--fg-3)']];
    $marks = [
        'open' => ['+', '#b45309'], 'close' => ['✓', '#15803d'], 'lost' => ['?', '#b45309'], 'pos' => ['•', 'var(--fg-2)'], 'decision' => ['•', 'var(--fg-2)'],
    ];
    $hm = fn (string $at) => substr($at, 11, 5);
    $day = fn (string $at) => \Illuminate\Support\Carbon::parse($at)->format('d.m');
    $saved = collect((array) $case->points)->where('wrong', true)->keyBy('reading')
        ->map(fn ($p) => ['step' => $p['right'] ?? '', 'what' => $p['what'] ?? '', 'note' => $p['note'] ?? ''])->all();
    $points = collect($tl['rows'])->where('type', 'point');
    $sel = 'height: 32px; padding: 0 8px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13px; background-color: var(--bg-surface); color: var(--fg-1);';
    $chipBtn = 'padding: 6px 11px; border: 1px solid var(--border-strong); border-radius: 8px; background-color: var(--bg-surface); font-size: 12.5px; cursor: pointer;';
    $chipOn = "{ background: 'var(--sky-50)', borderColor: 'var(--sky-500)', color: 'var(--sky-700)' }";
    $lastDay = null;
@endphp
<div style="flex: 3 1 560px; min-width: 0; display: flex; flex-direction: column; gap: 14px;" wire:key="tl-{{ $case->id }}-{{ $case->reviewed_at?->timestamp ?? 'new' }}"
     x-data="{ wrong: @js((object) $saved), unseen: @js($case->verdict === ReviewCase::UNSEEN), note: @js($case->note ?? ''),
               count() { return Object.values(this.wrong).filter(Boolean).length },
               ready() { return Object.values(this.wrong).every((w) => ! w || w.what !== '') } }">
    <div class="ds-card">
        <div class="ds-card-header" style="flex-wrap: wrap; gap: 8px;">
            <a href="{{ route('requests.show', $case->request_id) }}" target="_blank" class="mono text-sky-700 hover:underline" style="font-size: 13px;">{{ $case->request?->internal_code }}</a>
            <span style="font-size: 12.5px; color: var(--fg-2);">{{ $case->request?->client_name }} · {{ $case->request?->status?->label() }} · {{ $case->request?->assignedUser?->name ?? 'не назначен' }}</span>
            <span class="flex-1"></span>
            @if($case->verdict)
                <span class="chip {{ $case->verdict === ReviewCase::RIGHT ? 'chip-ok' : ($case->verdict === ReviewCase::WRONG ? 'chip-warn' : 'chip-neutral') }}">{{ ReviewCase::VERDICTS[$case->verdict] ?? $case->verdict }}</span>
            @else
                <span class="chip chip-neutral">{{ ReviewCase::SOURCES[$case->source] ?? $case->source }}</span>
            @endif
        </div>
        <div class="ds-card-body" style="display: flex; flex-direction: column; gap: 6px; font-size: 13px; color: var(--fg-2); line-height: 1.5;">
            @if($tl['positions'] !== [])
                <div style="overflow-wrap: anywhere;">Позиции:
                    @foreach(array_slice($tl['positions'], 0, 12) as $p)<b style="color: var(--fg-1);">{{ $p['n'] }}.</b> {{ $p['name'] }}@if(! $loop->last) · @endif @endforeach
                    @if(count($tl['positions']) > 12)<span style="color: var(--fg-3);"> и ещё {{ count($tl['positions']) - 12 }}</span>@endif
                </div>
            @endif
            @if($case->feedback)
                <div style="padding: 8px 10px; border-radius: 8px; background: #fdf0d5; color: #6b4600;">Менеджер {{ $case->feedback->user?->name }} отметил шаг неверным: {{ $case->feedback->comment }}</div>
            @endif
            <span style="color: var(--fg-3);">Ниже — вся переписка по заявке. Под письмом, после которого система заново прочла заявку, — что она поняла нового и какой шаг выбрала. Пройдите сверху вниз; где ошиблась — нажмите «ошибка» у этой точки. Верные точки трогать не нужно.</span>
        </div>
    </div>

    <div class="ds-card">
        <div class="ds-card-body" style="padding-top: 6px;">
            @foreach($tl['rows'] as $row)
                @if($lastDay !== $day($row['at']))
                    @php $lastDay = $day($row['at']); @endphp
                    <div style="font-size: 11.5px; color: var(--fg-3); text-transform: uppercase; letter-spacing: .04em; padding: 10px 0 2px;">{{ $lastDay }}</div>
                @endif
                @if($row['type'] === 'letter')
                    @php $l = $row['letter']; [$who, $color] = $parties[$l['who']] ?? [$l['who'], 'var(--fg-3)']; @endphp
                    <div style="display: grid; grid-template-columns: 46px minmax(0, 1fr); gap: 10px; padding: 8px 0; border-top: 1px solid var(--border-subtle);" wire:key="tl-l-{{ $case->id }}-{{ $l['id'] }}">
                        <span class="mono" style="font-size: 12px; color: var(--fg-3); padding-top: 1px;">{{ $hm($row['at']) }}</span>
                        <div style="min-width: 0;">
                            <div style="font-size: 12px;"><b style="color: {{ $color }};">{{ $who }}</b>@if(($l['channel'] ?? null) && $l['channel'] !== 'почта') · {{ $l['channel'] }}@endif @if($row['doc'])<span class="chip chip-info">{{ $row['doc'] }}</span>@endif</div>
                            @php
                                $own = $l['own'] ?? null;
                                $body = $own !== null ? preg_replace("/\n{3,}/u", "\n\n", trim($own['text'])) : ReviewTimeline::text((string) $l['snippet']);
                                $short = \Illuminate\Support\Str::limit($body, 600);
                            @endphp
                            @if($l['who'] === 'auto')
                                <div style="font-size: 12.5px; color: var(--fg-3); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', $body ?: (string) $l['subject']), 140) }}</div>
                            @else
                                <div x-data="{ more: false, sig: false }">
                                    <div x-show="! more" style="font-size: 13.5px; color: var(--fg-1); line-height: 1.5; overflow-wrap: anywhere; white-space: pre-line;">{{ $short ?: '(без текста)' }}</div>
                                    @if($short !== $body)
                                        <div x-show="more" x-cloak style="font-size: 13.5px; color: var(--fg-1); line-height: 1.5; overflow-wrap: anywhere; white-space: pre-line;">{{ $body }}</div>
                                    @endif
                                    @if($short !== $body || ($own['cut'] ?? '') !== '')
                                        <div style="display: flex; gap: 12px; margin-top: 3px;">
                                            @if($short !== $body)<button type="button" x-on:click="more = ! more" x-text="more ? 'свернуть' : 'весь текст'" style="background: none; border: 0; padding: 0; font-size: 12px; color: var(--fg-3); cursor: pointer;"></button>@endif
                                            @if(($own['cut'] ?? '') !== '')<button type="button" x-on:click="sig = ! sig" x-text="sig ? 'скрыть подпись' : 'подпись — система её не читает'" style="background: none; border: 0; padding: 0; font-size: 12px; color: var(--fg-3); cursor: pointer;"></button>@endif
                                        </div>
                                        @if(($own['cut'] ?? '') !== '')
                                            <div x-show="sig" x-cloak style="margin-top: 4px; padding: 6px 9px; border-left: 2px solid var(--border-strong); font-size: 12px; color: var(--fg-3); line-height: 1.45; overflow-wrap: anywhere; white-space: pre-line;">{{ \Illuminate\Support\Str::limit(preg_replace("/\n{2,}/u", "\n", trim($own['cut'])), 1500) }}</div>
                                        @endif
                                    @endif
                                </div>
                            @endif
                            @if($l['attachments']->isNotEmpty())
                                <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px;">
                                    @foreach($l['attachments'] as $att)
                                        @include('partials.file-link', ['url' => route('attachments.preview', $att), 'name' => $att->display_filename, 'mime' => $att->mime_type, 'fileDl' => route('attachments.download', $att)])
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                @elseif($row['type'] === 'action')
                    <div style="display: grid; grid-template-columns: 46px minmax(0, 1fr); gap: 10px; padding: 6px 0; border-top: 1px solid var(--border-subtle); font-size: 12.5px; color: var(--fg-3);">
                        <span class="mono">{{ $hm($row['at']) }}</span><span>{{ $row['by'] === 'manager' ? 'менеджер ' : '' }}{{ $row['text'] }}</span>
                    </div>
                @else
                    @php $id = $row['id']; $step = $row['step']; @endphp
                    <div style="display: grid; grid-template-columns: 46px minmax(0, 1fr); gap: 10px; padding: 2px 0 10px;" wire:key="tl-p-{{ $case->id }}-{{ $id }}" x-data="{ all: false }">
                        <span></span>
                        <div :style="wrong[{{ $id }}] ? { borderColor: '#d97706', background: '#fffaf0' } : {}"
                             style="border: 1px solid var(--border-subtle); border-left: 3px solid var(--sky-500); border-radius: 8px; padding: 9px 12px; background: var(--bg-surface-2, #f7f9fb); min-width: 0;">
                            <div style="display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline;">
                                <span style="font-size: 12.5px; color: var(--fg-3);">{{ $row['after'] ? 'После '.$row['after'].' система поняла' : 'Система прочла заявку '.$hm($row['at']) }}</span>
                                <span class="flex-1"></span>
                                <button type="button" x-show="! wrong[{{ $id }}]" x-on:click="wrong[{{ $id }}] = { step: '', what: '', note: '' }" class="text-sky-700 hover:underline" style="background: none; border: 0; padding: 0; font-size: 12.5px; cursor: pointer;">ошибка</button>
                                <button type="button" x-show="wrong[{{ $id }}]" x-cloak x-on:click="wrong[{{ $id }}] = null" style="background: none; border: 0; padding: 0; font-size: 12.5px; color: var(--fg-3); cursor: pointer;">отмена</button>
                            </div>
                            @forelse($row['changes'] as $c)
                                <div style="display: grid; grid-template-columns: 14px minmax(0, 1fr); gap: 4px; margin-top: 4px; font-size: 13.5px;">
                                    <b style="color: {{ $marks[$c['mark']][1] }};">{{ $marks[$c['mark']][0] }}</b>
                                    <span style="color: {{ $c['mark'] === 'lost' ? '#b45309' : 'var(--fg-1)' }}; overflow-wrap: anywhere;">{{ $c['text'] }}@if($c['quote'])<span style="display: block; font-size: 12.5px; color: var(--fg-3);">«{{ \Illuminate\Support\Str::limit($c['quote'], 200) }}»</span>@endif</span>
                                </div>
                            @empty
                                <div style="font-size: 13px; color: var(--fg-3); margin-top: 3px;">нового не увидела</div>
                            @endforelse
                            <div style="margin-top: 7px; font-size: 13.5px; overflow-wrap: anywhere;">Шаг: <b style="color: var(--fg-1);">{{ $step['verb'] ?? '—' }}</b>@if(! empty($step['about'])) <span style="color: var(--fg-2);">— {{ $step['about'] }}</span>@endif
                                @if($row['same'])<span style="font-size: 12px; color: var(--fg-3);">(без изменений)</span>@endif</div>
                            @if(! empty($step['also']))<div style="font-size: 12.5px; color: var(--fg-3);">ещё: {{ implode('; ', (array) $step['also']) }}</div>@endif
                            @if(! empty($step['postsale']))<div style="font-size: 12.5px; color: var(--fg-3);">к заказу, шага не даёт: {{ implode('; ', (array) $step['postsale']) }}</div>@endif

                            <div x-show="wrong[{{ $id }}]" x-cloak style="margin-top: 9px; padding-top: 9px; border-top: 1px dashed var(--border-strong); display: flex; flex-direction: column; gap: 8px;">
                                <template x-if="wrong[{{ $id }}]"><div style="display: flex; flex-direction: column; gap: 8px;">
                                    <label style="font-size: 12.5px; color: var(--fg-2); display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">Верный шаг здесь
                                        <select x-model="wrong[{{ $id }}].step" style="{{ $sel }}">
                                            <option value="">— тот же —</option>
                                            @foreach(StepVerb::groups() as $group => $verbs)
                                                <optgroup label="{{ $group }}">@foreach($verbs as $verb)<option value="{{ $verb->value }}">{{ $verb->label() }}</option>@endforeach</optgroup>
                                            @endforeach
                                        </select>
                                    </label>
                                    <div style="font-size: 12.5px; color: var(--fg-2);">Что система поняла не так
                                        <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px;">
                                            @foreach(ReviewCase::WHATS as $key => [$label])
                                                <button type="button" x-on:click="wrong[{{ $id }}].what = @js($key)" :style="wrong[{{ $id }}].what === @js($key) ? {{ $chipOn }} : {}" style="{{ $chipBtn }}">{{ $label }}</button>
                                            @endforeach
                                        </div>
                                    </div>
                                    <input type="text" x-model="wrong[{{ $id }}].note" maxlength="500" placeholder="коротко: что именно (необязательно)" style="{{ $sel }} width: 100%;">
                                </div></template>
                            </div>

                            <button type="button" x-on:click="all = ! all" style="background: none; border: 0; padding: 0; margin-top: 6px; font-size: 12px; color: var(--fg-3); cursor: pointer;" x-text="all ? 'свернуть' : 'всё, что система знала на этот момент'"></button>
                            <div x-show="all" x-cloak style="margin-top: 4px; font-size: 12.5px; color: var(--fg-2);">
                                @foreach(ReadingQuestions::list($row['answers'], $row['facts']) as $q)
                                    <div style="display: flex; flex-wrap: wrap; gap: 2px 10px; padding: 3px 0; border-top: 1px solid var(--border-subtle);">
                                        <span style="flex: 1 1 240px; min-width: 0; overflow-wrap: anywhere;">{{ $q['label'] }}</span><b style="color: var(--fg-1);">{{ $q['says'] }}</b>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endif
            @endforeach

            <div style="display: flex; flex-direction: column; gap: 8px; padding-top: 10px; border-top: 1px solid var(--border-subtle);">
                <textarea x-model="note" rows="2" maxlength="2000" placeholder="Заметка по заявке, если нужна" style="width: 100%; padding: 8px 10px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13.5px; background-color: var(--bg-surface); color: var(--fg-1);"></textarea>
                <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                    <button type="button" class="btn btn-primary" style="height: 36px;" wire:loading.attr="disabled" wire:target="record" :disabled="! unseen && ! ready()"
                            x-on:click="$wire.record({{ $case->id }}, Object.fromEntries(Object.entries(wrong).filter(([, w]) => w)), unseen, note)"
                            x-text="unseen ? 'Записать: по переписке не понять' : (count() ? 'Записать: ошибок ' + count() : 'Всё верно на всех шагах')">Всё верно на всех шагах</button>
                    <label style="display: inline-flex; gap: 6px; align-items: center; font-size: 12.5px; color: var(--fg-2); cursor: pointer;"><input type="checkbox" x-model="unseen"> по переписке не понять (решали по телефону, лично)</label>
                    <span style="font-size: 12px; color: var(--fg-3);">точек: {{ $points->count() }}@if($case->verdict) · {{ $case->reviewer?->name }}, {{ $case->reviewed_at?->format('d.m H:i') }}@endif</span>
                </div>
                <span x-show="! unseen && ! ready()" x-cloak style="font-size: 12px; color: #b45309;">У отмеченной точки выберите, что система поняла не так.</span>
            </div>
        </div>
    </div>
</div>
