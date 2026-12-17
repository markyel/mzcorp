<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Менеджер ещё не приступил к работе: заявки ему не приходят, пока руководитель не нажмёт «Начать приём заявок».
 * Новый менеджер заводится сразу так: 17.12.2026 учётка за 10 минут получила пять заявок до выхода человека.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'intake_paused')) {
            Schema::table('users', fn (Blueprint $table) => $table->boolean('intake_paused')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'intake_paused')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('intake_paused'));
        }
    }
};
