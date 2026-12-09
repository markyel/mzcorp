<?php

namespace App\Observers;

use App\Models\CatalogItemSupplierChoice;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\RequestItem;
use App\Models\RequestStateChange;
use App\Services\Request\Dialog\RequestSignalRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * Сигналы заявки для теневого разбора (RequestSignalRecorder): позиции, журнал статусов, QuoteParts, выбор поставщика.
 * Запись — после коммита: откатившееся действие сигналом не становится.
 */
class RequestSignalObserver
{
    public function created(Model $m): void
    {
        $this->after(fn () => match (true) {
            $m instanceof RequestStateChange => RequestSignalRecorder::stateChange($m),
            $m instanceof RequestItem => RequestSignalRecorder::itemSaved($m, created: true),
            $m instanceof QuotePartsRfq => RequestSignalRecorder::qpRfq($m),
            $m instanceof QuotePartsOffer => RequestSignalRecorder::qpOffer($m),
            $m instanceof CatalogItemSupplierChoice => RequestSignalRecorder::supplierChosen($m),
            default => null,
        });
    }

    public function updated(Model $m): void
    {
        if ($m instanceof RequestItem) {
            // wasChanged/getOriginal — сейчас, до коммита: после него модель могут сохранить ещё раз.
            $snapshot = clone $m;
            $this->after(fn () => RequestSignalRecorder::itemSaved($snapshot, created: false));
        } elseif ($m instanceof CatalogItemSupplierChoice && $m->wasChanged(['supplier_key', 'price', 'chosen_at'])) {
            $this->after(fn () => RequestSignalRecorder::supplierChosen($m));
        }
    }

    public function deleted(Model $m): void
    {
        if ($m instanceof RequestItem) {
            $this->after(fn () => RequestSignalRecorder::itemDeleted($m));
        }
    }

    private function after(\Closure $fn): void
    {
        \Illuminate\Support\Facades\DB::afterCommit($fn);
    }
}
