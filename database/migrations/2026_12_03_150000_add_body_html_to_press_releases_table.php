<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Свёрстанная версия пресс-релиза для письма редакциям: если заполнена, письмо
 * уходит этой вёрсткой (PressMailingService::letterHtml), текст body остаётся
 * текстовой частью письма.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('press_releases', function (Blueprint $table) {
            if (! Schema::hasColumn('press_releases', 'body_html')) {
                $table->text('body_html')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('press_releases', function (Blueprint $table) {
            if (Schema::hasColumn('press_releases', 'body_html')) {
                $table->dropColumn('body_html');
            }
        });
    }
};
