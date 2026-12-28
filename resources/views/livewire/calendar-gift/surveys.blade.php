{{-- «Календари» → «Анкеты» (Livewire CalendarGift\Surveys): сводка оценок и ответы. --}}
@php
    use App\Enums\SurveyGrade;
    use App\Models\CalendarGiftSurvey;
    use App\Models\CalendarGiftSurveyScan;

    $th = 'padding: 8px 10px; text-align: right; font-weight: 500; white-space: nowrap;';
    $td = 'padding: 8px 10px; text-align: right; font-variant-numeric: tabular-nums;';
@endphp
<div style="display: flex; flex-direction: column; gap: 14px;">
    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 13px; color: var(--fg-2);">
        <span>Анкету заполняет сам клиент: на <a href="{{ config('services.calendar_gift.site_url') }}/anketa" target="_blank" rel="noopener" style="color: var(--sky-700);">странице анкеты</a> или на бланке. Скан бланка загрузите сюда: CRM прочитает ответы, вам останется проверить.</span>
        <span style="flex: 1;"></span>
        <a href="{{ asset('myzipcalendar/anketa.pdf') }}" download="Анкета клиента.pdf" class="btn btn-sm">Бланк для печати</a>
    </div>
    @if($note)<div role="status" style="padding: 10px 14px; border-radius: 8px; font-size: 14px; background: var(--status-ok-bg); color: var(--status-ok-fg);">{{ $note }}</div>@endif
    <div style="border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface); overflow: hidden;"
         @if($this->scans->contains(fn ($s) => $s->isReading())) wire:poll.4s.visible @endif
         x-data="{
            total: 0, done: 0, failed: [],
            async send(files) {
                this.total = files.length; this.done = 0; this.failed = [];
                for (const f of files) {
                    await new Promise(next => this.$wire.upload('scan', f, () => { this.done++; next() }, () => { this.failed.push(f.name); this.done++; next() }));
                }
            },
         }">
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 14px; font-size: 13px; background: var(--bg-surface-2); border-bottom: 1px solid var(--border);">
            <b>Сканы на проверку</b> <span style="color: var(--fg-3);">{{ $this->scans->count() }}</span>
            <span x-show="total > 0 && done < total" x-cloak style="color: var(--fg-3);">загружаем <span x-text="done + 1"></span> из <span x-text="total"></span></span>
            <span style="flex: 1;"></span>
            <span style="font-size: 12px; color: var(--fg-3);">PDF или снимок до 20 МБ, можно несколько анкет сразу</span>
            <label class="btn btn-sm btn-primary" style="cursor: pointer;">Загрузить сканы
                <input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple style="display: none;" x-on:change="send([...$event.target.files]); $event.target.value = ''">
            </label>
        </div>
        <template x-if="failed.length"><div role="alert" style="padding: 8px 14px; font-size: 13px; color: var(--red-700);">Не загрузились: <span x-text="failed.join(', ')"></span></div></template>
        @error('scan')<div role="alert" style="padding: 8px 14px; font-size: 13px; color: var(--red-700);">{{ $message }}</div>@enderror
        @forelse($this->scans as $scan)
            <div wire:key="scan-{{ $scan->id }}" style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 8px 14px; font-size: 13px; {{ $loop->first ? '' : 'border-top: 1px solid var(--border-subtle);' }}">
                @include('partials.file-link', ['url' => route('calendar-gift.scan', $scan), 'name' => $scan->name, 'mime' => $scan->mime])
                @if($scan->page > 1)<span>стр. {{ $scan->page }}</span>@endif
                <span style="color: var(--fg-3);">{{ $scan->created_at->format('d.m.Y H:i') }}{{ $scan->uploadedBy ? ' · '.$scan->uploadedBy->name : '' }}</span>
                <span style="flex: 1;"></span>
                @if($scan->isReading())
                    <span style="color: var(--fg-3);">читаем…</span>
                @elseif($scan->status === CalendarGiftSurveyScan::STATUS_READ)
                    <span><b>{{ $scan->answers['contact_name'] ?? '' }}</b>{{ ($scan->answers['company_name'] ?? '') !== '' ? ', '.$scan->answers['company_name'] : '' }}</span>
                    @if($checking !== $scan->id)<button type="button" class="btn btn-sm btn-primary" wire:click="check({{ $scan->id }})">Проверить</button>@endif
                @else
                    <span style="color: var(--red-700);">{{ match ($scan->status) {
                        CalendarGiftSurveyScan::STATUS_NOT_FORM => 'не похоже на анкету',
                        CalendarGiftSurveyScan::STATUS_NEW => 'ещё не читали',
                        default => 'не удалось прочитать',
                    } }}</span>
                    <button type="button" class="btn btn-sm" wire:click="readAgain({{ $scan->id }})">Прочитать ещё раз</button>
                @endif
                <button type="button" class="btn btn-sm" wire:click="removeScan({{ $scan->id }})" wire:confirm="Убрать скан «{{ $scan->name }}»?">Убрать</button>
            </div>
            @if($checking === $scan->id)
                <livewire:calendar-gift.scan-check :scan-id="$scan->id" :key="'check-'.$scan->id" />
            @endif
        @empty
            <div style="padding: 14px; font-size: 13px; color: var(--fg-3);">Непроверенных сканов нет.</div>
        @endforelse
    </div>
    @if($this->answers->isEmpty())
        <div style="padding: 24px; text-align: center; font-size: 13px; color: var(--fg-3); border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface);">Сохранённых анкет пока нет.</div>
    @else
        <div style="overflow-x: auto; border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface);">
            <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                <thead><tr style="color: var(--fg-3); font-size: 12px; border-bottom: 1px solid var(--border-strong);">
                    <th style="{{ $th }} text-align: left;">Анкет: {{ $this->answers->count() }}</th>
                    <th style="{{ $th }}">Средняя из 7</th>
                    @foreach(SurveyGrade::cases() as $g)<th style="{{ $th }}">{{ $g->label() }}</th>@endforeach
                </tr></thead>
                <tbody>
                @foreach($this->summary as $key => $q)
                    <tr wire:key="sm-{{ $key }}" style="border-top: 1px solid var(--border-subtle);">
                        <td style="padding: 8px 10px; font-weight: 600;">{{ $q['title'] }}</td>
                        <td style="{{ $td }} font-weight: 600;">{{ $q['average'] > 0 ? number_format($q['average'], 1, ',', '') : '—' }}</td>
                        @foreach($q['counts'] as $grade => $count)<td style="{{ $td }} {{ $count === 0 ? 'color: var(--fg-3);' : ($grade <= SurveyGrade::RatherBad->value ? 'color: var(--red-700); font-weight: 600;' : '') }}">{{ $count ?: '—' }}</td>@endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div style="display: flex; gap: 8px;">
            <button type="button" wire:click="$set('onlyLow', false)" class="chip {{ $onlyLow ? 'chip-neutral' : 'chip-info' }}">Все</button>
            <button type="button" wire:click="$set('onlyLow', true)" class="chip {{ $onlyLow ? 'chip-info' : 'chip-neutral' }}">С плохими оценками</button>
        </div>
        <div style="border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface); overflow: hidden;">
            @forelse($this->rows as $s)
                <div wire:key="sv-{{ $s->id }}" style="padding: 12px 14px; display: flex; flex-direction: column; gap: 8px; font-size: 13px; {{ $loop->first ? '' : 'border-top: 1px solid var(--border);' }}">
                    <div style="display: flex; align-items: baseline; gap: 8px; flex-wrap: wrap;">
                        <b style="font-size: 14px;">{{ $s->recipient?->company_name ?? 'Запись удалена' }}</b>
                        <span style="color: var(--fg-2);">{{ $s->recipient?->contact_name }}{{ $s->recipient?->phone ? ', '.$s->recipient->phone : '' }}</span>
                        <span style="flex: 1;"></span>
                        @if($s->scan)
                            @include('partials.file-link', ['url' => route('calendar-gift.scan', ['scan' => $s->scan, 'page' => 1]), 'name' => 'Скан анкеты.jpg', 'mime' => 'image/jpeg', 'fileLabel' => 'скан'])
                        @endif
                        <span style="color: var(--fg-3);">{{ $s->created_at->format('d.m.Y H:i') }}</span>
                    </div>
                    <div style="display: flex; gap: 6px 16px; flex-wrap: wrap;">
                        @foreach(CalendarGiftSurvey::RATINGS as $key => [$title])
                            <span style="display: inline-flex; align-items: center; gap: 6px; color: var(--fg-2);">{{ $title }} @if($s->{$key})<span class="chip {{ $s->{$key}->chipClass() }}">{{ mb_strtolower($s->{$key}->label()) }}</span>@else<span style="color: var(--fg-3);">без ответа</span>@endif</span>
                        @endforeach
                    </div>
                    @foreach($s->comments() as $title => $text)
                        <div style="overflow-wrap: anywhere;"><span style="color: var(--fg-3);">{{ $title }}:</span> <span style="white-space: pre-line;">{{ $text }}</span></div>
                    @endforeach
                </div>
            @empty
                <div style="padding: 24px; text-align: center; font-size: 13px; color: var(--fg-3);">Плохих оценок нет.</div>
            @endforelse
        </div>
    @endif
</div>
