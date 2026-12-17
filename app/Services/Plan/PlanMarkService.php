<?php

namespace App\Services\Plan;

use App\Enums\Role;
use App\Enums\StepVerb;
use App\Enums\StepWrongReason;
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

    /**
     * «Шаг неверный»: каким он должен быть (StepVerb), почему (StepWrongReason) и что не так своими словами — замечание
     * копится в PlanStepFeedback со снимком картины, из которой построен шаг, и уходит РОПу (01.12.2026: «вводить текстом,
     * в чём система ошиблась, и дообучать»; закрытый выбор — 17.12.2026). Слова обязательны, только если выбрано не всё.
     *
     * @return bool  false — замечание пустое, ничего не записано
     */
    public function wrong(User $user, Request $request, string $stepKey, string $reason, string $stepText, string $comment = '', string $correct = ''): bool
    {
        $comment = trim(mb_substr($comment, 0, 2000));
        $why = StepWrongReason::tryFrom($reason);
        $verb = StepVerb::tryFrom($correct);
        if (! self::enough($why, $verb, $comment)) {
            return false;
        }
        $text = self::wrongText($why, $verb, $comment);
        $this->mark($user, $request, $stepKey, PlanStepMark::WRONG, mb_substr($text, 0, 255));
        try {
            $pic = \App\Models\RequestPicture::query()->where('request_id', $request->id)->first(['picture', 'next_step']);
            $step = (array) ($pic?->next_step ?? []);
            \App\Models\PlanStepFeedback::create([
                'request_id' => $request->id, 'user_id' => $user->id, 'step_key' => $stepKey,
                'verb' => $step['verb'] ?? null, 'action' => $stepText, 'basis' => $step['basis'] ?? null,
                'reason_key' => $why?->value, 'correct_verb' => $verb?->value, 'layer' => $why?->layer()?->value,
                'comment' => $comment !== '' ? $comment : $text,
                'snapshot' => $pic ? \App\Models\PlanStepFeedback::snapshotOf((array) $pic->picture, $step) : null,
                'status' => \App\Models\PlanStepFeedback::NEW,
            ]);
        } catch (\Throwable $e) {
            Log::warning('PlanMarkService: feedback not saved', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
        foreach (User::role(Role::HeadOfSales->value)->get() as $rop) {
            try {
                $rop->notify(new PlanStepWrongNotification($request, $user, $text, $stepText));
            } catch (\Throwable $e) {
                Log::warning('PlanMarkService: notify failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
            }
        }

        return true;
    }

    /** Замечание можно разобрать: есть слова либо выбраны и верный шаг, и причина (не «другое»). */
    public static function enough(?StepWrongReason $why, ?StepVerb $correct, string $comment): bool
    {
        return mb_strlen(trim($comment)) >= 5 || ($why !== null && $why !== StepWrongReason::Other && $correct !== null);
    }

    /** «Верно — «Ждать клиента»; вопрос уже отвечен; он написал, что посмотрит до пятницы» — для РОПа и отметки шага. */
    public static function wrongText(?StepWrongReason $why, ?StepVerb $correct, string $comment): string
    {
        return implode('; ', array_filter([
            $correct !== null ? 'верно — «'.$correct->label().'»' : null,
            $why !== null && $why !== StepWrongReason::Other ? $why->label() : null,
            trim($comment) !== '' ? trim($comment) : null,
        ]));
    }

    /** Одна отметка на шаг: новая заменяет прежнюю (отложил, потом начал — значит начал). */
    private function mark(User $user, Request $request, string $stepKey, string $kind, ?string $reason = null, ?Carbon $until = null): void
    {
        PlanStepMark::query()->where('request_id', $request->id)->where('step_key', $stepKey)->delete();
        PlanStepMark::create(['request_id' => $request->id, 'user_id' => $user->id, 'step_key' => $stepKey, 'kind' => $kind, 'reason' => $reason, 'until' => $until]);
    }
}
