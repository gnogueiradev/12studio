<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('printer_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('printer_name');
            $table->string('material_name')->nullable();
            $table->string('color_name')->nullable();
            $table->unsignedBigInteger('machine_micros_per_hour');
            $table->unsignedInteger('material_cents_per_kg')->nullable();
            $table->timestamp('scheduled_at');
            $table->unsignedInteger('estimated_minutes')->nullable();
            $table->unsignedInteger('estimated_grams')->nullable();
            $table->unsignedInteger('actual_minutes')->nullable();
            $table->unsignedInteger('actual_grams')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->index(['printer_profile_id', 'completed_at', 'scheduled_at']);
            $table->timestamps();
        });

        Schema::create('production_batch_items', function (Blueprint $table): void {
            $table->foreignId('production_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->primary(['production_batch_id', 'order_item_id']);
            $table->index('order_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_batch_items');
        Schema::dropIfExists('production_batches');
    }
};
