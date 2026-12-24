<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Точность автоподбора карточек по неделям прихода позиции и по тому, что прислал клиент (M-артикул, другой артикул,
 * название). Считает MatchQualityService, показывает «Аудит матчинга». Производные данные — можно пересчитать.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('catalog_match_quality_weeks')) {
            return;
        }

        Schema::create('catalog_match_quality_weeks', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->string('kind', 30);
            $table->unsignedInteger('matched')->default(0);
            $table->unsignedInteger('other')->default(0);
            $table->unsignedInteger('missed')->default(0);
            $table->timestamps();
            $table->unique(['week_start', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_match_quality_weeks');
    }
};
