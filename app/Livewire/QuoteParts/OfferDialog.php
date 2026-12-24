<?php

namespace App\Livewire\QuoteParts;

use App\Models\QuotePartsOffer;
use App\Models\Supplier;
use App\Models\SupplierOrganization;
use App\Services\Catalog\CatalogSearchService;
use App\Services\QuoteParts\HandmadeOfferService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Окна «Актуализации цен» (24.12.2026): «Внести цену поставщика» — без запроса через QuoteParts, и «Перенести
 * предложение» — поставщик предложил товар, который у нас в каталоге под другим M-артикулом. Отдельный компонент,
 * чтобы поиск позиции и поставщика не перерисовывал всю страницу. Готово — событие qp-offers-changed (PriceOffers).
 */
class OfferDialog extends Component
{
    public const CURRENCIES = ['RUB', 'USD', 'EUR', 'CNY'];

    /** null — закрыто, enter — внести цену, move — перенести предложение. */
    #[Locked]
    public ?string $mode = null;

    #[Locked]
    public ?int $offerId = null;

    /** Заявка, из карточки которой вносят цену. */
    #[Locked]
    public ?int $requestId = null;

    /** Выбранная позиция: M-артикул или код новой позиции T-…. */
    #[Locked]
    public ?string $sku = null;

    #[Locked]
    public ?string $positionName = null;

    #[Locked]
    public ?string $supplierKey = null;

    #[Locked]
    public ?string $supplierName = null;

    public string $positionSearch = '';

    public string $supplierSearch = '';

    public string $source = 'site';

    public string $price = '';

    public string $currency = 'RUB';

    public string $minQty = '';

    public string $leadDays = '';

    public string $kind = 'original';

    public string $brand = '';

    public string $partNumber = '';

    public string $priceDate = '';

    public string $validUntil = '';

    public string $note = '';

