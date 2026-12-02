<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aditiva: duas tabelas novas, sem preenchimento.
     *
     * - `automations`: o estado de cada automacao (a lista vive no codigo,
     *   `App\Automations\Automations`). Sem linha, esta desligada; ligada e
     *   `enabled_at` nao nulo.
     * - `automation_runs`: uma corrida por (automacao, sujeito, passo). O
     *   indice unico e o que impede dois emails quando duas varreduras se
     *   cruzam.
     *
     * `outbound_emails.automation_run_id` fica sem chave estrangeira: no
     * SQLite, juntar uma FK a uma tabela que ja existe obriga o Laravel a
     * reconstrui-la (copiar a caixa de saida inteira), e isso nao se faz numa
     * migracao aditiva. A app mantem-na coerente: o `AutomationRun` larga as
     * linhas da caixa de saida (poe o id a null) antes de sair no prune, e o
     * apagar do RGPD apaga as linhas do mesmo email antes das corridas.
     */
    public function up(): void
    {
        Schema::create('automations', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 60)->unique();
            $table->timestamp('enabled_at')->nullable();
            $table->foreignId('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('automation_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('automation', 60);
            $table->string('subject_type', 30);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedSmallInteger('step')->default(1);
            $table->string('email', 255)->index();
            $table->string('family', 20)->nullable();
            $table->string('skip_reason', 40)->nullable();
            $table->timestamps();

            $table->unique(['automation', 'subject_type', 'subject_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automations');
    }
};
