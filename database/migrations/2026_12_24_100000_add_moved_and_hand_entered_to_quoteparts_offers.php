<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Предложения поставщиков, к которым приложил руку снабженец (24.12.2026):
 *  - перенос на другую позицию: поставщик предложил аналог, а он у нас в каталоге под своим M-артикулом — откуда
 *    перенесено (moved_from_*), кем и когда;
 *  - цена, внесённая вручную без запроса через QuoteParts (сайт поставщика, запрос мимо QuoteParts, дана ранее):
 *    у неё нет remote_id, entered_by_user_id — кто внёс.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quoteparts_offers', function (Blueprint $table) {
            $table->unsignedBigInteger('remote_id')->nullable()->change();
            if (! Schema::hasColumn('quoteparts_offers', 'moved_at')) {
                $table->timestamp('moved_at')->nullable();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'moved_by_user_id')) {
                $table->foreignId('moved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'moved_from_sku')) {
                $table->string('moved_from_sku', 64)->nullable()->index();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'moved_from_catalog_item_id')) {
                $table->foreignId('moved_from_catalog_item_id')->nullable()->constrained('catalog_items')->nullOnDelete();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'moved_from_kind')) {
                $table->string('moved_from_kind', 20)->nullable();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'entered_by_user_id')) {
                $table->foreignId('entered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        // remote_id остаётся nullable: у внесённых вручную цен его нет, NOT NULL потребовал бы их удалить.
        Schema::table('quoteparts_offers', function (Blueprint $table) {
            foreach (['moved_by_user_id', 'moved_from_catalog_item_id', 'entered_by_user_id'] as $column) {
                if (Schema::hasColumn('quoteparts_offers', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
            if (Schema::hasColumn('quoteparts_offers', 'moved_from_sku')) {
                $table->dropIndex(['moved_from_sku']);
            }
            foreach (['moved_at', 'moved_from_sku', 'moved_from_kind'] as $column) {
                if (Schema::hasColumn('quoteparts_offers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
