<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * O email do carrinho (passo 1 do checkout), a prova do consentimento para UM
 * lembrete (App\Models\CartReminderConsent) e a lista de quem disse "nao quero
 * mais lembretes" (App\Models\ReminderOptOut, so o hash). So aditiva: colunas
 * nulas e duas tabelas novas. Sem chave estrangeira (como o `user_id` do
 * carrinho): no SQLite reconstruiria a tabela.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->string('email', 255)->nullable()->index();
            $table->timestamp('email_at')->nullable();
            $table->unsignedBigInteger('reminder_consent_id')->nullable();
            // A caixa que a pessoa viu no passo 1 (`opt_in` ou `opt_out`), ou
            // nula sem caixa: a rota (b) so vale para quem viu a de recusa.
            $table->string('reminder_mode', 10)->nullable();
        });

        Schema::create('cart_reminder_consents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('cart_id')->index();
            $table->string('email', 255)->index();
            $table->unsignedSmallInteger('text_version');
            $table->string('locale', 5);
            $table->string('action', 10);
            $table->boolean('verified')->default(false);
            $table->timestamp('created_at')->index();
        });

        Schema::create('reminder_opt_outs', function (Blueprint $table): void {
            $table->id();
            $table->string('email_hash', 64)->unique();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_opt_outs');
        Schema::dropIfExists('cart_reminder_consents');

        Schema::table('carts', function (Blueprint $table): void {
            $table->dropIndex(['email']);
            $table->dropColumn(['email', 'email_at', 'reminder_consent_id', 'reminder_mode']);
        });
    }
};
