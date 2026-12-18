<?php

namespace App\Services\Request\Picture;

use App\Enums\StepOutcome;
use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\PlanStepFeedback;
use App\Models\RequestReading;
use App\Models\RequestStepOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Очередь кураторов на день — из чтений писем новой системой (v4): не больше services.picture_review.per_day неразобранных.
 * Случай — одно чтение и шаг новой системы на тот момент; что было потом, на оценку не влияет. Сначала замечания
 * менеджеров, затем расхождения с нынешней системой, «не видно», «менеджер сделал другое»; несколько случайных — всегда:
 * только по ним честно считается доля верных шагов. Совет нынешней системы на тот же момент записывается в случай для
 * сравнения, куратору его не показываем.
 */
class PictureReviewQueue
{
    public function __construct(private readonly StepOutcomeService $outcomes) {}

    /** @return int сколько случаев добавлено */
    public function fill(): int
    {
        $this->expire();
        if (! config('services.request_reading.enabled', false)) {
            return 0;
        }
        $free = max(0, (int) config('services.picture_review.per_day', 10) - ReviewCase::query()->whereNull('verdict')->count());
        if ($free === 0) {
            return 0;
        }
        $random = min($free, max(0, (int) config('services.picture_review.random', 3) - ReviewCase::query()->whereNull('verdict')->where('source', ReviewCase::RANDOM)->count()));
        $busy = ReviewCase::query()->where('picked_on', '>=', today()->subDays(14))->pluck('request_id')->all();

        $readings = $this->readings();
        $live = $this->liveSteps($readings);
        $latest = $readings->groupBy('request_id')->map(fn (Collection $g) => $g->last())->values();
        $case = fn (RequestReading $r, string $source, array $extra = []) => $this->caseOf($r, $source, $live) + $extra;

        $differ = $latest->filter(fn (RequestReading $r) => self::differs($r, $live))->sortByDesc('id')->map(fn ($r) => $case($r, ReviewCase::DIFFER));
        $unclear = $latest->filter(fn (RequestReading $r) => self::unclear((array) $r->answers, $r->step['verb'] ?? null))->shuffle()->map(fn ($r) => $case($r, ReviewCase::UNCLEAR));
        $picked = self::take([$this->feedback($readings, $live), $differ, $unclear, $this->other($readings, $live)], $free - $random, $busy,
            (int) config('services.picture_review.per_source', 4));

        $busy = array_merge($busy, $picked->pluck('request_id')->all());
        // Остаток мест — случайными: по ним считается доля верных.
        $rest = $latest->reject(fn (RequestReading $r) => in_array($r->request_id, $busy, true))->shuffle()->take($free - $picked->count())
            ->map(fn ($r) => $case($r, ReviewCase::RANDOM));
        $picked->concat($rest)->each(fn (array $c) => ReviewCase::query()->create($c + ['picked_on' => today()]));

        return $picked->count() + $rest->count();
    }

    /**
     * Первые $limit случаев по приоритету источников, по одному на заявку и не больше $cap из одного источника: иначе
     * однотипные расхождения займут всю очередь.
     *
     * @param  list<iterable<array{request_id: int}>>  $sources
     * @param  list<int>  $busy  заявки, которые уже были в очереди
     */
    public static function take(array $sources, int $limit, array $busy, int $cap = PHP_INT_MAX): Collection
    {
        $out = collect();
        foreach ($sources as $list) {
            $taken = 0;
            foreach ($list as $c) {
                if ($out->count() >= $limit) {
                    return $out;
                }
                if ($taken < $cap && ! in_array($c['request_id'], $busy, true)) {
                    $out->push($c);
                    $busy[] = $c['request_id'];
                    $taken++;
                }
            }
        }

        return $out;
    }

    /** Новая система чего-то не видит: так и сказала шагом или ответила «не видно» на вопрос, от которого зависит шаг. */
    public static function unclear(array $answers, ?string $verb): bool
    {
        if (StepVerb::fromLive($verb) === StepVerb::NotVisible) {
            return true;
        }
        foreach ((array) ($answers['positions'] ?? []) as $p) {
            if (($p['asked'] ?? null) === 'не видно') {
                return true;
            }
        }

        return (($answers['decision'] ?? [])['value'] ?? null) === 'не видно';
    }

    /**
     * Совет нынешней системы на момент $at — по журналу советов. Чтение идёт сразу после письма, нынешняя картина
     * пересобирается следом: момент берём чуть позже (services.picture_review.live_lag_minutes).
     *
     * @param  iterable<RequestStepOutcome>  $history  советы по одной заявке
     */
    public static function liveAt(iterable $history, Carbon $at): ?RequestStepOutcome
    {
        $at = $at->copy()->addMinutes((int) config('services.picture_review.live_lag_minutes', 3));

        return collect($history)->filter(fn (RequestStepOutcome $o) => $o->recommended_at->lte($at) && ($o->superseded_at === null || $o->superseded_at->gt($at)))
            ->sortBy('recommended_at')->last();
    }

