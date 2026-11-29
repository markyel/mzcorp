<?php

namespace App\Observers;

use App\Jobs\Request\BuildRequestPictureJob;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * События заявки, которые не поднимают RequestActivityService::touch, но меняют картину: оплата счёта (импорт из 1С),
 * разбор нашего КП/счёта, цена QuoteParts, ответ поставщика. Регистрируется на Invoice, OutboundQuote, QuotePartsOffer,
 * SupplierOffer (AppServiceProvider).
 */
class RequestPictureObserver
{
    public function saved(Model $model): void
    {
        try {
            $requestId = $model->getAttribute('request_id')
                ?? ($model->getAttribute('supplier_inquiry_id')
                    ? DB::table('supplier_inquiries')->where('id', $model->getAttribute('supplier_inquiry_id'))->value('related_request_id')
                    : null);
            if ($requestId) {
                BuildRequestPictureJob::dispatchFor((int) $requestId);
            }
        } catch (\Throwable $e) {
            Log::warning('RequestPictureObserver: dispatch failed', ['model' => $model::class, 'id' => $model->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
