<?php

namespace App\Services\Plan;

use App\Jobs\Plan\DescribePlanStepJob;
use App\Models\ClientNotificationTemplate;
use App\Models\Request;
use App\Models\RequestPicture;
use App\Services\Request\Picture\RequestNextStepRules;
use App\Services\Request\Picture\RequestNextStepService;
use Illuminate\Support\Carbon;

/**
 * Шаг заявки в «Моём плане»: правила по картине (RequestNextStepRules) — сразу и даром; предмет и комментарий модели
 * (RequestNextStepService::describe) — фоном и только когда шаг сменился (next_step_key). Пересчёт — после каждой
 * сборки картины и раз в час (напоминания зависят от прошедших дней).
 */
class PlanStepService
{
    /** Вес глагола: что важнее сделать первым. Ожидание — внизу списка. */
    public const WEIGHT = [
        'Сверить оплату' => 95,
        'Ответить клиенту' => 90, 'Выставить счёт' => 90, 'Исправить счёт' => 90, 'Подготовить отгрузку' => 90,
        'Переслать поставщику ответ клиента' => 85, 'Спросить клиента (вопрос поставщика)' => 85,
        'Предложить замену' => 80, 'Подготовить КП' => 75, 'Решить: дубли позиций' => 72,
        'Запросить данные у клиента' => 70, 'Запросить цену у поставщиков' => 70, 'Ответить поставщику' => 65,
        'Напомнить об оплате' => 60, 'Напомнить клиенту о КП' => 55, 'Напомнить про уточнение' => 55,
        'Напомнить поставщику' => 50, 'Закрыть заявку' => 45,
        'Ждать клиента' => 2, 'Ждать поставщика' => 1, 'Ничего не делать' => 0,
    ];

    public function __construct(private readonly RequestNextStepService $describer)
    {
    }

    /** Какой это шаг: глагол + долг + с какого момента долг. Сменился — отметки по прошлому шагу не действуют. */
    public static function key(array $rule): string
    {
        $o = $rule['owed'] ?? null;

        return mb_substr($rule['verb'].'|'.($o['key'] ?? '-').'|'.($o['since'] ?? ''), 0, 200);
    }

    /** Порядок в плане: вес глагола × 100 + дни долга (до 60). */
    public static function priority(array $rule, Carbon $now): int
    {
        $weight = self::WEIGHT[$rule['verb']] ?? 40;
        $since = $rule['owed']['since'] ?? null;
        $days = $since ? max(0, (int) floor(Carbon::parse($since)->diffInHours($now, false) / 24)) : 0;

        return $weight * 100 + min(60, $days);
    }

    /**
     * Пересчитать шаг по картине. Шаг сменился — сохраняем шаг правил без комментария и ставим описание моделью
     * (если $describeNow — сразу, иначе задачей). Закрытая / объединённая заявка — шага нет.
     */
    public function refresh(Request $request, RequestPicture $picture, bool $describeNow = false): void
    {
        $now = now();
        if (in_array($request->status?->value, ['closed_won', 'closed_lost'], true) || $request->merged_into_id) {
            if ($picture->next_step !== null) {
                $picture->forceFill(['next_step' => null, 'next_step_key' => null, 'next_step_priority' => 0, 'next_step_at' => $now])->save();
            }

            return;
        }
        $rule = RequestNextStepRules::decide($picture->picture, $now, ClientNotificationTemplate::enabledTypes());
        $key = self::key($rule);
        $priority = self::priority($rule, $now);
        if ($picture->next_step_key === $key && $picture->next_step !== null) {
            // Тот же шаг, но основание другое (состав позиций, слова): основание — сразу, комментарий модель перепишет.
            // Ключ не меняем — к нему привязаны отметки менеджера (MZ2026-03621: «КП по позициям 1, 2» стало «по 1»,
            // а в карточке висели прежние основание и комментарий, 01.12.2026).
            $stored = (array) $picture->next_step;
            if (($stored['basis'] ?? '') !== $rule['why']) {
                $picture->forceFill(['next_step' => ['basis' => $rule['why']] + $stored, 'next_step_priority' => $priority])->save();
                if (! in_array($rule['verb'], RequestNextStepRules::IDLE, true)) {
                    $describeNow ? $this->describeStored($picture) : DescribePlanStepJob::dispatchFor($request->id);
                }

                return;
            }
            if ($picture->next_step_priority !== $priority) {
                $picture->forceFill(['next_step_priority' => $priority])->save();
            }

            return;
        }
        $step = ['verb' => $rule['verb'], 'object' => '', 'comment' => '', 'basis' => $rule['why'],
            'acts' => ! in_array($rule['verb'], RequestNextStepRules::IDLE, true), 'since' => $rule['owed']['since'] ?? null, 'described' => false];
        if ($describeNow && $step['acts']) {
            $step = $this->describe($picture, $rule) + $step;
        }
        $picture->forceFill(['next_step' => $step, 'next_step_key' => $key, 'next_step_priority' => $priority, 'next_step_at' => $now])->save();
        if (! $describeNow && $step['acts']) { // ожиданию хватает основания правил — модель не зовём
            DescribePlanStepJob::dispatchFor($request->id);
        }
    }

    /** Предмет и комментарий модели к шагу — только если шаг тот же, что в картине сейчас. */
    public function describeStored(RequestPicture $picture): void
    {
        $rule = RequestNextStepRules::decide($picture->picture, now(), ClientNotificationTemplate::enabledTypes());
        if ($picture->next_step_key !== self::key($rule)) {
            return; // шаг уже сменился — его опишет следующая задача
        }
        $picture->forceFill(['next_step' => $this->describe($picture, $rule) + (array) $picture->next_step])->save();
    }

    private function describe(RequestPicture $picture, array $rule): array
    {
        $d = $this->describer->describe($picture->picture, $rule);

        return ['verb' => $d['verb'], 'object' => $d['object'], 'comment' => $d['comment'], 'described' => true];
    }
}
