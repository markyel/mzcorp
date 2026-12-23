<?php

namespace App\Services\Request;

use App\Models\User;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Settings\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Рабочие часы менеджеров для раздачи общего потока (решение заказчика 15.12.2026): у организации общий график
 * (по умолчанию 09–18), у менеджера может быть свой (07–16). Заявка с info уходит тем, у кого сейчас рабочее время;
 * если не работает никто (ночь, выходной) — всем.
 *
 * «Поровну» считается внутри отрезка дня с тем же составом работающих: в общие часы 9–16 — по заявкам этих часов
 * (утренние 7–9 и вечерние 16–18 идут сверх нормы и делятся только между теми, кто тогда работал); нерабочее время —
 * отдельно, на всех. Письма в личный ящик остаются своему менеджеру в любое время — их часы не касаются; близнец
 * (та же заявка от другого покупателя) — своему, только если тот сейчас работает (с 23.12.2026, MZ2026-06805).
 */
class WorkingHoursService
{
    public const SETTING_START = 'assignment.work_start';

    public const SETTING_END = 'assignment.work_end';

    public const DEFAULT_START = '09:00';

    public const DEFAULT_END = '18:00';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly RussianWorkingDayService $calendar,
    ) {}

    /** «ЧЧ:ММ» → минуты от полуночи; не время — null. */
    public static function minutes(?string $hhmm): ?int
    {
        if ($hhmm === null || ! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($hhmm), $m)) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    public static function hhmm(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60) % 24, $minutes % 60);
    }

    /** Часы на выбор в настройках и карточке менеджера. @return array<string, string> */
    public static function options(): array
    {
        $out = [];
        for ($h = 5; $h <= 23; $h++) {
            foreach ([0, 30] as $m) {
                $out[sprintf('%02d:%02d', $h, $m)] = sprintf('%02d:%02d', $h, $m);
            }
        }

        return $out;
    }

    /** График организации в минутах. @return array{0: int, 1: int} */
    public function organization(): array
    {
        $start = self::minutes((string) $this->settings->get(self::SETTING_START, self::DEFAULT_START)) ?? self::minutes(self::DEFAULT_START);
        $end = self::minutes((string) $this->settings->get(self::SETTING_END, self::DEFAULT_END)) ?? self::minutes(self::DEFAULT_END);

        return $end > $start ? [$start, $end] : [self::minutes(self::DEFAULT_START), self::minutes(self::DEFAULT_END)];
    }

    /** График менеджера: свой, если задан целиком и осмысленно, иначе организации. @return array{0: int, 1: int} */
    public function of(User $user): array
    {
        $start = self::minutes($user->work_start);
        $end = self::minutes($user->work_end);

        return $start !== null && $end !== null && $end > $start ? [$start, $end] : $this->organization();
    }

    /**
     * Отрезок дня для раздачи: кто сейчас работает и за какие часы сегодня считать «поровну».
     *
     * @param  Collection<int, User>  $managers
     * @return array{duty: Collection<int, User>, ranges: list<array{0: Carbon, 1: Carbon}>, label: string}
     */
    public function segment(Collection $managers, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $schedules = $managers->mapWithKeys(fn (User $u) => [$u->id => $this->of($u)])->all();
        $business = $this->calendar->isBusinessDay($now);
        $s = self::segmentOf($schedules, $business, $now->hour * 60 + $now->minute);
        $day = $now->copy()->startOfDay();

        return [
            'duty' => $managers->filter(fn (User $u) => in_array($u->id, $s['duty'], true))->values(),
            'ranges' => array_map(fn ($r) => [$day->copy()->addMinutes($r[0]), $day->copy()->addMinutes($r[1])], $s['ranges']),
            'label' => $s['label'],
        ];
    }

    /**
     * Чистая часть: графики [id => [начало, конец]] в минутах, рабочий ли день, текущая минута. Отрезки дня — между
     * соседними границами графиков; «поровну» — по всем отрезкам сегодня с тем же составом работающих.
     *
     * @param  array<int, array{0: int, 1: int}>  $schedules
     * @return array{duty: list<int>, ranges: list<array{0: int, 1: int}>, label: string}
     */
    public static function segmentOf(array $schedules, bool $businessDay, int $minute): array
    {
        if (! $businessDay || $schedules === []) {
            return ['duty' => [], 'ranges' => [[0, 1440]], 'label' => 'нерабочий день'];
        }
        $bounds = [0, 1440];
        foreach ($schedules as [$start, $end]) {
            array_push($bounds, $start, $end);
        }
        $bounds = array_values(array_unique($bounds));
        sort($bounds);
        $dutyAt = function (int $m) use ($schedules): array {
            $ids = [];
            foreach ($schedules as $id => [$start, $end]) {
                if ($m >= $start && $m < $end) {
                    $ids[] = $id;
                }
            }
            sort($ids);

            return $ids;
        };
        $duty = $dutyAt($minute);
        $ranges = [];
        for ($i = 0; $i < count($bounds) - 1; $i++) {
            if ($dutyAt($bounds[$i]) === $duty) {
                // Соседние отрезки с тем же составом — одним куском.
                if ($ranges !== [] && $ranges[count($ranges) - 1][1] === $bounds[$i]) {
                    $ranges[count($ranges) - 1][1] = $bounds[$i + 1];
                } else {
                    $ranges[] = [$bounds[$i], $bounds[$i + 1]];
                }
            }
        }
        $label = $duty === [] ? 'нерабочее время' : implode(', ', array_map(fn ($r) => self::hhmm($r[0]).'–'.($r[1] >= 1440 ? '24:00' : self::hhmm($r[1])), $ranges));

        return ['duty' => $duty, 'ranges' => $ranges, 'label' => $label];
    }
}
