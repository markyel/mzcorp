<?php

namespace Tests\Unit\Request;

use App\Jobs\Request\AdvanceRequestDialogJob;
use App\Services\Request\Dialog\RequestDialogService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Пошаговый разбор в тени (04.12.2026): два разбора одной заявки параллельно падали на request_dialogs_request_id_unique,
 * а разбор, где модель не ответила, стоял до следующего письма.
 */
class AdvanceRequestDialogJobTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.dialog_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'dialog_test',
            'services.request_dialog.enabled' => true,
            'services.request_dialog.since' => '2026-12-03 09:06',
        ]);
        Schema::create('requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('merged_into_id')->nullable();
            $t->timestamps();
        });
        DB::table('requests')->insert(['id' => 7, 'created_at' => '2026-12-04 10:00:00', 'updated_at' => '2026-12-04 10:00:00']);
        Queue::fake();
    }

    public function test_a_second_run_for_the_same_request_waits_instead_of_running_in_parallel(): void
    {
        $dialogs = Mockery::mock(RequestDialogService::class);
        $dialogs->shouldNotReceive('advance');
        $running = Cache::lock('request-dialog-run:7', 900);
        $this->assertTrue($running->get());

        (new AdvanceRequestDialogJob(7))->handle($dialogs);

        Queue::assertPushed(AdvanceRequestDialogJob::class, fn (AdvanceRequestDialogJob $j) => $j->requestId === 7 && $j->retry === 0);
        $running->release();
    }

    public function test_a_model_failure_is_retried_a_few_times_then_waits_for_the_next_letter(): void
    {
        $dialogs = Mockery::mock(RequestDialogService::class);
        $dialogs->shouldReceive('advance')->andReturn(['done' => 0, 'left' => 2, 'error' => 'решающая модель не ответила']);

        (new AdvanceRequestDialogJob(7))->handle($dialogs);
        Queue::assertPushed(AdvanceRequestDialogJob::class, fn (AdvanceRequestDialogJob $j) => $j->retry === 1);

        Queue::fake();
        (new AdvanceRequestDialogJob(7, 3))->handle($dialogs);
        Queue::assertNothingPushed();
        $this->assertTrue(Cache::lock('request-dialog-run:7', 900)->get(), 'блокировка снята после разбора');
    }
}
