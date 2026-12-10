<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Os tetos das encomendas por pagar (revisao de seguranca de 2026-12-10):
 *
 * - `checkouts.ip_wide_hash`: o HMAC da /48 de quem pagou em IPv6 (o
 *   `ip_hash` e a /64; uma /48 sao 65 536 /64). Nulo em IPv4.
 * - `checkouts.multibanco`: se a sessao do Stripe ofereceu o Multibanco. So
 *   essas podem vir a ser encomendas por pagar, e so essas contam nos tetos.
 * - `checkouts.payment_failed_at`: o Stripe avisou que o pagamento falhou
 *   antes de a encomenda nascer (avisos fora de ordem).
 * - `orders.mail_muted`: uma encomenda por pagar para uma caixa de correio
 *   que ja tem demasiadas: nao lhe sai email nenhum ate ser paga.
 *
 * Aditiva: nulas ou falsas nas linhas de antes. Sem constraints, so indices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->string('ip_wide_hash', 64)->nullable()->index();
            $table->boolean('multibanco')->nullable();
            $table->timestamp('payment_failed_at')->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('mail_muted')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('mail_muted');
        });

        Schema::table('checkouts', function (Blueprint $table): void {
            $table->dropIndex(['ip_wide_hash']);
            $table->dropColumn(['ip_wide_hash', 'multibanco', 'payment_failed_at']);
        });
    }
};
