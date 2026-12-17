{{-- Новый разбор писем (v4): ответы системы по одному; молчание куратора — «верно», ошибку отмечает кликом. --}}
@php
    use App\Services\Request\Reading\ReadingQuestions;
    $reading = $case->reading;
    $questions = ReadingQuestions::list((array) $reading->answers, (array) $reading->facts);
    $step = (array) $case->reading_step;
    $done = $case->corrections;
    $sel = 'height: 32px; padding: 0 8px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13px; background-color: var(--bg-surface); color: var(--fg-1);';
@endphp
<div class="ds-card" wire:key="reading-{{ $case->id }}-{{ $done['at'] ?? 'new' }}">
    <div class="ds-card-header" style="flex-wrap: wrap; gap: 8px;">
        <h3>Как письма поняла новая система</h3>
        <span style="font-size: 12px; color: var(--fg-3);">на шаги менеджеров пока не влияет</span>
        <span class="flex-1"></span>
        @if($done)<span class="chip chip-ok">проверено{{ count($done['changes'] ?? []) + count($done['added'] ?? []) ? ', исправлений '.(count($done['changes'] ?? []) + count($done['added'] ?? [])) : ', всё верно' }}</span>@endif
    </div>
    <div class="ds-card-body" style="display: flex; flex-direction: column; gap: 12px;"
         x-data="{ fix: @js((object) ($done['changes'] ?? [])), added: @js(array_values($done['added'] ?? [])),
                   count() { return Object.values(this.fix).filter((v) => v !== '').length + this.added.length } }">
        <div style="font-size: 13px; color: var(--fg-2);">Её шаг: <b style="color: var(--fg-1);">{{ $step['verb'] ?? '—' }}</b>@if(! empty($step['about'])) — {{ $step['about'] }}@endif</div>
        <div style="font-size: 12.5px; color: var(--fg-3);">Прочитайте ответы ниже. Где неверно — нажмите «ошибка» и выберите, как правильно. Верные трогать не нужно.</div>
        @foreach(collect($questions)->groupBy('group') as $group => $rows)
            <div>
                <div style="font-size: 12.5px; font-weight: 600; color: var(--fg-2); margin-bottom: 2px;">{{ $group }}</div>
                @foreach($rows as $q)
                    <div style="padding: 7px 0; border-top: 1px solid var(--border-subtle);" wire:key="q-{{ $case->id }}-{{ $q['key'] }}">
                        <div style="display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: baseline;">
                            <span style="flex: 1 1 260px; min-width: 0; font-size: 13.5px; color: var(--fg-1); overflow-wrap: anywhere;">{{ $q['label'] }}</span>
                            <span style="display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: baseline; justify-content: flex-end;">
                            <span style="font-size: 13px; font-weight: 600;" :style="fix[@js($q['key'])] !== undefined ? { textDecoration: 'line-through', color: 'var(--fg-3)' } : { color: 'var(--fg-1)' }">{{ $q['says'] }}</span>
                            <button type="button" x-show="fix[@js($q['key'])] === undefined" x-on:click="fix[@js($q['key'])] = ''" class="text-sky-700 hover:underline" style="background: none; border: 0; padding: 0; font-size: 12.5px; cursor: pointer;">ошибка</button>
                            <span x-show="fix[@js($q['key'])] !== undefined" x-cloak>
                                <select x-model="fix[@js($q['key'])]" style="{{ $sel }}">
                                    <option value="">как правильно?</option>
                                    @foreach($q['options'] as $value => $label)@if((string) $value !== $q['value'])<option value="{{ $value }}">{{ $label }}</option>@endif @endforeach
                                </select>
                                <button type="button" x-on:click="delete fix[@js($q['key'])]" style="background: none; border: 0; padding: 0 4px; font-size: 12.5px; color: var(--fg-3); cursor: pointer;">отмена</button>
                            </span>
                            </span>
                        </div>
                        @if($q['quote'])<div style="font-size: 12.5px; color: var(--fg-3); overflow-wrap: anywhere;">«{{ $q['quote'] }}»</div>@endif
                    </div>
                @endforeach
            </div>
        @endforeach
        <div>
            <template x-for="(t, i) in added" :key="i">
                <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 6px 0; border-top: 1px solid var(--border-subtle);">
                    <select x-model="t.kind" style="{{ $sel }}">@foreach(ReadingQuestions::THREADS as $kind => $label)<option value="{{ $kind }}">{{ $label }}</option>@endforeach</select>
                    <span x-show="t.kind === 'просьба о документе'"><select x-model="t.doc" style="{{ $sel }}"><option value="">какой?</option>@foreach(ReadingQuestions::DOCS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></span>
                    <input type="text" x-model="t.about" maxlength="300" placeholder="что именно, коротко" style="{{ $sel }} flex: 1 1 220px; min-width: 0;">
                    <button type="button" x-on:click="added.splice(i, 1)" style="background: none; border: 0; padding: 0 4px; font-size: 12.5px; color: var(--fg-3); cursor: pointer;">убрать</button>
                </div>
            </template>
            <button type="button" x-on:click="added.push({ kind: 'вопрос клиента', doc: '', about: '' })" class="text-sky-700 hover:underline" style="background: none; border: 0; padding: 0; font-size: 13px; cursor: pointer;">+ система не заметила открытый вопрос, просьбу или обещание</button>
        </div>
        <div>
            <button type="button" class="btn btn-primary" style="height: 36px;" wire:loading.attr="disabled" wire:target="checkAnswers"
                    :disabled="Object.values(fix).some((v) => v === '') || added.some((t) => t.about.trim() === '')"
                    x-on:click="$wire.checkAnswers({{ $case->id }}, fix, added)" x-text="count() ? 'Записать исправления: ' + count() : 'Всё прочитано верно'">Всё прочитано верно</button>
        </div>
    </div>
</div>
