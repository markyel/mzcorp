<?php

namespace App\Services\Procurement;

use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\RequestItem;
use App\Models\SupplierInquiryItem;

/**
 * Отпечаток того, что показывает вкладка «Поставщики» заявки: предложения и фото по её позициям, запросы QuoteParts
 * (ответы, вопросы, переписка), ответы на письма рассылки. Изменился — открытую вкладку пора обновить
 * (Livewire SupplierNewsWatch). Считается часто, поэтому только лёгкие выборки, без сборки самой вкладки.
 */
class RequestSupplierNews
{
    public function version(int $requestId): string
    {
        $items = RequestItem::query()->where('request_id', $requestId)->where('is_active', true)->with('catalogItem:id,sku')->get();
        $skus = $items->flatMap(fn (RequestItem $i) => [(string) $i->catalogItem?->sku, (string) $i->quoteparts_code])
            ->concat(array_keys(RequestSupplierOverview::previousSkus($items)))->filter()->unique()->values()->all();

        $offers = QuotePartsOffer::query()->toBase()
            ->where(fn ($q) => $q->where('request_id', $requestId)->orWhereIn('sku', $skus)->orWhereIn('moved_from_sku', $skus))
            ->selectRaw('count(*) as n, sum(photos) as photos, max(updated_at) as at')->first();
        $letters = SupplierInquiryItem::query()->toBase()->whereIn('request_item_id', $items->modelKeys())
            ->selectRaw('count(*) as n, max(updated_at) as at')->first();
        // Снимок, а не updated_at: плановый синк переписывает запрос каждые 10 минут, даже когда ничего не изменилось.
        $rfqs = QuotePartsRfq::query()->toBase()->where('request_id', $requestId)->orderBy('id')->pluck('snapshot', 'id');

        return md5(json_encode([$offers, $letters]).$rfqs->map(fn ($s, $id) => $id.':'.md5((string) $s))->implode('|'));
    }
}
