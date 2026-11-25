<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A referencia Multibanco de uma encomenda a espera de pagamento, como o
     * Stripe a deu: entidade, referencia, prazo e o link da pagina dela. So
     * existe enquanto falta pagar; nula em todas as encomendas de antes.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->json('multibanco_reference')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('multibanco_reference');
        });
    }
};
