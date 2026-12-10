<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сайты-близнецы в ценах рынка IQOT (App\Services\Iqot\SellerTwins, 10.12.2026): одна компания под несколькими доменами
 * (thyssen.su, kone.su, sematic.su…) — в лучшую цену, медиану и наше место идёт одна её цена, самая низкая.
 * Группы и домены ведут руками; подсказки — пары сайтов с совпадающими ценами, объединяются только по подтверждению.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('market_seller_groups')) {
            Schema::create('market_seller_groups', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->text('note')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('market_seller_domains')) {
            Schema::create('market_seller_domains', function (Blueprint $table) {
                $table->id();
                $table->foreignId('market_seller_group_id')->constrained('market_seller_groups')->cascadeOnDelete();
                // Домен в ASCII (punycode для кириллицы), без www.
                $table->string('domain', 190)->unique();
                $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('market_seller_twin_hints')) {
            Schema::create('market_seller_twin_hints', function (Blueprint $table) {
                $table->id();
                $table->string('domain_a', 190);
                $table->string('domain_b', 190);
                // Позиций мониторинга с ценами обоих сайтов и сколько из них с одинаковой ценой.
                $table->unsignedInteger('shared');
                $table->unsignedInteger('equal');
                // pending — ждёт решения, rejected — «разные компании», merged — объединены.
                $table->string('status', 16)->default('pending')->index();
                $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();
                $table->unique(['domain_a', 'domain_b']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('market_seller_twin_hints');
        Schema::dropIfExists('market_seller_domains');
        Schema::dropIfExists('market_seller_groups');
    }
};
