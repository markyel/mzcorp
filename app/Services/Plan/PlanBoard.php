<?php

namespace App\Services\Plan;

use App\Models\PlanStepMark;
use App\Models\Request;
use App\Models\User;

/**
 * «Мой план» менеджера: одна последовательность шагов по его открытым заявкам (и заявкам коллег, которых он
 * замещает), от важного к ожиданию. Решения заказчика по макету (13.11.2026): у шага — заявка, что сделать и
 * законченный комментарий; главная кнопка — само действие (шаг закроется сам, когда система увидит результат);
 * «Сделал вне системы», «Отложить», «Неверно» (уходит РОПу).
 */
class PlanBoard
{
    /** Главная кнопка шага: подпись и вкладка карточки заявки. */
    public const ACTIONS = [
        'Ответить клиенту' => ['Написать ответ', 'thread'],
        'Выставить счёт' => ['Выставить счёт', 'invoices'],
        'Исправить счёт' => ['Исправить счёт', 'invoices'],
        'Подготовить отгрузку' => ['Открыть заявку', 'overview'],
        'Переслать поставщику ответ клиента' => ['Написать поставщику', 'suppliers'],
        'Спросить клиента (вопрос поставщика)' => ['Написать клиенту', 'thread'],
        'Предложить замену' => ['Открыть позиции', 'items'],
        'Подготовить КП' => ['Открыть позиции и КП', 'items'],
        'Решить: дубли позиций' => ['Открыть позиции', 'items'],
        'Запросить данные у клиента' => ['Написать клиенту', 'thread'],
        'Запросить цену у поставщиков' => ['Запросить цены', 'suppliers'],
        'Дозапросить поставщиков' => ['Дозапросить', 'suppliers'],
        'Проверить позиции и подбор' => ['Открыть позиции', 'items'],
        'Выбрать поставщика и актуализировать цену' => ['Выбрать поставщика', 'suppliers'],
        'Ответить поставщику' => ['Открыть поставщиков', 'suppliers'],
        'Напомнить об оплате' => ['Написать напоминание', 'thread'],
        'Напомнить клиенту о КП' => ['Написать напоминание', 'thread'],
        'Напомнить про уточнение' => ['Написать напоминание', 'thread'],
        'Напомнить поставщику' => ['Открыть поставщиков', 'suppliers'],
        'Сверить оплату' => ['Открыть счета', 'invoices'],
        'Закрыть заявку' => ['Открыть заявку', 'overview'],
        'Закрыть: не можем предложить' => ['Открыть позиции', 'items'],
    ];

    /**
     * @return array{now: ?array, next: list<array>, waiting: list<array>, started: list<array>, postponed: list<array>,
     *               offline: list<array>, wrong: list<array>, order: list<int>, total: int, passed: int}
     */
    public function forUser(User $user, ?int $currentRequestId = null): array
    {
        $requests = Request::query()
            ->whereNull('merged_into_id')
            ->whereNotIn('status', ['closed_won', 'closed_lost'])
            ->where(fn ($q) => $q->where('assigned_user_id', $user->id)
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('request_delegations')
                    ->whereColumn('request_delegations.request_id', 'requests.id')
                    ->where('request_delegations.acting_user_id', $user->id)
                    ->whereNull('request_delegations.ended_at')))
            ->whereHas('picture', fn ($q) => $q->whereNotNull('next_step'))
            ->with(['picture:id,request_id,next_step,next_step_key,next_step_priority,built_at', 'organization:id,name'])
            ->get(['id', 'internal_code', 'status', 'client_company', 'client_name', 'client_email', 'organization_id', 'assigned_user_id', 'last_activity_at']);

        $marks = PlanStepMark::query()->whereIn('request_id', $requests->pluck('id'))->get()
            ->keyBy(fn (PlanStepMark $m) => $m->request_id.'|'.$m->step_key);

        $groups = ['now' => null, 'next' => [], 'waiting' => [], 'started' => [], 'postponed' => [], 'offline' => [], 'wrong' => []];
        $actionable = [];
        $atEnd = [];
        foreach ($requests as $r) {
            $pic = $r->picture;
            $step = (array) $pic->next_step;
            $mark = $marks[$r->id.'|'.$pic->next_step_key] ?? null;
            $row = $this->row($r, $step, (string) $pic->next_step_key, (int) $pic->next_step_priority, $mark, $user, $pic->built_at);
            if ($mark?->kind === PlanStepMark::STARTED) {
                $groups['started'][] = $row;
            } elseif ($mark?->kind === PlanStepMark::OFFLINE) {
                $groups['offline'][] = $row;
            } elseif ($mark?->kind === PlanStepMark::WRONG) {
                $groups['wrong'][] = $row;
            } elseif ($mark?->kind === PlanStepMark::POSTPONED && $mark->until !== null && $mark->until->isFuture()) {
                $groups['postponed'][] = $row;
            } elseif (! ($step['acts'] ?? false)) {
                $groups['waiting'][] = $row;
            } elseif ($mark?->kind === PlanStepMark::POSTPONED && $mark->until === null) {
                $atEnd[] = $row;
            } else {
                $actionable[] = $row;
            }
        }
        $byPriority = fn ($a, $b) => $b['priority'] <=> $a['priority'];
        usort($actionable, $byPriority);
        usort($atEnd, $byPriority);
        usort($groups['waiting'], $byPriority);
        $actionable = array_merge($actionable, $atEnd);

