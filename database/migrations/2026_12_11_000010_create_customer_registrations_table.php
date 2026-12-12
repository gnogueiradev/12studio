<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contas criadas na montra, a espera de confirmacao do email. A
     * palavra-passe escolhida fica aqui (em hash) e so passa para a conta
     * quando o email se confirma: nunca vai antes para um cliente-sombra.
     * Do segredo do link so se guarda o sha256. Aditiva: nada muda em `users`.
     */
    public function up(): void
    {
        Schema::create('customer_registrations', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 255)->index();
            $table->string('name', 255);
            $table->string('password');
            $table->char('token_hash', 64)->unique();
            $table->boolean('newsletter')->default(false);
            $table->string('locale', 8)->nullable();
            $table->string('return_to', 255)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_registrations');
    }
};
