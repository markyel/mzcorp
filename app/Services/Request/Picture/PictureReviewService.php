<?php

namespace App\Services\Request\Picture;

use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\PlanStepFeedback;
use App\Models\RequestReading;
use App\Models\RequestStepOutcome;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Разбор кураторов (РОП, директорат, админ — решение заказчика 17.12.2026) — лентой (18.12.2026): куратор проходит все
 * перечитывания заявки новой системой и отмечает ошибку у точки, где она случилась. Молчание у точки — «верно». Отметка
 * куратора — эталон; отметка менеджера и его действия — только сигнал. Совет нынешней системы на тот же момент пишется в
 * точку для сравнения, куратору не показывается. Данные заявки раздел не меняет.
 */
class PictureReviewService
{
    /**
     * @param  array<int|string, array{step?: string, what?: string, note?: string}>  $marks  id чтения => отметка
     * @return string|null что не так; null — записано
     */
    public function record(ReviewCase $case, User $by, array $marks, bool $unseen = false, string $note = ''): ?string
    {
        $readings = ReviewTimeline::readingsOf($case);
        if ($readings->isEmpty()) {
            return 'У этого случая нет чтений новой системы.';
        }
        $history = RequestStepOutcome::query()->where('request_id', $case->request_id)->get(['verb', 'step_verb', 'recommended_at', 'superseded_at']);
        [$points, $error] = self::points(
            $readings->map(fn (RequestReading $r) => ['id' => $r->id, 'at' => $r->created_at->format('Y-m-d H:i:s'), 'verb' => StepVerb::fromLive($r->step['verb'] ?? null)])->all(),
            $marks,
            fn (string $at) => PictureReviewQueue::liveAt($history, Carbon::parse($at))?->step_verb,
        );
        if ($error !== null) {
            return $error;
        }
        $first = collect($points)->firstWhere('wrong', true);
        $verdict = $unseen ? ReviewCase::UNSEEN : ($first !== null ? ReviewCase::WRONG : ReviewCase::RIGHT);
        $note = trim($note) !== '' ? mb_substr(trim($note), 0, 2000) : null;
        DB::transaction(function () use ($case, $by, $points, $first, $verdict, $note) {
            $case->forceFill([
                'points' => $points, 'verdict' => $verdict, 'note' => $note, 'reviewer_id' => $by->id, 'reviewed_at' => now(),
                'correct_verb' => $first !== null ? StepVerb::tryFrom((string) ($first['right'] ?? $first['verb'])) : null,
                'layer' => $first !== null ? ReviewCase::WHATS[$first['what']][1] : null,
            ])->save();
            // Замечание менеджера, из-за которого случай попал в очередь, разобрано.
            if ($case->feedback_id) {
                $wrong = collect($points)->where('wrong', true)->count();
                PlanStepFeedback::query()->whereKey($case->feedback_id)->update(['status' => PlanStepFeedback::REVIEWED, 'reviewed_at' => now(), 'updated_at' => now(),
                    'review_note' => 'Куратор '.$by->name.': '.ReviewCase::VERDICTS[$verdict].($wrong ? ', ошибок '.$wrong : '').($note !== null ? '. '.mb_substr($note, 0, 500) : '')]);
            }
        });

        return null;
    }

    /**
     * Точки ленты с отметками куратора. Отметка без «что не так» не принимается; верный шаг, совпавший с шагом системы, —
     * значит, шаг верный, а ошибка в понимании.
     *
     * @param  list<array{id: int, at: string, verb: ?StepVerb}>  $readings
     * @param  array<int|string, array{step?: string, what?: string, note?: string}>  $marks
     * @param  \Closure(string): ?StepVerb  $live  совет нынешней системы на момент
     * @return array{0: list<array>, 1: ?string}
     */
    public static function points(array $readings, array $marks, \Closure $live): array
    {
        $out = [];
        foreach ($readings as $r) {
            $m = $marks[$r['id']] ?? $marks[(string) $r['id']] ?? null;
            $wrong = is_array($m);
            $what = $wrong ? (string) ($m['what'] ?? '') : '';
            if ($wrong && ! isset(ReviewCase::WHATS[$what])) {
                return [[], 'Отметьте, что система поняла не так, — в точке '.substr($r['at'], 11, 5).'.'];
            }
            $right = $wrong ? StepVerb::tryFrom((string) ($m['step'] ?? '')) : null;
            $out[] = ['reading' => $r['id'], 'at' => $r['at'], 'verb' => $r['verb']?->value, 'live' => $live($r['at'])?->value, 'wrong' => $wrong,
                'right' => $right !== null && $right !== $r['verb'] ? $right->value : null, 'what' => $wrong ? $what : null,
                'note' => $wrong && trim((string) ($m['note'] ?? '')) !== '' ? mb_substr(trim((string) $m['note']), 0, 500) : null];
        }

        return [$out, null];
    }

