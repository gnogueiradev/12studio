<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: tabela nova (entrega em mao em Gaia). A proposta de envio por
     * CTT que o dono faz quando nao consegue combinar a entrega em mao: o
     * cliente paga os portes pelo link /portes/{token}.
     *
     * `status`: offered | paid | withdrawn. Sem `constrained()`, como as
     * outras tabelas novas.
     */
    public function up(): void
    {
        Schema::create('shipping_switch_offers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('token', 64)->unique();
            $table->unsignedInteger('amount_cents');
            $table->string('status', 10);
            $table->string('stripe_session_id')->nullable();
            $table->string('stripe_payment_intent_id')->nullable()->index();
            $table->timestamp('offered_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_switch_offers');
    }
};
