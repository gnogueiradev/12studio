<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: uma coluna nova, vazia, sem tocar nos dados que ja la estao.
     *
     * `pieces_per_plate`: quantas pecas desta variante cabem num prato da
     * impressora. Com os minutos por peca, faz o prazo de quem compra por
     * encomenda crescer com a quantidade (App\Shop\LeadTime). Vazia = o
     * prazo de sempre.
     */
    public function up(): void
    {
        Schema::table('variants', function (Blueprint $table) {
            $table->unsignedSmallInteger('pieces_per_plate')->nullable()->after('printing_time_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('variants', function (Blueprint $table) {
            $table->dropColumn('pieces_per_plate');
        });
    }
};
