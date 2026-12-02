<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma coluna nula, sem preenchimento. `user_id` e o cliente com
     * sessao que escreveu no carrinho pela ultima vez (nunca a equipa); e o
     * que o carrinho abandonado (App\Automations\AbandonedCartAutomation)
     * procura. Apagar o utilizador larga o carrinho, sem o apagar.
     *
     * Com chave estrangeira: no SQLite isso reconstroi a tabela `carts`. Os
     * carrinhos sao poucos (o prune leva os que ninguem mexe ha mais dias do
     * que o cookie vive), e o Laravel desliga as chaves estrangeiras durante a
     * copia (as migracoes no SQLite nao correm numa transacao), por isso as
     * linhas de `cart_items` (cascadeOnDelete) ficam onde estao.
     */
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        // Em duas chamadas: no SQLite cada uma reconstroi a tabela, e largar a
        // chave estrangeira e a coluna no mesmo Blueprint deixa o grammar a
        // procurar uma coluna que ja nao existe.
        Schema::table('carts', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id']);
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->dropColumn('user_id');
        });
    }
};
