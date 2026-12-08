<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->index('order_draft_id');
        });

        Schema::create('order_quote_attachments', function (Blueprint $table): void {
            $table->foreignId('order_quote_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_attachment_id')->constrained()->cascadeOnDelete();
            $table->primary(['order_quote_id', 'conversation_attachment_id']);
            $table->index('conversation_attachment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_quote_attachments');
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex(['order_draft_id']);
            $table->dropConstrainedForeignId('order_id');
        });
    }
};
