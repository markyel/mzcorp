<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Остатки календарей (заказчик, 25.12.2026): тираж на складе, партии в офис, списания — журналом; откуда взят выданный
 * календарь (issued_from) и откуда уедет заказ с ним (ship_from: office — из офиса, пусто — со склада) — в записи получателя.
 */
return new class extends Migration
{
    private const MOVES = 'calendar_gift_stock_moves';

    private const RECIPIENTS = 'calendar_gift_recipients';

    public function up(): void
    {
        if (! Schema::hasTable(self::MOVES)) {
            Schema::create(self::MOVES, function (Blueprint $table) {
                $table->id();
                $table->string('campaign', 20)->index();
                $table->string('kind', 20);
                $table->unsignedInteger('quantity');
                $table->date('moved_on');
                $table->string('note')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
        if (Schema::hasTable(self::RECIPIENTS) && ! Schema::hasColumn(self::RECIPIENTS, 'ship_from')) {
            Schema::table(self::RECIPIENTS, fn (Blueprint $table) => $table->string('ship_from', 16)->nullable());
        }
        if (Schema::hasTable(self::RECIPIENTS) && ! Schema::hasColumn(self::RECIPIENTS, 'issued_from')) {
            Schema::table(self::RECIPIENTS, fn (Blueprint $table) => $table->string('issued_from', 16)->nullable());
            DB::table(self::RECIPIENTS)->where('status', 'sent')->where('delivery', 'with_order')->update(['issued_from' => 'warehouse']);
            DB::table(self::RECIPIENTS)->where('status', 'sent')->whereNull('issued_from')->update(['issued_from' => 'office']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::MOVES);
        foreach (['issued_from', 'ship_from'] as $column) {
            if (Schema::hasTable(self::RECIPIENTS) && Schema::hasColumn(self::RECIPIENTS, $column)) {
                Schema::table(self::RECIPIENTS, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
