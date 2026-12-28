<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сканы бумажных анкет (заказчик, 28.12.2026): клиент без Telegram и MAX заполняет бланк сам, секретарь ответы не
 * перепечатывает — загружает скан. Файл — на закрытом диске, здесь — что это и кто загрузил.
 */
return new class extends Migration
{
    private const TABLE = 'calendar_gift_survey_scans';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('campaign', 20);
            $table->string('path');
            $table->string('name');
            $table->string('mime', 60);
            $table->unsignedBigInteger('size');
            $table->char('sha1', 40);
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['campaign', 'sha1']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
