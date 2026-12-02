<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A lingua de cada pessoa e dos emails (App\Email\Locale\MailLocale).
     *
     * Aditiva: colunas `locale` nulas (sem chave estrangeira e sem
     * preenchimento: quem ja existe fica sem lingua e recebe em portugues ate
     * voltar a comprar, entrar ou se inscrever) e `email_templates.locale`
     * com o valor constante `pt` (os textos gravados ate hoje sao os
     * portugueses).
     *
     * A unica excecao ao "so aditiva": o indice unico de `email_templates.key`
     * passa a `(key, locale)`, com DROP INDEX e CREATE UNIQUE INDEX. No SQLite
     * isto nao reconstroi a tabela. O `EmailTemplates::write` continua a
     * detetar a corrida pelo indice: dois inserts de `(key, 'pt')` falham.
     */
    public function up(): void
    {
        foreach (['users', 'orders', 'newsletter_subscriptions', 'stock_alerts', 'notify_subscriptions', 'outbound_emails', 'newsletters'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->string('locale', 5)->nullable();
            });
        }

        Schema::table('email_templates', function (Blueprint $table): void {
            $table->string('locale', 5)->default('pt');
        });

        Schema::table('email_templates', function (Blueprint $table): void {
            $table->dropUnique('email_templates_key_unique');
        });

        Schema::table('email_templates', function (Blueprint $table): void {
            $table->unique(['key', 'locale']);
        });
    }

    public function down(): void
    {
        // Voltar ao indice unico so por `key` falharia com dois textos da
        // mesma chave: quem os grava noutras linguas apaga-os primeiro.
        if (DB::table('email_templates')->where('locale', '<>', 'pt')->exists()) {
            throw new RuntimeException('Há templates gravados noutras línguas; apaga-os antes de reverter esta migração.');
        }

        Schema::table('email_templates', function (Blueprint $table): void {
            $table->dropUnique(['key', 'locale']);
        });

        Schema::table('email_templates', function (Blueprint $table): void {
            $table->unique('key');
        });

        Schema::table('email_templates', function (Blueprint $table): void {
            $table->dropColumn('locale');
        });

        foreach (['newsletters', 'outbound_emails', 'notify_subscriptions', 'stock_alerts', 'newsletter_subscriptions', 'orders', 'users'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('locale');
            });
        }
    }
};
