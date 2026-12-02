<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: quatro colunas nulas e um indice, sem preenchimento.
     *
     * - `type`: o tipo de campanha (`App\Campaigns\CampaignType`). Nulo nas
     *   newsletters de antes dos tipos: contam como `newsletter`.
     * - `segment`: o segmento limpo (`App\Campaigns\CampaignSegment`). Nulo e
     *   o primeiro segmento do tipo (para a newsletter, `all`).
     * - `scheduled_at`: a hora a que uma campanha agendada arranca. Com
     *   indice, porque o `emails:send` procura as vencidas a cada minuto.
     * - `cancelled_at`: quando uma campanha agendada foi cancelada.
     */
    public function up(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->string('type', 20)->nullable();
            $table->json('segment')->nullable();
            $table->timestamp('scheduled_at')->nullable()->index();
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->dropIndex(['scheduled_at']);
            $table->dropColumn(['type', 'segment', 'scheduled_at', 'cancelled_at']);
        });
    }
};
