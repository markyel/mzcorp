<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Выгрузка цен в 1С (24.12.2026):
 *  - цена агента (UniSystem → Sicor Italy) уходит под кодом конкретного поставщика, подтверждённого человеком:
 *    quoteparts_offers.export_supplier_* — ключ поставщика, его название, кто и когда указал (ключ самого агента —
 *    «выгружать на агента»; null — ещё не спрашивали);
 *  - российский поставщик работает с НДС, а цену называет без него: supplier_organizations.vat_on_export — «прибавлять
 *    НДС к его ценам при выгрузке», quoteparts_offers.vat_percent — ставка, прибавленная к этой цене (null — не прибавлять).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quoteparts_offers', function (Blueprint $table) {
            if (! Schema::hasColumn('quoteparts_offers', 'export_supplier_key')) {
                $table->string('export_supplier_key', 64)->nullable()->index();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'export_supplier_name')) {
                $table->string('export_supplier_name')->nullable();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'export_supplier_by_user_id')) {
                $table->foreignId('export_supplier_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'export_supplier_at')) {
                $table->timestamp('export_supplier_at')->nullable();
            }
            if (! Schema::hasColumn('quoteparts_offers', 'vat_percent')) {
                $table->decimal('vat_percent', 5, 2)->nullable();
            }
        });

        Schema::table('supplier_organizations', function (Blueprint $table) {
            if (! Schema::hasColumn('supplier_organizations', 'vat_on_export')) {
                $table->boolean('vat_on_export')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('quoteparts_offers', function (Blueprint $table) {
            if (Schema::hasColumn('quoteparts_offers', 'export_supplier_by_user_id')) {
                $table->dropConstrainedForeignId('export_supplier_by_user_id');
            }
            foreach (['export_supplier_key', 'export_supplier_name', 'export_supplier_at', 'vat_percent'] as $column) {
                if (Schema::hasColumn('quoteparts_offers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('supplier_organizations', function (Blueprint $table) {
            if (Schema::hasColumn('supplier_organizations', 'vat_on_export')) {
                $table->dropColumn('vat_on_export');
            }
        });
    }
};