        $pick = $currentRequestId !== null ? collect($actionable)->firstWhere('request_id', $currentRequestId) : null;
        $groups['now'] = $pick ?? ($actionable[0] ?? null);
        $groups['next'] = array_values(array_filter($actionable, fn ($r) => $r['request_id'] !== ($groups['now']['request_id'] ?? null)));
        // Шаги по порядку (заявки): «Шаг N из M» и листание к соседнему шагу — текущий стоит на своём месте.
        $groups['order'] = array_column($actionable, 'request_id');
        $groups['passed'] = count($groups['started']) + count($groups['offline']) + count($groups['wrong']);
        $groups['total'] = count($actionable) + $groups['passed'];

        return $groups;
    }

    /** Шаг одной заявки — блок «Рекомендуемый шаг» в карточке; null — заявка закрыта или шага ещё нет. */
    public function forRequest(Request $r, User $viewer): ?array
    {
        $pic = \App\Models\RequestPicture::query()->where('request_id', $r->id)->first(['id', 'next_step', 'next_step_key', 'next_step_priority', 'built_at']);
        if ($pic === null || $pic->next_step === null || in_array($r->status?->value, ['closed_won', 'closed_lost'], true)) {
            return null;
        }
        $mark = PlanStepMark::query()->where('request_id', $r->id)->where('step_key', $pic->next_step_key)->first();

        return $this->row($r, (array) $pic->next_step, (string) $pic->next_step_key, (int) $pic->next_step_priority, $mark, $viewer, $pic->built_at);
    }

    private function row(Request $r, array $step, string $key, int $priority, ?PlanStepMark $mark, User $viewer, ?\DateTimeInterface $builtAt = null): array
    {
        [$label, $tab] = self::ACTIONS[$step['verb'] ?? ''] ?? ['Открыть заявку', 'overview'];
        $object = trim((string) ($step['object'] ?? ''));

        return [
            'request_id' => $r->id,
            'code' => $r->internal_code,
            'client' => trim((string) ($r->organization?->name ?: $r->client_company ?: $r->client_name ?: $r->client_email)),
            'status' => $r->status?->label(),
            'delegated' => (int) $r->assigned_user_id !== (int) $viewer->id,
            'step_key' => $key,
            'priority' => $priority,
            'verb' => (string) ($step['verb'] ?? ''),
            'action' => trim(($step['verb'] ?? '').($object !== '' ? ': '.$object : '')),
            'comment' => (string) ($step['comment'] ?? ''),
            'basis' => (string) ($step['basis'] ?? ''),
            'described' => (bool) ($step['described'] ?? false),
            'since' => $step['since'] ?? null,
            'button' => $label,
            // Остальные наши действия по заявке — каждое со своей кнопкой (RequestNextStepRules: also).
            'also' => array_map(function ($a) use ($r) {
                [$l, $t] = self::ACTIONS[$a['verb'] ?? ''] ?? ['Открыть заявку', 'overview'];

                return ['verb' => (string) ($a['verb'] ?? ''), 'why' => (string) ($a['why'] ?? ''), 'button' => $l, 'tab' => $t,
                    'url' => route('requests.show', ['request' => $r->id, 'tab' => $t] + ($t === 'thread' ? ['reply' => 1] : []))];
            }, (array) ($step['also'] ?? [])),
            'tab' => $tab,
            'acts' => (bool) ($step['acts'] ?? false),
            // Шаг «написать клиенту» (вкладка «Переписка») — карточка открывается сразу с окном ответа (detail: ?reply=1).
            'url' => route('requests.show', ['request' => $r->id, 'tab' => $tab] + ($tab === 'thread' ? ['reply' => 1] : [])),
            'mark' => $mark ? ['kind' => $mark->kind, 'reason' => $mark->reason, 'until' => $mark->until] : null,
            // По заявке было событие после сборки картины — шаг пересчитывается (до ~2 мин): не показываем прежний
            // совет рядом с новым статусом (MZ2026-03503: «ждёт счёт», а шаг ещё «ждать решения по КП»).
            'stale' => $builtAt !== null && $r->last_activity_at !== null && $r->last_activity_at->gt($builtAt),
        ];
    }
}
