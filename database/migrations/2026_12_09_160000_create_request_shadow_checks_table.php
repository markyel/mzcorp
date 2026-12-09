<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сверка с реальностью (App\Services\Request\Dialog\ShadowRealityCheck): утренний снимок «чей ход» по тени и по боевой
 * картине; через N рабочих дней — кто на самом деле сделал следующий ход. Точность обеих — против порога 90% для
 * переключения тени в бой (решение владельца продукта 09.12.2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_shadow_checks')) {
            return;
        }
        Schema::create('request_shadow_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
            $table->timestamp('taken_at')->index();
            // Линия с клиентом: мы | клиент | никто. Поставщик: ждём ли ответа поставщика.
            $table->string('shadow_turn', 16);
            $table->string('live_turn', 16);
            $table->boolean('shadow_supplier')->default(false);
            $table->boolean('live_supplier')->default(false);
            $table->jsonb('shadow_owed')->nullable();
            $table->jsonb('live_owed')->nullable();
            // Реальность: кто первым сдвинулся за окно (мы | клиент | тишина), ответил ли поставщик.
            $table->string('real_turn', 16)->nullable();
            $table->boolean('real_supplier')->nullable();
            $table->jsonb('real_event')->nullable();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['request_id', 'taken_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_shadow_checks');
    }
};
