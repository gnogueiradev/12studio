<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: so colunas nulas, sem preenchimento e sem chave estrangeira
     * (no SQLite, uma FK numa tabela que ja existe obriga a reconstrui-la).
     *
     * O teste A/B do assunto de uma campanha:
     * - `newsletters.subject_b`: o segundo assunto; o teste existe quando
     *   nao esta vazio;
     * - `ab_share` (10 a 50, em %) e `ab_wait_hours` (1 a 24): quanta gente
     *   recebe o teste e quanto se espera pelos cliques;
     * - `ab_winner` (`A` ou `B`) e `ab_decided_at`: a decisao, gravada uma vez;
     * - `outbound_emails.variant`: o assunto que esta linha leva (`A` ou
     *   `B`); nulo nas que esperam pelo vencedor e em tudo o que nao e teste.
     */
    public function up(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->string('subject_b', 150)->nullable();
            $table->unsignedTinyInteger('ab_share')->nullable();
            $table->unsignedTinyInteger('ab_wait_hours')->nullable();
            $table->char('ab_winner', 1)->nullable();
            $table->timestamp('ab_decided_at')->nullable();
        });

        Schema::table('outbound_emails', function (Blueprint $table): void {
            $table->char('variant', 1)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outbound_emails', function (Blueprint $table): void {
            $table->dropColumn('variant');
        });

        Schema::table('newsletters', function (Blueprint $table): void {
            $table->dropColumn(['subject_b', 'ab_share', 'ab_wait_hours', 'ab_winner', 'ab_decided_at']);
        });
    }
};
