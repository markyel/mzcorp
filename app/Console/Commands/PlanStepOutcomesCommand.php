<?php

namespace App\Console\Commands;

use App\Enums\StepOutcome;
use App\Enums\StepVerb;
use App\Models\RequestPicture;
use App\Models\RequestStepOutcome;
use App\Services\Request\Picture\StepOutcomeService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Чем кончились советы «следующий шаг» (StepOutcomeService): подвести итоги и показать сводку.
 *
 *   php artisan plan:step-outcomes                    — подвести итоги (по расписанию, раз в сутки)
 *   php artisan plan:step-outcomes --dry-run          — только показать, ничего не записывая
 *   php artisan plan:step-outcomes --current --days=3 — без журнала: нынешние шаги, которым уже N дней (для проверки правил)
 */
class PlanStepOutcomesCommand extends Command
{
    protected $signature = 'plan:step-outcomes
        {--dry-run : не записывать итоги}
        {--current : разобрать нынешние шаги открытых заявок, без журнала}
        {--days=3 : для --current — шаги за столько дней}
        {--show=20 : сколько строк показать}';

    protected $description = 'Советы «следующий шаг»: сделал ли менеджер рекомендованное';

    public function handle(StepOutcomeService $service): int
    {
        $rows = $this->option('current') ? $this->current($service) : $service->resolve(save: ! $this->option('dry-run'));
        foreach ($rows->shuffle()->take((int) $this->option('show')) as $o) {
            $this->line(sprintf('%s · %s · %s', $o->request?->internal_code ?? '#'.$o->request_id, $o->recommended_at?->format('d.m H:i'), $o->verb));
            $this->line('    '.$o->outcome?->label().($o->actual ? ': '.(StepOutcomeService::TYPES[$o->actual['type']] ?? $o->actual['type'])
                .' '.$o->actual['at'].($o->actual['text'] !== '' ? ' — '.mb_substr($o->actual['text'], 0, 110) : '') : ''));
        }
        $table = $rows->groupBy('verb')->map(fn (Collection $g, string $verb) => [$verb, $g->count(),
            ...array_map(fn (StepOutcome $c) => $g->where('outcome', $c)->count() ?: '', StepOutcome::cases())])->sortByDesc(1)->values()->all();
        $this->table(['Шаг', 'Всего', ...array_map(fn (StepOutcome $c) => $c->label(), StepOutcome::cases())], $table);

        return self::SUCCESS;
    }

    /** @return Collection<int, RequestStepOutcome> */
    private function current(StepOutcomeService $service): Collection
    {
        return RequestPicture::query()->with('request')->whereNotNull('next_step')->where('next_step_at', '>=', now()->subDays((int) $this->option('days')))
            ->whereHas('request', fn ($q) => $q->whereNull('closed_at'))->get()
            ->map(function (RequestPicture $p) use ($service) {
                $verb = StepVerb::fromLive($p->next_step['verb'] ?? null);
                if ($verb === null || $p->next_step_at === null) {
                    return null;
                }
                $due = $service->due($p->next_step_at);
                [$outcome, $event] = StepOutcomeService::decide($verb, $service->events($p->request_id, $p->next_step_at, now()), false, $due->isPast());
                if ($outcome === StepOutcome::Dropped) {
                    return null; // ждём, и ничего не случилось — совет ещё в силе
                }
                $o = new RequestStepOutcome(['request_id' => $p->request_id, 'verb' => $p->next_step['verb'], 'step_verb' => $verb, 'recommended_at' => $p->next_step_at, 'outcome' => $outcome, 'actual' => $event]);

                return $o->setRelation('request', $p->request);
            })->filter()->values();
    }
}
