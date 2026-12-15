<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O percurso de cada visita, so de quem aceitou "Estatisticas" nos
     * cookies. Sai aos 90 dias (model:prune). Aditiva: tabela nova, sem
     * preenchimento.
     */
    public function up(): void
    {
        Schema::create('site_visit_hits', function (Blueprint $table): void {
            $table->id();
            $table->string('visit_id', 36)->index();
            $table->string('path', 120);
            $table->string('kind', 20);
            $table->timestamp('seen_at')->index();
            $table->timestamp('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_visit_hits');
    }
};
