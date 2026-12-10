<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * As campanhas de brinde por valor de compra. So tabelas e colunas novas: as
 * colunas de `carts` e `order_items` vao sem chave estrangeira, como o
 * `carts.user_id` — no SQLite uma chave numa tabela que ja existe obriga a
 * reconstrui-la, e estas tem dados em producao.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gift_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
            $table->index(['is_active', 'starts_at', 'ends_at']);
        });

        Schema::create('gift_campaign_tiers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gift_campaign_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('min_cents');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['gift_campaign_id', 'min_cents']);
        });

        Schema::create('gift_campaign_tier_variants', function (Blueprint $table): void {
            $table->foreignId('gift_campaign_tier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained()->restrictOnDelete();
            $table->primary(['gift_campaign_tier_id', 'variant_id']);
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->unsignedBigInteger('gift_variant_id')->nullable();
            $table->json('gift_personalization')->nullable();
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('gift_campaign_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropIndex(['gift_campaign_id']);
            $table->dropColumn('gift_campaign_id');
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->dropColumn(['gift_variant_id', 'gift_personalization']);
        });

        Schema::dropIfExists('gift_campaign_tier_variants');
        Schema::dropIfExists('gift_campaign_tiers');
        Schema::dropIfExists('gift_campaigns');
    }
};
