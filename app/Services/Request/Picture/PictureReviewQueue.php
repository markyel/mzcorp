<?php

namespace App\Services\Request\Picture;

use App\Enums\RequestStatus;
use App\Enums\StepOutcome;
use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\PlanStepFeedback;
use App\Models\Request;
use App\Models\RequestPicture;
use App\Models\RequestReading;
use App\Models\RequestStepOutcome;
use App\Services\Request\Reading\LetterReadingService;
use Illuminate\Support\Collection;

/**
 * Очередь кураторов на день: не больше services.picture_review.per_day неразобранных случаев. Сначала замечания менеджеров,
 * затем «менеджер сделал другое», потери при нашем ходе; несколько случайных — всегда: только по ним честно считается доля
 * верных шагов. Чего не набралось — добирается случайными. Не разобрали — новых сверх предела не добавляем.
 */
class PictureReviewQueue
{
    public function __construct(private readonly LetterReadingService $reading) {}

    /** @return int сколько случаев добавлено */
    public function fill(): int
    {
        $this->expire();
        $free = max(0, (int) config('services.picture_review.per_day', 10) - ReviewCase::query()->whereNull('verdict')->count());
        if ($free === 0) {
            return 0;
        }
        $random = min($free, max(0, (int) config('services.picture_review.random', 3) - ReviewCase::query()->whereNull('verdict')->where('source', ReviewCase::RANDOM)->count()));
        $busy = ReviewCase::query()->where('picked_on', '>=', today()->subDays(14))->pluck('request_id')->all();

        $picked = self::take([$this->feedback(), $this->other(), $this->losses()], $free - $random, $busy);
        $busy = array_merge($busy, $picked->pluck('request_id')->all());
        $picked = $picked->concat($this->random($free - $picked->count(), $busy));
        $picked->each(fn (array $c) => $this->add($c));

        return $picked->count();
    }

    /**
     * Первые $limit случаев по приоритету источников, по одному на заявку.
     *
     * @param  list<Collection<int, array{request_id: int}>>  $sources
     * @param  list<int>  $busy  заявки, которые уже были в очереди
     */
    public static function take(array $sources, int $limit, array $busy): Collection
    {
        $out = collect();
        foreach ($sources as $list) {
            foreach ($list as $c) {
                if ($out->count() >= $limit) {
                    return $out;
                }
                if (! in_array($c['request_id'], $busy, true)) {
                    $out->push($c);
                    $busy[] = $c['request_id'];
                }
            }
        }

        return $out;
    }

    private function expire(): void
    {
        ReviewCase::query()->whereNull('verdict')->where('picked_on', '<', today()->subDays((int) config('services.picture_review.expire_days', 7)))
            ->update(['verdict' => ReviewCase::EXPIRED, 'updated_at' => now()]);
    }

    private function feedback(): Collection
    {
        return PlanStepFeedback::query()->where('status', PlanStepFeedback::NEW)->whereNotNull('request_id')
            ->whereNotIn('id', ReviewCase::query()->whereNotNull('feedback_id')->select('feedback_id'))->orderBy('id')->limit(30)->get()
            ->map(fn (PlanStepFeedback $f) => ['request_id' => (int) $f->request_id, 'source' => ReviewCase::FEEDBACK, 'feedback_id' => $f->id,
                'live_verb' => (string) ($f->verb ?: $f->action), 'basis' => $f->basis, 'recommended_at' => $f->created_at, 'snapshot' => $f->snapshot])->toBase();
    }

    private function other(): Collection
    {
        return $this->outcomes(ReviewCase::OTHER, fn ($q) => $q->where('outcome', StepOutcome::Other)->where('resolved_at', '>=', $this->since()));
    }

    /** Закрыта потерей, а последний совет был «сделать нам» и не выполнен. */
    private function losses(): Collection
    {
        return $this->outcomes(ReviewCase::LOSS, fn ($q) => $q->where('acts', true)->where('next_verb', RequestStepOutcome::CLOSED)->where('superseded_at', '>=', $this->since())
            ->where('outcome', '!=', StepOutcome::Done)->whereHas('request', fn ($r) => $r->where('status', RequestStatus::ClosedLost->value)));
    }

    private function outcomes(string $source, \Closure $scope): Collection
    {
        return RequestStepOutcome::query()->tap($scope)->inRandomOrder()->limit(30)->get()
            ->map(fn (RequestStepOutcome $o) => ['request_id' => (int) $o->request_id, 'source' => $source, 'outcome_id' => $o->id,
                'live_verb' => $o->verb, 'basis' => $o->basis, 'recommended_at' => $o->recommended_at])->toBase();
    }

    /** Случайные открытые заявки с их нынешним шагом — любым, и «ждать» тоже. */
    private function random(int $limit, array $busy): Collection
    {
        if ($limit <= 0) {
            return collect();
        }

        return RequestPicture::query()->whereNotNull('next_step')->whereNotIn('request_id', $busy)
            ->whereHas('request', fn ($q) => $q->whereNull('closed_at')->whereNull('merged_into_id'))
            ->inRandomOrder()->limit($limit * 3)->get()
            ->filter(fn (RequestPicture $p) => StepVerb::fromLive($p->next_step['verb'] ?? null) !== null)->take($limit)
            ->map(fn (RequestPicture $p) => ['request_id' => (int) $p->request_id, 'source' => ReviewCase::RANDOM, 'live_verb' => (string) $p->next_step['verb'],
                'basis' => $p->next_step['basis'] ?? null, 'recommended_at' => $p->next_step_at])->values()->toBase();
    }

    private function since(): \Illuminate\Support\Carbon
    {
        return now()->subDays((int) config('services.picture_review.lookback_days', 4));
    }

    private function add(array $c): void
    {
        if (! isset($c['snapshot'])) {
            $pic = RequestPicture::query()->where('request_id', $c['request_id'])->first(['picture', 'next_step']);
            $c['snapshot'] = $pic ? PlanStepFeedback::snapshotOf((array) $pic->picture, ['verb' => $c['live_verb'], 'basis' => $c['basis']]) : null;
        }
        ReviewCase::query()->create($c + $this->readingFor($c) + ['picked_on' => today(), 'step_verb' => StepVerb::fromLive($c['live_verb'])]);
    }

    /**
     * Новый разбор к случаю. Случайному читаем письма сейчас, если ещё не читали: совет у него тоже нынешний, по нему
     * сравниваются оба способа. Остальным — чтение, которое было на момент совета: позднее видит уже, чем кончилось.
     */
    private function readingFor(array $c): array
    {
        if (! config('services.request_reading.enabled', false)) {
            return [];
        }
        if ($c['source'] !== ReviewCase::RANDOM) {
            $reading = RequestReading::query()->where('request_id', $c['request_id'])->whereNotNull('answers')->where('created_at', '<=', $c['recommended_at'])->latest('id')->first();
            $step = $reading?->step;
        } else {
            $request = Request::query()->find($c['request_id']);
            $reading = $request !== null ? $this->reading->read($request) : null;
            $step = $reading !== null ? $this->reading->stepNow($request, $reading) : null;
        }

        return $reading === null || $step === null ? [] : ['reading_id' => $reading->id, 'reading_step' => $step, 'reading_verb' => StepVerb::fromLive($step['verb'])];
    }
}
