<?php

namespace App\Livewire\Plan;

use App\Models\Request;
use App\Models\User;
use App\Services\Plan\PlanBoard;
use App\Services\Plan\PlanMarkService;
use App\Services\Plan\PlanModeService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Мой план» — следующий шаг по каждой открытой заявке менеджера, одной последовательностью (PlanBoard). РОП, директор
 * и админ смотрят план любого менеджера. Отметки — PlanMarkService; шаг закрывается сам, когда система увидит
 * результат (сменится шаг заявки).
 */
class MyPlan extends Component
{
    #[Url(as: 'm', except: null)]
    public ?int $managerId = null;

    public ?int $current = null;

    /** Справа вместо шага — группа: ждём ответа, сделано, отложено, вне системы, неверно (null — текущий шаг). */
    public ?string $show = null;

    private const GROUPS = ['waiting', 'started', 'postponed', 'offline', 'wrong'];

    public function mount(): void
    {
        if (! $this->canChoose()) {
            $this->managerId = null;
        }
        // Вернулся в план — режим плана с прошлого шага закончен: полоса на других страницах больше не нужна.
        app(PlanModeService::class)->leave();
    }

    public function canChoose(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['head_of_sales', 'director', 'admin']);
    }

    #[Computed]
    public function owner(): User
    {
        $me = auth()->user();
        if ($this->managerId !== null && $this->canChoose()) {
            return User::query()->findOrFail($this->managerId);
        }

        return $me;
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function managers(): Collection
    {
        // Все, у кого есть открытые заявки, — не только роль «менеджер» (у Ильи Курзаева другая роль, а заявок больше всех).
        return $this->canChoose() ? User::query()->whereIn('id', Request::query()->whereNull('merged_into_id')
            ->whereNotIn('status', ['closed_won', 'closed_lost'])->whereNotNull('assigned_user_id')->distinct()->pluck('assigned_user_id'))
            ->orderBy('name')->get(['id', 'name']) : collect();
    }

    #[Computed]
    public function board(): array
    {
        return app(PlanBoard::class)->forUser($this->owner, $this->current);
    }

    /** Сборка картины, которую видно сейчас: изменилась — сводка и шаг подтягиваются (pictureCheck). */
    public ?string $pictureSeen = null;

    private function nowRequestId(): ?int
    {
        return $this->board['now']['request_id'] ?? null;
    }

    /**
     * Сводка заявки текущего шага — та же, что в карточке (partials.picture-summary): решать шаг, не открывая заявку.
     *
     * @return array{picture: array, stale: bool}|null
     */
    #[Computed]
    public function requestPicture(): ?array
    {
        $id = $this->nowRequestId();
        $p = $id ? \App\Models\RequestPicture::query()->where('request_id', $id)->first(['picture', 'built_at', 'updated_at']) : null;
        if ($p === null) {
            return null;
        }
        $this->pictureSeen = $p->updated_at?->toDateTimeString();
        $last = Request::query()->whereKey($id)->value('last_activity_at');

        return ['picture' => (array) $p->picture, 'stale' => $last !== null && $p->built_at !== null && \Illuminate\Support\Carbon::parse($last)->gt($p->built_at)];
    }

    /** «Коротко о заявке» текущего шага (RequestStoryService::forView). */
    #[Computed]
    public function requestStory(): ?array
    {
        try {
            $id = $this->nowRequestId();

            return $id ? app(\App\Services\Request\Picture\RequestStoryService::class)->forView($id) : null;
        } catch (\Throwable $e) {
            return null; // рассказ — подсказка: без него план работает
        }
    }

    /** Файлы заявки текущего шага с предпросмотром (RequestFilesService). */
    #[Computed]
    public function requestFiles(): array
    {
        $id = $this->nowRequestId();
        $r = $id ? Request::query()->find($id) : null;
        if ($r === null || ! $r->isAccessibleBy(auth()->user())) {
            return [];
        }
        try {
            return app(\App\Services\Request\RequestFilesService::class)->forRequest($r, auth()->user());
        } catch (\Throwable $e) {
            return []; // файлы — подсказка: без них план работает
        }
    }

    /** Опрос сводки: картина заявки пересобрана — перерисовать шаг и сводку; иначе ничего не рисуем. */
    public function pictureCheck(): void
    {
        $id = $this->nowRequestId();
        $at = $id ? \App\Models\RequestPicture::query()->where('request_id', $id)->value('updated_at') : null;
        if ($at === null || \Illuminate\Support\Carbon::parse($at)->toDateTimeString() === $this->pictureSeen) {
            $this->skipRender();

            return;
        }
        unset($this->board, $this->requestPicture, $this->requestStory, $this->requestFiles);
    }

    public function pick(int $requestId): void
    {
        $this->current = $requestId;
        $this->show = null;
        unset($this->board, $this->requestPicture, $this->requestStory, $this->requestFiles);
    }

    /** Соседний шаг по порядку (стрелки, свайп на телефоне): ничего не отмечает, только листает. */
    public function step(int $delta): void
    {
        $order = $this->board['order'];
        $i = array_search($this->nowRequestId(), $order, true);
        $to = $i === false ? null : ($order[$i + ($delta < 0 ? -1 : 1)] ?? null);
        if ($to !== null) {
            $this->pick($to);
        }
    }

    public function showGroup(?string $group): void
    {
        $this->show = in_array($group, self::GROUPS, true) ? $group : null;
    }

    /** Номер текущего шага по порядку (с 1). */
    public function position(): int
    {
        $i = array_search($this->nowRequestId(), $this->board['order'], true);

        return $i === false ? 1 : $i + 1;
    }

    /**
     * Главная кнопка: в той же вкладке — нужный раздел заявки, сверху полоса режима плана (Plan\ModeBar) с этим шагом.
     * Отметка «начал» — кнопкой «Сделал — к следующему шагу» на полосе, если система к тому времени результата не увидит.
     */
    public function go(int $requestId): void
    {
        $now = $this->board['now'];
        abort_unless($now !== null && $now['request_id'] === $requestId, 404);
        $this->request($requestId);
        app(PlanModeService::class)->enter($now, $this->managerId, $this->position(), count($this->board['order']));
        $this->redirect($now['url']);
    }

    /** Главная кнопка: заявка открывается в новой вкладке (ссылкой), шаг уходит в «Ждут подтверждения». */
    public function start(int $requestId, string $stepKey): void
    {
        app(PlanMarkService::class)->start(auth()->user(), $this->request($requestId), $stepKey);
        $this->done();
    }

    public function offline(int $requestId, string $stepKey, string $reason): void
    {
        app(PlanMarkService::class)->offline(auth()->user(), $this->request($requestId), $stepKey, $reason);
        $this->done();
    }

    public function postpone(int $requestId, string $stepKey, string $choice): void
    {
        app(PlanMarkService::class)->postpone(auth()->user(), $this->request($requestId), $stepKey, $choice);
        $this->done();
    }

    public function wrong(int $requestId, string $stepKey, string $reason, string $stepText, string $comment = '', string $correct = ''): void
    {
        if (! app(PlanMarkService::class)->wrong(auth()->user(), $this->request($requestId), $stepKey, $reason, $stepText, $comment, $correct)) {
            $this->dispatch('toast', type: 'error', message: 'Выберите верный шаг и причину или напишите, что не так.');

            return;
        }
        $this->done();
        $this->dispatch('toast', type: 'success', message: 'Спасибо! Замечание передано РОПу и попадёт в разбор ошибок плана.');
    }

    private function done(): void
    {
        $this->current = null;
        unset($this->board, $this->requestPicture, $this->requestStory, $this->requestFiles);
    }

    private function request(int $id): Request
    {
        $r = Request::query()->findOrFail($id);
        abort_unless($r->isAccessibleBy(auth()->user()), 403);

        return $r;
    }

    public function render()
    {
        return view('livewire.plan.my-plan');
    }
}
