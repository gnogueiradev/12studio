<?php

namespace App\Services;

use App\Http\Requests\Order\StoreManualOrderRequest;
use App\Mcp\FormRequestRunner;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\Order;
use App\Models\OrderDraft;
use App\Models\OrderQuote;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderQuoteService
{
    public function __construct(private OrderService $orders, private FormRequestRunner $validation) {}

    public function latest(int $draftId): ?OrderQuote
    {
        return OrderQuote::query()->where('draft_id', $draftId)->latest('id')->first();
    }

    /** @return array<string, mixed>|null */
    public function draftProps(int $draftId): ?array
    {
        $quote = $this->latest($draftId);
        if ($quote === null) {
            return null;
        }

        return [
            'status' => $quote->status(),
            'expiresAt' => $quote->expires_at->toIso8601String(),
            'totalCents' => $quote->snapshot['totalCents'],
            'attachmentNames' => $quote->attachments->pluck('original_name')->all(),
            'promisedOn' => $quote->promised_ship_on?->format('Y-m-d'),
            'url' => $quote->status() === 'pending' ? $this->url($quote) : null,
        ];
    }

    /** @param array<int, int|string> $attachmentIds */
    public function issue(OrderDraft $draft, User $user, int $days, ?string $scope, ?string $promisedOn = null, array $attachmentIds = []): OrderQuote
    {
        $quote = DB::transaction(function () use ($draft, $user, $days, $scope, $promisedOn, $attachmentIds): OrderQuote {
            $draft = OrderDraft::query()->lockForUpdate()->findOrFail($draft->id);
            $previous = $this->latest($draft->id);
            if ($previous !== null && in_array($previous->status(), ['pending', 'accepted', 'converted'], true)) {
                throw ValidationException::withMessages(['quote' => 'Cancela o orçamento atual antes de emitir outro.']);
            }

            // O rascunho pode estar incompleto. O orçamento exige os mesmos dados da encomenda.
            $data = $this->validation->validate(StoreManualOrderRequest::class, $draft->payload, $user);

            if ($attachmentIds !== []) {
                $source = Conversation::query()->where('order_draft_id', $draft->id)->first();
                if ($source?->quoteAttachments()->whereKey($attachmentIds)->count() !== count($attachmentIds)) {
                    throw ValidationException::withMessages(['attachments' => 'Seleciona apenas ficheiros partilhados na conversa de origem.']);
                }
            }

            $quote = OrderQuote::query()->create([
                'draft_id' => $draft->id,
                'created_by_user_id' => $user->id,
                'public_id' => Str::random(40),
                'snapshot' => $this->orders->manualQuote($data),
                'scope' => $scope,
                'promised_ship_on' => $promisedOn,
                'expires_at' => now()->addDays($days),
            ]);
            $quote->attachments()->attach($attachmentIds);

            return $quote;
        });

        Log::info('Orçamento emitido.', ['quote_id' => $quote->id, 'draft_id' => $draft->id, 'user_id' => $user->id]);

        return $quote;
    }

    public function accept(OrderQuote $quote): void
    {
        $changed = OrderQuote::query()->whereKey($quote->id)
            ->whereNull('accepted_at')->whereNull('revoked_at')->whereNull('converted_at')
            ->where('expires_at', '>', now())
            ->update(['accepted_at' => now()]);

        if ($changed === 1) {
            Log::info('Orçamento aprovado.', ['quote_id' => $quote->id, 'draft_id' => $quote->draft_id]);
        }
    }

    public function revoke(OrderDraft $draft, User $user): void
    {
        DB::transaction(function () use ($draft, $user): void {
            OrderDraft::query()->lockForUpdate()->findOrFail($draft->id);
            $quote = $this->latest($draft->id);
            if ($quote === null || ! in_array($quote->status(), ['pending', 'accepted'], true)) {
                throw ValidationException::withMessages(['quote' => 'Este orçamento já não está ativo.']);
            }

            $quote->update(['revoked_at' => now()]);

            Log::info('Orçamento cancelado.', ['quote_id' => $quote->id, 'draft_id' => $draft->id, 'user_id' => $user->id]);
        });
    }

    public function deleteDraft(OrderDraft $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $draft = OrderDraft::query()->lockForUpdate()->findOrFail($draft->id);
            $quote = $this->latest($draft->id);
            if ($quote !== null && in_array($quote->status(), ['pending', 'accepted'], true)) {
                throw ValidationException::withMessages(['quote' => 'Cancela o orçamento antes de apagar o rascunho.']);
            }

            $draft->delete();
        });
    }

    /** @param  array<string, mixed>  $data */
    public function createOrder(array $data, User $user): Order
    {
        if (empty($data['draft_id'])) {
            return $this->orders->createManual($data, $user);
        }

        return DB::transaction(function () use ($data, $user): Order {
            $draftId = (int) $data['draft_id'];
            $draft = OrderDraft::query()->where('created_by_user_id', $user->id)->lockForUpdate()->find($draftId);
            $quote = $draft !== null
                ? $this->latest($draftId)
                : OrderQuote::query()->where('draft_id', $draftId)->where('created_by_user_id', $user->id)
                    ->whereNotNull('converted_at')->latest('id')->first();

            if ($quote !== null && ! in_array($quote->status(), ['accepted', 'revoked'], true)) {
                $message = $quote->status() === 'converted'
                    ? 'Este orçamento já foi convertido numa encomenda.'
                    : 'O cliente tem de aprovar um orçamento válido antes da conversão.';

                throw ValidationException::withMessages(['quote' => $message]);
            }

            $approved = $quote?->status() === 'accepted' ? $quote : null;
            $order = $this->orders->createManual(
                [...$data, 'promised_ship_on' => $approved?->promised_ship_on?->format('Y-m-d')],
                $user,
                $approved?->snapshot,
            );
            if ($approved !== null) {
                $approved->update(['order_id' => $order->id, 'converted_at' => now()]);
                Log::info('Orçamento convertido.', ['quote_id' => $approved->id, 'order_id' => $order->id, 'user_id' => $user->id]);
            }

            if ($draft !== null) {
                Conversation::query()->where('order_draft_id', $draft->id)->update(['order_id' => $order->id]);
                $draft->delete();
            }

            return $order;
        });
    }

    /** @return list<array{id: int, name: string, url: string}> */
    public function productionFiles(Order $order): array
    {
        return array_values($order->approvedQuote?->attachments->map(fn (ConversationAttachment $file): array => [
            'id' => $file->id,
            'name' => $file->original_name,
            'url' => route('admin.producao.ficheiro', ['order' => $order, 'attachment' => $file], false),
        ])->all() ?? []);
    }

    private function url(OrderQuote $quote): string
    {
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute(
            'order-quotes.show',
            $quote->linkExpiresAt(),
            ['quote' => $quote->public_id],
            absolute: false,
        );
    }
}
