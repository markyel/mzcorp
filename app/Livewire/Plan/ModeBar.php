<?php

namespace App\Livewire\Plan;

use App\Models\Request;
use App\Services\Plan\PlanMarkService;
use App\Services\Plan\PlanModeService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Полоса «Режим плана» под шапкой на любой странице mzcorp (layouts.app), пока менеджер делает шаг из «Моего плана»
 * (PlanModeService): какой шаг, что сделать, видит ли система результат; «Сделал — к следующему шагу», «Отложить»,
 * «Выйти из плана». Решение заказчика по макету — полоса сверху, и на телефоне тоже (01.12.2026).
 */
class ModeBar extends Component
{
    public bool $gone = false;

    #[Computed]
    public function mode(): ?array
    {
        return app(PlanModeService::class)->current();
    }

    /** Что видит система по шагу: PlanModeService::WAITING | CHECKING | DONE. */
    #[Computed]
    public function state(): string
    {
        $m = $this->mode;
        $r = $m ? Request::query()->with('picture:id,request_id,next_step_key,built_at')
            ->find($m['request_id'], ['id', 'status', 'merged_into_id', 'last_activity_at']) : null;
        if ($r === null) {
            return PlanModeService::DONE;
        }
        $closed = $r->merged_into_id !== null || in_array($r->status?->value, ['closed_won', 'closed_lost'], true);

        return PlanModeService::state($r->picture?->next_step_key, $m['step_key'], $closed, $r->last_activity_at, $r->picture?->built_at, Carbon::parse($m['since']));
    }

    /** «Сделал — к следующему шагу»: система результата ещё не видит — отметка «начал» (шаг закроется сам), и в план. */
    public function finish(): void
    {
        $m = $this->mode;
        if ($m === null) {
            $this->gone = true;

            return;
        }
        if ($this->state !== PlanModeService::DONE) {
            app(PlanMarkService::class)->start(auth()->user(), $this->request($m['request_id']), $m['step_key']);
        }
        $this->toPlan($m);
    }

    public function postpone(string $choice): void
    {
        $m = $this->mode;
        if ($m === null || ! array_key_exists($choice, PlanMarkService::POSTPONE)) {
            return;
        }
        app(PlanMarkService::class)->postpone(auth()->user(), $this->request($m['request_id']), $m['step_key'], $choice);
        $this->toPlan($m);
    }

    /** «Выйти из плана»: полоса пропадает, шаг остаётся в плане как был. */
    public function leave(): void
    {
        app(PlanModeService::class)->leave();
        $this->gone = true;
    }

    private function toPlan(array $m): void
    {
        app(PlanModeService::class)->leave();
        $this->redirect(route('plan.index', $m['owner_id'] ? ['m' => $m['owner_id']] : []));
    }

    private function request(int $id): Request
    {
        $r = Request::query()->findOrFail($id);
        abort_unless($r->isAccessibleBy(auth()->user()), 403);

        return $r;
    }

    public function render()
    {
        return view('livewire.plan.mode-bar');
    }
}
