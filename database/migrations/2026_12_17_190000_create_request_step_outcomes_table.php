<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Журнал советов «следующий шаг» и того, чем каждый кончился (App\Services\Request\Picture\StepOutcomeService).
 * В request_pictures хранится только нынешний шаг: прежний перезаписывался, и узнать, послушался ли менеджер, было нельзя.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_step_outcomes')) {
            return;
        }
        Schema::create('request_step_outcomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
            $table->foreignId('manager_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('step_key', 200);
            $table->string('verb', 120);
            $table->string('step_verb', 32)->index();
            $table->boolean('acts')->default(false);
            $table->text('basis')->nullable();
            $table->timestamp('recommended_at');
            // Шаг сменился (или заявка закрыта) — когда и на какой.
            $table->timestamp('superseded_at')->nullable();
            $table->string('next_verb', 120)->nullable();
            $table->string('outcome', 16)->nullable();
            $table->jsonb('actual')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['request_id', 'superseded_at']);
            $table->index(['outcome', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_step_outcomes');
    }
};
