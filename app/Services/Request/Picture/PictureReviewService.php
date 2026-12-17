<?php

namespace App\Services\Request\Picture;

use App\Enums\StepLayer;
use App\Enums\StepVerb;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\PlanStepFeedback;
use App\Models\User;
use App\Services\Request\Reading\ReadingQuestions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Вердикты кураторов (РОП, директорат, админ — решение заказчика 17.12.2026). Вердикт — эталон; отметка менеджера и его
 * действия — только сигнал, в эталон они попадают через куратора. Данные заявки раздел не меняет.
 */
class PictureReviewService
{
    /** @return string|null что не заполнено; null — вердикт записан */
    public function verdict(ReviewCase $case, User $by, string $verdict, string $correct = '', string $layer = '', string $note = ''): ?string
    {
        $verb = StepVerb::tryFrom($correct);
        $where = StepLayer::tryFrom($layer);
        $error = self::missing($verdict, $verb, $where, $case->step_verb);
        if ($error !== null) {
            return $error;
        }
        $wrong = $verdict === ReviewCase::WRONG;
        DB::transaction(function () use ($case, $by, $verdict, $verb, $where, $note, $wrong) {
            $case->forceFill([
                'verdict' => $verdict, 'correct_verb' => $wrong ? $verb : null, 'layer' => $wrong ? $where : null,
                'note' => trim($note) !== '' ? mb_substr(trim($note), 0, 2000) : null, 'reviewer_id' => $by->id, 'reviewed_at' => now(),
            ])->save();
            // Замечание менеджера, из-за которого случай попал в очередь, разобрано.
            if ($case->feedback_id) {
                PlanStepFeedback::query()->whereKey($case->feedback_id)->update(['status' => PlanStepFeedback::REVIEWED, 'reviewed_at' => now(), 'updated_at' => now(),
                    'review_note' => 'Куратор '.$by->name.': '.ReviewCase::VERDICTS[$verdict].($wrong ? ', верно — «'.$verb->label().'»' : '').(trim($note) !== '' ? '. '.mb_substr(trim($note), 0, 500) : '')]);
            }
        });

        return null;
    }

    /**
     * Проверка ответов нового чтения: исправления куратора → верные ответы (эталон контрольного набора). Пустые
     * исправления — тоже эталон: всё прочитано верно.
     *
     * @param  array<string, string>  $changes  ключ вопроса => верный ответ
     * @param  list<array{kind: string, doc?: ?string, about: string}>  $added  открытое, чего система не заметила
     * @return string|null  что не так; null — записано
     */
    public function answers(ReviewCase $case, User $by, array $changes, array $added = []): ?string
    {
        $reading = $case->reading;
        if ($reading === null) {
            return 'У этого случая нет нового разбора.';
        }
        $questions = collect(ReadingQuestions::list((array) $reading->answers, (array) $reading->facts))->keyBy('key');
        $changes = collect($changes)->filter(fn ($v, $k) => is_string($v) && isset($questions[$k]['options'][$v]) && $v !== $questions[$k]['value'])->all();
        $added = array_values(array_filter($added, fn ($t) => is_array($t) && isset(ReadingQuestions::THREADS[$t['kind'] ?? ''])));
        if (array_filter($added, fn ($t) => trim((string) ($t['about'] ?? '')) === '') !== []) {
            return 'Напишите, что именно система не заметила.';
        }
        $case->forceFill([
            'corrections' => ['changes' => $changes, 'added' => $added, 'by' => $by->id, 'at' => now()->toDateTimeString()],
            'gold_answers' => ReadingQuestions::apply((array) $reading->answers, $changes, $added),
        ])->save();

        return null;
    }

    /**
     * Оба способа на одних и тех же вердиктах: нынешний шаг и новый разбор. Только случайные случаи с новым разбором.
     *
     * @return array{total: int, live: int, reading: int, checked: int, answers: int, wrong: int}
     */
    public function comparison(): array
    {
        return self::compare(ReviewCase::query()->where('source', ReviewCase::RANDOM)->whereNotNull('reading_id')->with('reading:id,facts,answers')->get());
    }

    /** @param  iterable<ReviewCase>  $cases */
    public static function compare(iterable $cases): array
    {
        $out = ['total' => 0, 'live' => 0, 'reading' => 0, 'checked' => 0, 'answers' => 0, 'wrong' => 0];
        foreach ($cases as $c) {
            if (($right = $c->rightVerb()) !== null) {
                $out['total']++;
                $out['live'] += (int) ($c->step_verb === $right);
                $out['reading'] += (int) ($c->reading_verb === $right);
            }
            if ($c->corrections !== null && $c->reading !== null) {
                $out['checked']++;
                $out['answers'] += count(ReadingQuestions::list((array) $c->reading->answers, (array) $c->reading->facts));
                $out['wrong'] += count((array) ($c->corrections['changes'] ?? [])) + count((array) ($c->corrections['added'] ?? []));
            }
        }

        return $out;
    }

    public static function missing(string $verdict, ?StepVerb $correct, ?StepLayer $layer, ?StepVerb $was): ?string
    {
        return match (true) {
            ! isset(ReviewCase::VERDICTS[$verdict]) => 'Выберите вердикт.',
            $verdict !== ReviewCase::WRONG => null,
            $correct === null => 'Выберите верный шаг.',
            $correct === $was => 'Верный шаг совпадает с советом системы — тогда шаг верный.',
            $layer === null => 'Укажите, где ошибка: данные, чтение письма или правило.',
            default => null,
        };
    }

    /**
     * Доля верных шагов по неделям — только случайная выборка: остальные случаи отобраны как подозрительные.
     *
     * @return Collection<string, array{from: Carbon, total: int, right: int, unseen: int}>  понедельник => итог, новые первыми
     */
    public function weeks(int $weeks = 8): Collection
    {
        return self::byWeek(ReviewCase::query()->where('source', ReviewCase::RANDOM)->whereIn('verdict', array_keys(ReviewCase::VERDICTS))
            ->where('reviewed_at', '>=', now()->startOfWeek()->subWeeks($weeks - 1))->get(['verdict', 'reviewed_at']));
    }

    /** @param  iterable<ReviewCase>  $cases */
    public static function byWeek(iterable $cases): Collection
    {
        return collect($cases)->groupBy(fn ($c) => Carbon::parse($c->reviewed_at)->startOfWeek()->toDateString())
            ->map(fn (Collection $g, string $monday) => ['from' => Carbon::parse($monday),
                'total' => $g->whereIn('verdict', [ReviewCase::RIGHT, ReviewCase::WRONG])->count(), 'right' => $g->where('verdict', ReviewCase::RIGHT)->count(),
                'unseen' => $g->where('verdict', ReviewCase::UNSEEN)->count()])
            ->sortKeysDesc();
    }

    /**
     * Частые ошибки за $days дней: совет системы → верный шаг, по слоям.
     *
     * @return Collection<int, array{was: string, correct: ?string, layer: ?string, count: int}>
     */
    public function mistakes(int $days = 30): Collection
    {
        return ReviewCase::query()->where('verdict', ReviewCase::WRONG)->where('reviewed_at', '>=', now()->subDays($days))->get()
            ->groupBy(fn (ReviewCase $c) => $c->live_verb.'|'.$c->correct_verb?->value.'|'.$c->layer?->value)
            ->map(fn (Collection $g) => ['was' => $g->first()->live_verb, 'correct' => $g->first()->correct_verb?->label(), 'layer' => $g->first()->layer?->label(), 'count' => $g->count()])
            ->sortByDesc('count')->values()->take(10);
    }
}
