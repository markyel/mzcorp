<?php

namespace Tests\Unit\Request;

use App\Models\EmailMessage;
use App\Models\Request;
use App\Models\User;
use App\Services\Mail\InboundReplyLinker;
use App\Services\Request\ManagerUnavailabilityService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 17.12.2026: новый менеджер получил пять заявок до выхода; переданная заявка возвращалась по ответу на старое письмо. */
class NewManagerIntakeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.intake_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'intake_test',
        ]);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            foreach (['archived_at', 'unavailable_from', 'unavailable_until'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->string('unavailable_reason')->nullable();
            $t->boolean('unavailable_auto_delegate')->default(false);
            $t->boolean('intake_paused')->default(false);
            $t->timestamps();
        });
        Schema::create('request_assignments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
        });
        Schema::create('request_delegations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id')->nullable();
            $t->unsignedBigInteger('original_user_id')->nullable();
            $t->unsignedBigInteger('acting_user_id')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
        });
        Schema::create('email_messages', function (Blueprint $t) {
            $t->id();
            $t->text('detected_artifacts')->nullable();
            $t->boolean('is_history')->default(false);
            $t->timestamps();
        });
    }

    public function test_a_manager_who_has_not_started_gets_nothing_until_switched_on(): void
    {
        $new = User::forceCreate(['name' => 'Новый', 'intake_paused' => true]);
        $old = User::forceCreate(['name' => 'Опытный']);

        $this->assertSame([$old->id], User::query()->available()->pluck('id')->all());
        $this->assertTrue($new->isUnavailable());
        $this->assertSame('Новый ещё не приступил(а) к работе', $new->absenceText());

        app(ManagerUnavailabilityService::class)->markAvailable($new);

        $this->assertFalse($new->fresh()->isUnavailable());
        $this->assertCount(2, User::query()->available()->get());
    }

    public function test_a_reply_to_the_former_manager_leaves_the_request_with_the_current_one(): void
    {
        DB::table('request_assignments')->insert([['request_id' => 10, 'user_id' => 1], ['request_id' => 10, 'user_id' => 2]]);

        $this->assertSame(2, $this->mark(current: 2, mailboxOwner: 1)['delegated_thread']['assigned_user_id'] ?? null);
        // Письмо нынешнему менеджеру и тому, кто заявку не вёл, — без метки.
        $this->assertNull($this->mark(current: 2, mailboxOwner: 2));
        $this->assertNull($this->mark(current: 2, mailboxOwner: 3));
    }

    public function test_a_reply_to_the_acting_manager_still_stays_with_the_owner(): void
    {
        DB::table('request_delegations')->insert(['request_id' => 10, 'original_user_id' => 2, 'acting_user_id' => 5]);

        $this->assertSame(5, $this->mark(current: 2, mailboxOwner: 5)['delegated_thread']['acting_user_id'] ?? null);
    }

    /** @return array<string, mixed>|null */
    private function mark(int $current, int $mailboxOwner): ?array
    {
        $message = EmailMessage::withoutEvents(fn () => EmailMessage::forceCreate(['is_history' => false]));
        $request = (new Request)->forceFill(['id' => 10, 'assigned_user_id' => $current]);
        (new \ReflectionMethod(InboundReplyLinker::class, 'markDelegatedThread'))
            ->invoke(app(InboundReplyLinker::class), $message, $request, $mailboxOwner);

        return $message->fresh()->detected_artifacts;
    }
}
