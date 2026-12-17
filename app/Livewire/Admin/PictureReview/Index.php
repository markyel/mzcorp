<?php

namespace App\Livewire\Admin\PictureReview;

use App\Enums\Role as RoleEnum;
use App\Models\EmailAttachment;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\RequestPicture;
use App\Services\Request\Picture\PictureReviewService;
use App\Services\Request\Picture\StepOutcomeService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Разбор шагов» — раздел кураторов (РОП, директорат, админ; решение заказчика 17.12.2026): очередь случаев на день, по
 * каждому — что посоветовала система, что было в переписке и что сделал менеджер; вердикт куратора — эталон. Там же доля
 * верных шагов по неделям и частые ошибки. Данные заявок раздел не меняет.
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

    public function decide(int $id, string $verdict, string $correct, string $layer, string $note, PictureReviewService $service): void
    {
        $case = ReviewCase::query()->findOrFail($id);
        $error = $service->verdict($case, auth()->user(), $verdict, $correct, $layer, $note);
        if ($error !== null) {
            $this->dispatch('toast', type: 'error', message: $error);

            return;
        }
        unset($this->queue, $this->reviewed, $this->current);
        if ($this->tab === 'queue') {
            $this->caseId = $this->queue->first()?->id;
        }
        $this->dispatch('toast', type: 'success', message: $this->tab === 'queue' && $this->caseId === null ? 'Вердикт записан. Очередь на сегодня разобрана.' : 'Вердикт записан.');
    }

    /** Ответы нового чтения писем: исправления куратора (пусто — всё верно). */
    public function checkAnswers(int $id, array $changes, array $added, PictureReviewService $service): void
    {
        $error = $service->answers(ReviewCase::query()->with('reading')->findOrFail($id), auth()->user(), $changes, $added);
        unset($this->current, $this->comparison);
        $this->dispatch('toast', type: $error === null ? 'success' : 'error', message: $error ?? 'Записано. Теперь отметьте шаг, если ещё не отметили.');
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
        return $this->caseId ? ReviewCase::query()->with(['request.assignedUser:id,name', 'feedback.user:id,name', 'outcome', 'reviewer:id,name', 'reading'])->find($this->caseId) : null;
    }

    /**
     * Заявка случая: лента писем с вложениями, позиции, что сделано после совета.
     *
     * @return array{letters: list<array>, positions: list<array>, after: list<array>}|null
     */
    #[Computed]
    public function details(): ?array
    {
        $case = $this->current;
        if ($case === null) {
            return null;
        }
        $picture = (array) (RequestPicture::query()->where('request_id', $case->request_id)->first(['picture'])?->picture ?? []);
        $letters = array_values(array_filter((array) ($picture['letters'] ?? []), fn ($l) => ($l['request'] ?? null) === null));
        $files = EmailAttachment::query()->whereIn('email_message_id', array_values(array_filter(array_column($letters, 'id'), 'is_int')))->orderBy('id')->get()
            ->reject(fn (EmailAttachment $a) => EmailAttachment::isSignatureImage($a) || \App\Services\RequestItemParsingService::isOwnEmbeddedImage($a))->groupBy('email_message_id');

        return [
            'letters' => array_map(fn ($l) => $l + ['attachments' => is_int($l['id'] ?? null) ? ($files[$l['id']] ?? collect()) : collect()], $letters),
            'positions' => (array) ($picture['positions'] ?? []),
            'after' => $case->recommended_at ? app(StepOutcomeService::class)->events($case->request_id, $case->recommended_at, now()) : [],
        ];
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

    /** @return array{total: int, live: int, reading: int, checked: int, answers: int, wrong: int} */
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
