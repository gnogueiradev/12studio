<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma coluna nula, indexada, sem preenchimento. `user_id` e o
     * cliente com sessao que escreveu no carrinho pela ultima vez (nunca a
     * equipa); e o que o carrinho abandonado
     * (App\Automations\AbandonedCartAutomation) procura.
     *
     * Sem chave estrangeira: no SQLite, juntar uma FK a uma tabela que ja
     * existe obriga o Laravel a reconstrui-la (criar outra, copiar as linhas,
     * apagar e renomear), e isso nao se faz numa migracao aditiva com a loja a
     * funcionar. Assim fica so um ALTER TABLE ADD COLUMN e um CREATE INDEX.
     * Apagar o utilizador deixa o id no carrinho, sem dono: a automacao so
     * conta carrinhos cujo utilizador existe, e o prune leva-os a seu tempo.
     */
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
    }
};
