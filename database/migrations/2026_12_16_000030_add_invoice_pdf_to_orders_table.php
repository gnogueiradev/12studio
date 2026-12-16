<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: duas colunas nulas. O PDF da fatura emitida no Portal das
     * Financas (no disco privado `local`, nunca no publico) e quando o link
     * para o descarregar seguiu por email ao cliente.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('invoice_path', 255)->nullable();
            $table->timestamp('invoice_emailed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['invoice_path', 'invoice_emailed_at']);
        });
    }
};
