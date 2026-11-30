<?php

namespace App\Services\Plan;

use App\Enums\Role;
use App\Models\PlanStepMark;
use App\Models\Request;
use App\Models\User;
use App\Notifications\PlanStepWrongNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Отметки менеджера по шагу «Моего плана» (решения заказчика по макету, 13.11.2026): начал делать — шаг ждёт, когда
 * система увидит результат; сделал вне системы — шаг скрыт до следующего события; отложить — понизить приоритет;
 * неверно — сигнал об ошибке системы, уходит РОПу. Отметка действует, пока у заявки тот же шаг (step_key).
 */
class PlanMarkService
{
    public const OFFLINE_REASONS = ['call' => 'позвонил', 'messenger' => 'написал в мессенджер', 'other' => 'сделал иначе'];

    public const POSTPONE = ['1h' => 'на 1 час', 'tomorrow' => 'до завтра 9:00', '3d' => 'на 3 дня', 'end' => 'в конец списка'];

    public const WRONG_REASONS = ['status' => 'статус заявки неверный', 'data' => 'сумма, клиент или письмо неверные', 'not_needed' => 'этот шаг не нужен'];

    public function start(User $user, Request $request, string $stepKey): void
    {
        $this->mark($user, $request, $stepKey, PlanStepMark::STARTED);
    }

    public function offline(User $user, Request $request, string $stepKey, string $reason): void
    {
        $this->mark($user, $request, $stepKey, PlanStepMark::OFFLINE, self::OFFLINE_REASONS[$reason] ?? self::OFFLINE_REASONS['other']);
    }

    public function postpone(User $user, Request $request, string $stepKey, string $choice): void
    {
        $until = match ($choice) {
            '1h' => now()->addHour(),
            'tomorrow' => now()->addDay()->setTime(9, 0),
            '3d' => now()->addDays(3),
            default => null, // «в конец списка» — без срока, до смены шага
        };
        $this->mark($user, $request, $stepKey, PlanStepMark::POSTPONED, self::POSTPONE[$choice] ?? self::POSTPONE['end'], $until);
    }

    public function wrong(User $user, Request $request, string $stepKey, string $reason, string $stepText): void
    {
        $why = self::WRONG_REASONS[$reason] ?? self::WRONG_REASONS['not_needed'];
        $this->mark($user, $request, $stepKey, PlanStepMark::WRONG, $why);
        foreach (User::role(Role::HeadOfSales->value)->get() as $rop) {
            try {
                $rop->notify(new PlanStepWrongNotification($request, $user, $why, $stepText));
            } catch (\Throwable $e) {
                Log::warning('PlanMarkService: notify failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** Одна отметка на шаг: новая заменяет прежнюю (отложил, потом начал — значит начал). */
    private function mark(User $user, Request $request, string $stepKey, string $kind, ?string $reason = null, ?Carbon $until = null): void
    {
        PlanStepMark::query()->where('request_id', $request->id)->where('step_key', $stepKey)->delete();
        PlanStepMark::create(['request_id' => $request->id, 'user_id' => $user->id, 'step_key' => $stepKey, 'kind' => $kind, 'reason' => $reason, 'until' => $until]);
    }
}
