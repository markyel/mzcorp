<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Случаи на разбор кураторам: какой шаг система посоветовала и верен ли он (App\Services\Request\Picture\PictureReviewService).
 * Вердикт куратора — эталон: по нему считается доля верных шагов и собирается контрольный набор.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('picture_review_cases')) {
            return;
        }
        Schema::create('picture_review_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->index()->constrained('requests')->cascadeOnDelete();
            $table->string('source', 16);
            $table->date('picked_on');
            $table->string('live_verb', 120);
            $table->string('step_verb', 32)->nullable();
            $table->string('shadow_verb', 32)->nullable();
            $table->text('basis')->nullable();
            $table->timestamp('recommended_at')->nullable();
            $table->jsonb('snapshot')->nullable();
            $table->foreignId('feedback_id')->nullable()->constrained('plan_step_feedback')->nullOnDelete();
            $table->foreignId('outcome_id')->nullable()->constrained('request_step_outcomes')->nullOnDelete();
            $table->string('verdict', 16)->nullable();
            $table->string('correct_verb', 32)->nullable();
            $table->string('layer', 16)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['verdict', 'picked_on']);
            $table->index(['source', 'reviewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('picture_review_cases');
    }
};
