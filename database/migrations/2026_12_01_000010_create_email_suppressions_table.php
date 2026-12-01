<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quem nao recebe emails, uma linha por motivo. O email fica a null num
     * apagamento; o hash (HMAC com a APP_KEY) e o que se compara sempre.
     */
    public function up(): void
    {
        Schema::create('email_suppressions', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 255)->nullable();
            $table->char('email_hash', 64);
            $table->string('reason', 20);
            $table->string('source', 40)->nullable();
            $table->timestamps();

            $table->unique(['email_hash', 'reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_suppressions');
    }
};
