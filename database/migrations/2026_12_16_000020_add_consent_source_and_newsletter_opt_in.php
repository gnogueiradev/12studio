<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A caixa de novidades, ofertas e lembretes do passo 1 do checkout. So
 * aditiva, com colunas nulas (a 2026_12_16_000010 ja correu em producao):
 *
 * - `cart_reminder_consents.source`: de onde veio a prova (`checkout`); nula
 *   nas linhas antigas;
 * - `checkouts.newsletter_opt_in`: a caixa marcada no ultimo passo 1 antes
 *   do "Pagar" (inscreve na newsletter depois de pagar); nula nos antigos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_reminder_consents', function (Blueprint $table): void {
            $table->string('source', 20)->nullable();
        });

        Schema::table('checkouts', function (Blueprint $table): void {
            $table->boolean('newsletter_opt_in')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('checkouts', function (Blueprint $table): void {
            $table->dropColumn('newsletter_opt_in');
        });

        Schema::table('cart_reminder_consents', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
