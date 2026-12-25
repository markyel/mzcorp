<?php

namespace App\Services\Requests;

use App\Enums\RequestStatus;
use App\Livewire\Requests\Pool;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Сколько заявок в работе есть с позицией — для ссылки «Заявки в работе» в «Актуализации цен» (25.12.2026). Считает то же,
 * что покажет пул по этой ссылке: статусы корзины «Активные», менеджеру — только его заявки (Pool, Request::scopeWithPosition).
 */
class PositionOpenRequests
{
    /**
     * @param  iterable<array{sku: ?string, cid: ?int}>  $items  позиции на экране
     * @return array<string, int> артикул => заявок в работе (нет ключа — ни одной)
     */
    public function counts(iterable $items, ?User $user): array
    {
        $items = collect($items)->filter(fn ($it) => ! empty($it['sku']))->unique('sku');
        if ($items->isEmpty()) {
            return [];
        }
        $byCard = $items->filter(fn ($it) => ! empty($it['cid']))->mapWithKeys(fn ($it) => [(int) $it['cid'] => (string) $it['sku']]);
        $codes = $items->pluck('sku')->filter(fn ($sku) => str_starts_with((string) $sku, 'T-'))->values();

        $rows = DB::table('request_items as rp')->join('requests', 'requests.id', '=', 'rp.request_id')
            ->where('rp.is_active', true)
            ->where(fn ($w) => $w->whereIn('rp.catalog_item_id', $byCard->keys()->all())->orWhereIn('rp.quoteparts_code', $codes->all()))
            ->whereIn('requests.status', self::openStatuses())
            ->when(! Pool::seesAll($user), fn ($q) => $q->where(fn ($w) => $w->where('requests.assigned_user_id', $user?->id)
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('request_delegations')
                    ->whereColumn('request_delegations.request_id', 'requests.id')
                    ->where('request_delegations.acting_user_id', $user?->id)
                    ->whereNull('request_delegations.ended_at'))))
            ->get(['rp.request_id', 'rp.catalog_item_id', 'rp.quoteparts_code']);

        // Позиция с карточкой и кодом T-… считается у обоих артикулов, повтор позиции в заявке — один раз.
        return $rows->flatMap(fn ($r) => array_map(fn ($sku) => ['sku' => $sku, 'request' => $r->request_id], array_values(array_unique(array_filter([
            $byCard->get((int) $r->catalog_item_id),
            $codes->contains($r->quoteparts_code) ? $r->quoteparts_code : null,
        ])))))->groupBy('sku')->map(fn (Collection $g) => $g->pluck('request')->unique()->count())->all();
    }

    /** @return list<string> */
    private static function openStatuses(): array
    {
        return array_values(array_map(fn (RequestStatus $s) => $s->value,
            array_filter(RequestStatus::cases(), fn (RequestStatus $s) => $s->isOpenForAssignment())));
    }
}
