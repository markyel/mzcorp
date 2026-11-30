<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Отметки менеджера по шагу «Моего плана» (App\Models\PlanStepMark): начал делать (ждём, когда система увидит
 * результат), сделал вне системы, отложил, неверно (уходит РОПу). Действует, пока у заявки тот же шаг (step_key).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plan_step_marks')) {
            return;
        }
        Schema::create('plan_step_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('step_key', 200);
            $table->string('kind', 16);
            $table->string('reason', 255)->nullable();
            $table->timestamp('until')->nullable();
            $table->timestamps();
            $table->index(['request_id', 'step_key']);
            $table->index(['kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_step_marks');
    }
};
