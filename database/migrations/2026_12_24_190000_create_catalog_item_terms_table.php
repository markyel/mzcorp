<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Обозначения карточек каталога: что за деталь, коды из названия и артикулы, надпись кнопки, контакты, сторона,
 * числа («Кнопка "0" 24В» → w:кнопк, l:0, n:0, n:24). По ним подбор ищет карточку, понимая, что просят, а не по
 * общей похожести названия (разбор 24.12.2026).
 *
 * Производный указатель: собирается из catalog_items (CatalogTermIndex::sync), каталог 1С не трогаем.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('catalog_item_terms')) {
            return;
        }

        Schema::create('catalog_item_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_item_id')->constrained('catalog_items')->cascadeOnDelete();
            $table->string('term', 80)->index();
            $table->unique(['catalog_item_id', 'term']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_item_terms');
    }
};
