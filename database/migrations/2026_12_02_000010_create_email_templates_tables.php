<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Os textos dos emails que o dono mudou e os modelos de newsletter.
     *
     * - `layered`: um email do catalogo (`key`); o `content` so tem os campos
     *   gravados, incluindo o assunto. O que falta vem do codigo.
     * - `blocks`: um modelo de newsletter (`key` a null), com `{sections}`.
     *
     * A `version` e a concorrencia otimista: cada gravacao leva a que leu.
     */
    public function up(): void
    {
        Schema::create('email_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 80)->nullable()->unique();
            $table->string('type', 20);
            $table->string('name', 80)->nullable();
            $table->string('subject', 150)->nullable();
            $table->string('preheader', 150)->nullable();
            $table->json('content');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('email_template_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('email_template_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('subject', 150)->nullable();
            $table->string('preheader', 150)->nullable();
            $table->json('content');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_template_revisions');
        Schema::dropIfExists('email_templates');
    }
};
