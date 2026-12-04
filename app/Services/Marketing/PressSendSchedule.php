<?php

namespace App\Services\Marketing;

use App\Models\PressReleaseSend;
use App\Services\Calendar\RussianWorkingDayService;
use Illuminate\Support\Carbon;

/**
 * Когда уходят письма пресс-рассылки: не больше services.marketing.press.daily_limit в рабочий день, ровно по окну
 * window_from–window_to (по Москве, производственный календарь). Лимит общий для всех релизов — по scheduled_for.
 *
 * 03.12.2026 релиз ушёл 78 письмами за час с нового ящика marketing@ (Яндекс 360), и с 22-го письма Яндекс отклонял
 * их «554 5.7.1 Message rejected under suspicion of SPAM» — 35 не ушло, среди них все крупные СМИ. Решение заказчика
 * 04.12: дорассылка — малыми пачками через тот же Яндекс. Отказ «как спам» — сигнал, что на сегодня хватит:
 * postponeToday() переносит оставшиеся письма дня на следующий рабочий.
 */
class PressSendSchedule
{
    public function __construct(private readonly RussianWorkingDayService $calendar)
    {
    }

    /**
     * Время для $count писем начиная с $from (по умолчанию сейчас): свободные места окна рабочих дней.
     *
     * @return list<Carbon>
     */
    public function slots(int $count, ?Carbon $from = null): array
    {
        $from = ($from ?? now())->copy()->setTimezone((string) config('app.timezone'));
        $limit = max(1, (int) config('services.marketing.press.daily_limit', 12));
        $out = [];
        for ($day = $from->copy()->startOfDay(), $guard = 0; count($out) < $count && $guard < 400; $day->addDay(), $guard++) {
            if (! $this->calendar->isBusinessDay($day)) {
                continue;
            }
            [$start, $end] = $this->window($day);
            $step = intdiv(max(60, $start->diffInSeconds($end)), $limit);
            $taken = PressReleaseSend::query()->whereIn('status', ['queued', 'sent', 'replied'])
                ->whereBetween('scheduled_for', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
                ->pluck('scheduled_for')->map(fn ($t) => Carbon::parse($t))->all();
            $used = count($taken);
            for ($k = 0; $k < $limit && $used < $limit && count($out) < $count; $k++) {
                $at = $start->copy()->addSeconds($k * $step);
                if ($at->lte($from)) {
                    continue;
                }
                foreach ($taken as $t) {
                    if (abs($t->diffInSeconds($at)) < $step / 2) {
                        continue 2;
                    }
                }
                $out[] = $at;
                $taken[] = $at;
                $used++;
            }
        }

        return $out;
    }

    /**
     * Яндекс отклонил письмо как спам: остальные письма, назначенные на сегодня, — на следующий рабочий день и дальше.
     *
     * @return int сколько перенесено
     */
    public function postponeToday(): int
    {
        $rest = PressReleaseSend::query()->where('status', 'queued')
            ->whereBetween('scheduled_for', [now(), now()->endOfDay()])
            ->orderBy('scheduled_for')->get();
        if ($rest->isEmpty()) {
            return 0;
        }
        // Освобождаем их места сегодня, чтобы считать заново с завтрашнего утра.
        PressReleaseSend::query()->whereKey($rest->modelKeys())->update(['scheduled_for' => null]);
        $slots = $this->slots($rest->count(), now()->endOfDay());
        foreach ($rest->values() as $i => $send) {
            $send->forceFill(['scheduled_for' => $slots[$i] ?? null])->save();
        }

        return $rest->count();
    }

    /** @return array{Carbon, Carbon} */
    private function window(Carbon $day): array
    {
        $at = fn (string $hm) => $day->copy()->setTimeFromTimeString($hm);

        return [$at((string) config('services.marketing.press.window_from', '10:00')), $at((string) config('services.marketing.press.window_to', '17:00'))];
    }
}
