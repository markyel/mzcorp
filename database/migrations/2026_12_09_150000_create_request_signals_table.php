<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сигналы заявки для теневого разбора (App\Services\Request\Dialog\RequestDialogService): события в системе, которых
 * нет в переписке, — правки позиций менеджером, оплата из 1С, запросы и цены QuoteParts, выбор поставщика, закрытие и
 * реанимация, объединение и выделение. Пишутся в момент события (App\Services\Request\Dialog\RequestSignalRecorder),
 * тень разбирает их вместе с письмами одной лентой по времени.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_signals')) {
            return;
        }
        Schema::create('request_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
            $table->string('kind', 40);
            $table->timestamp('at');
            $table->unsignedBigInteger('request_item_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->jsonb('payload')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['request_id', 'at']);
            $table->index('kind');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_signals');
    }
};
