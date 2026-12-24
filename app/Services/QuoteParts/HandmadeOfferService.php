<?php

namespace App\Services\QuoteParts;

use App\Models\CatalogItem;
use App\Models\CatalogItemSupplierChoice;
use App\Models\PriceDraftSku;
use App\Models\PricePosition;
use App\Models\QuotePartsOffer;
use App\Models\User;
use App\Services\Procurement\PriceExportService;
use App\Services\Supplier\SupplierKeys;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Предложения «Актуализации цен», к которым приложил руку снабженец (24.12.2026, заказчик):
 *  - move() — поставщик на запрос по одной позиции предложил аналог или замену, а этот товар есть у нас в каталоге под
 *    своим M-артикулом: предложение переходит на ту позицию — со сравнением, «Закупаем здесь» и выгрузкой в 1С там;
 *  - enter() — цена поставщика без запроса через QuoteParts: с его сайта, из запроса мимо QuoteParts, дана ранее.
 * Дальше это обычные предложения позиции. В QuoteParts ничего не пишем: там только то, что сказал сам поставщик.
 */
class HandmadeOfferService
{
    /** Сколько дней действует внесённая цена, если срок не указан, — как у цены без срока в QuoteParts. */
    public const DEFAULT_VALID_DAYS = 90;

    /**
     * Перенести предложение на другую позицию каталога. $kind — чем товар поставщика приходится новой позиции: обычно
     * это она сама (original).
     */
    public function move(QuotePartsOffer $offer, CatalogItem $to, string $kind, User $by): QuotePartsOffer
    {
        if (! array_key_exists($kind, QuotePartsOffer::KINDS)) {
            throw new \DomainException('Укажите, что это для новой позиции: оригинал, аналог, копия…');
        }
        if ((int) $offer->catalog_item_id === (int) $to->id) {
            throw new \DomainException('Предложение уже у позиции '.$to->sku.'.');
        }
        if ($offer->isEntered()) {
            throw new \DomainException('Цена внесена вручную — уберите её и внесите у нужной позиции.');
        }
        if (! $offer->isUsable()) {
            throw new \DomainException('Предложение устарело — переносить нечего.');
        }
        // Перенесли обратно на исходную позицию — это отмена переноса.
        if ($offer->isMoved() && $offer->moved_from_catalog_item_id !== null && (int) $offer->moved_from_catalog_item_id === (int) $to->id) {
            return $this->moveBack($offer, $by);
        }

        DB::transaction(function () use ($offer, $to, $kind, $by) {
            $this->forgetChoice($offer);
            $offer->forceFill([
                // Второй перенос (ошиблись позицией) — исходная позиция прежняя.
                'moved_from_sku' => $offer->isMoved() ? $offer->moved_from_sku : $offer->sku,
                'moved_from_catalog_item_id' => $offer->isMoved() ? $offer->moved_from_catalog_item_id : $offer->catalog_item_id,
                'moved_from_kind' => $offer->isMoved() ? $offer->moved_from_kind : ($offer->kind ?? 'original'),
                'moved_at' => now(), 'moved_by_user_id' => $by->id,
                'sku' => $to->sku, 'catalog_item_id' => $to->id, 'kind' => $kind,
                'review_status' => $kind === 'original' ? null : QuotePartsOffer::REVIEW_PENDING,
                'reviewed_by_user_id' => null, 'reviewed_at' => null,
                // Поправленный комментарий и «Игнорировать» — о прежней позиции.
                'export_comment' => null, 'export_comment_by_user_id' => null,
                'ignored_at' => null, 'ignored_by_user_id' => null,
            ])->save();
        });
        Log::info('QuoteParts offer moved', ['offer_id' => $offer->id, 'from' => $offer->moved_from_sku, 'to' => $to->sku, 'kind' => $kind, 'by' => $by->id]);

        return $offer;
    }

