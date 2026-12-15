<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: colunas nulas, sem preenchimento (entrega em mao em Gaia).
     *
     * `delivery_method`: 'post' (CTT) ou 'hand' (em mao); nulo nas anteriores,
     * que valem como correio. `orders.contact_preference`: como o cliente quer
     * ser contactado para combinar a entrega em mao.
     */
    public function up(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->string('delivery_method', 10)->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('delivery_method', 10)->nullable();
            $table->string('contact_preference', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['delivery_method', 'contact_preference']);
        });

        Schema::table('checkouts', function (Blueprint $table): void {
            $table->dropColumn('delivery_method');
        });
    }
};
