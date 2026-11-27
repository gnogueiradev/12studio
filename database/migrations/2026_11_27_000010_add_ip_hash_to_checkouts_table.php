<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * De onde veio cada compra da loja, para limitar as encomendas por pagar por
 * comprador (segunda ronda da revisao de seguranca de 2026-11-27): cada
 * referencia Multibanco prende o stock ate expirar, e um so IP esgotava a
 * loja sem pagar nada.
 *
 * O IP nao se guarda: so um HMAC dele com a APP_KEY, que serve para comparar
 * e nao se reverte. Aditiva: nula nas compras de antes. Sem constraint, so o
 * indice (no SQLite um constrained() reconstruia a tabela).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->string('ip_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->dropIndex(['ip_hash']);
            $table->dropColumn('ip_hash');
        });
    }
};
