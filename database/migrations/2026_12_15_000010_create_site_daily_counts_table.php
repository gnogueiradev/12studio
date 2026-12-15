<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contadores diarios do site (visitas, vistas de pagina, carrinhos...).
     * So numeros agregados por dia: nenhum identificador de visitante. Ficam
     * para sempre. Aditiva: tabela nova, sem preenchimento.
     */
    public function up(): void
    {
        Schema::create('site_daily_counts', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('metric', 20);
            $table->string('dimension', 20)->default('');
            $table->string('value', 120)->default('');
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();

            $table->unique(['day', 'metric', 'dimension', 'value']);
            $table->index(['metric', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_daily_counts');
    }
};
