<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma tabela nova, sem preenchimento (as chaves estrangeiras so
     * valem para tabelas novas).
     *
     * `product_views`: as paginas de produto que um cliente com sessao abriu
     * (App\Marketing\ProductViews), para o "Viu e nao comprou". Uma linha por
     * (cliente, produto): `views` conta as visitas e as duas datas dizem
     * quando foi a primeira e a ultima. Nada mais: sem IP, sem browser, sem
     * sessao. So se escreve com o interruptor `marketing.view_tracking`
     * ligado; sai aos 90 dias da ultima visita. A conta ou o produto
     * apagados levam as visitas com eles.
     */
    public function up(): void
    {
        Schema::create('product_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('views')->default(1);
            $table->timestamp('first_viewed_at');
            $table->timestamp('last_viewed_at')->index();
            $table->timestamps();

            $table->unique(['user_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_views');
    }
};
