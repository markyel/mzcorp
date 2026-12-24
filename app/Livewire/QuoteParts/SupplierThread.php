<?php

namespace App\Livewire\QuoteParts;

use App\Livewire\Concerns\AnswersQuotePartsSuppliers;
use App\Models\EmailMessage;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\Supplier;
use App\Models\SupplierInquiry;
use App\Services\QuoteParts\QuotePartsRfqService;
use App\Services\Supplier\SupplierKeys;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Окно переписки с поставщиком в «Актуализации цен» и в карточке заявки (24.12.2026). Отдельный компонент: раньше
 * переписка раскрывалась под строкой, и ради неё пересчитывалась вся страница — около двух секунд на щелчок.
 *
 * Открывают события: qp-thread-offer (по предложению), qp-thread-rfq (отказ, «ждём ответ», срок запроса вышел),
 * qp-thread-mail (запрос обычным письмом). Окно показывает сохранённый снимок сразу и обновляет его из QuoteParts
 * следом. Написали поставщику — событие qp-thread-answered, страница пересчитается.
 */
class SupplierThread extends Component
{
    use AnswersQuotePartsSuppliers;
    use WithFileUploads;

    /** null — закрыто, rfq — запрос QuoteParts, supplier — обращение без запроса, mail — запрос обычным письмом. */
    #[Locked]
    public ?string $mode = null;

    #[Locked]
    public ?int $offerId = null;

    #[Locked]
    public ?int $rfqId = null;

    #[Locked]
    public ?string $supplierKey = null;

    #[Locked]
    public ?int $inquiryId = null;

    /** Позиция, из строки которой открыли, — в заголовок. */
    #[Locked]
    public ?string $sku = null;

    #[On('qp-thread-offer')]
    public function openOffer(int $offerId): void
    {
        $offer = QuotePartsOffer::query()->with('catalogItem:id,sku')->find($offerId);
        if ($offer === null) {
            $this->dispatch('toast', type: 'error', message: 'Предложение не найдено — обновите страницу.');

            return;
        }
        $rfq = $offer->rfq_remote_id ? QuotePartsRfq::query()->where('remote_id', $offer->rfq_remote_id)->first(['id']) : null;
        $this->show($rfq !== null ? 'rfq' : 'supplier', offerId: $offer->id, rfqId: $rfq?->id, supplierKey: (string) $offer->supplier_key, sku: $offer->catalogItem?->sku ?? $offer->sku);
    }

    #[On('qp-thread-rfq')]
    public function openRfq(int $rfqRemoteId, string $supplierKey, ?string $sku = null): void
    {
        $rfq = QuotePartsRfq::query()->where('remote_id', $rfqRemoteId)->first(['id']);
        if ($rfq === null) {
            $this->dispatch('toast', type: 'error', message: 'Запрос не найден — обновите страницу.');

            return;
        }
        $this->show('rfq', rfqId: $rfq->id, supplierKey: $supplierKey, sku: $sku);
    }

    #[On('qp-thread-mail')]
    public function openMail(int $inquiryId, ?string $sku = null): void
    {
        $inquiry = SupplierInquiry::query()->find($inquiryId);
        // Доступ как у заявки запроса.
        $request = $inquiry?->relatedRequest;
        if ($request !== null && ! $request->isViewableBy(auth()->user())) {
            $this->dispatch('toast', type: 'error', message: 'Нет доступа к заявке '.$request->internal_code.'.');

            return;
        }
        if ($inquiry !== null) {
            $this->show('mail', inquiryId: $inquiry->id, sku: $sku);
        }
    }

    /** Набранный ответ остаётся: закрыли окно случайно — откроют ту же переписку, и текст на месте. */
    public function close(): void
    {
        $this->reset('mode', 'offerId', 'rfqId', 'supplierKey', 'inquiryId', 'sku');
    }

