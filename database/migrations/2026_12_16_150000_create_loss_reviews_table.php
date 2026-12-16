<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Разбор потерь без КП (Аналитика → «Потери без КП», решение заказчика 16.12.2026): заявка закрыта потерей, КП нет,
 * номера 1С нет. Группа по правилам (auto_*) пересчитывается при каждом разборе; правка руководителя (manual_*) —
 * поверх и не затирается. Ошибки системы отсюда же — журнал для правки правил (LossReviewService).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('loss_reviews')) {
            return;
        }
        Schema::create('loss_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->unique()->constrained('requests')->cascadeOnDelete();
            $table->foreignId('manager_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable()->index();
            $table->string('auto_group', 32);
            $table->string('auto_kind', 48)->nullable();
            $table->jsonb('reasons')->nullable();
            $table->jsonb('facts')->nullable();
            $table->string('manual_group', 32)->nullable();
            $table->string('manual_kind', 48)->nullable();
            $table->text('manual_note')->nullable();
            $table->foreignId('manual_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manual_at')->nullable();
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loss_reviews');
    }
};