    /** Отменить перенос: предложение снова у позиции, на запрос по которой оно пришло. */
    public function moveBack(QuotePartsOffer $offer, User $by): QuotePartsOffer
    {
        if (! $offer->isMoved()) {
            throw new \DomainException('Предложение не переносили.');
        }
        DB::transaction(function () use ($offer) {
            $this->forgetChoice($offer);
            $kind = $offer->moved_from_kind ?? 'original';
            $offer->forceFill([
                'sku' => $offer->moved_from_sku, 'catalog_item_id' => $offer->moved_from_catalog_item_id, 'kind' => $kind,
                'review_status' => $kind === 'original' ? null : QuotePartsOffer::REVIEW_PENDING,
                'reviewed_by_user_id' => null, 'reviewed_at' => null,
                'export_comment' => null, 'export_comment_by_user_id' => null,
                'ignored_at' => null, 'ignored_by_user_id' => null,
                'moved_at' => null, 'moved_by_user_id' => null, 'moved_from_sku' => null, 'moved_from_catalog_item_id' => null, 'moved_from_kind' => null,
            ])->save();
        });
        Log::info('QuoteParts offer moved back', ['offer_id' => $offer->id, 'sku' => $offer->sku, 'by' => $by->id]);

        return $offer;
    }

    /**
     * Внести цену поставщика по позиции: $sku — M-артикул карточки или код новой позиции T-….
     *
     * Прежняя внесённая вручную цена того же поставщика на тот же товар заменяется; предложения, пришедшие через
     * QuoteParts, не трогаем — это слова поставщика.
     *
     * @param  array{source: string, price: float, currency: string, kind?: ?string, brand?: ?string, part_number?: ?string,
     *     min_qty?: ?float, lead_time_days?: ?int, price_date?: ?string, valid_until?: ?string, note?: ?string}  $data
     */
    public function enter(string $sku, ?int $catalogItemId, string $supplierKey, array $data, User $by, ?int $requestId = null): QuotePartsOffer
    {
        $price = (float) ($data['price'] ?? 0);
        if ($price <= 0 || $price > 100000000) {
            throw new \DomainException('Цена — больше нуля.');
        }
        if (! array_key_exists($data['source'] ?? '', QuotePartsOffer::ENTERED_SOURCES)) {
            throw new \DomainException('Укажите, откуда цена.');
        }
        $kind = ($data['kind'] ?? null) ?: 'original';
        if (! array_key_exists($kind, QuotePartsOffer::KINDS)) {
            throw new \DomainException('Неизвестный вид предложения.');
        }
        $supplier = app(SupplierKeys::class)->names([$supplierKey])->get($supplierKey);
        if ($supplier === null) {
            throw new \DomainException('Поставщик не найден в справочнике.');
        }
        // Дата цены: сегодня — сейчас, иначе полдень того дня (чтобы дата не съехала при переводе часового пояса).
        $date = empty($data['price_date']) ? now() : Carbon::parse($data['price_date']);
        $date = $date->isToday() ? now() : $date->copy()->startOfDay()->addHours(12);
        if ($date->isFuture()) {
            throw new \DomainException('Дата цены — не позже сегодняшней.');
        }
        $validUntil = empty($data['valid_until']) ? now()->addDays(self::DEFAULT_VALID_DAYS) : Carbon::parse($data['valid_until']);
        if ($validUntil->copy()->startOfDay()->lt(now()->startOfDay())) {
            throw new \DomainException('Срок действия цены уже прошёл.');
        }
        $text = fn (string $field, int $max) => mb_substr(trim((string) ($data[$field] ?? '')), 0, $max) ?: null;
        $minQty = max(1.0, (float) ($data['min_qty'] ?? 1));

        $offer = DB::transaction(function () use ($sku, $catalogItemId, $supplierKey, $supplier, $data, $by, $requestId, $price, $kind, $date, $validUntil, $text, $minQty) {
            $offer = new QuotePartsOffer;
            $offer->forceFill([
                'remote_id' => null, 'entered_by_user_id' => $by->id, 'source_type' => $data['source'],
                'sku' => $sku, 'catalog_item_id' => $catalogItemId, 'request_id' => $requestId,
                'supplier_key' => $supplierKey, 'supplier_name' => mb_substr($supplier, 0, 255),
                'price' => $price, 'currency' => mb_strtoupper((string) $data['currency']), 'tiers' => [['min_qty' => $minQty, 'price' => $price]],
                'kind' => $kind, 'brand' => $kind === 'original' ? null : $text('brand', 100), 'part_number' => $kind === 'original' ? null : $text('part_number', 100),
                'review_status' => $kind === 'original' ? null : QuotePartsOffer::REVIEW_PENDING,
                'lead_time_days' => ($data['lead_time_days'] ?? null) !== null ? (int) $data['lead_time_days'] : null,
                'note' => $text('note', 1000), 'valid_until' => $validUntil->toDateString(),
                'status' => 'active', 'superseded' => false, 'remote_updated_at' => $date, 'photos' => 0,
            ]);
            $variant = PriceExportService::variantKey($offer);
            $earlier = QuotePartsOffer::query()->whereNull('remote_id')->where('sku', $sku)->where('supplier_key', $supplierKey)->where('superseded', false)->get()
                ->filter(fn (QuotePartsOffer $o) => PriceExportService::variantKey($o) === $variant);
            $offer->vat_percent = app(SupplierVatService::class)->percentFor($offer);
            $offer->save();
            foreach ($earlier as $o) {
                $this->forgetChoice($o);
                $o->forceFill(['superseded' => true])->save();
            }

            return $offer;
        });
        Log::info('Supplier price entered by hand', ['offer_id' => $offer->id, 'sku' => $sku, 'supplier' => $supplierKey, 'price' => $price, 'currency' => $offer->currency, 'source' => $offer->source_type, 'by' => $by->id]);

        return $offer;
    }

