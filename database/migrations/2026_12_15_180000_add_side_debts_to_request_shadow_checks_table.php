<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сверка с реальностью по каждой стороне (решение владельца продукта 15.12.2026): «должны оба» — нормальное состояние,
 * а не «должны мы». Реальность — был ли за окно у нас свой шаг (не ответ на новое письмо клиента; или клиент нас
 * торопил) и был ли свой шаг у клиента (не ответ на наше новое письмо). См. ShadowRealityCheck::sideDebts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_shadow_checks', function (Blueprint $table) {
            if (! Schema::hasColumn('request_shadow_checks', 'real_we')) {
                $table->boolean('real_we')->nullable();
            }
            if (! Schema::hasColumn('request_shadow_checks', 'real_client')) {
                $table->boolean('real_client')->nullable();
            }
            if (! Schema::hasColumn('request_shadow_checks', 'real_we_event')) {
                $table->jsonb('real_we_event')->nullable();
            }
            if (! Schema::hasColumn('request_shadow_checks', 'real_client_event')) {
                $table->jsonb('real_client_event')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('request_shadow_checks', function (Blueprint $table) {
            foreach (['real_we', 'real_client', 'real_we_event', 'real_client_event'] as $column) {
                if (Schema::hasColumn('request_shadow_checks', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
