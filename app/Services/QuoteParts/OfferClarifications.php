<?php

namespace App\Services\QuoteParts;

use App\Models\QuotePartsOffer;
use App\Models\QuotePartsRfq;
use App\Services\Calendar\RussianWorkingDayService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Уточнение у поставщика по предложению («Актуализация цен»): пока ждём ответа — решение по
 * предложению не принимаем, позиция не «готова к актуализации».
 *
 * Спросили — наше письмо поставщику в ветке запроса после его предложения (из диалога, из
 * карточки заявки — всё равно) или отметка, поставленная при обращении к нему. Ждём, пока
 * поставщик не ответит (его письмо в ветке после вопроса или новое предложение по позиции),
 * но не дольше одного рабочего дня. Снять ожидание можно руками — «решить без ответа».
 */
class OfferClarifications
{
    public const WAIT_BUSINESS_DAYS = 1;

    public const WAITING = 'waiting';

    public const ANSWERED = 'answered';

    public const EXPIRED = 'expired';

    public function __construct(private readonly RussianWorkingDayService $calendar) {}

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  строки вкладки (id, key, sku, at, rfq_remote_id, clarify_asked_at, clarify_cleared_at)
     * @param  array<int, mixed>|null  $loaded  уже разобранные снимки: remote_id запроса => snapshot («Актуализация цен» —
     *                                         windowRfqs); недостающие догружаем
     * @return array<int, array{state:string, asked_at:Carbon, until:Carbon, answered_at:?Carbon}> по id предложения; без уточнения — нет ключа
     */
    public function states(Collection $rows, ?CarbonInterface $now = null, ?array $loaded = null): array
    {
        $now ??= now();
        $snapshots = $loaded ?? [];
        $missing = $rows->pluck('rfq_remote_id')->filter()->unique()->reject(fn ($id) => isset($snapshots[$id]))->values();
        if ($missing->isNotEmpty()) {
            foreach (QuotePartsRfq::query()->whereIn('remote_id', $missing)->get(['remote_id', 'snapshot']) as $rfq) {
                $snapshots[$rfq->remote_id] = $rfq->snapshot;
            }
        }

        $asks = [];
        foreach ($rows as $r) {
            $thread = collect();
            if ($r['rfq_remote_id'] && ($snap = $snapshots[$r['rfq_remote_id']] ?? null)) {
                $s = collect($snap['suppliers'] ?? [])->firstWhere('external_id', $r['key']);
                $thread = collect($s['thread'] ?? [])->filter(fn ($m) => ! empty($m['at']))
                    ->map(fn ($m) => $m + ['ts' => Carbon::parse($m['at'])]);
            }
            $asked = self::latest([
                $r['clarify_asked_at'] ?? null,
                $thread->where('direction', 'out')->filter(fn ($m) => $r['at'] && $m['ts']->gt($r['at']))->max('ts'),
            ]);
            if ($asked === null || (($r['clarify_cleared_at'] ?? null) && $r['clarify_cleared_at']->gte($asked))) {
                continue;
            }
            $asks[] = [$r, $asked, $thread->where('direction', 'in')->filter(fn ($m) => empty($m['auto']) && $m['ts']->gt($asked))->min('ts')];
        }

        // Ответ новым предложением — для всех спрошенных без ответа в ветке одним запросом (было по запросу на строку, 30.11.2026).
        $pending = collect($asks)->filter(fn ($a) => $a[2] === null)->map(fn ($a) => $a[0]);
        $later = $pending->isEmpty() ? collect() : QuotePartsOffer::query()
            ->whereIn('supplier_key', $pending->pluck('key')->filter()->unique()->values())
            ->whereIn('sku', $pending->pluck('sku')->filter()->unique()->values())
            ->whereNotNull('remote_updated_at')
            ->get(['id', 'supplier_key', 'sku', 'remote_updated_at'])
            ->groupBy(fn (QuotePartsOffer $o) => $o->supplier_key.'|'.$o->sku);

        $out = [];
        foreach ($asks as [$r, $asked, $answeredAt]) {
            $answeredAt ??= $later->get($r['key'].'|'.$r['sku'], collect())
                ->filter(fn (QuotePartsOffer $o) => $o->id !== $r['id'] && $o->remote_updated_at->gt($asked))->min('remote_updated_at');
            $until = $this->waitUntil($asked);
            $out[$r['id']] = [
                'state' => $answeredAt !== null ? self::ANSWERED : ($now->lt($until) ? self::WAITING : self::EXPIRED),
                'asked_at' => $asked,
                'until' => $until,
                'answered_at' => $answeredAt !== null ? Carbon::parse($answeredAt) : null,
            ];
        }

        return $out;
    }

    /** Один рабочий день с вопроса (в то же время суток). */
    public function waitUntil(CarbonInterface $askedAt): Carbon
    {
        $day = $this->calendar->addBusinessDays($askedAt, self::WAIT_BUSINESS_DAYS);

        return Carbon::parse($day->toDateString().' '.$askedAt->format('H:i:s'), $askedAt->getTimezone());
    }

    /** @param  list<mixed>  $times */
    private static function latest(array $times): ?Carbon
    {
        $times = array_values(array_filter(array_map(fn ($t) => $t ? Carbon::parse($t) : null, $times)));

        return $times === [] ? null : collect($times)->max();
    }
}
