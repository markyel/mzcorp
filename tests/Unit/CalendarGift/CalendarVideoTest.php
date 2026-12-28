<?php

namespace Tests\Unit\CalendarGift;

use App\Livewire\CalendarGift\Videos;
use App\Models\CalendarVideo;
use App\Models\CalendarVideoView;
use App\Models\User;
use App\Services\CalendarGift\CalendarVideoCounter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/** Просмотры роликов по QR-кодам календаря (28.12.2026). БД — SQLite. */
class CalendarVideoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.cal_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'cal_test',
            'services.calendar_gift.campaign' => '2027',
            'services.calendar_gift.site_url' => 'https://calendar.test',
            'session.driver' => 'array',
            'cache.default' => 'array',
        ]);
        $this->travelTo('2026-12-28 10:00:00');
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_28_200000_create_calendar_videos_tables.php'))->up();
    }

    private function hit(string $event, string $visitor = 'a', string $code = 'JanuaryTest1'): int
    {
        return $this->post('/video-view', ['code' => $code, 'event' => $event, 'visitor' => str_repeat($visitor, 32)])->status();
    }

    private function staff(string $role): User
    {
        $u = new class extends User
        {
            public string $testRole = '';

            protected $table = 'users';

            public function hasAnyRole(...$roles): bool
            {
                return in_array($this->testRole, collect($roles)->flatten()->all(), true);
            }
        };
        $u->forceFill(['name' => 'Анна', 'email' => 'anna@example.ru'])->save();
        $u->testRole = $role;

        return $u;
    }

    public function test_a_person_is_counted_once_and_the_placeholder_apart_from_the_clip(): void
    {
        $january = CalendarVideo::query()->create(['campaign' => '2027', 'code' => 'JanuaryTest1', 'month' => 1]);
        CalendarVideo::query()->create(['campaign' => '2027', 'code' => 'CoverTest123', 'month' => null, 'has_clip' => true]);
        $this->hit('open', 'c'); // пришёл, когда на странице ещё была заглушка
        $january->update(['has_clip' => true]);

        foreach (['open', 'play', 'finish', 'play', 'open'] as $event) {
            $this->assertSame(204, $this->hit($event));
        }
        $this->hit('open', 'b');
        $this->travelTo('2026-12-29 10:00:00');
        $this->hit('open');
        $this->hit('play'); // тот же телефон на следующий день — тот же человек

        $rows = app(CalendarVideoCounter::class)->summary();
        $this->assertSame(['Обложка', 'Январь'], $rows->map(fn ($r) => $r['video']->title())->all());
        $this->assertSame(['opened' => 2, 'watched' => 1, 'finished' => 1, 'plays' => 3], $rows[1]['clip']);
        $this->assertSame(1, $rows[1]['stub']['opened']);
        $this->assertSame(4, CalendarVideoView::query()->count());
    }

    public function test_foreign_requests_are_not_stored(): void
    {
        $this->assertSame(204, $this->hit('open', 'a', 'UnknownCode1'));
        $this->assertSame(422, $this->hit('like'));
        $this->assertSame(422, $this->post('/video-view', ['code' => '../etc', 'event' => 'open', 'visitor' => 'x'])->status());
        $this->assertSame(0, CalendarVideoView::query()->count());
    }

    public function test_the_tab_shows_the_numbers_to_the_secretary_only(): void
    {
        CalendarVideo::query()->create(['campaign' => '2027', 'code' => 'JanuaryTest1', 'month' => 1, 'has_clip' => true]);
        CalendarVideo::query()->create(['campaign' => '2027', 'code' => 'FebruaryTst2', 'month' => 2]);
        $this->hit('open');
        $this->actingAs($this->staff('secretary'));
        Livewire::test(Videos::class)->assertSeeInOrder(['Январь', '1', 'Февраль', 'Ещё рано!'])->assertSeeHtml('https://calendar.test/v/JanuaryTest1/');
        $this->actingAs($this->staff('manager'));
        Livewire::test(Videos::class)->assertForbidden();
    }
}
