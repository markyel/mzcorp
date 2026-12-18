<?php

namespace App\Livewire\Admin\PictureReview;

use App\Enums\Role as RoleEnum;
use App\Models\PictureReviewCase as ReviewCase;
use App\Services\Request\Picture\PictureReviewService;
use App\Services\Request\Picture\ReviewTimeline;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Разбор шагов» — раздел кураторов (РОП, директорат, админ; решение заказчика 17.12.2026): очередь заявок на день, по
 * каждой — лента (18.12.2026): переписка по порядку и после каждого письма, что новая система увидела и какой шаг выбрала;
 * куратор отмечает ошибку у точки. Там же доля верных шагов по неделям и частые ошибки. Данные заявок раздел не меняет.
 */
class Index extends Component
{
    public const ROLES = [RoleEnum::HeadOfSales, RoleEnum::Director, RoleEnum::Admin];

    #[Url(as: 'case', except: null)]
    public ?int $caseId = null;

    #[Url(as: 'tab', except: 'queue')]
    public string $tab = 'queue';

    public function mount(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(array_column(self::ROLES, 'value')), 403, 'Раздел доступен РОПу, директорату и админам.');
        $this->caseId ??= $this->queue->first()?->id;
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['queue', 'done', 'stats'], true) ? $tab : 'queue';
        $this->caseId = match ($this->tab) {
            'queue' => $this->queue->first()?->id,
            'done' => $this->reviewed->first()?->id,
            default => null,
        };
    }

    public function pick(int $id): void
    {
        $this->caseId = $id;
    }

    /** Разбор ленты: отметки у точек (пусто — всё верно) или «по данным не понять». */
    public function record(int $id, array $marks, bool $unseen, string $note, PictureReviewService $service): void
    {
        $error = $service->record(ReviewCase::query()->with('request:id,created_at')->findOrFail($id), auth()->user(), $marks, $unseen, $note);
        if ($error !== null) {
            $this->dispatch('toast', type: 'error', message: $error);

            return;
        }
        unset($this->queue, $this->reviewed, $this->current, $this->timeline, $this->comparison);
        if ($this->tab === 'queue') {
            $this->caseId = $this->queue->first()?->id;
        }
        $this->dispatch('toast', type: 'success', message: $this->tab === 'queue' && $this->caseId === null ? 'Записано. Очередь на сегодня разобрана.' : 'Записано.');
    }

    /** @return Collection<int, ReviewCase> неразобранные: по приоритету источника */
    #[Computed]
    public function queue(): Collection
    {
        $order = array_flip(array_keys(ReviewCase::SOURCES));

        return ReviewCase::query()->whereNull('verdict')->with(['request:id,internal_code,subject,client_name,status,assigned_user_id', 'request.assignedUser:id,name'])->get()
            ->sortBy(fn (ReviewCase $c) => [$order[$c->source] ?? 9, $c->id])->values();
    }

    /** @return Collection<int, ReviewCase> последние разобранные */
    #[Computed]
    public function reviewed(): Collection
    {
        return ReviewCase::query()->whereIn('verdict', array_keys(ReviewCase::VERDICTS))
            ->with(['request:id,internal_code,subject,client_name,status,assigned_user_id', 'request.assignedUser:id,name', 'reviewer:id,name'])
            ->latest('reviewed_at')->limit(50)->get();
    }

    #[Computed]
    public function current(): ?ReviewCase
    {
        return $this->caseId ? ReviewCase::query()->with(['request.assignedUser:id,name', 'feedback.user:id,name', 'reviewer:id,name'])->find($this->caseId) : null;
    }

    /** @return array{rows: list<array>, later: int, positions: list<array>}|null лента случая */
    #[Computed]
    public function timeline(): ?array
    {
        return $this->current ? app(ReviewTimeline::class)->build($this->current) : null;
    }

    #[Computed]
    public function weeks(): Collection
    {
        return app(PictureReviewService::class)->weeks();
    }

    #[Computed]
    public function mistakes(): Collection
    {
        return app(PictureReviewService::class)->mistakes();
    }

    /** @return array{cases: int, total: int, reading: int, understood: int, live_total: int, live: int} */
    #[Computed]
    public function comparison(): array
    {
        return app(PictureReviewService::class)->comparison();
    }

    public function render()
    {
        return view('livewire.admin.picture-review.index');
    }
}
