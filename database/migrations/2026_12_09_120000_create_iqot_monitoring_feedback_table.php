<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Отметки по результатам мониторинга IQOT (API «feedback», 08.12.2026): «не тот товар» по источнику цены — вручную,
 * «сомнительно» по позиции — автоматом (экстремальное расхождение с рынком), «верно» — отмена своей отметки.
 * Кто, когда, что отметил и чем закончилась перепроверка IQOT.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('iqot_monitoring_feedback')) {
            return;
        }
        Schema::create('iqot_monitoring_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_item_id')->index()->constrained('catalog_items')->cascadeOnDelete();
            $table->string('client_ref', 64)->index();
            $table->string('source_id', 32)->nullable();
            $table->string('verdict', 24);
            $table->text('comment')->nullable();
            $table->boolean('auto')->default(false);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('feedback_id', 64)->nullable()->unique();
            $table->string('status', 24)->nullable();
            $table->jsonb('result')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['client_ref', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iqot_monitoring_feedback');
    }
};