    #[On('qp-price-enter')]
    public function openEnter(?string $sku = null, ?int $requestId = null): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        if ($requestId !== null) {
            $request = \App\Models\Request::query()->find($requestId);
            abort_unless($request !== null && $request->isViewableBy(auth()->user()), 403);
        }
        $this->reset();
        $this->resetErrorBag();
        $this->mode = 'enter';
        $this->requestId = $requestId;
        $this->priceDate = now()->toDateString();
        $this->validUntil = now()->addDays(HandmadeOfferService::DEFAULT_VALID_DAYS)->toDateString();
        if ($sku !== null) {
            $this->pickPosition($sku);
        }
    }

    #[On('qp-offer-move')]
    public function openMove(int $offerId): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        $offer = QuotePartsOffer::query()->findOrFail($offerId);
        $this->reset();
        $this->resetErrorBag();
        $this->mode = 'move';
        $this->offerId = $offer->id;
        // Поставщик назвал артикул аналога — сразу ищем по нему.
        $this->positionSearch = QuotePartsOffer::isBlank($offer->part_number) ? '' : trim((string) $offer->part_number);
    }

    public function close(): void
    {
        $this->reset();
        $this->resetErrorBag();
    }

    #[Computed]
    public function offer(): ?QuotePartsOffer
    {
        return $this->offerId ? QuotePartsOffer::query()->with('catalogItem:id,sku,name')->find($this->offerId) : null;
    }

    /** @return Collection<int, \App\Models\CatalogItem> */
    #[Computed]
    public function positionResults(): Collection
    {
        if ($this->mode === null || $this->sku !== null || mb_strlen(trim($this->positionSearch)) < 2) {
            return collect();
        }
        $own = $this->offer?->catalog_item_id;

        return app(CatalogSearchService::class)->search($this->positionSearch, 10)->toBase()->reject(fn ($c) => $c->id === $own)->values();
    }

    /**
     * Позиции заявки, из карточки которой вносят цену, — на выбор, пока ничего не ищут.
     *
     * @return list<array{sku: string, name: string}>
     */
    #[Computed]
    public function requestPositions(): array
    {
        if ($this->mode !== 'enter' || $this->requestId === null || $this->sku !== null || trim($this->positionSearch) !== '') {
            return [];
        }

        return \App\Models\RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)->with('catalogItem:id,sku,name')
            ->orderBy('position')->orderBy('id')->get()
            ->map(fn ($i) => ['sku' => (string) ($i->catalogItem?->sku ?: $i->quoteparts_code), 'name' => (string) ($i->catalogItem?->name ?: $i->parsed_name)])
            ->filter(fn ($r) => $r['sku'] !== '')->unique('sku')->values()->all();
    }

    /**
     * Поставщики справочника по названию (нашему и из 1С), коду 1С или адресу; организация — один раз.
     *
     * @return list<array{key: string, name: string, hint: ?string}>
     */
    #[Computed]
    public function supplierResults(): array
    {
        $term = trim($this->supplierSearch);
        if ($this->mode !== 'enter' || $this->supplierKey !== null || mb_strlen($term) < 2) {
            return [];
        }
        $like = '%'.addcslashes($term, '%_\\').'%';
        $orgs = SupplierOrganization::query()->notArchived()
            ->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('onec_name', 'ilike', $like)->orWhere('onec_code', 'ilike', $like)
                ->orWhereHas('suppliers', fn ($s) => $s->where('email', 'ilike', $like)->orWhere('name', 'ilike', $like)))
            ->orderBy('name')->limit(10)->get(['id', 'name', 'qp_key', 'onec_code', 'onec_name'])
            ->map(fn (SupplierOrganization $o) => ['key' => (string) ($o->qp_key ?: 'org:'.$o->id), 'name' => (string) $o->name,
                'hint' => $o->onec_code ? '1С '.$o->onec_code.($o->onec_name && $o->onec_name !== $o->name ? ' · '.$o->onec_name : '') : 'нет кода 1С']);
        $single = Supplier::query()->whereNull('supplier_organization_id')
            ->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like))
            ->orderBy('name')->limit(5)->get(['id', 'name', 'email'])
            ->map(fn (Supplier $s) => ['key' => 'sup:'.$s->id, 'name' => (string) ($s->name ?: $s->email), 'hint' => $s->name ? $s->email : null]);

        return $orgs->toBase()->merge($single)->values()->all();
    }

    public function pickPosition(string $sku): void
    {
        $position = HandmadeOfferService::position($sku);
        if ($position === null) {
            $this->addError('sku', 'Позиция '.$sku.' не найдена.');

            return;
        }
        $this->sku = $position['sku'];
        $this->positionName = $position['name'];
        $this->resetErrorBag('sku');
    }

    public function clearPosition(): void
    {
        $this->sku = $this->positionName = null;
    }

    public function pickSupplier(string $key): void
    {
        $row = collect($this->supplierResults)->firstWhere('key', $key);
        if ($row === null) {
            return;
        }
        $this->supplierKey = $row['key'];
        $this->supplierName = $row['name'];
        // Валюта, в которой поставщик давал цену в последний раз.
        $last = (string) QuotePartsOffer::query()->where('supplier_key', $key)->whereNotNull('currency')->latest('id')->value('currency');
        if (in_array($last, self::CURRENCIES, true)) {
            $this->currency = $last;
        }
        $this->resetErrorBag('supplierKey');
    }

    public function clearSupplier(): void
    {
        $this->supplierKey = $this->supplierName = null;
    }

    public function save(HandmadeOfferService $service): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        $this->mode === 'move' ? $this->saveMove($service) : $this->saveEnter($service);
    }

    private function saveMove(HandmadeOfferService $service): void
    {
        $this->validate(['sku' => 'required', 'kind' => 'required|in:'.implode(',', array_keys(QuotePartsOffer::KINDS))], ['sku.required' => 'Выберите позицию, на которую перенести.']);
        $to = \App\Models\CatalogItem::query()->where('sku', $this->sku)->first();
        if ($to === null) {
            $this->addError('sku', 'Перенести можно только на позицию каталога.');

            return;
        }
        try {
            $service->move(QuotePartsOffer::query()->findOrFail($this->offerId), $to, $this->kind, auth()->user());
        } catch (\DomainException $e) {
            $this->addError('sku', $e->getMessage());

            return;
        }
        $this->finish('Предложение перенесено на '.$to->sku.'. Найти позицию — поиском по артикулу.');
    }

    private function saveEnter(HandmadeOfferService $service): void
    {
        foreach (['price', 'minQty', 'leadDays'] as $field) {
            $this->$field = str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim($this->$field));
        }
        $data = $this->validate([
            'sku' => 'required', 'supplierKey' => 'required',
            'source' => 'required|in:'.implode(',', array_keys(QuotePartsOffer::ENTERED_SOURCES)),
            'price' => 'required|numeric|gt:0|max:100000000', 'currency' => 'required|in:'.implode(',', self::CURRENCIES),
            'minQty' => 'nullable|numeric|gt:0|max:1000000', 'leadDays' => 'nullable|integer|min:0|max:1000',
            'kind' => 'required|in:'.implode(',', array_keys(QuotePartsOffer::KINDS)),
            'brand' => 'nullable|string|max:100', 'partNumber' => 'nullable|string|max:100',
            'priceDate' => 'required|date|before_or_equal:today', 'validUntil' => 'required|date|after_or_equal:today',
            'note' => 'nullable|string|max:1000',
        ], [
            'sku.required' => 'Выберите позицию.', 'supplierKey.required' => 'Выберите поставщика из справочника.',
            'price.*' => 'Цена — число больше нуля, например 746,64.', 'minQty.*' => 'Количество — число больше нуля.', 'leadDays.*' => 'Срок — целое число дней.',
            'priceDate.*' => 'Дата цены — не позже сегодняшней.', 'validUntil.*' => 'Срок действия — сегодня или позже.',
        ]);
        $position = HandmadeOfferService::position((string) $this->sku);
        if ($position === null) {
            $this->addError('sku', 'Позиция '.$this->sku.' не найдена.');

            return;
        }
        try {
            $service->enter($position['sku'], $position['cid'], (string) $this->supplierKey, [
                'source' => $data['source'], 'price' => (float) $data['price'], 'currency' => $data['currency'], 'kind' => $data['kind'],
                'brand' => $data['brand'], 'part_number' => $data['partNumber'],
                'min_qty' => $data['minQty'] !== '' && $data['minQty'] !== null ? (float) $data['minQty'] : null,
                'lead_time_days' => $data['leadDays'] !== '' && $data['leadDays'] !== null ? (int) $data['leadDays'] : null,
                'price_date' => Carbon::parse($data['priceDate'])->toDateString(), 'valid_until' => Carbon::parse($data['validUntil'])->toDateString(),
                'note' => $data['note'],
            ], auth()->user(), $this->requestId);
        } catch (\DomainException $e) {
            $this->addError('price', $e->getMessage());

            return;
        }
        $this->finish($position['sku'].': цена «'.$this->supplierName.'» внесена. Дальше — «Закупаем здесь» и «+ В выгрузку».');
    }

    private function finish(string $toast): void
    {
        $this->close();
        $this->dispatch('qp-offers-changed');
        $this->dispatch('toast', type: 'success', message: $toast);
    }

    public function render()
    {
        return view('livewire.quoteparts.offer-dialog');
    }
}
