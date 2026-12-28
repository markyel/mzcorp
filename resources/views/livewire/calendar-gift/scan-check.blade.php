{{-- «Календари» → «Анкеты» → проверка скана (Livewire CalendarGift\ScanCheck): слева страница, справа прочитанное. --}}
@php
    use App\Enums\SurveyGrade;
    use App\Models\CalendarGiftSurvey;
    use App\Services\CalendarGift\CalendarSurveyScanService;

    $answers = (array) $this->scan->answers;
    $doubts = (array) ($answers['doubts'] ?? []);
    $doubt = fn (string $field) => in_array($field, $doubts, true);
    $field = fn (string $name) => 'height: 32px; padding: 0 8px; border: 1px solid '.($doubt($name) ? 'var(--status-attn-fg)' : 'var(--border-strong)').'; border-radius: 6px; font-size: 13px; width: 100%; background-color: '.($doubt($name) ? 'var(--status-attn-bg)' : 'var(--bg-surface)').';';
    $label = 'display: flex; flex-direction: column; gap: 3px; font-size: 12px; color: var(--fg-2);';
    $picture = route('calendar-gift.scan', ['scan' => $this->scan, 'page' => 1]);
@endphp
<form wire:submit="save" style="display: flex; gap: 16px; flex-wrap: wrap; align-items: flex-start; padding: 14px; border-top: 1px solid var(--border); background: var(--bg-surface-2);">
    <a href="{{ $picture }}" title="Увеличить" style="flex: 1 1 380px; min-width: 0; max-width: 620px; cursor: zoom-in;"
       x-on:click.prevent="$dispatch('open-image', {{ \Illuminate\Support\Js::from(['src' => $picture, 'name' => $this->scan->name, 'dl' => $picture]) }})">
        <img src="{{ $picture }}" alt="Скан анкеты" style="display: block; width: 100%; border: 1px solid var(--border); border-radius: 6px; background: #ffffff;">
    </a>
    <div style="flex: 1 1 380px; min-width: 0; display: flex; flex-direction: column; gap: 14px;">
        <div style="font-size: 13px; color: var(--fg-2);">Сравните со сканом.
            @if($doubts !== [])<span style="padding: 1px 6px; border: 1px solid var(--status-attn-fg); border-radius: 4px; background: var(--status-attn-bg); color: var(--fg-1);">Жёлтым</span> — где CRM не уверена.@endif
            @if(! ($answers['checked'] ?? false)) Второй проверки не было, сверьте всё внимательнее.@endif
        </div>

        @foreach(CalendarGiftSurvey::RATINGS as $q => [$title])
            <div wire:key="q-{{ $q }}" style="display: grid; grid-template-columns: minmax(0, 11fr) minmax(0, 14fr); gap: 8px; align-items: end;">
                <label style="{{ $label }}">{{ $loop->iteration }}. {{ $title }}
                    <select wire:model="form.{{ $q }}" style="{{ $field($q) }}">
                        <option value="">Не отмечено</option>
                        @foreach(SurveyGrade::cases() as $g)<option value="{{ $g->value }}">{{ $g->label() }}</option>@endforeach
                    </select>
                </label>
                <input type="text" wire:model="form.{{ $q }}_comment" autocomplete="off" placeholder="Комментария нет" aria-label="Комментарий: {{ $title }}" style="{{ $field($q.'_comment') }}">
            </div>
        @endforeach
        @foreach(CalendarGiftSurvey::TEXTS as $q => [$title])
            <label wire:key="t-{{ $q }}" style="{{ $label }}">{{ $loop->iteration + count(CalendarGiftSurvey::RATINGS) }}. {{ $title }}
                <textarea wire:model="form.{{ $q }}" rows="2" placeholder="Нет ответа" style="{{ $field($q) }} height: auto; padding: 6px 8px; line-height: 1.4; resize: vertical;"></textarea>
            </label>
        @endforeach

        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px;">
            @foreach(['contact_name' => 'Контактное лицо', 'company_name' => 'Организация', 'phone' => 'Телефон или e-mail', 'invoice_number' => 'Счёт №'] as $name => $title)
                <label wire:key="c-{{ $name }}" style="{{ $label }}">{{ $title }}
                    <input type="text" wire:model.blur="form.{{ $name }}" autocomplete="off" style="{{ $field($name) }}">
                    @error('form.'.$name)<span role="alert" style="color: var(--red-700);">{{ $message }}</span>@enderror
                </label>
            @endforeach
        </div>
        <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px;"><input type="checkbox" wire:model="form.consent"> Согласие на обработку данных отмечено{{ ($answers['signed'] ?? false) ? ', подпись есть' : '; подписи не видно' }}</label>

        @if($this->similar->isNotEmpty())
            <fieldset style="border: 1px solid var(--border-strong); border-radius: 6px; padding: 8px 12px 10px; margin: 0; background: var(--bg-surface); display: flex; flex-direction: column; gap: 6px; font-size: 13px;">
                <legend style="padding: 0 4px; font-weight: 600;">Похожие уже в списке</legend>
                @foreach($this->similar as $r)
                    <label wire:key="s-{{ $r->id }}" style="display: flex; align-items: baseline; gap: 6px; {{ $r->has_survey ? 'color: var(--fg-3);' : '' }}">
                        <input type="radio" wire:model.live="who" value="{{ $r->id }}" @disabled($r->has_survey)>
                        <span>Это {{ $r->contact_name }}, {{ $r->company_name }} <span style="color: var(--fg-3);">· {{ $r->isIssued() ? 'календарь выдан '.$r->sent_at?->format('d.m') : 'ждёт, '.$r->deliveryLabel() }}{{ $r->has_survey ? ' · анкета уже есть' : '' }}</span></span>
                    </label>
                @endforeach
                <label style="display: flex; align-items: baseline; gap: 6px;"><input type="radio" wire:model.live="who" value="new"> Другой человек, записать нового</label>
            </fieldset>
        @endif

        @php($chosen = $this->similar->firstWhere('id', (int) $who))
        @if(! $chosen?->isIssued())
            <fieldset style="border: 1px solid {{ $errors->has('how') ? 'var(--red-700)' : 'var(--border-strong)' }}; border-radius: 6px; padding: 8px 12px 10px; margin: 0; background: var(--bg-surface); display: flex; gap: 6px 16px; flex-wrap: wrap; font-size: 13px;">
                <legend style="padding: 0 4px; font-weight: 600;">Календарь</legend>
                @if($chosen)
                    <label style="display: inline-flex; align-items: center; gap: 6px;"><input type="radio" wire:model.live="how" value=""> Ещё ждёт</label>
                    <label style="display: inline-flex; align-items: center; gap: 6px;"><input type="radio" wire:model.live="how" value="{{ CalendarSurveyScanService::HOW_GIVEN }}"> Уже отдан</label>
                @else
                    @foreach(CalendarSurveyScanService::HOW as $key => $title)
                        <label wire:key="h-{{ $key }}" style="display: inline-flex; align-items: center; gap: 6px;"><input type="radio" wire:model.live="how" value="{{ $key }}"> {{ $title }}</label>
                    @endforeach
                @endif
                @error('how')<span role="alert" style="flex-basis: 100%; font-size: 12px; color: var(--red-700);">{{ $message }}</span>@enderror
            </fieldset>
        @endif

        @error('save')<div role="alert" style="font-size: 13px; color: var(--red-700);">{{ $message }}</div>@enderror
        <div style="display: flex; gap: 8px;">
            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">Всё верно, сохранить</button>
            <button type="button" class="btn" wire:click="$parent.closeScan">Закрыть</button>
        </div>
    </div>
</form>
