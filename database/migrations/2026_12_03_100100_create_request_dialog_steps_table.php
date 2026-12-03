<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Шаги пошагового разбора переписки — по письму: суть (шаг 0), ответ решающей модели, что сделал код, кто кому должен
 * после письма. Для разбора расхождений с картиной заявки (requests:dialog-compare).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_dialog_steps')) {
            return;
        }
        Schema::create('request_dialog_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->index()->constrained('requests')->cascadeOnDelete();
            $table->string('letter_key', 32);
            $table->unsignedInteger('letter_no');
            $table->string('who', 16);
            $table->timestamp('sent_at')->nullable();
            $table->jsonb('essence')->nullable();
            $table->jsonb('answer')->nullable();
            $table->jsonb('events')->nullable();
            $table->jsonb('changes')->nullable();
            $table->jsonb('owed_after')->nullable();
            $table->timestamps();

            $table->unique(['request_id', 'letter_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_dialog_steps');
    }
};
