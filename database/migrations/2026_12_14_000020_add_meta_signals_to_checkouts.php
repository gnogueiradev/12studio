<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva. `checkouts.meta_signals`: o que o browser tinha no "Pagar"
     * para a Conversions API da Meta (`_fbp`, `_fbc`, user agent), so com a
     * categoria `marketing` aceite. Null sem consentimento (App\Marketing\MetaPixel).
     */
    public function up(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->json('meta_signals')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->dropColumn('meta_signals');
        });
    }
};