    /** Свежая переписка из QuoteParts — следом за открытием окна; не ответил — остаётся последний снимок. */
    public function sync(QuotePartsRfqService $rfqs): void
    {
        if ($this->rfq === null) {
            return;
        }
        try {
            $rfqs->refresh($this->rfq);
        } catch (Throwable) {
            // Показан последний снимок, время обновления — в шапке.
        }
        unset($this->rfq);
    }

    /** «Обновить» в шапке переписки. */
    public function refreshQuotePartsRfq(int $id, QuotePartsRfqService $rfqs): void
    {
        try {
            $rfqs->refresh(QuotePartsRfq::query()->findOrFail($id));
        } catch (Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'QuoteParts не ответил: '.mb_substr($e->getMessage(), 0, 200));
        }
        unset($this->rfq);
    }

    #[Computed]
    public function rfq(): ?QuotePartsRfq
    {
        return $this->rfqId !== null ? QuotePartsRfq::query()->find($this->rfqId) : null;
    }

    /** Поставщик предложения без запроса — для обращений через QuoteParts. */
    #[Computed]
    public function supplier(): ?Supplier
    {
        // Контакт, связанный с QuoteParts, — первым.
        return $this->supplierKey ? app(SupplierKeys::class)->suppliers($this->supplierKey)->sortBy(fn (Supplier $s) => $s->quoteparts_link_id === null ? 1 : 0)->first() : null;
    }

    #[Computed]
    public function inquiry(): ?SupplierInquiry
    {
        return $this->inquiryId !== null ? SupplierInquiry::query()->with('relatedRequest:id,internal_code')->find($this->inquiryId) : null;
    }

    /**
     * Письма запроса обычной почтой — наш запрос, напоминания, ответы — от старых к новым.
     *
     * @return Collection<int, EmailMessage>
     */
    #[Computed]
    public function mailThread(): Collection
    {
        if ($this->inquiryId === null) {
            return collect();
        }

        return EmailMessage::withHistory()->withoutRawSource()
            ->with('attachments:id,email_message_id,filename,mime_type,is_inline')
            ->where('supplier_inquiry_id', $this->inquiryId)
            ->where('is_draft', false)
            ->orderBy('sent_at')->orderBy('id')
            ->get()
            // Копии того же письма в других ящиках — один раз.
            ->unique(fn ($m) => ($mid = trim((string) $m->message_id)) !== '' ? mb_strtolower($mid) : 'row-'.$m->id)
            ->values();
    }

    #[On('quoteparts-conversation-sent')]
    public function onConversationSent(string $supplierKey = ''): void
    {
        if ($this->mode === 'supplier' && $this->supplierKey === $supplierKey) {
            $this->markAsked();
        }
    }

    protected function quotePartsRfqForAnswer(int $id): QuotePartsRfq
    {
        return QuotePartsRfq::query()->findOrFail($id);
    }

    protected function afterQuotePartsAnswer(): void
    {
        $this->markAsked();
        unset($this->rfq);
    }

    /** Написали поставщику: предложение, по которому открыли переписку, ждёт его ответа; страница пересчитывается. */
    private function markAsked(): void
    {
        if ($this->offerId !== null) {
            QuotePartsOffer::query()->find($this->offerId)?->forceFill(['clarify_asked_at' => now()])->save();
        }
        $this->dispatch('qp-thread-answered');
    }

    private function show(string $mode, ?int $offerId = null, ?int $rfqId = null, ?string $supplierKey = null, ?int $inquiryId = null, ?string $sku = null): void
    {
        [$this->mode, $this->offerId, $this->rfqId, $this->supplierKey, $this->inquiryId, $this->sku] = [$mode, $offerId, $rfqId, $supplierKey, $inquiryId, $sku];
        $this->resetErrorBag();
        unset($this->rfq, $this->supplier, $this->inquiry, $this->mailThread);
    }

    public function render()
    {
        return view('livewire.quoteparts.supplier-thread');
    }
}
