<?php

namespace App\Services\Reports;

use App\Models\QuotePartsRfq;
use App\Services\QuoteParts\QuotePartsRfqService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Запросы менеджера поставщикам для еженедельного отчёта — по обоим каналам: прямые письма
 * (supplier_inquiries) и QuoteParts (quoteparts_rfqs), через который с ноября 2026 идут почти все.
 *
 * Единица счёта одна: один спрошенный поставщик = один запрос. Прямая ветка всегда на одного
 * поставщика, запрос QuoteParts — на нескольких, поэтому там считаем поставщиков, которым он ушёл.
 */
class WeeklySupplierRequests
{
    /** Заявки, где цена поставщика ещё нужна: молчание по выданным и закрытым менеджера не касается. */
    private const PRICE_NEEDED = ['new', 'assigned', 'in_progress', 'awaiting_client_clarification', 'partially_quoted'];

    private const STUCK_LIMIT = 15;

    /** Сначала то, где ход за нами. */
    private const STUCK_ORDER = ['question', 'error', 'no_offer', 'silent'];

    public function __construct(private readonly QuotePartsRfqService $quoteParts) {}

    /**
     * @return array{rfqs: int, rfq_requests: int, offers: int} запросов поставщикам, заявок под ними,
     *                                                          полученных предложений
     */
    public function counts(int $userId, Carbon $from, Carbon $to): array
    {
        $direct = DB::table('supplier_inquiries')->where('created_by_user_id', $userId)
            ->whereBetween('created_at', [$from, $to])->pluck('related_request_id');
        $rfqs = $direct->count();
        $requestIds = $direct->filter()->all();

        $sent = QuotePartsRfq::query()->where('created_by_user_id', $userId)
            ->whereBetween('created_at', [$from, $to])->get(['id', 'request_id', 'snapshot']);
        foreach ($sent as $rfq) {
            if ($rfq->isSupplierQuestion()) {
                continue;
            }
            $asked = count(array_filter($rfq->snapshot['suppliers'] ?? [], fn ($s) => ! empty($s['sent'])));
            $rfqs += $asked;
            if ($asked > 0 && $rfq->request_id) {
                $requestIds[] = $rfq->request_id;
            }
        }

        return [
            'rfqs' => $rfqs,
            'rfq_requests' => count(array_unique($requestIds)),
            'offers' => $this->directOffers($userId, $from, $to) + $this->quotePartsOffers($userId, $from, $to),
        ];
    }

    /**
     * Застрявшие поставщики открытых запросов QuoteParts (QuotePartsRfq::stuckSuppliers) — только там,
     * где цена ещё нужна. Снимок на сейчас.
     *
     * @return array{count: int, rows: list<array{id: ?int, code: ?string, name: string, state: string, ours: bool, url: string}>}
     */
    public function stuckQuoteParts(int $userId): array
    {
        $rfqs = QuotePartsRfq::query()->where('created_by_user_id', $userId)->where('status', 'open')
            ->with('request:id,internal_code,status')->orderBy('id')->get()
            ->filter(fn (QuotePartsRfq $r) => $r->request_id === null
                || in_array($r->request?->getRawOriginal('status'), self::PRICE_NEEDED, true));
        $max = (int) config('services.suppliers.reminder.max', 2);

        $rows = [];
        foreach ($rfqs as $rfq) {
            foreach ($rfq->stuckSuppliers($max) as $key => $reason) {
                $rows[] = [$rfq, (string) $key, $reason];
            }
        }
        $order = array_flip(self::STUCK_ORDER);
        usort($rows, fn ($a, $b) => ($order[$a[2]] ?? 9) <=> ($order[$b[2]] ?? 9));

        $shown = array_slice($rows, 0, self::STUCK_LIMIT);
        $names = $shown === [] ? collect() : $this->quoteParts->namesByKeys(array_column($shown, 1));

        return [
            'count' => count($rows),
            'rows' => array_map(fn ($r) => [
                'id' => $r[0]->request_id,
                'code' => $r[0]->request?->internal_code ?? $r[0]->tag,
                'name' => (string) ($names[$r[1]] ?? $r[1]),
                'state' => QuotePartsRfq::STUCK_LABELS[$r[2]] ?? $r[2],
                'ours' => $r[2] === 'question',
                'url' => $r[0]->authorLink($r[2] === 'question' ? 'question' : 'offers'),
            ], $shown),
        ];
    }

    private function directOffers(int $userId, Carbon $from, Carbon $to): int
    {
        return DB::table('supplier_offers as o')->join('supplier_inquiries as si', 'si.id', '=', 'o.supplier_inquiry_id')
            ->where('si.created_by_user_id', $userId)->where('o.outcome', 'quoted')
            ->whereBetween('o.created_at', [$from, $to])->count();
    }

    /** Повторная цена того же поставщика на ту же позицию (уточнил, исправил) — одно предложение. */
    private function quotePartsOffers(int $userId, Carbon $from, Carbon $to): int
    {
        return DB::table('quoteparts_offers as o')->join('quoteparts_rfqs as f', 'f.remote_id', '=', 'o.rfq_remote_id')
            ->where('f.created_by_user_id', $userId)->whereNull('o.entered_by_user_id')
            ->whereBetween('o.created_at', [$from, $to])
            ->distinct()->get(['o.rfq_remote_id', 'o.supplier_key', 'o.sku', 'o.kind'])->count();
    }
}
