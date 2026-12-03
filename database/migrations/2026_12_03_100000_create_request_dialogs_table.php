<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Пошаговый разбор переписки заявки (App\Services\Request\Dialog\RequestDialogService): состояние на последнее
 * разобранное письмо — позиции, открытые цели сторон, документы — и какие письма уже разобраны. Работает в тени рядом с
 * картиной заявки: на план не влияет, сверяется командой requests:dialog-compare.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_dialogs')) {
            return;
        }
        Schema::create('request_dialogs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->unique()->constrained('requests')->cascadeOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->jsonb('state')->nullable();
            $table->jsonb('letter_keys')->nullable();
            $table->unsignedInteger('letters_done')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('advanced_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_dialogs');
    }
};
