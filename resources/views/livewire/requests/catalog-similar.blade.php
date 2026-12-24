<div>
    @if($this->rows !== [])
        <div style="padding: 10px 2px 2px; display: flex; flex-direction: column; gap: 10px">
            <div style="font-size: 12px; color: var(--fg-3)">У этих позиций нет M-артикула — поставщикам они уйдут текстом. Похожие в каталоге, если среди них есть нужная:</div>
            @foreach($this->rows as $r)
                <div wire:key="similar-{{ $r['id'] }}" style="display: flex; flex-direction: column; gap: 4px; min-width: 0">
                    <div style="font-size: 12.5px; font-weight: 600; color: var(--fg-1)">{{ \Illuminate\Support\Str::limit($r['name'], 90) }}</div>
                    @foreach($r['cards'] as $card)
                        @include('livewire.requests._catalog-card-hint', ['card' => $card, 'itemId' => $r['id'], 'link' => "\$dispatch('supplier-link-card', { itemId: {$r['id']}, cardId: {$card->id} })"])
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
</div>
