<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A caixa de saida: uma linha por email que a loja manda, de qualquer
     * familia. Comeca com as entregas da newsletter, que eram uma tabela so
     * delas (a `newsletter_deliveries` fica, sem uso).
     */
    public function up(): void
    {
        Schema::create('outbound_emails', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 255);
            $table->string('family', 20);
            $table->string('kind', 60);
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('newsletter_subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('queued');
            $table->string('skip_reason', 40)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('provider_message_id', 255)->nullable()->index();
            $table->string('problem', 20)->nullable();
            $table->timestamps();

            // Com `source_id` nulo (emails diretos) o SQLite deixa repetir.
            $table->unique(['source_type', 'source_id', 'email']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['email', 'sent_at']);
        });

        $this->copyDeliveries();
    }

    /**
     * Copia as entregas da newsletter. Uma reservada (`sending`) passa a
     * `unknown`: pode ter saido, nunca se reenvia, e nao deixa a newsletter
     * presa a sair. Correr outra vez nao duplica nada.
     */
    public function copyDeliveries(): void
    {
        DB::table('newsletter_deliveries')
            ->join('newsletter_subscriptions', 'newsletter_subscriptions.id', '=', 'newsletter_deliveries.newsletter_subscription_id')
            ->select([
                'newsletter_deliveries.id',
                'newsletter_deliveries.newsletter_id',
                'newsletter_deliveries.newsletter_subscription_id',
                'newsletter_deliveries.status',
                'newsletter_deliveries.attempts',
                'newsletter_deliveries.reserved_at',
                'newsletter_deliveries.sent_at',
                'newsletter_deliveries.created_at',
                'newsletter_deliveries.updated_at',
                'newsletter_subscriptions.email',
            ])
            ->chunkById(500, function ($deliveries): void {
                DB::table('outbound_emails')->insertOrIgnore($deliveries->map(fn (object $delivery): array => [
                    'email' => $delivery->email,
                    'family' => 'marketing',
                    'kind' => 'newsletter',
                    'source_type' => 'newsletter',
                    'source_id' => $delivery->newsletter_id,
                    'newsletter_subscription_id' => $delivery->newsletter_subscription_id,
                    'status' => $delivery->status === 'sending' ? 'unknown' : $delivery->status,
                    'attempts' => $delivery->attempts,
                    'reserved_at' => $delivery->reserved_at,
                    'sent_at' => $delivery->sent_at,
                    'created_at' => $delivery->created_at,
                    'updated_at' => $delivery->updated_at,
                ])->all());
            }, 'newsletter_deliveries.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_emails');
    }
};
