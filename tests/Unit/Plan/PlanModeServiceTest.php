<?php

namespace Tests\Unit\Plan;

use App\Services\Plan\PlanModeService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PlanModeServiceTest extends TestCase
{
    private Carbon $since;

    protected function setUp(): void
    {
        parent::setUp();
        $this->since = Carbon::parse('2026-12-01 10:00');
    }

    public function test_the_step_changed_or_the_request_closed_means_done(): void
    {
        $this->assertSame(PlanModeService::DONE, PlanModeService::state('other', 'taken', false, null, null, $this->since));
        $this->assertSame(PlanModeService::DONE, PlanModeService::state(null, 'taken', false, null, null, $this->since));
        $this->assertSame(PlanModeService::DONE, PlanModeService::state('taken', 'taken', true, null, null, $this->since));
    }

    public function test_an_event_after_taking_the_step_before_the_picture_is_rebuilt_is_checking(): void
    {
        $this->assertSame(PlanModeService::CHECKING, PlanModeService::state('taken', 'taken', false,
            Carbon::parse('2026-12-01 10:05'), Carbon::parse('2026-12-01 09:00'), $this->since));
    }

    public function test_no_event_since_taking_or_the_picture_already_rebuilt_is_waiting(): void
    {
        // Событие было до того, как шаг взяли.
        $this->assertSame(PlanModeService::WAITING, PlanModeService::state('taken', 'taken', false,
            Carbon::parse('2026-12-01 09:30'), Carbon::parse('2026-12-01 09:00'), $this->since));
        // Событие после взятия, но картина уже пересобрана, а шаг тот же — результата система не видит.
        $this->assertSame(PlanModeService::WAITING, PlanModeService::state('taken', 'taken', false,
            Carbon::parse('2026-12-01 10:05'), Carbon::parse('2026-12-01 10:07'), $this->since));
        $this->assertSame(PlanModeService::WAITING, PlanModeService::state('taken', 'taken', false, null, null, $this->since));
    }
}
