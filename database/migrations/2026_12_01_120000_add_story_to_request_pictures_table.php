<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Рассказ о заявке для руководителя (RequestStoryService): текст и отпечаток входа, по которому он написан — изменилась
 * заявка, при следующем открытии карточки рассказ пишется заново.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_pictures', function (Blueprint $table) {
            if (! Schema::hasColumn('request_pictures', 'story')) {
                $table->text('story')->nullable();
            }
            if (! Schema::hasColumn('request_pictures', 'story_fingerprint')) {
                $table->string('story_fingerprint', 64)->nullable();
            }
            if (! Schema::hasColumn('request_pictures', 'story_at')) {
                $table->timestamp('story_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('request_pictures', function (Blueprint $table) {
            foreach (['story', 'story_fingerprint', 'story_at'] as $col) {
                if (Schema::hasColumn('request_pictures', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
