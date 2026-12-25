<?php

namespace App\Jobs\QuoteParts;

use App\Enums\Role;
use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Models\User;
use App\Notifications\QuotePartsSupplierNotification;
use App\Services\QuoteParts\QuotePartsPriceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Поставщик добавил фото к предложению (или убрал): забрать предложения сразу, а не плановым синком раз в 10 минут, и,
 * если фото пришло позже цены, — «колокольчик» автору запроса. MZ2026-06668, 25.12.2026: менеджер попросил фото у YuanQi,
 * тот загрузил, а в заявке оно появилось только со следующим синком. Фото, выбранные вместе с ценой, — без отдельного
 * уведомления: о самой цене автору уже сказали.
 */
class HandleQuotePartsPhotosJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public int $offerId,
        public ?int $rfqId = null,
        public ?string $supplierKey = null,
        public int $added = 0,
        public bool $withPrice = false,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(QuotePartsPriceService $prices): void
    {
        $prices->syncOffers();

        if ($this->added < 1 || $this->withPrice || $this->rfqId === null) {
            return;
        }
        $rfq = QuotePartsRfq::query()->where('remote_id', $this->rfqId)->first();
        if ($rfq === null) {
            return; // не наш запрос
        }

        $offer = QuotePartsOffer::query()->with('catalogItem:id,sku,name')->where('remote_id', $this->offerId)->first();
        $what = trim(($offer?->catalogItem?->sku ?? $offer?->sku).' '.($offer?->catalogItem?->name ?? $offer?->product_name));
        foreach ($this->recipients($rfq) as $user) {
            if ($this->alreadyTold($user)) {
                continue;
            }
            $user->notify(new QuotePartsSupplierNotification($rfq, QuotePartsSupplierNotification::PHOTOS, $offer?->supplier_name ?? $this->supplierKey,
                array_filter([$what]), $this->offerId));
        }
    }

    /** Автор запроса; запрос, открытый вопросом самого поставщика, — общий для снабжения. @return Collection<int, User> */
    private function recipients(QuotePartsRfq $rfq): Collection
    {
        return $rfq->isSupplierQuestion()
            ? User::role(Role::Procurement->value)->whereNull('archived_at')->get()
            : collect([$rfq->createdBy])->filter(fn (?User $u) => $u !== null && $u->archived_at === null);
    }

    /** Поставщик добавляет фото по одному — непрочитанного уведомления об этом предложении достаточно. */
    private function alreadyTold(User $user): bool
    {
        return $user->unreadNotifications()->where('type', QuotePartsSupplierNotification::class)->where('created_at', '>=', now()->subDay())->get()
            ->contains(fn ($n) => ($n->data['kind'] ?? null) === 'quoteparts_photos' && (int) ($n->data['offer_id'] ?? 0) === $this->offerId);
    }
}
