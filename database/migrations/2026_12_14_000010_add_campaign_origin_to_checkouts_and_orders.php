<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: colunas nulas, sem preenchimento (App\Marketing\CampaignOrigin).
     *
     * `checkouts.campaign_origin`: a origem da sessao no "Pagar", tal e qual.
     * `orders.utm_*` e `orders.referrer_host`: a mesma origem na encomenda, em
     * colunas para se poder filtrar e contar por fonte e por campanha.
     */
    public function up(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->json('campaign_origin')->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->string('utm_term', 100)->nullable();
            $table->string('utm_content', 100)->nullable();
            $table->string('referrer_host', 100)->nullable();

            $table->index(['utm_source', 'utm_campaign'], 'orders_utm_source_campaign_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_utm_source_campaign_idx');
            $table->dropColumn(['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'referrer_host']);
        });

        Schema::table('checkouts', function (Blueprint $table): void {
            $table->dropColumn('campaign_origin');
        });
    }
};
