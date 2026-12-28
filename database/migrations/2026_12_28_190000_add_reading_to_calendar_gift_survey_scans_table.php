<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CRM читает скан анкеты сама, секретарь проверяет (заказчик, 28.12.2026): прочитанное — в answers, после проверки —
 * обычная анкета (survey_id). На бумаге вопрос могут пропустить — оценки в анкетах необязательны.
 */
return new class extends Migration
{
    private const SCANS = 'calendar_gift_survey_scans';

    private const SURVEYS = 'calendar_gift_surveys';

    private const RATINGS = ['price', 'supply', 'speed', 'overall'];

    public function up(): void
    {
        if (! Schema::hasColumn(self::SCANS, 'status')) {
            Schema::table(self::SCANS, function (Blueprint $table) {
                $table->unsignedSmallInteger('page')->default(1);
                $table->string('status', 16)->default('new');
                $table->jsonb('answers')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->foreignId('survey_id')->nullable()->constrained(self::SURVEYS)->nullOnDelete();
            });
        }
        Schema::table(self::SURVEYS, function (Blueprint $table) {
            foreach (self::RATINGS as $question) {
                $table->unsignedTinyInteger($question)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        // Оценки остаются необязательными: в анкетах с бумаги могут быть пропуски.
        if (Schema::hasColumn(self::SCANS, 'status')) {
            Schema::table(self::SCANS, function (Blueprint $table) {
                $table->dropConstrainedForeignId('survey_id');
                $table->dropColumn(['page', 'status', 'answers', 'read_at']);
            });
        }
    }
};
