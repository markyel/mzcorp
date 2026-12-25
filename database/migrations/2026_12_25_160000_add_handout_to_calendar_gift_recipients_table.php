<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Учёт выдачи календарей (заказчик, 25.12.2026). Самовывоз: сообщили о готовности, день, приехал, код получения.
 * С заказом: спросили номер счёта, счёт, передан на склад. Выдача: кто и сколько штук. Без списка — запись заводит
 * менеджер (source = manager), мессенджера у неё нет, поэтому channel / external_user_id необязательны.
 */
return new class extends Migration
{
    private const TABLE = 'calendar_gift_recipients';

    private const COLUMNS = [
        'source', 'created_by_user_id', 'notified_at', 'notice_failed_at', 'pickup_code', 'pickup_date', 'arrived_at',
        'invoice_number', 'warehouse_told_at', 'issued_by_user_id', 'quantity',
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        $missing = array_values(array_filter(self::COLUMNS, fn (string $c) => ! Schema::hasColumn(self::TABLE, $c)));
        Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
            $table->string('channel', 20)->nullable()->change();
            $table->string('external_user_id', 64)->nullable()->change();
            foreach ($missing as $column) {
                match ($column) {
                    // bot — записался сам, manager — без списка, анкету заполнил сотрудник, warehouse — из списка склада.
                    'source' => $table->string('source', 16)->default('bot'),
                    'created_by_user_id' => $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete(),
                    'issued_by_user_id' => $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete(),
                    'pickup_code' => $table->string('pickup_code', 8)->nullable(),
                    'pickup_date' => $table->date('pickup_date')->nullable()->index(),
                    'invoice_number' => $table->string('invoice_number', 30)->nullable()->index(),
                    'quantity' => $table->unsignedSmallInteger('quantity')->default(1),
                    default => $table->timestamp($column)->nullable(),
                };
            }
            if (in_array('pickup_code', $missing, true)) {
                $table->unique(['campaign', 'pickup_code']);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                if (! Schema::hasColumn(self::TABLE, $column)) {
                    continue;
                }
                if ($column === 'pickup_code') {
                    $table->dropUnique(['campaign', 'pickup_code']);
                }
                if (in_array($column, ['pickup_date', 'invoice_number'], true)) {
                    $table->dropIndex([$column]);
                }
                if (in_array($column, ['created_by_user_id', 'issued_by_user_id'], true)) {
                    $table->dropForeign([$column]);
                }
                $table->dropColumn($column);
            }
        });
        // Обратно NOT NULL — только если записей без мессенджера нет: иначе откат упадёт на выданных менеджером.
        if (DB::table(self::TABLE)->whereNull('channel')->orWhereNull('external_user_id')->doesntExist()) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('channel', 20)->nullable(false)->change();
                $table->string('external_user_id', 64)->nullable(false)->change();
            });
        }
    }
};
