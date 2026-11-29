<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * История картины заявки: что изменилось между двумя сборками (позиция добавлена / убрана, количество, состояние
 * работы по позиции, закрытый или новый долг «кто кому что должен»). Ловит и то, что система сама не журналирует —
 * менеджер убрал дубли, поправил количество (App\Services\Request\Picture\RequestPictureDiff).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_picture_events')) {
            return;
        }
        Schema::create('request_picture_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
            $table->timestamp('happened_at');
            $table->string('kind', 32);
            $table->string('text', 500);
            $table->jsonb('payload')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['request_id', 'happened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_picture_events');
    }
};
