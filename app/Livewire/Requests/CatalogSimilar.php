<?php

namespace App\Livewire\Requests;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use App\Services\Catalog\CatalogHintService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Похожие в каталоге» к выбранным позициям без карточки — под списком позиций нового запроса поставщикам. Отдельным
 * отложенным запросом (lazy): поиск по смыслу занимает до секунды и не должен тормозить форму. Сам ничего не меняет:
 * «Привязать» обрабатывает форма (SupplierDispatchPanel::linkCard).
 */
class CatalogSimilar extends Component
{
    #[Locked]
    public int $requestId;

    /** @var list<int> */
    #[Locked]
    public array $itemIds = [];

    /** @return list<array{id: int, name: string, cards: list<CatalogItem>}> */
    #[Computed]
    public function rows(): array
    {
        $items = RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)->whereNull('catalog_item_id')
            ->whereIn('id', $this->itemIds)->with(['brand:id,name', 'kbCategory'])->orderBy('position')->get()->keyBy('id');
        if ($items->isEmpty()) {
            return [];
        }

        // Галочку сняли и поставили — не считаем заново; правка названия или артикула — считаем.
        $cards = app(CatalogHintService::class)->similarRemembered($items);

        return $items->map(fn (RequestItem $it) => [
            'id' => (int) $it->id, 'name' => (string) $it->parsed_name,
            'cards' => $cards[$it->id] ?? [],
        ])->filter(fn ($r) => $r['cards'] !== [])->values()->all();
    }

    public function placeholder(): string
    {
        return '<div style="padding: 10px 2px 2px; font-size: 12px; color: var(--fg-3)">Ищем похожие в каталоге…</div>';
    }

    public function render()
    {
        return view('livewire.requests.catalog-similar');
    }
}
