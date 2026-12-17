{{-- «Шаг неверный»: каким шаг должен быть (StepVerb) и почему (StepWrongReason) — закрытый выбор; слова — по желанию, а
     если выбрано не всё или причина «другое» — обязательно. Копится в PlanStepFeedback со снимком картины и уходит РОПу
     (PlanMarkService::wrong). Ожидает $wrongSubmit — JS-вызов Livewire с переменными reason, text, correct (например
     «$wire.wrong(12, 'key', reason, 'Подготовить КП', text, correct)»), $wrongDone — JS после отправки (закрыть меню).
     :style — объектом: строка в Alpine стирает собственный style кнопки, и рамки пропадали (17.12.2026). --}}
<div x-data="{ reason: '', text: '', correct: '', get ready() { return this.text.trim().length >= 5 || (this.correct !== '' && this.reason !== '' && this.reason !== 'other') } }"
     style="display: flex; flex-direction: column; gap: 8px; padding: 10px 12px; min-width: 0;">
    <label style="display: flex; flex-direction: column; gap: 4px; font-size: 13px; font-weight: 600; color: var(--fg-1);">
        Какой шаг верный?
        <select x-model="correct" style="width: 100%; height: 36px; padding: 0 8px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13.5px; font-weight: 400; background-color: var(--bg-surface); color: var(--fg-1);">
            <option value="">— выберите —</option>
            @foreach(\App\Enums\StepVerb::groups() as $group => $verbs)
                <optgroup label="{{ $group }}">
                    @foreach($verbs as $verb)
                        <option value="{{ $verb->value }}">{{ $verb->label() }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
    </label>
    <div style="font-size: 13px; font-weight: 600; color: var(--fg-1);">Почему система ошиблась?</div>
    <div style="display: flex; flex-wrap: wrap; gap: 6px;">
        @foreach(\App\Enums\StepWrongReason::cases() as $case)
            <button type="button" x-on:click="reason = reason === @js($case->value) ? '' : @js($case->value)"
                    :style="reason === @js($case->value) ? { background: 'var(--sky-50)', borderColor: 'var(--sky-500)', color: 'var(--sky-700)' } : {}"
                    style="padding: 4px 10px; border: 1px solid var(--border-strong); border-radius: 999px; background: var(--bg-surface); font-size: 12.5px; color: var(--fg-2); cursor: pointer;">{{ \Illuminate\Support\Str::ucfirst($case->label()) }}</button>
        @endforeach
    </div>
    <textarea x-model="text" rows="3" maxlength="2000"
              :placeholder="reason === 'other' ? 'Напишите, в чём ошибка' : 'Подробности, если нужны. Например: «клиент не просил счёт, он передал КП собственнику»'"
              style="width: 100%; min-height: 72px; padding: 8px 10px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13.5px; line-height: 1.45; resize: vertical; background-color: var(--bg-surface); color: var(--fg-1);"></textarea>
    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <button type="button" class="btn btn-primary" style="height: 36px;" :disabled="! ready"
                x-on:click="{!! $wrongSubmit !!}; {!! $wrongDone ?? '' !!}; reason = ''; text = ''; correct = ''">Отправить</button>
        <span style="font-size: 12px; color: var(--fg-3);">Уйдёт РОПу. По таким замечаниям мы исправляем, как система выбирает шаги.</span>
    </div>
</div>
