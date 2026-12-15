<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Личный график менеджера («ЧЧ:ММ»): кто работает с 07 до 16, кто с 09 до 18. NULL — как у организации
 * (настройки assignment.work_start / assignment.work_end). Влияет на раздачу общего потока — см. WorkingHoursService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'work_start')) {
                $table->string('work_start', 5)->nullable();
            }
            if (! Schema::hasColumn('users', 'work_end')) {
                $table->string('work_end', 5)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['work_start', 'work_end'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
