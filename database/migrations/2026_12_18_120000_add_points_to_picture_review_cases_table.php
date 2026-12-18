<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Разбор лентой (18.12.2026): куратор проходит все перечитывания заявки новой системой и отмечает ошибку у конкретной точки.
 * points — по точке на чтение: шаг новой системы, совет нынешней на тот же момент, отметка куратора (PictureReviewService::record).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('picture_review_cases') && ! Schema::hasColumn('picture_review_cases', 'points')) {
            Schema::table('picture_review_cases', function (Blueprint $table) {
                $table->jsonb('points')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('picture_review_cases') && Schema::hasColumn('picture_review_cases', 'points')) {
            Schema::table('picture_review_cases', function (Blueprint $table) {
                $table->dropColumn('points');
            });
        }
    }
};
