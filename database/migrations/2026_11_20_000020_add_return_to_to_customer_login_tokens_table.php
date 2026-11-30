<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A pagina de onde o cliente pediu o link, para voltar la depois de
     * entrar. Guarda-se so o que passou no SafeReturnPath. Aditiva.
     */
    public function up(): void
    {
        Schema::table('customer_login_tokens', function (Blueprint $table): void {
            $table->string('return_to', 255)->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('customer_login_tokens', function (Blueprint $table): void {
            $table->dropColumn('return_to');
        });
    }
};
