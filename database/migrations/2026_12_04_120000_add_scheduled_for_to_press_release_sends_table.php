<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Когда письмо пресс-рассылки должно уйти (PressSendSchedule). 03.12.2026 релиз ушёл 78 письмами за час, и с 22-го
 * Яндекс отклонял их как спам (35 не ушло) — теперь не больше N писем в рабочий день, по нему и считается лимит.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('press_release_sends') && ! Schema::hasColumn('press_release_sends', 'scheduled_for')) {
            Schema::table('press_release_sends', function (Blueprint $table) {
                $table->timestamp('scheduled_for')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('press_release_sends') && Schema::hasColumn('press_release_sends', 'scheduled_for')) {
            Schema::table('press_release_sends', function (Blueprint $table) {
                $table->dropIndex(['scheduled_for']);
                $table->dropColumn('scheduled_for');
            });
        }
    }
};
