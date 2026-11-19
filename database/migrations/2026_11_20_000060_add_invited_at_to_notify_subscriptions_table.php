<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quando a pessoa recebeu o convite para a newsletter. Nulo: ainda nao
     * foi convidada. Fica gravado para ninguem ser convidado duas vezes,
     * mesmo depois de a inscricao pendente ser apagada. Aditiva.
     */
    public function up(): void
    {
        Schema::table('notify_subscriptions', function (Blueprint $table): void {
            $table->timestamp('invited_at')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('notify_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('invited_at');
        });
    }
};
