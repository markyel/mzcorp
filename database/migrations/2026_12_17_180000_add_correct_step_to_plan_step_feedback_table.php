<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Шаг неверный» с закрытым выбором: каким шаг должен быть (App\Enums\StepVerb) и в каком слое ошибка
 * (App\Enums\StepLayer — данные, чтение письма, правило).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_step_feedback', function (Blueprint $table) {
            if (! Schema::hasColumn('plan_step_feedback', 'correct_verb')) {
                $table->string('correct_verb', 32)->nullable()->index();
            }
            if (! Schema::hasColumn('plan_step_feedback', 'layer')) {
                $table->string('layer', 16)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('plan_step_feedback', function (Blueprint $table) {
            foreach (['correct_verb', 'layer'] as $column) {
                if (Schema::hasColumn('plan_step_feedback', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
