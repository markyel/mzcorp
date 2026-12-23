<?php

namespace Tests\Unit\Catalog;

use App\Models\User;
use App\Notifications\CatalogSyncFailedNotification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 18–23.12.2026: источник каталога (getxfile.php) пять дней отвечал HTTP 500 — каталог стоял, M35146 из 1С
 * не пришла, сбой видно было только в .last_sync.json. Плюс state терял sha256 после импорта
 * (последний updateState писал поверх устаревшего $state) — каждый прогон заново импортировал тот же файл.
 */
class CatalogSyncFromUrlStateTest extends TestCase
{
    private const STATE = 'catalog/.last_sync.json';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.catsync_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'catsync_test',
            'services.catalog_sync.url' => 'https://catalog-source.example/getxfile.php?id=test',
            'services.catalog_sync.table' => 'Номенклатура',
            'services.catalog_sync.alert_stale_hours' => 18,
            'support.developer_email' => null,
        ]);
        Storage::fake('local');
        Notification::fake();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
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
        DB::table('users')->insert(['id' => 1, 'name' => 'Админ', 'email' => 'admin@crm.example']);
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => (new User())->getMorphClass(), 'model_id' => 1]);
    }

    private function putState(array $state): void
    {
        Storage::disk('local')->put(self::STATE, json_encode($state));
    }

    private function state(): array
    {
        return json_decode(Storage::disk('local')->get(self::STATE), true);
    }

    public function test_failures_are_counted_and_admins_alerted_once_when_catalog_is_stale(): void
    {
        $this->putState(['last_import_at' => now()->subDays(5)->toIso8601String()]);
        Http::fake(['*' => Http::response('', 500)]);

        for ($i = 0; $i < 3; $i++) {
            $this->artisan('catalog:sync-from-url')->assertExitCode(1);
        }

        $state = $this->state();
        $this->assertSame(3, $state['failed_runs']);
        $this->assertSame('HTTP 500', $state['last_error']);
        $this->assertNotEmpty($state['failing_since']);
        $this->assertNotEmpty($state['alerted_at']);
        Notification::assertSentToTimes(User::find(1), CatalogSyncFailedNotification::class, 1);
    }

    public function test_a_single_failure_after_a_recent_success_does_not_alert(): void
    {
        $this->putState(['last_ok_at' => now()->subHours(3)->toIso8601String()]);
        Http::fake(['*' => Http::response('', 500)]);

        $this->artisan('catalog:sync-from-url')->assertExitCode(1);

        $this->assertSame(1, $this->state()['failed_runs']);
        Notification::assertNothingSent();
    }

    public function test_a_successful_run_resets_the_failure_streak(): void
    {
        $this->putState([
            'last_modified' => 'Tue, 23 Dec 2026 10:00:00 GMT',
            'failed_runs' => 30,
            'failing_since' => now()->subDays(5)->toIso8601String(),
            'alerted_at' => now()->subHours(2)->toIso8601String(),
            'last_error' => 'HTTP 500',
        ]);
        Http::fake(['*' => Http::response('', 200, ['Last-Modified' => 'Tue, 23 Dec 2026 10:00:00 GMT'])]);

        $this->artisan('catalog:sync-from-url')->assertExitCode(0);

        $state = $this->state();
        $this->assertSame(0, $state['failed_runs']);
        $this->assertNull($state['failing_since']);
        $this->assertNull($state['alerted_at']);
        $this->assertNull($state['last_error']);
        $this->assertNotEmpty($state['last_ok_at']);
    }

    public function test_content_that_failed_to_import_is_not_marked_as_imported(): void
    {
        $mdb = "\x00\x01\x00\x00Standard Jet DB" . str_repeat("\x00", 64);
        config(['services.catalog_sync.table' => '']);
        $this->putState(['sha256' => 'old-imported-sha', 'last_ok_at' => now()->subHour()->toIso8601String()]);
        Http::fake(['*' => Http::response($mdb, 200)]);

        $this->artisan('catalog:sync-from-url')->assertExitCode(1);

        $state = $this->state();
        $this->assertSame('old-imported-sha', $state['sha256'], 'не импортированный файл не должен считаться загруженным');
        $this->assertSame(hash('sha256', $mdb), $state['pulled_sha256']);
        $this->assertNotEmpty($state['last_pull_at'], 'сведения о скачивании не должны теряться при сбое после него');
        $this->assertSame(1, $state['failed_runs']);
    }
}
