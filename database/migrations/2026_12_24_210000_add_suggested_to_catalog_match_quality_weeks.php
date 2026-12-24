<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Подбор не поставил карточку сам, а предложил менеджеру на подтверждение: сколько таких и в скольких угадал. */
return new class extends Migration
{
    private const COLUMNS = ['suggested', 'suggested_right'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('catalog_match_quality_weeks', $column)) {
                Schema::table('catalog_match_quality_weeks', fn (Blueprint $table) => $table->unsignedInteger($column)->default(0));
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('catalog_match_quality_weeks', $column)) {
                Schema::table('catalog_match_quality_weeks', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
