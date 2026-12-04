<?php

namespace Tests\Unit\Marketing;

use App\Models\PressReleaseSend;
use App\Services\Calendar\RussianWorkingDayService;
use App\Services\Marketing\PressMailingService;
use App\Services\Marketing\PressSendSchedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Пресс-рассылка малыми пачками (решение заказчика 04.12.2026): 03.12 78 писем за час — с 22-го Яндекс отклонял их
 * как спам. Не больше daily_limit писем в рабочий день, ровно по окну; отказ «как спам» — остальное на завтра.
 */
class PressSendScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.press_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'press_test',
            'services.marketing.press.daily_limit' => 12,
            'services.marketing.press.window_from' => '10:00',
            'services.marketing.press.window_to' => '17:00',
        ]);
        Schema::create('press_release_sends', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('press_release_id')->default(1);
            $t->unsignedBigInteger('press_outlet_id')->default(1);
            $t->string('email')->default('x@y.ru');
            $t->string('status');
            $t->timestamp('scheduled_for')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
        });
        $calendar = Mockery::mock(RussianWorkingDayService::class);
        $calendar->shouldReceive('isBusinessDay')->andReturnUsing(fn ($d) => ! $d->isWeekend());
        $this->app->instance(RussianWorkingDayService::class, $calendar);
        // Пятница, 04.12.2026, 15:30 по Москве.
        Carbon::setTestNow(Carbon::parse('2026-12-04 15:30', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private static function times(array $slots): array
    {
        return array_map(fn (Carbon $c) => $c->format('d.m H:i'), $slots);
    }

    public function test_letters_go_evenly_through_the_working_window_and_skip_the_weekend(): void
    {
        // Окно 10:00–17:00, 12 писем — раз в 35 минут; сегодня осталось 15:50 и 16:25, дальше — понедельник.
        $this->assertSame(['04.12 15:50', '04.12 16:25', '07.12 10:00', '07.12 10:35', '07.12 11:10'],
            self::times(app(PressSendSchedule::class)->slots(5)));
    }

    public function test_the_daily_limit_counts_letters_of_every_release(): void
    {
        foreach (range(0, 11) as $k) {
            PressReleaseSend::query()->create(['status' => 'queued', 'scheduled_for' => Carbon::parse('2026-12-07 10:00')->addMinutes(35 * $k)]);
        }

        $this->assertSame(['04.12 15:50', '04.12 16:25', '08.12 10:00'], self::times(app(PressSendSchedule::class)->slots(3)));
    }

    public function test_a_spam_rejection_moves_the_rest_of_today_to_the_next_working_day(): void
    {
        $a = PressReleaseSend::query()->create(['status' => 'queued', 'scheduled_for' => Carbon::parse('2026-12-04 15:50')]);
        $b = PressReleaseSend::query()->create(['status' => 'queued', 'scheduled_for' => Carbon::parse('2026-12-04 16:25')]);

        $this->assertSame(2, app(PressSendSchedule::class)->postponeToday());
        $this->assertSame(['07.12 10:00', '07.12 10:35'], [$a->fresh()->scheduled_for->format('d.m H:i'), $b->fresh()->scheduled_for->format('d.m H:i')]);

        $this->assertTrue(PressMailingService::isSpamRejection('Expected response code "250" but got code "554", with message "554 5.7.1 Message rejected under suspicion of SPAM; https://ya.cc/1IrBc"'));
        $this->assertFalse(PressMailingService::isSpamRejection('550 5.1.1 User unknown'));
    }
}
