<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * As notas da equipa sobre um contacto. O contacto nao tem tabela: a nota
     * prende-se ao email normalizado. O autor fica a null se a conta sair.
     */
    public function up(): void
    {
        Schema::create('contact_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 255)->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
    }
};
