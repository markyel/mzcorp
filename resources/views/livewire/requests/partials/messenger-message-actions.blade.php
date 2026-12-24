{{-- Что сделать с репликой клиента: $m — MessengerMessage, $canSplitMessages — менять заявку можно. --}}
@if($canSplitMessages && $m->isClientReply())
    @php $made = \App\Services\Bot\MessengerItemService::itemIds($m); @endphp
    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 6px;">
        @if($made !== [])
            <span style="font-size: 11px; color: var(--fg-3);">Позиций из сообщения: {{ count($made) }}</span>
        @else
            <button type="button" class="btn btn-sm" style="height: 24px; padding: 0 8px; font-size: 11.5px" x-data="{ busy: false }" x-bind:disabled="busy" x-on:click="busy = true; setTimeout(() => busy = false, 20000); $dispatch('messenger-to-items', { messageId: {{ $m->id }} })"
                    title="Разобрать сообщение и добавить деталь в позиции этой заявки"><x-action-icon name="plus" size="13" /><span x-text="busy ? 'Читаю сообщение…' : 'В позиции'">В позиции</span></button>
        @endif
        <button type="button" class="btn btn-sm" style="height: 24px; padding: 0 8px; font-size: 11.5px" x-data x-on:click="$dispatch('open-split-dialog', { messageId: {{ $m->id }} })"
                title="Клиент просит о другом — вынести сообщение в новую заявку"><x-action-icon name="split" size="13" />В новую заявку</button>
    </div>
@endif
