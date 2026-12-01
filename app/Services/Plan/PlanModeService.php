<?php

namespace App\Services\Plan;

use Illuminate\Support\Carbon;

/**
 * «Режим плана»: менеджер нажал главную кнопку шага и ушёл в нужный раздел mzcorp — сверху на любой странице полоса
 * с шагом (Plan\ModeBar): что сделать, увидела ли система результат, «Сделал — к следующему шагу», «Отложить»,
 * «Выйти из плана» (решение заказчика по макету, 01.12.2026). Шаг запоминается в сессии таким, каким его взяли:
 * когда система увидит результат, у заявки будет уже другой шаг, а полоса показывает тот, над которым работали.
 */
class PlanModeService
{
    public const SESSION = 'plan_mode';

    /** Система ещё не видит результата. */
    public const WAITING = 'waiting';

    /** По заявке было событие, шаг пересчитывается. */
    public const CHECKING = 'checking';

    /** Шаг сменился или заявка закрыта — результат есть. */
    public const DONE = 'done';

    /**
     * @param  array  $row  строка шага PlanBoard (request_id, step_key, action, comment, code, client, url)
     */
    public function enter(array $row, ?int $ownerId, int $position, int $total): void
    {
        session()->put(self::SESSION, [
            'request_id' => (int) $row['request_id'],
            'step_key' => (string) $row['step_key'],
            'action' => (string) $row['action'],
            'comment' => (string) ($row['comment'] !== '' ? $row['comment'] : $row['basis']),
            'code' => (string) $row['code'],
            'client' => (string) $row['client'],
            'url' => (string) $row['url'],
            'owner_id' => $ownerId,
            'position' => $position,
            'total' => $total,
            'since' => now()->toIso8601String(),
        ]);
    }

    public function current(): ?array
    {
        $m = session()->get(self::SESSION);

        return is_array($m) && isset($m['request_id'], $m['step_key']) ? $m : null;
    }

    public function leave(): void
    {
        session()->forget(self::SESSION);
    }

    /**
     * Что видит система по шагу, взятому в работу: сменился шаг (или заявка закрыта) — готово; после взятия было событие,
     * а картина заявки ещё не пересобрана — проверяет; иначе — ещё не видит.
     */
    public static function state(?string $nowKey, string $takenKey, bool $closed, ?\DateTimeInterface $lastActivity, ?\DateTimeInterface $builtAt, \DateTimeInterface $since): string
    {
        if ($closed || $nowKey === null || $nowKey !== $takenKey) {
            return self::DONE;
        }
        $activity = $lastActivity ? Carbon::instance($lastActivity) : null;
        if ($activity !== null && $activity->gt($since) && ($builtAt === null || $activity->gt($builtAt))) {
            return self::CHECKING;
        }

        return self::WAITING;
    }
}
