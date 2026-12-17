<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Новое чтение писем (v4): что модель ответила на закрытые вопросы по заявке и какой шаг из этого выбрала таблица
 * (App\Services\Request\Reading). Вход и факты храним вместе с ответом: размеченный случай потом повторяется в точности.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('request_readings')) {
            Schema::create('request_readings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
                $table->string('letters_hash', 40);
                $table->timestamp('evaluated_at');
                $table->jsonb('facts');
                $table->text('input');
                $table->jsonb('answers')->nullable();
                $table->jsonb('step')->nullable();
                $table->string('model', 64)->nullable();
                $table->string('prompt_version', 16);
                $table->text('error')->nullable();
                $table->timestamps();

                $table->index(['request_id', 'id']);
            });
        }
        // Разметка куратора по новому разбору: исправленные ответы — эталон, по нему проверяется каждая правка промпта.
        Schema::table('picture_review_cases', function (Blueprint $table) {
            if (! Schema::hasColumn('picture_review_cases', 'reading_id')) {
                $table->foreignId('reading_id')->nullable()->constrained('request_readings')->nullOnDelete();
            }
            if (! Schema::hasColumn('picture_review_cases', 'reading_verb')) {
                $table->string('reading_verb', 32)->nullable();
            }
            if (! Schema::hasColumn('picture_review_cases', 'reading_step')) {
                $table->jsonb('reading_step')->nullable();
            }
            if (! Schema::hasColumn('picture_review_cases', 'corrections')) {
                $table->jsonb('corrections')->nullable();
            }
            if (! Schema::hasColumn('picture_review_cases', 'gold_answers')) {
                $table->jsonb('gold_answers')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('picture_review_cases', function (Blueprint $table) {
            if (Schema::hasColumn('picture_review_cases', 'reading_id')) {
                $table->dropConstrainedForeignId('reading_id');
            }
            foreach (['reading_verb', 'reading_step', 'corrections', 'gold_answers'] as $column) {
                if (Schema::hasColumn('picture_review_cases', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::dropIfExists('request_readings');
    }
};
