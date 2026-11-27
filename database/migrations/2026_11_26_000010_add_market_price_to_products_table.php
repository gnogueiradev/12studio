<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A referencia de mercado de um produto: o preco que se ve la fora, COM
     * IVA, e de onde veio (um URL ou uma nota curta, "LUME ALYQO 22,90"). As
     * duas nulas em todos os produtos de antes: sem referencia, a calculadora
     * da exatamente o que dava.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('market_price_cents')->nullable();
            $table->string('market_price_source', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['market_price_cents', 'market_price_source']);
        });
    }
};
