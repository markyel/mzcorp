<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Английское название позиции без карточки каталога — с ним уходит запрос иностранному поставщику.
 * name_en_source — русское название, к которому оно относится: переименовали позицию — перевод устарел.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_items', function (Blueprint $table) {
            if (! Schema::hasColumn('request_items', 'name_en')) {
                $table->text('name_en')->nullable();
            }
            if (! Schema::hasColumn('request_items', 'name_en_source')) {
                $table->text('name_en_source')->nullable();
            }
            if (! Schema::hasColumn('request_items', 'name_en_manual')) {
                $table->boolean('name_en_manual')->default(false);
            }
        });
    }

    public function down(): void
    {
        foreach (['name_en', 'name_en_source', 'name_en_manual'] as $column) {
            if (Schema::hasColumn('request_items', $column)) {
                Schema::table('request_items', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
