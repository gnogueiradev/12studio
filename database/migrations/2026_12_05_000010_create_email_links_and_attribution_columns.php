<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma tabela nova e colunas nulas, sem preenchimento.
     *
     * `email_links`: um link para o proprio site num email da caixa de saida,
     * trocado por `/e/{token}` (App\Email\Tracking\TrackedLinks). Um por
     * (email, URL): conta os cliques, nao guarda cada um. O token e aleatorio
     * e nao leva o id da linha. Sai aos 24 meses, como os emails.
     *
     * A atribuicao de uma compra ao clique (`carts.attribution`,
     * `checkouts.attribution`, `orders.attribution_*`): colunas nulas, sem
     * chave estrangeira. No SQLite, juntar uma FK a uma tabela que ja existe
     * obriga a reconstrui-la; assim fica so ALTER TABLE ADD COLUMN e CREATE
     * INDEX. Um link apagado pelo prune deixa o id na encomenda, sem dono.
     */
    public function up(): void
    {
        Schema::create('email_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('outbound_email_id')->index();
            $table->string('token', 32)->unique();
            $table->text('url');
            $table->char('url_hash', 64);
            $table->unsignedInteger('clicks')->default(0);
            $table->timestamp('first_clicked_at')->nullable();
            // Indexado: o caminho do email da atribuicao procura por ela,
            // dentro da transacao do pagamento.
            $table->timestamp('last_clicked_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['outbound_email_id', 'url_hash']);
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->json('attribution')->nullable();
        });

        Schema::table('checkouts', function (Blueprint $table): void {
            $table->json('attribution')->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('attribution_link_id')->nullable()->index();
            $table->string('attribution_source_type', 40)->nullable();
            $table->unsignedBigInteger('attribution_source_id')->nullable();

            $table->index(['attribution_source_type', 'attribution_source_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['attribution_source_type', 'attribution_source_id']);
            $table->dropIndex(['attribution_link_id']);
            $table->dropColumn(['attribution_link_id', 'attribution_source_type', 'attribution_source_id']);
        });

        Schema::table('checkouts', function (Blueprint $table): void {
            $table->dropColumn('attribution');
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->dropColumn('attribution');
        });

        Schema::dropIfExists('email_links');
    }
};
