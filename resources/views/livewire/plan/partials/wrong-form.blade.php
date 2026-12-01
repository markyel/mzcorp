{{-- «Шаг неверный»: что не так своими словами (обязательно) и причина-подсказка (необязательно) — замечание копится
     в PlanStepFeedback со снимком картины и уходит РОПу (PlanMarkService::wrong). Ожидает $wrongSubmit — JS-вызов
     Livewire с переменными reason и text (например «$wire.wrong(12, 'key', reason, 'Подготовить КП', text)»),
     $wrongDone — JS после отправки (закрыть меню / шторку). --}}
<div x-data="{ reason: '', text: '' }" style="display: flex; flex-direction: column; gap: 8px; padding: 10px 12px; min-width: 0;">
    <div style="font-size: 13px; font-weight: 600; color: var(--fg-1);">Что не так с шагом?</div>
    <div style="display: flex; flex-wrap: wrap; gap: 6px;">
        @foreach(\App\Services\Plan\PlanMarkService::WRONG_REASONS as $key => $label)
            <button type="button" x-on:click="reason = reason === @js($key) ? '' : @js($key)"
                    :style="reason === @js($key) ? 'background: var(--sky-50); border-color: var(--sky-500); color: var(--sky-700);' : ''"
                    style="padding: 4px 10px; border: 1px solid var(--border-strong); border-radius: 999px; background: var(--bg-surface); font-size: 12.5px; color: var(--fg-2); cursor: pointer;">{{ \Illuminate\Support\Str::ucfirst($label) }}</button>
        @endforeach
    </div>
    <textarea x-model="text" rows="4" maxlength="2000"
              placeholder="Своими словами: в чём система ошиблась и как должно быть. Например: «клиент не просил счёт — он передал КП собственнику, ждём ответа»"
              style="width: 100%; min-height: 96px; padding: 8px 10px; border: 1px solid var(--border-strong); border-radius: 8px; font-size: 13.5px; line-height: 1.45; resize: vertical; background-color: var(--bg-surface); color: var(--fg-1);"></textarea>
    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <button type="button" class="btn btn-primary" style="height: 36px;" :disabled="text.trim().length < 5"
                x-on:click="{!! $wrongSubmit !!}; {!! $wrongDone ?? '' !!}; reason = ''; text = ''">Отправить</button>
        <span style="font-size: 12px; color: var(--fg-3);">Уйдёт РОПу. По таким замечаниям мы исправляем, как система выбирает шаги.</span>
    </div>
</div>
