<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Как получатель заберёт календарь (решение заказчика 30.11.2026): самовывоз из офиса или вместе с очередным заказом
 * (CalendarGiftRecipient::DELIVERIES). Бот спрашивает при записи; у записавшихся раньше — пусто, спросит при заходе.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('calendar_gift_recipients') && ! Schema::hasColumn('calendar_gift_recipients', 'delivery')) {
            Schema::table('calendar_gift_recipients', function (Blueprint $table) {
                $table->string('delivery', 16)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('calendar_gift_recipients') && Schema::hasColumn('calendar_gift_recipients', 'delivery')) {
            Schema::table('calendar_gift_recipients', function (Blueprint $table) {
                $table->dropIndex(['delivery']);
                $table->dropColumn('delivery');
            });
        }
    }
};
