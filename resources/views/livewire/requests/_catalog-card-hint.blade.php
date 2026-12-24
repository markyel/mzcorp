{{-- Карточка каталога, предложенная позиции без M-артикула: $card, $itemId, $link — как привязать (выражение для wire:click). --}}
<div wire:key="hint-{{ $itemId }}-{{ $card->id }}" style="display: flex; align-items: center; gap: 8px; min-width: 0">
    <span class="mono" style="font-size: 12px; font-weight: 600; color: var(--fg-1); flex: none">{{ $card->sku }}</span>
    <span style="font-size: 12.5px; color: var(--fg-1); min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap" title="{{ $card->name }}{{ $card->brand_article ? ' · '.$card->brand_article : '' }}">{{ $card->name }}</span>
    @if($card->photo_url)
        <a href="#" style="font-size: 11.5px; color: var(--sky-700); flex: none"
           x-on:click.prevent="$dispatch('open-image', {{ \Illuminate\Support\Js::from(['src' => \App\Services\Catalog\CatalogPhotoCache::proxyUrl((int) $card->id, $card->photo_url), 'name' => $card->sku.' · '.$card->name]) }})">фото</a>
    @endif
    <button type="button" class="btn btn-xs" style="flex: none" wire:click="{{ $link }}" wire:loading.attr="disabled"
            title="Поставить позиции этот M-артикул — запрос уйдёт по нему">Привязать</button>
</div>
