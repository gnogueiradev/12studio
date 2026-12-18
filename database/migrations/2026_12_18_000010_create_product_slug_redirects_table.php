<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma tabela nova. Os enderecos antigos dos produtos, para o
     * /produtos/<antigo> responder 301 para o atual em vez de 404 (ver
     * Store\ProductController e ProductService::update).
     *
     * Leva uma linha: a "Personagem Suriel com chavena de cafe" passou a
     * "Figura Encapuzada com Chavena" antes de esta tabela existir, e o Search
     * Console de 2026-12-14 tinha o endereco velho como 404 nos quatro
     * idiomas. So entra se o produto la estiver e ninguem usar o slug velho.
     */
    public function up(): void
    {
        Schema::create('product_slug_redirects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 140)->unique();
            $table->timestamps();
        });

        $product = DB::table('products')->where('slug', 'figura-encapuzada-com-chavena')->value('id');
        $old = 'personagem-suriel-com-chavena-de-cafe';

        if ($product !== null && DB::table('products')->where('slug', $old)->doesntExist()) {
            DB::table('product_slug_redirects')->insert([
                'product_id' => $product,
                'slug' => $old,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_slug_redirects');
    }
};
