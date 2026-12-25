<?php

namespace App\Services\CalendarGift;

use App\Enums\InvoiceStatus;
use App\Models\CalendarGiftRecipient;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Какие свежие счета у записавшихся на календарь «с заказом» — подсказка сотруднику, номер счёта подтверждает он или сам
 * клиент. Точно — тот же e-mail, телефон или контрагент; похоже — совпало название компании (люди пишут его как придётся).
 */
class CalendarInvoiceMatcher
{
    /** Счета за этот срок ещё могут ехать. */
    private const DAYS = 45;

    private const PER_RECIPIENT = 3;

    /** Счета, с которыми календарь ещё может поехать: выставлены недавно, не отменены и не просрочены. */
    public static function recent(): Builder
    {
        return Invoice::query()->where('issued_at', '>=', now()->subDays(self::DAYS))
            ->whereIn('status', [InvoiceStatus::Pending, InvoiceStatus::Paid, InvoiceStatus::PartiallyPaid]);
    }

    /**
     * Счета по номерам: номера в 1С повторяются по годам — берём последний.
     *
     * @param  iterable<string>  $numbers
     * @return Collection<string, Invoice>
     */
    public function byNumbers(iterable $numbers): Collection
    {
        $numbers = collect($numbers)->filter()->map(fn ($n) => (string) $n)->unique()->values();

        return $numbers->isEmpty() ? collect() : Invoice::query()->whereIn('invoice_number', $numbers)
            ->with('request:id,internal_code,client_name,client_company,client_email,organization_id', 'request.organization:id,name')
            ->orderBy('issued_at')->get()->keyBy(fn (Invoice $i) => (string) $i->invoice_number);
    }

    public static function client(?Invoice $invoice): ?string
    {
        $r = $invoice?->request;

        return $r === null ? null : ($r->organization?->name ?: ($r->client_company ?: ($r->client_name ?: $r->client_email)));
    }

    /**
     * @param  Collection<int, CalendarGiftRecipient>  $recipients
     * @return array<int, list<array{invoice: Invoice, sure: bool}>> по id записи: точные впереди, потом свежие
     */
    public function suggest(Collection $recipients): array
    {
        if ($recipients->isEmpty()) {
            return [];
        }
        $invoices = self::recent()->with('request:id,internal_code,client_name,client_company,client_email,client_phone,organization_id', 'request.organization:id,name')
            ->orderByDesc('issued_at')->orderByDesc('id')->get();

        $sure = [];
        $similar = [];
        foreach ($invoices as $i => $invoice) {
            $r = $invoice->request;
            if ($r === null) {
                continue;
            }
            foreach (array_filter([CalendarGiftRecipient::contactKey($r->client_email), CalendarGiftRecipient::contactKey($r->client_phone),
                $r->organization_id ? 'org:'.$r->organization_id : null]) as $key) {
                $sure[$key][] = $i;
            }
            foreach (array_unique(array_filter([CalendarGiftRecipient::companyKey($r->organization?->name), CalendarGiftRecipient::companyKey($r->client_company)])) as $key) {
                $similar[$key][] = $i;
            }
        }

        $out = [];
        foreach ($recipients as $p) {
            $keys = array_filter([CalendarGiftRecipient::contactKey($p->phone), $p->organization_id ? 'org:'.$p->organization_id : null,
                $p->chat?->isVerified() ? CalendarGiftRecipient::contactKey($p->chat->email) : null]);
            $exact = collect($keys)->flatMap(fn ($k) => $sure[$k] ?? [])->unique()->sort()->values();
            $byName = collect($similar[CalendarGiftRecipient::companyKey($p->company_name)] ?? [])->diff($exact);
            $found = $exact->map(fn ($i) => ['invoice' => $invoices[$i], 'sure' => true])
                ->concat($byName->map(fn ($i) => ['invoice' => $invoices[$i], 'sure' => false]))
                ->take(self::PER_RECIPIENT)->values()->all();
            if ($found !== []) {
                $out[$p->id] = $found;
            }
        }

        return $out;
    }
}
