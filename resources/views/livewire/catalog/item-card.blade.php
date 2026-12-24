<div>
    @if($cat)
        @include('livewire.catalog._catalog-item-detail', ['allowIqotAnalyze' => false])
    @else
        <div class="text-[12.5px] text-fg-3" style="padding:10px 4px">Товара больше нет в каталоге.</div>
    @endif
</div>
