<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * O registo das escolhas do aviso de cookies (App\Models\CookieConsentLog).
 * So aditiva: uma tabela nova, nada mexe nas que ja existem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cookie_consents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('consent_id')->index();
            $table->unsignedSmallInteger('version');
            $table->json('categories');
            $table->json('offered');
            $table->string('action', 20);
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cookie_consents');
    }
};
