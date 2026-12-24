<?php

namespace App\Services\QuoteParts;

use App\Models\CatalogItemSupplierChoice;
use App\Models\PricePosition;
use App\Models\QuotePartsOffer;
use App\Models\SupplierOrganization;
use App\Models\User;
use App\Services\Supplier\SupplierKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * НДС к ценам российского поставщика при выгрузке в 1С (24.12.2026, заказчик): поставщик работает с НДС, а цену называет
 * без него. Решение — о поставщике: отмечают один раз на любом его предложении, и ко всем его рублёвым ценам, о которых
 * сказано «цена без НДС», прибавляется ставка; цены «с НДС» и те, где про НДС не сказано, не меняются. Кто работает без
 * НДС (ИП на упрощёнке), остаётся как есть.
 *
 * Ставка записывается в предложение (vat_percent): цена для 1С, сравнение и выбор считаются из одной строки, без
 * обращений к карточке поставщика на каждое предложение.
 */
class SupplierVatService
{
    public function __construct(private readonly SupplierKeys $suppliers) {}

    public static function rate(): float
    {
        return (float) app_setting('tax.vat_percent', config('services.tax.vat_percent'));
    }

    /** Какую ставку прибавить к цене предложения; null — не прибавлять. Ставку, которую назвал поставщик, берём его. */
    public function percentFor(QuotePartsOffer $offer): ?float
    {
        if (! $offer->isQuotedWithoutVat() || ! $this->isOn((string) $offer->supplier_key)) {
            return null;
        }

        return $offer->statedVatPercent() ?? self::rate();
    }

    public function isOn(string $supplierKey): bool
    {
        return $supplierKey !== '' && (bool) $this->suppliers->organization($supplierKey)?->vat_on_export;
    }

    /**
     * Включить или снять «прибавлять НДС при выгрузке» у поставщика: пересчитываются все его действующие предложения,
     * цена уже выбранных к закупке и отметка «выгружено» — в 1С ушла прежняя цена. Завершённые позиции не открываются.
     *
     * @return int у скольких предложений изменилась цена для 1С
     */
    public function set(string $supplierKey, bool $on, User $by): int
    {
        $org = $this->suppliers->organization($supplierKey);
        if ($org === null) {
            throw new \DomainException('Поставщика нет в справочнике — настройку сохранить негде.');
        }
        $changed = DB::transaction(function () use ($org, $supplierKey, $on) {
            SupplierOrganization::query()->whereKey($org->id)->update(['vat_on_export' => $on]);
            $org->vat_on_export = $on;
            $changed = QuotePartsOffer::query()->with('catalogItem:id,sku')->where('supplier_key', $supplierKey)->usable()->get()
                ->filter(function (QuotePartsOffer $o) {
                    $before = $o->exportPrice();
                    $o->vat_percent = $this->percentFor($o);
                    $o->save();

                    return $o->exportPrice() !== $before;
                });
            $this->refreshChoices($changed);

            return $changed;
        });
        Log::info('Supplier VAT on export changed', ['organization_id' => $org->id, 'supplier_key' => $supplierKey, 'on' => $on, 'offers' => $changed->pluck('id')->all(), 'by' => $by->id]);

        return $changed->count();
    }

    /** @param  \Illuminate\Support\Collection<int, QuotePartsOffer>  $offers */
    private function refreshChoices(\Illuminate\Support\Collection $offers): void
    {
        if ($offers->isEmpty()) {
            return;
        }
        $byId = $offers->keyBy('id');
        foreach (CatalogItemSupplierChoice::query()->where('source', 'quoteparts')->whereIn('offer_ref', $byId->keys())->get() as $choice) {
            $choice->forceFill(['price' => $byId[(int) $choice->offer_ref]->exportPrice()])->save();
        }
        PricePosition::query()->whereIn('sku', $offers->map(fn (QuotePartsOffer $o) => (string) ($o->catalogItem?->sku ?? $o->sku))->unique()->values())
            ->whereNull('closed_at')->whereNotNull('exported_at')->update(['exported_at' => null]);
    }
}
