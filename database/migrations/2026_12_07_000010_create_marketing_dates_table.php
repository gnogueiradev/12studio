<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * As datas do calendario de marketing que o dono acrescenta
     * (App\Marketing\SeasonalCalendar). Repetem-se todos os anos: guarda-se so
     * o mes e o dia.
     *
     * Aditiva: uma tabela nova, sem mexer em nenhuma que ja exista.
     */
    public function up(): void
    {
        Schema::create('marketing_dates', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->unsignedTinyInteger('month');
            $table->unsignedTinyInteger('day');
            $table->unsignedSmallInteger('lead_days');
            $table->string('subject', 150)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_dates');
    }
};