    /**
     * Не разобрали за неделю — место освобождается. Случаи, где чтение сделано позже совета (до 18.12.2026 и прочитанные
     * задним числом), не проверяем: новая система видела то, что было после.
     */
    private function expire(): void
    {
        $lag = (int) config('services.picture_review.live_lag_minutes', 3) + 45;
        ReviewCase::query()->whereNull('verdict')->where(fn ($q) => $q
            ->where('picked_on', '<', today()->subDays((int) config('services.picture_review.expire_days', 7)))
            ->orWhereNull('reading_id')
            ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('request_readings')->whereColumn('request_readings.id', 'picture_review_cases.reading_id')
                ->whereRaw("request_readings.created_at > picture_review_cases.recommended_at + make_interval(mins => {$lag})")))
            ->update(['verdict' => ReviewCase::EXPIRED, 'updated_at' => now()]);
    }

    /** Чтения за последние дни, по которым уже есть шаг. Старые по времени — первыми. */
    private function readings(): Collection
    {
        return RequestReading::query()->whereNotNull('answers')->whereNotNull('step')->where('created_at', '>=', $this->since())
            ->where('created_at', '<=', now()->subMinutes((int) config('services.picture_review.live_lag_minutes', 3)))
            ->whereHas('request', fn ($q) => $q->whereNull('merged_into_id'))
            ->orderBy('id')->get(['id', 'request_id', 'step', 'answers', 'created_at']);
    }

    /** @return Collection<int, Collection<int, RequestStepOutcome>> журнал советов нынешней системы по заявкам */
    private function liveSteps(Collection $readings): Collection
    {
        return RequestStepOutcome::query()->whereIn('request_id', $readings->pluck('request_id')->unique()->values())
            ->where('recommended_at', '>=', $this->since()->subDays(30))->get(['request_id', 'verb', 'step_verb', 'recommended_at', 'superseded_at'])
            ->groupBy('request_id');
    }

    private static function differs(RequestReading $r, Collection $live): bool
    {
        $new = StepVerb::fromLive($r->step['verb'] ?? null);
        $old = self::liveAt($live[$r->request_id] ?? [], $r->created_at)?->step_verb;

        return $new !== null && $old !== null && $new !== $old;
    }

    /** Замечания менеджеров «Шаг неверный» — с чтением, которое было на тот момент. */
    private function feedback(Collection $readings, Collection $live): Collection
    {
        $byRequest = $readings->groupBy('request_id');

        return PlanStepFeedback::query()->where('status', PlanStepFeedback::NEW)->whereIn('request_id', $byRequest->keys())
            ->whereNotIn('id', ReviewCase::query()->whereNotNull('feedback_id')->select('feedback_id'))->orderBy('id')->limit(30)->get()
            ->map(function (PlanStepFeedback $f) use ($byRequest, $live) {
                $r = $byRequest[$f->request_id]->filter(fn (RequestReading $x) => $x->created_at->lte($f->created_at))->last();

                return $r ? $this->caseOf($r, ReviewCase::FEEDBACK, $live) + ['feedback_id' => $f->id] : null;
            })->filter()->values();
    }

    /** Менеджер после чтения сделал не то, что советовала новая система (исход — как у журнала советов, StepOutcomeService). */
    private function other(Collection $readings, Collection $live): Collection
    {
        $next = [];
        foreach ($readings->groupBy('request_id') as $g) {
            foreach ($g->values() as $i => $r) {
                $next[$r->id] = $g->values()[$i + 1]->created_at ?? null;
            }
        }

        return $readings->filter(fn (RequestReading $r) => StepVerb::fromLive($r->step['verb'] ?? null) !== null
            && ($next[$r->id] !== null || $this->outcomes->due($r->created_at)->isPast()))
            ->shuffle()->take(30)
            ->map(function (RequestReading $r) use ($next, $live) {
                $due = $this->outcomes->due($r->created_at);
                $until = $next[$r->id] ?? $due;
                [$outcome] = StepOutcomeService::decide(StepVerb::fromLive($r->step['verb']), $this->outcomes->events($r->request_id, $r->created_at, $until),
                    $next[$r->id] !== null, $due->isPast() && $until->gte($due));

                return $outcome === StepOutcome::Other ? $this->caseOf($r, ReviewCase::OTHER, $live) : null;
            })->filter()->values();
    }

    /** Случай из чтения: шаг новой системы на момент чтения и совет нынешней на тот же момент. */
    private function caseOf(RequestReading $r, string $source, Collection $live): array
    {
        $old = self::liveAt($live[$r->request_id] ?? [], $r->created_at);

        return ['request_id' => (int) $r->request_id, 'source' => $source, 'recommended_at' => $r->created_at,
            'reading_id' => $r->id, 'reading_step' => $r->step, 'reading_verb' => StepVerb::fromLive($r->step['verb'] ?? null),
            'live_verb' => (string) ($old?->verb ?? ''), 'step_verb' => $old?->step_verb, 'basis' => null];
    }

    private function since(): Carbon
    {
        return now()->subDays((int) config('services.picture_review.lookback_days', 4));
    }
}
