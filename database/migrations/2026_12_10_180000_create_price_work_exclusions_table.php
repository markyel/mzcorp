<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Работа с ценами» (App\Livewire\Iqot\PriceWork): позиции, исключённые из списка — по ним работать с ценой не нужно
 * (заказчик, 10.12.2026). Кто, когда, почему и цена каталога на тот момент: изменилась — повод пересмотреть.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('price_work_exclusions')) {
            return;
        }
        Schema::create('price_work_exclusions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_item_id')->unique()->constrained('catalog_items')->cascadeOnDelete();
            $table->text('comment')->nullable();
            $table->decimal('catalog_price', 14, 2)->nullable();
            $table->foreignId('excluded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_work_exclusions');
    }
};
