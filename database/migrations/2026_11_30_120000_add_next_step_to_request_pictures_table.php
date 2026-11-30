<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Следующий шаг менеджера по заявке для «Моего плана» (App\Services\Plan\PlanStepService): шаг выбирают правила по
 * картине (RequestNextStepRules), предмет и комментарий пишет модель. next_step_key — какой это шаг (глагол + долг);
 * сменился — отметки менеджера по прошлому шагу больше не действуют. next_step_priority — порядок в плане.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('request_pictures') || Schema::hasColumn('request_pictures', 'next_step')) {
            return;
        }
        Schema::table('request_pictures', function (Blueprint $table) {
            $table->jsonb('next_step')->nullable();
            $table->string('next_step_key', 200)->nullable();
            $table->integer('next_step_priority')->default(0)->index();
            $table->timestamp('next_step_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('request_pictures') || ! Schema::hasColumn('request_pictures', 'next_step')) {
            return;
        }
        Schema::table('request_pictures', function (Blueprint $table) {
            $table->dropIndex(['next_step_priority']);
            $table->dropColumn(['next_step', 'next_step_key', 'next_step_priority', 'next_step_at']);
        });
    }
};
