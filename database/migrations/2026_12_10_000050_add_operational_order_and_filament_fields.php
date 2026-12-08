<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->date('promised_ship_on')->nullable()->index();
            $table->unsignedInteger('shipping_cost_cents')->nullable();
            $table->unsignedInteger('payment_fee_cents')->nullable();
            $table->unsignedInteger('other_cost_cents')->nullable();
        });

        Schema::table('order_quotes', function (Blueprint $table): void {
            $table->date('promised_ship_on')->nullable();
        });

        Schema::create('filament_spools', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->foreignId('color_id')->constrained()->restrictOnDelete();
            $table->string('label', 80);
            $table->unsignedInteger('initial_grams');
            $table->unsignedInteger('remaining_grams');
            $table->timestamps();
            $table->index(['material_id', 'color_id']);
        });

        Schema::table('production_batches', function (Blueprint $table): void {
            $table->foreignId('filament_spool_id')->nullable()->constrained()->restrictOnDelete();
            $table->index('filament_spool_id');
        });
    }

    public function down(): void
    {
        Schema::table('production_batches', function (Blueprint $table): void {
            $table->dropIndex(['filament_spool_id']);
            $table->dropConstrainedForeignId('filament_spool_id');
        });
        Schema::dropIfExists('filament_spools');
        Schema::table('order_quotes', fn (Blueprint $table) => $table->dropColumn('promised_ship_on'));
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['promised_ship_on']);
            $table->dropColumn(['promised_ship_on', 'shipping_cost_cents', 'payment_fee_cents', 'other_cost_cents']);
        });
    }
};
