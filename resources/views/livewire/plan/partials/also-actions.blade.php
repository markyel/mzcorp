{{-- «Ещё по заявке»: остальные наши действия по заявке, кроме главного шага, — каждое со своим основанием и кнопкой
     (RequestNextStepRules: also; PlanBoard). Ожидает $alsoList — список {verb, why, button, tab, url}; $alsoInCard —
     в карточке заявки кнопка переключает вкладку (setTab), иначе открывает заявку на нужной вкладке. --}}
@if(($alsoList ?? []) !== [])
    <div style="display: flex; flex-direction: column; gap: 0; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; min-width: 0;">
        <div style="padding: 8px 12px; font-size: 12px; font-weight: 600; color: var(--fg-3); background: var(--bg-surface-2, var(--bg-app));">
            Ещё по заявке · {{ count($alsoList) }}
        </div>
        @foreach($alsoList as $i => $a)
            <div style="display: flex; gap: 10px; align-items: flex-start; flex-wrap: wrap; padding: 10px 12px; {{ $i > 0 ? 'border-top: 1px solid var(--border-subtle);' : '' }}">
                <div style="flex: 1 1 260px; min-width: 0;">
                    <div style="font-size: 13.5px; font-weight: 600; color: var(--fg-1);">{{ $a['verb'] }}</div>
                    @if($a['why'] !== '')
                        <div style="font-size: 12.5px; color: var(--fg-2); line-height: 1.45; white-space: pre-line; overflow-wrap: anywhere;">{{ $a['why'] }}</div>
                    @endif
                </div>
                @if($alsoInCard ?? false)
                    <button type="button" class="btn btn-sm" wire:click="setTab(@js($a['tab']))">{{ $a['button'] }}</button>
                @else
                    <a href="{{ $a['url'] }}" class="btn btn-sm">{{ $a['button'] }}</a>
                @endif
            </div>
        @endforeach
    </div>
@endif
