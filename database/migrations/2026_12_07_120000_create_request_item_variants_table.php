<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Варианты позиции на выбор клиенту: запросили поручень — предлагаем три бренда, клиент берёт один. Сама позиция —
 * вариант 1, здесь — 2, 3… Цена варианта — из каталога; поставщикам варианты не уходят.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_item_variants')) {
            return;
        }
        Schema::create('request_item_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_item_id')->index()->constrained('request_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('catalog_item_id')->nullable()->index()->constrained('catalog_items')->nullOnDelete();
            $table->string('name', 500);
            $table->string('brand', 120)->nullable();
            $table->string('article', 120)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['request_item_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_item_variants');
    }
};