    /** Убрать внесённую вручную цену (ошиблись): не действует, выбор снят. Строка остаётся в истории. */
    public function withdraw(QuotePartsOffer $offer, User $by): void
    {
        if (! $offer->isEntered()) {
            throw new \DomainException('Убрать можно только цену, внесённую вручную; предложение поставщика — «Игнорировать».');
        }
        DB::transaction(function () use ($offer) {
            $this->forgetChoice($offer);
            $offer->forceFill(['status' => QuotePartsOffer::STATUS_WITHDRAWN, 'review_status' => null])->save();
        });
        Log::info('Supplier price entered by hand withdrawn', ['offer_id' => $offer->id, 'sku' => $offer->sku, 'by' => $by->id]);
    }

    /**
     * Позиция по M-артикулу или коду T-…: M-артикул — из каталога, T-… — код новой позиции (с карточкой, если привязана).
     *
     * @return array{sku: string, cid: ?int, name: ?string}|null
     */
    public static function position(string $sku): ?array
    {
        $item = CatalogItem::query()->where('sku', $sku)->first(['id', 'sku', 'name']);
        if ($item === null && str_starts_with($sku, 'T-')) {
            $cid = PriceDraftSku::query()->where('draft_code', $sku)->value('catalog_item_id');
            $item = $cid ? CatalogItem::query()->find($cid, ['id', 'sku', 'name']) : null;
            if ($item === null) {
                return ['sku' => $sku, 'cid' => null, 'name' => \App\Models\RequestItem::query()->where('quoteparts_code', $sku)->whereNotNull('parsed_name')->orderBy('id')->value('parsed_name')];
            }
        }

        return $item === null ? null : ['sku' => (string) $item->sku, 'cid' => (int) $item->id, 'name' => $item->name];
    }

    /** Предложение было выбрано «Закупаем здесь» — выбор снят, позиция уходит из списка выгрузки (как clearChoice). */
    private function forgetChoice(QuotePartsOffer $offer): void
    {
        $deleted = CatalogItemSupplierChoice::query()->where('source', 'quoteparts')->where('offer_ref', $offer->id)->delete();
        if ($deleted === 0) {
            return;
        }
        $skus = array_filter([(string) $offer->sku, (string) $offer->catalogItem?->sku]);
        PricePosition::query()->whereIn('sku', $skus)
            ->update(['in_export_at' => null, 'in_export_by_user_id' => null, 'exported_at' => null]);
    }
}
