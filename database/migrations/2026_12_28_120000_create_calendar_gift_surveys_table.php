<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Анкета клиента (заказчик, 28.12.2026): у кого нет Telegram и MAX, получает календарь за ответы на вопросы. Здесь —
 * оценки (1–7) и комментарии, сам получатель — calendar_gift_recipients (source = survey).
 */
return new class extends Migration
{
    private const TABLE = 'calendar_gift_surveys';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('campaign', 20)->index();
            $table->foreignId('recipient_id')->nullable()->unique()->constrained('calendar_gift_recipients')->nullOnDelete();
            foreach (['price', 'supply', 'speed', 'overall'] as $question) {
                $table->unsignedTinyInteger($question);
                $table->text($question.'_comment')->nullable();
            }
            foreach (['improve', 'strengths', 'other'] as $question) {
                $table->text($question)->nullable();
            }
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
