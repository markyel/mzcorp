<?php

namespace App\Livewire\Analytics;

use App\Enums\Role as RoleEnum;
use App\Models\LossReview;
use App\Services\Analytics\LossReviewService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Потери без КП» для руководства (решение заказчика 16.12.2026): заявки, закрытые потерей без КП и номера 1С, по группам —
 * ошибка системы / честный отказ / клиент отказался / клиент не ответил на вопрос / можно было дать КП / недоработка.
 * Группы ставят правила (LossReviewService), руководитель может поправить — правка остаётся. Вкладка «Ошибки системы» —
 * журнал для правки правил. Доступ — как у аналитики.
 */
class Losses extends Component
{
    public const PERIODS = ['7' => '7 дн.', '10' => '10 дн.', '30' => '30 дн.'];

    #[Url(as: 'p', except: '10')]
    public string $period = '10';

    #[Url(as: 'g', except: '')]
    public string $group = '';

    #[Url(as: 'm', except: '')]
    public string $manager = '';

    #[Url(as: 'tab', except: 'list')]
    public string $tab = 'list';

    public function mount(LossReviewService $service): void
    {
        abort_unless(auth()->user()?->hasAnyRole([RoleEnum::HeadOfSales->value, RoleEnum::Director->value, RoleEnum::Secretary->value, RoleEnum::Admin->value]),
            403, 'Раздел доступен РОПу, директорату, секретарю и админам.');
        // Разбор пересчитывается утром по расписанию; сегодня ещё не было (первый вход, сбой) — считаем сейчас.
        if (! LossReview::query()->where('computed_at', '>=', today())->exists()) {
            $service->refresh(now()->subDays(30)->startOfDay(), now());
        }
    }

    public function setPeriod(string $p): void
    {
        $this->period = array_key_exists($p, self::PERIODS) ? $p : '10';
    }

    public function setGroup(string $g): void
    {
        $this->group = array_key_exists($g, LossReviewService::GROUPS) && $this->group !== $g ? $g : '';
    }

    public function setManager(string $id): void
    {
        $this->manager = $this->manager === $id ? '' : $id;
    }

    public function clearFilters(): void
    {
        $this->manager = '';
        $this->group = '';
    }

    public function setTab(string $t): void
    {
        $this->tab = $t === 'journal' ? 'journal' : 'list';
    }

    public function recompute(LossReviewService $service): void
    {
        $n = $service->refresh(now()->subDays(30)->startOfDay(), now());
        unset($this->reviews);
        $this->dispatch('toast', message: 'Пересчитано: '.$n.' заявок за 30 дней. Правки руководителя сохранены.', type: 'success');
    }

    /** Правка руководителя: своя группа (и вид ошибки системы) с пояснением; пустая группа — вернуть правила. */
    public function override(int $requestId, string $group, string $kind = '', string $note = ''): void
    {
        abort_unless(auth()->user()?->hasAnyRole([RoleEnum::HeadOfSales->value, RoleEnum::Director->value, RoleEnum::Admin->value]), 403);
        app(LossReviewService::class)->override($requestId, $group !== '' ? $group : null, $kind !== '' ? $kind : null, $note, auth()->user());
        unset($this->reviews);
        $this->dispatch('toast', message: $group !== '' ? 'Группа изменена, правка сохранена.' : 'Вернули группу по правилам.', type: 'success');
    }

    /** @return Collection<int, LossReview> все разобранные за период (без фильтров группы и менеджера) */
    #[Computed]
    public function reviews(): Collection
    {
        return LossReview::query()
            ->with(['request:id,internal_code,subject,client_email,client_name,closed_lost_reason,closed_at,messenger_chat_id', 'manager:id,name', 'manualBy:id,name'])
            ->where('closed_at', '>=', now()->subDays((int) $this->period)->startOfDay())
            ->orderByDesc('closed_at')
            ->get();
    }

    /** @return Collection<int, LossReview> */
    #[Computed]
    public function shown(): Collection
    {
        return $this->reviews
            ->filter(fn (LossReview $r) => ($this->group === '' || $r->group() === $this->group) && ($this->manager === '' || (string) $r->manager_id === $this->manager))
            ->filter(fn (LossReview $r) => $this->tab !== 'journal' || $r->group() === 'system_error')
            ->values();
    }

    /** @return array<string, int> группа => заявок (с фильтром менеджера) */
    #[Computed]
    public function groupCounts(): array
    {
        $out = array_fill_keys(array_keys(LossReviewService::GROUPS), 0);
        foreach ($this->reviews as $r) {
            if ($this->manager === '' || (string) $r->manager_id === $this->manager) {
                $out[$r->group()]++;
            }
        }

        return $out;
    }

    /** @return array<int, array{name: string, groups: array<string, int>, total: int}> менеджер => группы */
    #[Computed]
    public function byManager(): array
    {
        $out = [];
        foreach ($this->reviews as $r) {
            $id = (int) $r->manager_id;
            $out[$id] ??= ['name' => $r->manager?->name ?? 'не назначен', 'groups' => array_fill_keys(array_keys(LossReviewService::GROUPS), 0), 'total' => 0];
            $out[$id]['groups'][$r->group()]++;
            $out[$id]['total']++;
        }
        uasort($out, fn ($a, $b) => ($b['groups']['underwork'] + $b['groups']['possible_underwork']) <=> ($a['groups']['underwork'] + $a['groups']['possible_underwork']) ?: $b['total'] <=> $a['total']);

        return $out;
    }

    /** @return array<string, int> вид ошибки системы => заявок */
    #[Computed]
    public function journal(): array
    {
        $out = [];
        foreach ($this->reviews as $r) {
            if ($r->group() === 'system_error') {
                $k = $r->kind() ?? 'other';
                $out[$k] = ($out[$k] ?? 0) + 1;
            }
        }
        arsort($out);

        return $out;
    }

    public function canEdit(): bool
    {
        return (bool) auth()->user()?->hasAnyRole([RoleEnum::HeadOfSales->value, RoleEnum::Director->value, RoleEnum::Admin->value]);
    }

    public function render()
    {
        return view('livewire.analytics.losses');
    }
}
