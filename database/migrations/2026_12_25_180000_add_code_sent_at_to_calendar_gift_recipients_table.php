<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Когда получателю ушёл код выдачи календаря (кнопка «Отправить код» или ответ бота) — видно в списке самовывоза. */
return new class extends Migration
{
    private const TABLE = 'calendar_gift_recipients';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && ! Schema::hasColumn(self::TABLE, 'code_sent_at')) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->timestamp('code_sent_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, 'code_sent_at')) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn('code_sent_at'));
        }
    }
};
