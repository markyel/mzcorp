<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Отмена заявки на календарь: когда и почему (CalendarGiftRecipient::CANCEL_*). Решение заказчика 03.12.2026: записался и
 * отписался от канала — заявка отменяется сама, получателю пишет бот (RecheckCalendarGiftSubscriptionsJob).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('calendar_gift_recipients')) {
            return;
        }
        Schema::table('calendar_gift_recipients', function (Blueprint $table) {
            if (! Schema::hasColumn('calendar_gift_recipients', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable();
            }
            if (! Schema::hasColumn('calendar_gift_recipients', 'cancel_reason')) {
                $table->string('cancel_reason', 20)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('calendar_gift_recipients')) {
            return;
        }
        Schema::table('calendar_gift_recipients', function (Blueprint $table) {
            foreach (['cancelled_at', 'cancel_reason'] as $column) {
                if (Schema::hasColumn('calendar_gift_recipients', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
