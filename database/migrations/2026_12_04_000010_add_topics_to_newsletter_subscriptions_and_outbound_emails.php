<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: duas colunas nulas, sem preenchimento.
     *
     * - `newsletter_subscriptions.topics`: os temas que a pessoa aceitou
     *   (`App\Newsletter\NewsletterTopics`). Nulo nas inscricoes v1: so o
     *   resumo mensal, que era o que o texto v1 prometia.
     * - `outbound_emails.topic`: o tema de uma linha de marketing. Nulo conta
     *   como o resumo mensal.
     */
    public function up(): void
    {
        Schema::table('newsletter_subscriptions', function (Blueprint $table): void {
            $table->json('topics')->nullable();
        });

        Schema::table('outbound_emails', function (Blueprint $table): void {
            $table->string('topic', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outbound_emails', function (Blueprint $table): void {
            $table->dropColumn('topic');
        });

        Schema::table('newsletter_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('topics');
        });
    }
};
