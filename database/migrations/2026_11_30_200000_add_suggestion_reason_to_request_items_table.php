<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Почему позиция из ответа клиента предложена менеджеру, а не добавлена сразу («похоже на поз. 2 — артикул другой»).
 * Раньше пояснение не хранилось нигде, а supplier_note для него не годится — уходит поставщику в запросе цены.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_items', function (Blueprint $table) {
            if (! Schema::hasColumn('request_items', 'suggestion_reason')) {
                $table->string('suggestion_reason', 300)->nullable()->after('suggestion_confidence');
            }
        });
    }

    public function down(): void
    {
        Schema::table('request_items', function (Blueprint $table) {
            if (Schema::hasColumn('request_items', 'suggestion_reason')) {
                $table->dropColumn('suggestion_reason');
            }
        });
    }
};
