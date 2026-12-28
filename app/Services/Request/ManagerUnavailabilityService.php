<?php

namespace App\Services\Request;

use App\Enums\Role as RoleEnum;
use App\Models\Request;
use App\Models\RequestDelegation;
use App\Models\RequestStateChange;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Менеджер «недоступен» — отпуск / командировка / больничный
 * (Foundation Фаза 2).
 *
 * Семантика — DELEGATION, не reassignment. Заявка ОСТАЁТСЯ за оригинальным
 * менеджером (`requests.assigned_user_id` НЕ меняется), но на время его
 * отсутствия выбранный коллега получает временный доступ — видит её в
 * Pool, может работать (отвечать клиенту, менять статус, править позиции).
 * Когда оригинал вернулся → delegation закрывается, коллега больше не
 * видит заявку, оригинал продолжает работу.
 *
 *  - markUnavailable(User, Carbon $until, string $reason, User $by)
 *      — выставить `unavailable_until` + `unavailable_reason`.
 *  - markAvailable(User, User $by)
 *      — снять «недоступен» И закрыть все active delegations этого
 *        менеджера (acting'и больше не видят его заявки).
 *  - delegateActiveRequests(User $unavailable, User $by)
 *      — открыть active-заявкам недоступного менеджера временный доступ
 *        для коллег. Round-robin по available() менеджерам.
 *
 * AssignmentService уже фильтрует по `available()` — недоступный
 * менеджер не получает НОВЫХ заявок. Delegation — отдельный механизм
 * для уже существующих open-заявок.
 */
class ManagerUnavailabilityService
{
    public function __construct(
        private readonly AssignmentService $assignment,
    ) {
    }

    /**
     * Пометить менеджера «недоступен».
     *
     * @param  ?Carbon  $from  начало периода. NULL = «прямо сейчас» (с now()).
     *                        В будущем — планирование, до этого момента
     *                        менеджер ещё в available().
     * @param  bool  $autoDelegate  Открыть активные заявки коллегам автоматически
     *                              в момент начала отсутствия. Применяется
     *                              cron'ом `users:apply-planned-unavailability`
     *                              если from > now(); либо сразу синхронно
     *                              если from <= now() (текущая логика
     *                              UnavailabilityDialog).
     */
    public function markUnavailable(
        User $user,
        ?Carbon $from,
        Carbon $until,
        string $reason,
        ?User $byUser = null,
        bool $autoDelegate = false,
    ): User {
        if (! $user->hasAnyRole(RoleEnum::requestHandlerRoles())) {
            throw new \DomainException('Помечать «недоступен» можно только менеджеров.');
        }
        if ($until->isPast()) {
            throw new \DomainException('Дата возврата должна быть в будущем.');
        }
        if ($from !== null && $from->greaterThanOrEqualTo($until)) {
            throw new \DomainException('Начало периода должно быть раньше даты возврата.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new \DomainException('Укажите причину (минимум 3 символа).');
        }

        $user->forceFill([
            'unavailable_from' => $from,
            'unavailable_until' => $until,
            'unavailable_reason' => mb_substr($reason, 0, 500),
            'unavailable_auto_delegate' => $autoDelegate,
        ])->save();

        Log::info('ManagerUnavailabilityService: marked unavailable', [
            'user_id' => $user->id,
            'from' => $from?->toIso8601String(),
            'until' => $until->toIso8601String(),
            'planned' => $from !== null && $from->isFuture(),
            'auto_delegate' => $autoDelegate,
            'reason' => $reason,
            'by' => $byUser?->id,
        ]);

        return $user;
    }

    /**
     * Снять «недоступен» и «ещё не приступил» + закрыть active delegations.
     * Коллеги-acting'и больше не видят заявок этого менеджера.
     */
    public function markAvailable(User $user, ?User $byUser = null): User
    {
        $closedCount = 0;
        DB::transaction(function () use ($user, &$closedCount) {
            $user->forceFill([
                'unavailable_from' => null,
                'unavailable_until' => null,
                'unavailable_reason' => null,
                'unavailable_auto_delegate' => false,
                'intake_paused' => false,
            ])->save();

            // Закрываем все active delegations где original_user_id = $user.
            // Коллеги-acting'и больше не увидят эти заявки в своих Pool.
            $closedCount = RequestDelegation::query()
                ->where('original_user_id', $user->id)
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);
        });

        Log::info('ManagerUnavailabilityService: marked available', [
            'user_id' => $user->id,
            'closed_delegations' => $closedCount,
            'by' => $byUser?->id,
        ]);

        return $user;
    }

    /**
     * Открыть active-заявкам $unavailable временный доступ для коллег.
     *
     * Семантика: заявка ОСТАЁТСЯ за $unavailable (assigned_user_id не
     * меняется), но создаётся `request_delegations` row на коллегу-acting'а.
     * Round-robin по доступным менеджерам (sticky-резолвер тоже задействован
     * — если у кого-то уже есть похожие позиции, ему быстрее войти в курс).
     *
     * Только active-статусы (isOpenForAssignment). Paused / closed / pending
     * не делегируем — там либо менеджер заморозил, либо терминал, либо
     * парсинг ещё не отработал.
     *
     * @return array{delegated: int, skipped: int}
     */
    public function delegateActiveRequests(User $unavailable, ?User $byUser = null): array
    {
        $delegated = 0;
        $skipped = 0;

        // Доступные менеджеры (без самого недоступного) для round-robin.
        // РОП включён в pool (requestHandlerRoles).
        $available = User::role(RoleEnum::requestHandlerRoles())
            ->available()
            ->where('id', '!=', $unavailable->id)
            ->get();

        if ($available->isEmpty()) {
            Log::warning('ManagerUnavailabilityService: no available managers to delegate to', [
                'unavailable_user_id' => $unavailable->id,
            ]);

            return ['delegated' => 0, 'skipped' => 0];
        }

        $reasonText = $unavailable->absenceText();

        // Коллеги уже ведут его заявки — это дораздача: заявке, севшей на отсутствующего позже, нужны письма,
        // пришедшие за это время. Первая раздача (null) писем не кладёт вовсе.
        $absentSince = RequestDelegation::query()->where('original_user_id', $unavailable->id)
            ->whereNull('ended_at')->orderBy('started_at')->first()?->started_at;

        // Простой round-robin: считаем сколько delegations уже досталось
        // каждому acting'у, отдаём наименее загруженному.
        Request::query()
            ->where('assigned_user_id', $unavailable->id)
            ->orderBy('id')
            ->chunkById(100, function ($chunk) use ($unavailable, $byUser, $available, $reasonText, $absentSince, &$delegated, &$skipped) {
                foreach ($chunk as $req) {
                    if (! $req->status->isOpenForAssignment()) {
                        $skipped++;
                        continue;
                    }
                    // Идемпотентность: если у заявки уже есть active delegation —
                    // не плодим дублей.
                    $alreadyActive = RequestDelegation::query()
                        ->where('request_id', $req->id)
                        ->whereNull('ended_at')
                        ->exists();
                    if ($alreadyActive) {
                        $skipped++;
                        continue;
                    }

                    // Кому передать: пропорционально проценту нагрузки —
                    // пересчитываем на каждой заявке, чтобы раздача внутри
                    // одного отсутствия шла по очереди, а не вся одному.
                    $actingId = self::pickActing($available);

                    DB::transaction(function () use ($req, $unavailable, $actingId, $byUser, $reasonText) {
                        RequestDelegation::create([
                            'request_id' => $req->id,
                            'original_user_id' => $unavailable->id,
                            'acting_user_id' => $actingId,
                            'started_at' => now(),
                            'reason' => $reasonText,
                        ]);

                        // Audit в state_changes (от текущего статуса в тот же
                        // — фиксируем факт делегации в общей timeline).
                        RequestStateChange::create([
                            'request_id' => $req->id,
                            'from_status' => $req->status->value,
                            'to_status' => $req->status->value,
                            'by_user_id' => $byUser?->id,
                            'event' => 'delegated_during_absence',
                            'comment' => $reasonText,
                            'payload' => [
                                'original_user_id' => $unavailable->id,
                                'acting_user_id' => $actingId,
                            ],
                        ]);
                    });
                    if ($absentSince !== null) {
                        $this->deliverMailSince($req, $actingId, $absentSince);
                    }

                    $delegated++;
                }
            });

        Log::info('ManagerUnavailabilityService: batch delegate done', [
            'from_user_id' => $unavailable->id,
            'delegated' => $delegated,
            'skipped' => $skipped,
            'by' => $byUser?->id,
        ]);

        return ['delegated' => $delegated, 'skipped' => $skipped];
    }

    /**
     * Письма клиента, пришедшие с начала отсутствия, — исполняющему в личный ящик, чтобы он отвечал обычным «Ответить».
     *
     * Делегирование не действует задним числом: письма, полученные до него, в ящик исполняющего не кладём — они
     * видны в карточке заявки. 25.12.2026 раздача 202 заявок отпускника разложила коллегам 464 старых письма.
     * Новые письма после делегирования кладёт маршрутизация (RequestDelegation::mailTargetUserId).
     *
     * @return int сколько писем поставлено в доставку
     */
    private function deliverMailSince(Request $req, int $actingId, \DateTimeInterface $since): int
    {
        try {
            $ids = \App\Models\EmailMessage::query()->where('related_request_id', $req->id)
                ->where('direction', \App\Enums\MailDirection::Inbound->value)->whereNull('supplier_inquiry_id')
                ->whereIn('category', [\App\Enums\EmailCategory::ClientRequest->value, \App\Enums\EmailCategory::ThreadReply->value, \App\Enums\EmailCategory::PostSale->value])
                // Копия старого письма в чужом ящике создана недавно, но письмо не новое.
                ->whereRaw("(detected_artifacts->>'cross_mailbox_copy_of') IS NULL")
                ->where('created_at', '>=', $since)
                ->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                \App\Jobs\Mail\DeliverToManagerInboxJob::dispatch((int) $id, $actingId);
            }

            return $ids->count();
        } catch (\Throwable $e) {
            Log::warning('ManagerUnavailabilityService: mail to acting failed (non-fatal)', ['request_id' => $req->id, 'acting_user_id' => $actingId, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /**
     * Кому отдать заявку отсутствующего — пропорционально проценту нагрузки.
     *
     * Раньше брали просто того, у кого меньше активных делегаций. При разных
     * процентах это неверно: менеджер на четверти ставки получал столько же,
     * сколько полный. Считаем «додано относительно своей доли» и берём того,
     * кому додано меньше всех; при равенстве — у кого доля больше.
     *
     * @param  \Illuminate\Support\Collection<int, User>  $available
     */
    public static function pickActing($available): int
    {
        $loadByActing = RequestDelegation::query()
            ->whereIn('acting_user_id', $available->pluck('id'))
            ->whereNull('ended_at')
            ->selectRaw('acting_user_id, COUNT(*) as c')
            ->groupBy('acting_user_id')
            ->pluck('c', 'acting_user_id');

        $share = fn (User $u) => max(1, min(500, (int) ($u->load_weight ?? 100))) / 100.0;
        $fill = fn (User $u) => (int) ($loadByActing[$u->id] ?? 0) / $share($u);

        return (int) $available
            ->sort(function (User $a, User $b) use ($fill, $share) {
                if (abs($fill($a) - $fill($b)) > 1e-9) {
                    return $fill($a) <=> $fill($b);
                }

                // Никому ничего не додано — первым берёт тот, чья доля больше.
                return $share($b) <=> $share($a);
            })
            ->first()
            ->id;
    }

    /**
     * Заявка оказалась на недоступном менеджере в обход autoAssign — дочерняя на счёт по выигранной
     * сделке, наследник (M-2026-20542: письмо в ящик РОПа в отпуске, заявка на нём без acting) —
     * открыть её коллеге, как при обычном назначении. Non-fatal.
     *
     * @param  ?int  $letterId  новое письмо, из-за которого появилась заявка, — см. delegateOne
     */
    public function delegateIfUnavailable(Request $request, ?User $byUser = null, ?int $letterId = null): ?int
    {
        $assignee = $request->assigned_user_id ? User::find($request->assigned_user_id) : null;
        if ($assignee === null || ! $assignee->isUnavailable()) {
            return null;
        }
        try {
            return $this->delegateOne($request->fresh(), $assignee, $byUser, $letterId);
        } catch (\Throwable $e) {
            Log::warning('ManagerUnavailabilityService: delegate on assignment failed (non-fatal)', ['request_id' => $request->id, 'assignee_id' => $assignee->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Делегировать ОДНУ заявку наименее загруженному доступному менеджеру.
     * Нужно для заявок, прилетевших на недоступного менеджера УЖЕ ПОСЛЕ
     * markUnavailable (delegateActiveRequests — одноразовый снимок): напр.
     * sticky `direct_mailbox` назначает на личный ящик владельца, игнорируя
     * доступность (кейс M-2026-5396). Вызывается из AssignmentService::autoAssign.
     *
     * Идемпотентно (active delegation уже есть → no-op). Возвращает acting_user_id
     * или null (не open / нет доступных / уже делегирована).
     *
     * @param  ?int  $letterId  письмо клиента, пришедшее сейчас (новая заявка, ответ, вернувший её в работу), — его кладём
     *                          исполняющему в ящик. Прежние письма заявки не кладём: делегирование не задним числом.
     */
    public function delegateOne(Request $req, User $unavailable, ?User $byUser = null, ?int $letterId = null): ?int
    {
        if (! $req->status->isOpenForAssignment()) {
            return null;
        }
        if (RequestDelegation::query()->where('request_id', $req->id)->whereNull('ended_at')->exists()) {
            return null;
        }

        $available = User::role(RoleEnum::requestHandlerRoles())
            ->available()
            ->where('id', '!=', $unavailable->id)
            ->get();
        if ($available->isEmpty()) {
            Log::warning('ManagerUnavailabilityService: delegateOne — нет доступных менеджеров', [
                'request_id' => $req->id, 'unavailable_user_id' => $unavailable->id,
            ]);

            return null;
        }

        $actingId = self::pickActing($available);

        $reasonText = $unavailable->absenceText();

        DB::transaction(function () use ($req, $unavailable, $actingId, $byUser, $reasonText) {
            RequestDelegation::create([
                'request_id' => $req->id,
                'original_user_id' => $unavailable->id,
                'acting_user_id' => $actingId,
                'started_at' => now(),
                'reason' => $reasonText,
            ]);
            RequestStateChange::create([
                'request_id' => $req->id,
                'from_status' => $req->status->value,
                'to_status' => $req->status->value,
                'by_user_id' => $byUser?->id,
                'event' => 'delegated_during_absence',
                'comment' => $reasonText,
                'payload' => [
                    'original_user_id' => $unavailable->id,
                    'acting_user_id' => $actingId,
                ],
            ]);
        });

        if ($letterId !== null) {
            \App\Jobs\Mail\DeliverToManagerInboxJob::dispatch($letterId, $actingId);
        }

        Log::info('ManagerUnavailabilityService: delegateOne done', [
            'request_id' => $req->id,
            'original_user_id' => $unavailable->id,
            'acting_user_id' => $actingId,
        ]);

        return $actingId;
    }
}
