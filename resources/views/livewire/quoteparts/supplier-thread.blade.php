{{-- Окно переписки с поставщиком (SupplierThread). Стили pa-* — из _po-styles страницы. Escape закрывает окно, только
     когда поверх него нет просмотрщика вложений. --}}
<div>
    @if($mode !== null)
        <div class="pa-modal" x-data
             x-on:keydown.escape.window="if (document.elementFromPoint(window.innerWidth / 2, window.innerHeight / 2)?.closest('.pa-modal') === $el) $wire.close()">
            <div class="pa-dialog" style="max-width: 860px" role="dialog" aria-modal="true" aria-label="Переписка с поставщиком" wire:key="st-{{ $mode }}-{{ $rfqId }}-{{ $supplierKey }}-{{ $inquiryId }}-{{ $offerId }}">
                <div class="pa-pop-head">
                    <h3>Переписка с поставщиком @if($sku)<span class="mono" style="font-weight: 500; color: var(--fg-3)">· {{ $sku }}</span>@endif</h3>
                    <span style="flex: 1"></span>
                    @if($mode === 'rfq')<span class="pa-meta" wire:loading wire:target="sync">обновляем…</span>@endif
                    <button type="button" class="pa-pop-x" wire:click="close" title="Закрыть" aria-label="Закрыть">✕</button>
                </div>

                @if($mode === 'rfq' && $this->rfq)
                    <div wire:init="sync">
                        @if($this->rfq->status !== 'open')
                            <div class="pa-note" style="margin-bottom: 8px">Срок запроса вышел, QuoteParts его закрыл. Написать можно: ответ поставщика с ценой станет предложением как обычно.</div>
                        @endif
                        @include('livewire.quote-parts._rfq-dialog', ['rfq' => $this->rfq, 'supplierNames' => app(\App\Services\QuoteParts\QuotePartsRfqService::class)->supplierNames([$this->rfq]), 'refreshAction' => 'refreshQuotePartsRfq', 'onlySupplier' => $supplierKey])
                    </div>
                @elseif($mode === 'supplier' && $this->supplier)
                    <div class="pa-meta">Предложение не по запросу — уточнить можно обращением к поставщику через QuoteParts.</div>
                    <livewire:suppliers.quote-parts-conversations :supplier="$this->supplier" :key="'st-conv-'.$this->supplier->id" />
                @elseif($mode === 'supplier')
                    <div class="pa-meta">Поставщик не найден в справочнике — написать ему из mzCorp нельзя.</div>
                @elseif($mode === 'mail')
                    @include('livewire.quoteparts._po-mail-thread', ['inquiryId' => $inquiryId, 'requestId' => $this->inquiry?->related_request_id, 'requestCode' => $this->inquiry?->relatedRequest?->internal_code])
                @else
                    <div class="pa-meta">Запрос не найден.</div>
                @endif
            </div>
        </div>
    @endif
</div>
