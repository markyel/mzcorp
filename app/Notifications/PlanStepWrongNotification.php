<?php

namespace App\Notifications;

use App\Models\Request;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * РОПу: менеджер отметил шаг «Моего плана» как неверный — сигнал об ошибке системы (статус, данные, лишний шаг).
 * Колокольчик (kind plan_step_wrong), ссылка — на заявку.
 */
class PlanStepWrongNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly Request $request,
        public readonly User $by,
        public readonly string $reason,
        public readonly string $step,
    ) {
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'plan_step_wrong',
            'request_id' => $this->request->id,
            'internal_code' => $this->request->internal_code,
            'manager' => $this->by->name,
            'reason' => $this->reason,
            'step' => mb_substr($this->step, 0, 160),
        ];
    }
}
