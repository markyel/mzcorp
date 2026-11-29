<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Картина заявки (App\Services\Request\Picture\RequestPictureBuilder): одна запись на заявку — текущие позиции и работа
 * по ним, кто кому что должен, документы, поставщики, хроника. picture — структура, text — та же картина текстом,
 * как её читает ИИ при совете менеджеру. fingerprint — хэш структуры: не изменилась — не перезаписываем.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_pictures')) {
            return;
        }
        Schema::create('request_pictures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->unique()->constrained('requests')->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->jsonb('picture');
            $table->text('text');
            $table->string('fingerprint', 64);
            $table->timestamp('built_at')->index();
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_pictures');
    }
};
