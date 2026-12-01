{{-- «Коротко о заявке» — рассказ для руководителя, как менеджер ответил бы на «расскажи, что с заявкой»
     (Detail::requestStory, App\Services\Request\Picture\RequestStoryService). Над «Сводкой». --}}
@php $st = $this->requestStory; @endphp
@if($st && ($st['text'] !== null || $st['stale']))
    <div class="ds-card" style="min-width: 0; overflow-wrap: anywhere;">
        <div class="ds-card-header">
            <h3>Коротко о заявке</h3>
            <span class="flex-1"></span>
            @if($st['stale'])<span class="chip chip-neutral">обновляется</span>@endif
        </div>
        @if($st['stale'])
            <div wire:poll.10s style="display: none"></div>
        @endif
        {{-- Пока пишется новый — прежний рассказ приглушён: по нему не судят о заявке (MZ2026-03728). --}}
        <div class="ds-card-body" style="font-size: 13.5px; line-height: 1.6; color: var(--fg-1); white-space: pre-line;{{ $st['stale'] && $st['text'] !== null ? ' opacity: 0.5;' : '' }}">{{ $st['text'] ?? 'Рассказ о заявке готовится — обычно несколько секунд.' }}</div>
    </div>
@endif
