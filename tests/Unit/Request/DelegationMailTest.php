<?php

namespace Tests\Unit\Request;

use App\Jobs\Mail\DeliverToManagerInboxJob;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Models\RequestDelegation;
use App\Models\User;
use App\Services\DocumentDetector\AiDecisionService;
use App\Services\DocumentDetector\InboundIntentClassifier;
use App\Services\Request\ManagerUnavailabilityService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** 25.12.2026: раздача 202 заявок отпускника разложила коллегам 464 старых письма, и копии сдвинули статусы 12 заявок. */
class DelegationMailTest extends TestCase
{
    private User $absent;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.delegation_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'delegation_test',
            'cache.default' => 'array',
            'permission.cache.store' => 'array',
        ]);
        $this->travelTo('2026-12-25 17:59:00');
        Bus::fake();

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
            $t->integer('load_weight')->default(100);
            $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('guard_name');
            $t->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
        });
        Schema::create('requests', function (Blueprint $t) {
            $t->id();
            $t->string('internal_code')->nullable();
            $t->string('status');
            $t->unsignedBigInteger('assigned_user_id')->nullable();
            $t->unsignedBigInteger('email_message_id')->nullable();
            $t->timestamps();
        });
        Schema::create('request_delegations', function (Blueprint $t) {
            $t->id();
            foreach (['request_id', 'original_user_id', 'acting_user_id'] as $c) {
                $t->unsignedBigInteger($c);
            }
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('reason')->nullable();
            $t->timestamps();
        });
        Schema::create('request_state_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('by_user_id')->nullable();
            foreach (['from_status', 'to_status', 'event', 'comment', 'payload'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('email_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('related_request_id')->nullable();
            $t->unsignedBigInteger('supplier_inquiry_id')->nullable();
            $t->string('direction')->default('inbound');
            $t->string('category')->default('thread_reply');
            $t->text('detected_artifacts')->nullable();
            $t->timestamp('intent_classified_at')->nullable();
            $t->boolean('is_history')->default(false);
            $t->timestamps();
        });
        Schema::create('ai_decisions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('email_message_id')->nullable();
            $t->string('detector_type')->nullable();
        });

        foreach (\App\Enums\Role::requestHandlerRoles() as $role) {
            Role::query()->create(['name' => $role instanceof \BackedEnum ? $role->value : $role, 'guard_name' => 'web']);
        }
        $this->absent = User::forceCreate(['name' => 'Отпускник', 'unavailable_until' => '2027-01-10 23:59:59', 'unavailable_reason' => 'Отпуск']);
        $this->colleague = User::forceCreate(['name' => 'Коллега']);
        foreach ([$this->absent, $this->colleague] as $u) {
            DB::table('model_has_roles')->insert(['role_id' => Role::query()->where('name', 'manager')->value('id'), 'model_type' => User::class, 'model_id' => $u->id]);
        }
    }

    public function test_handing_requests_over_brings_no_old_letters(): void
    {
        $request = $this->request($this->letter('2026-11-16 10:00'));
        $this->letter('2026-12-25 14:00', $request->id);

        $stats = app(ManagerUnavailabilityService::class)->delegateActiveRequests($this->absent);

        $this->assertSame(1, $stats['delegated']);
        $this->assertSame($this->colleague->id, RequestDelegation::mailTargetUserId($request));
        Bus::assertNotDispatched(DeliverToManagerInboxJob::class);
    }

    public function test_a_request_handed_over_later_brings_only_letters_of_the_absence(): void
    {
        app(ManagerUnavailabilityService::class)->delegateOne($this->request(), $this->absent);

        $this->travelTo('2026-12-28 10:00:00');
        $late = $this->request($this->letter('2026-12-20 10:00'));
        $new = $this->letter('2026-12-28 09:10', $late->id);
        $this->letter('2026-12-28 09:15', $late->id, copyOf: 1);

        app(ManagerUnavailabilityService::class)->delegateActiveRequests($this->absent);

        $this->assertDelivered([$new]);
    }

    public function test_a_single_request_brings_only_the_letter_that_caused_it(): void
    {
        $service = app(ManagerUnavailabilityService::class);
        $revived = $this->request($this->letter('2026-11-01 10:00'));
        $reply = $this->letter('2026-12-25 17:58', $revived->id);

        $service->delegateOne($revived, $this->absent, null, $reply);
        $service->delegateIfUnavailable($this->request($this->letter('2026-11-02 10:00')));

        $this->assertSame(2, RequestDelegation::query()->count());
        $this->assertDelivered([$reply]);
    }

    public function test_a_copy_of_a_letter_is_not_read_as_a_new_reply(): void
    {
        $request = $this->request();
        $original = $this->letter('2026-12-25 17:00', $request->id);
        $this->letter('2026-12-25 17:59', $request->id, copyOf: $original);

        $classifier = \Mockery::mock(InboundIntentClassifier::class);
        $classifier->shouldReceive('isApplicable')->andReturnTrue();
        $classifier->shouldReceive('classify')->once()
            ->withArgs(fn (EmailMessage $m) => $m->id === $original)->andReturnNull();
        $this->app->instance(InboundIntentClassifier::class, $classifier);
        $this->app->instance(AiDecisionService::class, \Mockery::mock(AiDecisionService::class));

        $this->artisan('mail:classify-intent-pending')->assertSuccessful();
    }

    private function assertDelivered(array $letterIds): void
    {
        $jobs = Bus::dispatched(DeliverToManagerInboxJob::class);
        $this->assertSame($letterIds, $jobs->map(fn ($j) => $j->emailMessageId)->values()->all());
        $this->assertTrue($jobs->every(fn ($j) => $j->managerId === $this->colleague->id));
    }

    private function request(?int $letterId = null): Request
    {
        $id = DB::table('requests')->insertGetId(['status' => 'in_progress', 'assigned_user_id' => $this->absent->id,
            'email_message_id' => $letterId, 'internal_code' => 'MZ2026-0000'.DB::table('requests')->count(), 'created_at' => now(), 'updated_at' => now()]);
        if ($letterId !== null) {
            DB::table('email_messages')->where('id', $letterId)->update(['related_request_id' => $id]);
        }

        return Request::query()->findOrFail($id);
    }

    private function letter(string $at, ?int $requestId = null, ?int $copyOf = null): int
    {
        return DB::table('email_messages')->insertGetId(['related_request_id' => $requestId, 'created_at' => $at, 'updated_at' => $at,
            'detected_artifacts' => $copyOf !== null ? json_encode(['cross_mailbox_copy_of' => $copyOf]) : null]);
    }
}
