<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Какой вариант позиции выбрал клиент: variant_chosen_at задан — выбор есть; variant_chosen_id пуст — выбран вариант 1
 * (сама позиция). Источник — manual (менеджер) или invoice (вариант оказался в нашем счёте).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('request_items', 'variant_chosen_at')) {
            return;
        }
        Schema::table('request_items', function (Blueprint $table) {
            $table->timestamp('variant_chosen_at')->nullable();
            $table->foreignId('variant_chosen_id')->nullable()->constrained('request_item_variants')->nullOnDelete();
            $table->string('variant_chosen_source', 16)->nullable();
            $table->foreignId('variant_chosen_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('variant_chosen_outbound_quote_id')->nullable()->constrained('outbound_quotes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('request_items', 'variant_chosen_at')) {
            return;
        }
        Schema::table('request_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('variant_chosen_id');
            $table->dropConstrainedForeignId('variant_chosen_by_user_id');
            $table->dropConstrainedForeignId('variant_chosen_outbound_quote_id');
            $table->dropColumn(['variant_chosen_at', 'variant_chosen_source']);
        });
    }
};
