<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ролики по QR-кодам календаря и их просмотры (заказчик, 28.12.2026). Коды страниц — только в базе: репозиторий публичный,
 * а страницы доступны по секретной ссылке. Просмотр — одна строка на зрителя, ролик и день.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('calendar_videos')) {
            Schema::create('calendar_videos', function (Blueprint $table) {
                $table->id();
                $table->string('campaign', 20)->index();
                $table->string('code', 32)->unique();
                // Лист календаря: 1–12, пусто — обложка.
                $table->unsignedTinyInteger('month')->nullable();
                // Сейчас на странице клип месяца, а не заглушка «Ещё рано».
                $table->boolean('has_clip')->default(false);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('calendar_video_views')) {
            Schema::create('calendar_video_views', function (Blueprint $table) {
                $table->id();
                $table->foreignId('calendar_video_id')->constrained('calendar_videos')->cascadeOnDelete();
                $table->date('day');
                $table->string('visitor', 36);
                $table->boolean('of_clip')->default(false);
                $table->unsignedInteger('plays')->default(0);
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->unique(['calendar_video_id', 'day', 'visitor', 'of_clip'], 'calendar_video_views_once');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_video_views');
        Schema::dropIfExists('calendar_videos');
    }
};
