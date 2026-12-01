<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Замечания менеджеров «Шаг неверный» своими словами (App\Models\PlanStepFeedback): что не так и как должно быть, со
 * снимком того, из чего система построила шаг. Копятся навсегда (отметка шага — одна и заменяется), разбираются
 * пачками: правила картины, промпты, тесты.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plan_step_feedback')) {
            return;
        }
        Schema::create('plan_step_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->nullable()->index()->constrained('requests')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('step_key', 255);
            $table->string('verb', 120)->nullable();
            $table->text('action')->nullable();
            $table->text('basis')->nullable();
            $table->string('reason_key', 32)->nullable();
            $table->text('comment');
            $table->jsonb('snapshot')->nullable();
            $table->string('status', 16)->default('new')->index();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_step_feedback');
    }
};
