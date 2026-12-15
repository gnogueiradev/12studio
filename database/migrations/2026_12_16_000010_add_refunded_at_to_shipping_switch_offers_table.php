<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma coluna nula. Quando os portes de uma proposta de CTT foram
     * reembolsados por inteiro no Stripe, para a pagina /portes deixar de
     * dizer "vamos devolver" (ou "estao pagos") e dizer que ja devolvemos.
     */
    public function up(): void
    {
        Schema::table('shipping_switch_offers', function (Blueprint $table): void {
            $table->timestamp('refunded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shipping_switch_offers', function (Blueprint $table): void {
            $table->dropColumn('refunded_at');
        });
    }
};
