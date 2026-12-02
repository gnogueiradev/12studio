<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma tabela nova, sem preenchimento.
     *
     * `stock_alerts`: o "Avisa-me quando voltar" da montra. Um aviso por
     * (variante, email), com o email normalizado; `notified_at` marca o aviso
     * ja servido (o `BackInStockAutomation::scheduled`). A variante apagada
     * leva os avisos com ela.
     */
    public function up(): void
    {
        Schema::create('stock_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('variant_id')->constrained()->cascadeOnDelete();
            $table->string('email', 255)->index();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['variant_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_alerts');
    }
};
