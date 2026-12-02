<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: duas colunas nulas, sem preenchimento.
     *
     * - `automation_run_id`: a corrida de automacao que agendou a linha (uma
     *   linha por corrida, dai o indice unico). A chave estrangeira vem com a
     *   tabela das corridas.
     * - `template_version`: a versao do template gravado com que o email saiu
     *   (nula se saiu com o texto do catalogo, ou sem template).
     */
    public function up(): void
    {
        Schema::table('outbound_emails', function (Blueprint $table): void {
            $table->unsignedBigInteger('automation_run_id')->nullable()->unique();
            $table->unsignedInteger('template_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outbound_emails', function (Blueprint $table): void {
            $table->dropUnique(['automation_run_id']);
            $table->dropColumn(['automation_run_id', 'template_version']);
        });
    }
};
