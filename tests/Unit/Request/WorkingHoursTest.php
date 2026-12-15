<?php

namespace Tests\Unit\Request;

use App\Services\Request\WorkingHoursService;
use PHPUnit\Framework\TestCase;

/** Рабочие часы менеджеров в раздаче общего потока (15.12.2026): 1 и 2 — с 07 до 16, 3 и 4 — как у организации 09–18. */
class WorkingHoursTest extends TestCase
{
    private const SCHEDULES = [1 => [420, 960], 2 => [420, 960], 3 => [540, 1080], 4 => [540, 1080]];

    private function at(string $hhmm): array
    {
        return WorkingHoursService::segmentOf(self::SCHEDULES, true, WorkingHoursService::minutes($hhmm));
    }

    public function test_common_hours_go_to_everybody_and_count_only_common_hours(): void
    {
        $s = $this->at('10:30');
        $this->assertSame([1, 2, 3, 4], $s['duty']);
        $this->assertSame([[540, 960]], $s['ranges']);
        $this->assertSame('09:00–16:00', $s['label']);
    }

    public function test_early_and_late_hours_go_only_to_those_who_work(): void
    {
        $this->assertSame([1, 2], $this->at('07:00')['duty']);
        $this->assertSame([[420, 540]], $this->at('08:15')['ranges']);
        $this->assertSame([3, 4], $this->at('16:00')['duty']);
        $this->assertSame([[960, 1080]], $this->at('17:59')['ranges']);
    }

    public function test_night_and_days_off_go_to_everybody(): void
    {
        $night = $this->at('18:00');
        $this->assertSame([], $night['duty']);
        $this->assertSame([[0, 420], [1080, 1440]], $night['ranges']);
        $this->assertSame([], $this->at('06:59')['duty']);

        $off = WorkingHoursService::segmentOf(self::SCHEDULES, false, WorkingHoursService::minutes('11:00'));
        $this->assertSame([], $off['duty']);
        $this->assertSame([[0, 1440]], $off['ranges']);
    }

    public function test_time_parsing(): void
    {
        $this->assertSame(420, WorkingHoursService::minutes('07:00'));
        $this->assertNull(WorkingHoursService::minutes('7:00'));
        $this->assertNull(WorkingHoursService::minutes(''));
        $this->assertSame('16:30', WorkingHoursService::hhmm(990));
    }
}
