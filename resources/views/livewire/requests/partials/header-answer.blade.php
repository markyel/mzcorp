{{-- Клиент ответил на уточнение: что распознано, цитата и «применить всё». Видно с любой вкладки, пока есть неразобранное. --}}
@php
    $answers = collect();
    foreach ($items as $it) {
        if (! $it->is_active) {
            continue;
        }
        foreach ((array) ($it->quality_assessment_payload['enrichment_suggestions'] ?? []) as $sg) {
            if (is_array($sg) && ($sg['status'] ?? 'pending') === 'pending') {
                $answers->push(['item' => $it, 'sugg' => $sg]);
            }
        }
    }
    $canApply = auth()->id() === $req->assigned_user_id || auth()->user()?->hasAnyRole(['head_of_sales', 'director', 'secretary', 'admin']);
@endphp
@if($answers->isNotEmpty() && $canApply && ! $aiBannerHidden)
    @php
        $names = ['parsed_brand' => 'бренд', 'parsed_article' => 'артикул', 'parsed_qty' => 'количество'];
        $pairs = [];
        foreach ($answers->take(4) as $e) {
            [$f, $v] = [(string) ($e['sugg']['field'] ?? ''), (string) ($e['sugg']['value'] ?? '')];
            if ($v !== '' && isset($names[$f])) {
                $pairs[] = $names[$f].' '.$v;
            } elseif ($v !== '' && str_starts_with($f, 'kb:')) {
                $slot = collect(app(\App\Services\Kb\PositionSlotResolver::class)->resolve($e['item']))->firstWhere('key', $f);
                $pairs[] = mb_strtolower((string) ($slot['label'] ?? substr($f, 3))).' '.$v;
            }
        }
        $said = $answers->map(fn ($e) => trim((string) ($e['sugg']['source_quote'] ?? '')))->first(fn ($q) => $q !== '');
        $sure = (int) round($answers->avg(fn ($e) => (float) ($e['sugg']['confidence'] ?? 0)) * 100);
        $of = $answers->groupBy(fn ($e) => $e['item']->id)->count();
        $waiting = $req->status === \App\Enums\RequestStatus::AwaitingClientClarification;
        $n = $answers->count();
    @endphp
    <div class="rh-note is-info">
        <div class="rh-row">
            <div class="rh-t"><b class="rh-note-h">Клиент ответил на уточнение по {{ $of }} {{ trans_choice('позиции|позициям|позициям', $of, [], 'ru') }}</b>{{ $pairs !== [] ? ': '.implode(', ', $pairs).($n > 4 ? ' и ещё '.($n - 4) : '') : '' }}
                <p>{{ $said ? 'Из письма: «'.\Illuminate\Support\Str::limit($said, 200).'». ' : '' }}Распознано системой, уверенность {{ $sure }}%</p></div>
            <div class="rh-b">
                @if($waiting)
                    <button type="button" class="btn btn-sm rh-go" wire:click="applyAllAndProgress" wire:loading.attr="disabled" wire:target="applyAllAndProgress"
                            wire:confirm="Применить все уточнения ({{ $n }}) и перевести заявку в «В работе»?"><x-action-icon name="tick" />Применить и вернуть в работу</button>
                @else
                    <button type="button" class="btn btn-sm rh-go" wire:click="applyAllEnrichments" wire:loading.attr="disabled" wire:target="applyAllEnrichments"
                            wire:confirm="Применить все уточнения ({{ $n }})?"><x-action-icon name="tick" />Применить всё</button>
                @endif
                @if($tab !== 'items')<button type="button" class="btn btn-sm" wire:click="setTab('items')">Открыть позиции</button>@endif
                <button type="button" class="btn btn-sm" wire:click="hideAiBanner">Скрыть</button>
            </div>
        </div>
    </div>
@endif
