<?php

namespace App\Livewire\Catalog;

use App\Models\CatalogItem;
use App\Models\CatalogPriceChange;
use App\Models\IqotPosition;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Полная карточка товара каталога под позицией заявки. Подключается с lazy: данные и разметка — когда карточку
 * раскрыли («📦 «название»»), а не для всех позиций сразу.
 */
class ItemCard extends Component
{
    #[Locked]
    public int $catalogItemId;

    public function mount(int $catalogItemId): void
    {
        $this->catalogItemId = $catalogItemId;
    }

    public function placeholder(): string
    {
        return '<div class="text-[12.5px] text-fg-3" style="padding:10px 4px">Загружаю карточку товара…</div>';
    }

    public function render()
    {
        $canIqot = auth()->user()?->hasAnyRole(['head_of_sales', 'director', 'admin']) ?? false;

        return view('livewire.catalog.item-card', [
            'cat' => CatalogItem::query()->find($this->catalogItemId),
            'pc' => CatalogPriceChange::query()->where('catalog_item_id', $this->catalogItemId)
                ->orderByDesc('changed_at')->orderByDesc('id')->first(),
            'iqp' => $canIqot ? IqotPosition::query()->where('catalog_item_id', $this->catalogItemId)->orderByDesc('id')->first() : null,
            'canIqot' => $canIqot,
        ]);
    }
}
