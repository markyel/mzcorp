<?php

namespace App\Livewire\QuoteParts;

use App\Services\QuoteParts\QuotePartsClient;
use App\Services\QuoteParts\QuotePartsPilot;
use App\Services\QuoteParts\QuotePartsPriceService;
use App\Services\QuoteParts\QuotePartsRfqService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * Вкладка «Прайсы поставщиков» раздела QuoteParts: что поставщики загрузили в своём кабинете — принятые цены,
 * строки на проверку и прайсы, которые поставщик не подтвердил. До 23.12.2026 жила в «Снабжении» (логика та же,
 * перенесена без изменений): поставщик работает через QuoteParts — и прайс его ищут здесь.
 */
class PriceLists extends Component
{
    /** Открытый прайс во вкладке «Прайсы поставщиков». */
    #[Url(as: 'pl')]
    public ?int $openPriceList = null;

    /** @var array<int|string, string> строка прайса => M-артикул, если это другая наша позиция */
    public array $priceRowCode = [];

    #[Computed]
    public function quotePartsPriceLists(): array
    {
        if (! QuotePartsPilot::canConverse(auth()->user())) {
            return [];
        }
        try {
            $lists = app(QuotePartsClient::class)->priceLists();
            $names = app(QuotePartsRfqService::class)->supplierNames([(object) ['snapshot' => ['suppliers' => array_map(fn ($l) => ['external_id' => $l['supplier'] ?? null], $lists)]]]);

            return array_map(fn ($l) => $l + ['supplier_name' => $names[$l['supplier'] ?? ''] ?? null], $lists);
        } catch (Throwable $e) {
            return [['error' => mb_substr($e->getMessage(), 0, 200)]];
        }
    }

    #[Computed]
    public function quotePartsPriceList(): ?array
    {
        if ($this->openPriceList === null || ! QuotePartsPilot::canConverse(auth()->user())) {
            return null;
        }
        try {
            return app(QuotePartsClient::class)->priceList($this->openPriceList);
        } catch (Throwable) {
            return null;
        }
    }

    public function acceptPriceRow(int $rowId, QuotePartsPriceService $prices): void
    {
        $code = trim((string) ($this->priceRowCode[$rowId] ?? '')) ?: null;
        try {
            $prices->accept((int) $this->openPriceList, $rowId, $code ? strtoupper($code) : null, auth()->user());
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: mb_substr($e->getMessage(), 0, 300));

            return;
        }
        unset($this->quotePartsPriceList, $this->quotePartsPriceLists, $this->priceRowCode[$rowId]);
        $this->dispatch('toast', type: 'success', message: 'Цена принята — оффер записан.');
    }

    public function rejectPriceRow(int $rowId, QuotePartsPriceService $prices): void
    {
        try {
            $prices->reject((int) $this->openPriceList, $rowId, auth()->user());
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: mb_substr($e->getMessage(), 0, 300));

            return;
        }
        unset($this->quotePartsPriceList, $this->quotePartsPriceLists);
    }

    public function render()
    {
        return view('livewire.quoteparts.price-lists');
    }
}