    /**
     * Новая и нынешняя система на одних точках — только случайные случаи: остальные отобраны как подозрительные.
     *
     * @return array{cases: int, total: int, reading: int, understood: int, live_total: int, live: int}
     */
    public function comparison(): array
    {
        return self::compare(ReviewCase::query()->where('source', ReviewCase::RANDOM)->whereIn('verdict', [ReviewCase::RIGHT, ReviewCase::WRONG])->whereNotNull('points')->get(['points']));
    }

    /** @param  iterable<ReviewCase>  $cases */
    public static function compare(iterable $cases): array
    {
        $out = ['cases' => 0, 'total' => 0, 'reading' => 0, 'understood' => 0, 'live_total' => 0, 'live' => 0];
        foreach ($cases as $c) {
            $out['cases']++;
            foreach ((array) $c->points as $p) {
                $right = $p['right'] ?? $p['verb'];
                $out['total']++;
                $out['reading'] += (int) (($p['right'] ?? null) === null);
                $out['understood'] += (int) ! $p['wrong'];
                if (($p['live'] ?? null) !== null) {
                    $out['live_total']++;
                    $out['live'] += (int) ($p['live'] === $right);
                }
            }
        }

        return $out;
    }

    /**
     * Доля верных шагов новой системы по неделям — по точкам случайной выборки.
     *
     * @return Collection<string, array{from: Carbon, total: int, right: int, unseen: int}>  понедельник => итог, новые первыми
     */
    public function weeks(int $weeks = 8): Collection
    {
        return self::byWeek(ReviewCase::query()->where('source', ReviewCase::RANDOM)->whereIn('verdict', array_keys(ReviewCase::VERDICTS))
            ->where('reviewed_at', '>=', now()->startOfWeek()->subWeeks($weeks - 1))->get(['verdict', 'points', 'reviewed_at']));
    }

    /** @param  iterable<ReviewCase>  $cases */
    public static function byWeek(iterable $cases): Collection
    {
        return collect($cases)->groupBy(fn ($c) => Carbon::parse($c->reviewed_at)->startOfWeek()->toDateString())
            ->map(function (Collection $g, string $monday) {
                $points = $g->where('verdict', '!=', ReviewCase::UNSEEN)->flatMap(fn ($c) => (array) $c->points);

                return ['from' => Carbon::parse($monday), 'total' => $points->count(), 'right' => $points->filter(fn ($p) => ($p['right'] ?? null) === null)->count(),
                    'unseen' => $g->where('verdict', ReviewCase::UNSEEN)->count()];
            })
            ->sortKeysDesc();
    }

    /**
     * Частые ошибки за $days дней: шаг новой системы → верный шаг и что она поняла не так.
     *
     * @return Collection<int, array{was: string, correct: string, what: string, count: int}>
     */
    public function mistakes(int $days = 30): Collection
    {
        return self::mistakesOf(ReviewCase::query()->where('verdict', ReviewCase::WRONG)->where('reviewed_at', '>=', now()->subDays($days))->get(['points']));
    }

    /** @param  iterable<ReviewCase>  $cases */
    public static function mistakesOf(iterable $cases): Collection
    {
        $label = fn (?string $v) => StepVerb::tryFrom((string) $v)?->label() ?? '—';

        return collect($cases)->flatMap(fn ($c) => (array) $c->points)->where('wrong', true)
            ->groupBy(fn ($p) => $p['verb'].'|'.($p['right'] ?? '').'|'.$p['what'])
            ->map(fn (Collection $g) => ['was' => $label($g->first()['verb']), 'correct' => $g->first()['right'] ? $label($g->first()['right']) : 'тот же шаг',
                'what' => ReviewCase::WHATS[$g->first()['what']][0] ?? '', 'count' => $g->count()])
            ->sortByDesc('count')->values()->take(10);
    }
}
