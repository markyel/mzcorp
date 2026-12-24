{{-- Черновик письма с вопросами клиенту — полоса внизу вкладки «Позиции». Сами вопросы пишут у позиций (PositionPanel);
     здесь — общий вопрос, как увидит клиент, и кнопка письма. --}}
<div class="mt-3 sticky bottom-0 z-20" wire:key="clarification-panel-{{ $requestId }}">
    @php
        $pending = $this->pendingCount;
        $perItemNonEmpty = collect($perItem)->filter(fn ($q) => trim((string) $q) !== '')->mapWithKeys(fn ($q, $id) => [(int) $id => $q]);
        $_unlinked = $items->whereNull('catalog_item_id')->count();
    @endphp

    @if($canCompose)
    @if($expanded)
        <div class="ds-card" style="margin-bottom: 8px; box-shadow: var(--shadow-md); max-height: 62vh; overflow: auto">
            <div class="ds-card-body" style="display: flex; flex-direction: column; gap: 14px">
                <div>
                    <label class="pos-lab" for="clar-general-{{ $requestId }}">Общий вопрос, не про одну позицию</label>
                    <textarea id="clar-general-{{ $requestId }}" wire:model.live.debounce.500ms="generalQuestion" rows="2" maxlength="2000" class="pos-in"
                              placeholder="Например: уточните, пожалуйста, бренд оборудования и серию лифта"></textarea>
                    @error('generalQuestion')<div class="pos-err">{{ $message }}</div>@enderror
                </div>

                @if($perItemNonEmpty->isNotEmpty())
                    <div>
                        <div class="pos-lab">Вопросы по позициям</div>
                        @foreach($items as $item)
                            @continue(! $perItemNonEmpty->has($item->id))
                            <div wire:key="clar-q-{{ $item->id }}" style="display: flex; gap: 12px; padding: 8px 0; border-top: 1px solid var(--border); font-size: 13px; line-height: 1.4">
                                <span class="tnum" style="width: 24px; flex: none; color: var(--fg-2)">{{ $item->position }}</span>
                                <div style="flex: 1; min-width: 0">
                                    <div style="font-weight: 500; color: var(--fg-1)">{{ $item->parsed_name ?: '(без названия)' }}</div>
                                    <div style="white-space: pre-line; color: var(--fg-2)">{{ $perItemNonEmpty[$item->id] }}</div>
                                </div>
                                <button type="button" wire:click="clearItemQuestion({{ $item->id }})" class="pos-link" style="flex: none; align-self: flex-start">Убрать</button>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if($pending > 0)
                    <div>
                        <div class="pos-lab">Так увидит клиент</div>
                        <div style="white-space: pre-wrap; font-size: 13px; line-height: 1.5; padding: 12px; border: 1px solid var(--border); border-radius: 6px; background: var(--bg-app); color: var(--fg-1)">{{ $this->previewBody }}</div>
                    </div>
                @endif
            </div>
        </div>
    @endif

    <div class="ds-card" style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 8px 16px; font-size: 13px; box-shadow: var(--shadow-md)">
        @if($pending > 0)
            <span class="tnum" style="font-weight: 600; color: var(--fg-1)">Вопросов клиенту: {{ $pending }}</span>
        @else
            <span style="color: var(--fg-2)">Вопросов клиенту пока нет — их задают в раскрытой позиции</span>
        @endif
        <span class="flex-1"></span>
        @if($_unlinked > 0)
            <button type="button" wire:click="addTypicalForUnmatched" wire:loading.attr="disabled" wire:target="addTypicalForUnmatched" class="btn btn-sm"
                    title="К каждой позиции без карточки и без вопроса — что обычно спрашивают по такой детали">Добавить типовые вопросы</button>
        @endif
        <button type="button" wire:click="toggle" class="btn btn-sm">{{ $expanded ? 'Свернуть' : ($pending > 0 ? 'Предпросмотр' : 'Общий вопрос') }}</button>
        @if($pending > 0)
            <button type="button" wire:click="formLetter" class="btn btn-sm btn-primary" wire:loading.attr="disabled" wire:target="formLetter" title="Соберёт черновик письма — проверите и отправите сами">
                <span wire:loading.remove wire:target="formLetter">Письмо клиенту</span>
                <span wire:loading wire:target="formLetter">Собираю…</span>
            </button>
        @endif
    </div>
    @endif
</div>
