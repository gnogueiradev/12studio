<?php

namespace App\Services;

use App\Alerts\ConversationAlerts;
use App\Images\ImageVariants;
use App\Mail\ConversationOpenedMail;
use App\Mail\ConversationRepliedMail;
use App\Mail\WithdrawalReceivedMail;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\ConversationToken;
use App\Models\OrderDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Rules\ConversationFile;
use App\Shop\CartService;
use App\Shop\Countries;
use App\Shop\Personalization\PersonalizationSchema;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * O unico sitio que escreve conversas: abre, responde (cliente ou loja),
 * fecha, reabre e passa a rascunho de encomenda. Mexe no estado e no
 * `last_message_at`, e manda os emails e os alertas depois do commit.
 *
 * Os links privados: cada email leva um token novo de 48 caracteres, e so o
 * hash fica guardado (ConversationToken). Os tokens antigos continuam a
 * valer — o link nunca expira enquanto a conversa existir.
 */
class ConversationService
{
    public const TOKEN_LENGTH = 48;

    public function __construct(
        private ConversationAlerts $alerts,
        private ImageVariants $images,
        private OrderTotalsCalculator $totals,
    ) {}

    /**
     * @param  array{type: string, name: string, email: string, message: string, locale: string, phone?: string|null, product_id?: int|null, variant_id?: int|null, quantity?: int|null, personalization?: array<string, string>|null, details?: array<string, mixed>|null}  $data
     * @param  array<int, UploadedFile>  $files
     * @return array{0: Conversation, 1: string} A conversa e o token em claro (so para o email e a resposta).
     */
    public function open(array $data, array $files = [], ?string $ip = null): array
    {
        $product = isset($data['product_id']) ? Product::query()->visibleInStore()->find($data['product_id']) : null;
        // So variantes a venda do proprio produto: uma arquivada mostrava a
        // cor/material ainda por lancar na pagina da conversa.
        $variant = isset($data['variant_id']) && $product !== null
            ? Variant::query()->visibleInStore()->where('product_id', $product->id)->find($data['variant_id'])
            : null;

        [$conversation, $token] = DB::transaction(function () use ($data, $files, $ip, $product, $variant): array {
            $now = Carbon::now();

            $conversation = Conversation::query()->create([
                'type' => $data['type'],
                'status' => 'open',
                'name' => trim($data['name']),
                'email' => mb_strtolower(trim($data['email'])),
                'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
                'locale' => $data['locale'],
                'subject' => $this->subject($data['type'], $product, $data['details'] ?? null),
                'product_id' => $product?->id,
                // Ja vem filtrada pelo produto (e so a venda) la em cima.
                'variant_id' => $variant?->id,
                'quantity' => $data['quantity'] ?? null,
                'personalization' => $this->personalization($product, $variant, $data['personalization'] ?? null),
                'details' => $data['details'] ?? null,
                'last_message_at' => $now,
                'customer_read_at' => $now,
                'consent_at' => $now,
                'ip_address' => $ip,
            ]);

            $this->message($conversation, 'customer', $data['message'], null, $files);

            return [$conversation, $this->issueToken($conversation)];
        });

        // A livre resolucao leva a copia do que foi declarado, com a data e a hora.
        Mail::to($conversation->email)->locale($conversation->locale)->queue($conversation->type === 'withdrawal'
            ? new WithdrawalReceivedMail($conversation, $token)
            : new ConversationOpenedMail($conversation, $token));
        $this->alerts->opened($conversation);

        return [$conversation, $token];
    }

    /**
     * Uma mensagem nova. Sem `$staff` e o cliente (reabre uma conversa
     * fechada); com `$staff` e a loja — uma resposta passa a conversa a
     * "respondida" e manda email; uma nota interna nao sai de ca.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function reply(Conversation $conversation, string $body, ?User $staff = null, array $files = [], bool $internal = false): ConversationMessage
    {
        $internal = $internal && $staff !== null;

        $message = DB::transaction(function () use ($conversation, $body, $staff, $files, $internal): ConversationMessage {
            $now = Carbon::now();
            $message = $this->message($conversation, $staff === null ? 'customer' : 'staff', $body, $staff, $files, $internal);

            if ($staff === null) {
                $conversation->forceFill([
                    'status' => 'open',
                    'closed_at' => null,
                    'last_message_at' => $now,
                    'customer_read_at' => $now,
                ])->save();
            } elseif ($internal) {
                $conversation->forceFill(['admin_read_at' => $now])->save();
            } else {
                $conversation->forceFill([
                    'status' => 'answered',
                    'closed_at' => null,
                    'last_message_at' => $now,
                    'admin_read_at' => $now,
                ])->save();
            }

            return $message;
        });

        // Um alerta por conversa a cada 10 minutos: uma conversa a responder
        // sem parar inundava o canal do Discord.
        if ($staff === null) {
            if (Cache::add('conversation-replied-alert:'.$conversation->id, true, now()->addMinutes(10))) {
                $this->alerts->customerReplied($conversation, $message);
            }
        } elseif (! $internal) {
            $token = $this->issueToken($conversation);
            Mail::to($conversation->email)->locale($conversation->locale)->queue(new ConversationRepliedMail($conversation, $token));
        }

        return $message;
    }

    public function close(Conversation $conversation): Conversation
    {
        $conversation->forceFill(['status' => 'closed', 'closed_at' => Carbon::now()])->save();

        return $conversation;
    }

    public function reopen(Conversation $conversation): Conversation
    {
        $conversation->forceFill(['status' => 'open', 'closed_at' => null])->save();

        return $conversation;
    }

    public function markRead(Conversation $conversation): void
    {
        $conversation->forceFill(['admin_read_at' => Carbon::now()])->saveQuietly();
    }

    public function markReadByCustomer(Conversation $conversation): void
    {
        $conversation->forceFill(['customer_read_at' => Carbon::now()])->saveQuietly();
    }

    /** Um token novo para a conversa (devolve-o em claro; guarda o hash). */
    public function issueToken(Conversation $conversation): string
    {
        $token = Str::random(self::TOKEN_LENGTH);

        ConversationToken::query()->create([
            'conversation_id' => $conversation->id,
            'token_hash' => hash('sha256', $token),
            'created_at' => Carbon::now(),
        ]);

        return $token;
    }

    public function findByToken(string $token): ?Conversation
    {
        if (strlen($token) !== self::TOKEN_LENGTH) {
            return null;
        }

        return ConversationToken::query()
            ->where('token_hash', hash('sha256', $token))
            ->first()
            ?->conversation;
    }

    /**
     * "Reenviar o meu link": um email por conversa desse endereco (as dos
     * ultimos 12 meses), cada um com um token novo. Quem chama responde
     * sempre o mesmo, haja conversas ou nao.
     */
    public function resendLinks(string $email): void
    {
        $conversations = Conversation::query()
            ->where('email', mb_strtolower(trim($email)))
            ->where('last_message_at', '>=', Carbon::now()->subYear())
            ->latest('last_message_at')
            ->limit(5)
            ->get();

        foreach ($conversations as $conversation) {
            Mail::to($conversation->email)
                ->locale($conversation->locale)
                ->queue(new ConversationOpenedMail($conversation, $this->issueToken($conversation)));
        }
    }

    /**
     * "Criar rascunho de encomenda": o cliente, a variante, a quantidade e a
     * personalizacao num rascunho do formulario de encomenda manual. Uma
     * segunda vez abre o mesmo rascunho.
     */
    public function toOrderDraft(Conversation $conversation, User $user): OrderDraft
    {
        return DB::transaction(function () use ($conversation, $user): OrderDraft {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            if ($conversation->order_id !== null) {
                throw ValidationException::withMessages(['draft' => 'Esta conversa já tem uma encomenda.']);
            }

            $existing = $conversation->orderDraft;
            if ($existing !== null) {
                abort_unless($existing->created_by_user_id === $user->id, 404);

                return $existing;
            }

            $draft = $this->createOrderDraft($conversation, $user);
            $conversation->update(['order_draft_id' => $draft->id]);
            Log::info('Rascunho criado a partir de conversa.', ['conversation_id' => $conversation->id, 'draft_id' => $draft->id, 'user_id' => $user->id]);

            return $draft;
        });
    }

    private function createOrderDraft(Conversation $conversation, User $user): OrderDraft
    {
        $variant = $conversation->variant()->with(['product', 'color', 'material'])->first();
        /** @var Product|null $product */
        $product = $variant?->product;
        $items = [];

        if ($conversation->type === 'shipping') {
            $items = $this->shippingItems($conversation);
        } elseif ($variant !== null && $product !== null && ! $product->trashed()) {
            // A sobretaxa da personalizacao, como o carrinho a cobra
            // (CartQuoter::line): uma nota sozinha nunca a paga.
            $surcharge = PersonalizationSchema::chargesSurcharge($product, (array) $conversation->personalization, $variant)
                ? (int) $product->personalization_surcharge_cents
                : 0;

            $items[] = [
                'variant_id' => $variant->id,
                'product_name' => $product->name,
                'variant_label' => $this->variantLabel($variant),
                'sku' => $variant->sku,
                'unit_price' => Money::toDecimal(($variant->salePriceCents() ?? $variant->price_cents) + $surcharge),
                'qty' => max(1, (int) ($conversation->quantity ?? 1)),
                'price_override_reason' => $surcharge > 0 ? 'Preço com a personalização' : '',
                'fulfillment_mode' => (string) $product->fulfillment_mode,
                'vat_rate' => (int) $product->vat_rate,
            ];
        }

        if ($items === [] && $conversation->type === 'quote') {
            $items[] = [
                'variant_id' => null,
                'product_name' => Str::limit($conversation->subject, 120, ''),
                'variant_label' => '',
                'sku' => '',
                'price_override_reason' => '',
                'vat_rate' => 23,
                // Texto livre do formulario: "uma duzia" daria 0.
                'qty' => max(1, (int) ($conversation->details['quantity'] ?? 1)),
                'unit_price' => '',
                'fulfillment_mode' => 'made_to_order',
            ];
        }

        $note = ['Conversa '.$conversation->reference().': '.$conversation->subject, $this->quoteSpecifications($conversation)];

        foreach ((array) $conversation->personalization as $key => $value) {
            $note[] = "Personalização ({$key}): {$value}";
        }

        foreach ($conversation->type === 'shipping' ? (array) ($conversation->details['items'] ?? []) : [] as $line) {
            foreach ((array) ($line['personalization'] ?? []) as $key => $value) {
                $note[] = 'Personalização ('.($line['product_name'] ?? 'artigo')." — {$key}): {$value}";
            }
        }

        // O envio para fora: a morada que o cliente escreveu no pedido. Os
        // portes vem ja os da zona (Espanha como Portugal, o resto pelo valor
        // da zona); numa zona "a combinar" ficam a zero para a loja os decidir
        // antes do orçamento.
        $address = $conversation->type === 'shipping' ? (array) ($conversation->details['address'] ?? []) : [];
        $country = $conversation->type === 'shipping' ? (string) ($conversation->details['country'] ?? 'PT') : 'PT';
        $shippingCents = $conversation->type === 'shipping'
            ? $this->totals->suggestedShippingTo(
                array_sum(array_map(fn (array $item): int => Money::fromDecimal((string) $item['unit_price']) * (int) $item['qty'], $items)),
                $country,
                (string) ($address['postal_code'] ?? ''),
            )
            : null;

        $payload = [
            'user_id' => null,
            'customer_name' => $conversation->name,
            'email' => $conversation->email,
            'phone' => (string) $conversation->phone,
            'nif' => '',
            'sales_channel' => 'website',
            'external_order_reference' => '',
            'payment_method' => 'bank_transfer',
            'payment_status' => 'pending',
            'shipping_price' => $shippingCents === null ? '0' : Money::toDecimal($shippingCents),
            'shipping_method_name' => '',
            'line1' => (string) ($address['line1'] ?? ''),
            'line2' => (string) ($address['line2'] ?? ''),
            'postal_code' => (string) ($address['postal_code'] ?? ''),
            'city' => (string) ($address['city'] ?? ''),
            'country' => $country,
            'admin_note' => Str::limit(implode("\n", array_filter($note)), 2000, ''),
            'send_confirmation' => false,
            'items' => $items,
        ];

        return OrderDraft::query()->create([
            'created_by_user_id' => $user->id,
            'customer_name' => $conversation->name,
            'total_cents' => array_sum(array_map(
                fn (array $item): int => Money::fromDecimal((string) $item['unit_price']) * (int) $item['qty'],
                $items,
            )) + ($shippingCents ?? 0),
            'payload' => $payload,
        ]);
    }

    /**
     * As linhas do carrinho de um pedido de envio, como linhas do rascunho.
     * O preco e o que o cliente viu no carrinho (promocao e personalizacao
     * incluidas): quando nao e o do catalogo, o motivo vai ja escrito. Uma
     * variante que entretanto desapareceu passa a linha livre com o nome.
     *
     * @return list<array<string, mixed>>
     */
    private function shippingItems(Conversation $conversation): array
    {
        $items = [];

        foreach ((array) ($conversation->details['items'] ?? []) as $line) {
            $variant = isset($line['variant_id']) ? Variant::query()->with('product')->find((int) $line['variant_id']) : null;
            if ($variant !== null && $variant->product->trashed()) {
                $variant = null;
            }

            $unitCents = (int) ($line['unit_cents'] ?? 0);
            $reason = '';
            if ($variant !== null && $variant->price_cents !== $unitCents) {
                $reason = (int) ($line['surcharge_cents'] ?? 0) > 0
                    ? 'Preço do carrinho na loja, com a personalização'
                    : 'Preço do carrinho na loja';
            }

            $items[] = [
                'variant_id' => $variant?->id,
                'product_name' => Str::limit((string) ($line['product_name'] ?? ''), 120, ''),
                'variant_label' => Str::limit((string) ($line['variant_label'] ?? ''), 120, ''),
                'sku' => (string) ($line['sku'] ?? ''),
                'unit_price' => Money::toDecimal($unitCents),
                'qty' => max(1, (int) ($line['qty'] ?? 1)),
                'price_override_reason' => $reason,
                'fulfillment_mode' => (string) ($line['mode'] ?? ''),
                'vat_rate' => (int) ($line['vat_rate'] ?? 23),
            ];
        }

        return $items;
    }

    public function quoteSpecifications(Conversation $conversation): string
    {
        $details = [];
        foreach ([
            'purpose' => 'Finalidade', 'dimensions' => 'Medidas', 'quantity' => 'Quantidade',
            'color' => 'Cor', 'material' => 'Material', 'deadline' => 'Data pedida',
        ] as $key => $label) {
            $value = $conversation->details[$key] ?? null;
            if (is_scalar($value)) {
                $details[] = $label.': '.$value;
            }
        }

        if ($conversation->type === 'quote') {
            $message = $conversation->messages()->where('author', 'customer')->where('internal', false)->orderBy('id')->value('body');
            if (is_string($message) && $message !== '') {
                $details[] = $message;
            }
        }

        return Str::limit(implode("\n", $details), 2000, '');
    }

    public function variantLabel(Variant $variant): string
    {
        return implode(' · ', array_filter([
            $variant->color?->name,
            $variant->material?->name,
            $variant->size_label,
        ]));
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    private function message(Conversation $conversation, string $author, string $body, ?User $user, array $files, bool $internal = false): ConversationMessage
    {
        if ($author === 'customer' && $files !== []) {
            $this->ensureUploadQuota($conversation, $files);
        }

        $message = $conversation->messages()->create([
            'author' => $author,
            'user_id' => $user?->id,
            'body' => trim($body),
            'internal' => $internal,
        ]);

        foreach ($files as $file) {
            $extension = strtolower($file->getClientOriginalExtension());
            $path = $file->storeAs("conversations/{$conversation->id}", Str::uuid().'.'.$extension, 'local');

            if ($path === false) {
                throw new RuntimeException('Nao foi possivel guardar o anexo.');
            }

            $size = (int) $file->getSize();

            // As fotos dos clientes trazem o EXIF: localizacao GPS, modelo
            // do telemovel, data. A loja nao precisa de nada disso: sai ja
            // aqui, como nas fotos dos produtos (pen testing de 2026-12-09;
            // revisao de seguranca de 2026-12-10). O ConversationFile ja
            // garantiu que e uma imagem parada e dentro do teto de
            // megapixeis. Se falhar, o anexo fica como veio (privado, so
            // para a loja e para quem o mandou) e fica registado.
            if (in_array($extension, ConversationFile::IMAGE_EXTENSIONS, true)) {
                try {
                    $this->images->stripMetadata('local', $path);
                    $size = (int) Storage::disk('local')->size($path);
                } catch (Throwable $exception) {
                    Log::warning('Conversa: nao foi possivel tirar os metadados de um anexo.', [
                        'conversation_id' => $conversation->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }

            $message->attachments()->create([
                'conversation_id' => $conversation->id,
                'path' => $path,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 200),
                'mime' => $file->getClientMimeType(),
                'size' => $size,
            ]);
        }

        return $message;
    }

    /**
     * Os anexos de um cliente cabem na quota da conversa e na do dia de toda
     * a loja (ConversationFile::MAX_CONVERSATION_KB e MAX_DAILY_KB).
     *
     * @param  array<int, UploadedFile>  $files
     *
     * @throws ValidationException
     */
    private function ensureUploadQuota(Conversation $conversation, array $files): void
    {
        $incoming = array_sum(array_map(fn (UploadedFile $file): int => (int) $file->getSize(), $files));

        $inConversation = (int) ConversationAttachment::query()
            ->where('conversation_id', $conversation->id)
            ->sum('size');

        $today = (int) ConversationAttachment::query()
            ->where('created_at', '>=', now()->startOfDay())
            ->whereHas('message', fn ($query) => $query->where('author', 'customer'))
            ->sum('size');

        if ($inConversation + $incoming > ConversationFile::MAX_CONVERSATION_KB * 1024
            || $today + $incoming > ConversationFile::MAX_DAILY_KB * 1024) {
            throw ValidationException::withMessages(['files' => trans('store.conversation.quota')]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    private function subject(string $type, ?Product $product, ?array $details = null): string
    {
        return match ($type) {
            'interest' => 'Interesse: '.($product->name ?? 'produto'),
            'quote' => 'Peça personalizada',
            'shipping' => 'Envio para '.Countries::name((string) ($details['country'] ?? ''), 'pt'),
            'withdrawal' => 'Livre resolução: '.($details['order_number'] ?? ''),
            default => $product !== null ? 'Pergunta: '.$product->name : 'Contacto',
        };
    }

    /**
     * So os campos que o produto pede (nesta variante, se a ha). Aqui a conversa e um contacto, nao uma
     * compra: o que nao serve sai em silencio (uma escolha fora das opcoes) ou
     * corta-se (o texto ao maxLength do campo, com teto de 200).
     *
     * @param  array<mixed>|null  $values
     * @return array<string, string>|null
     */
    private function personalization(?Product $product, ?Variant $variant, ?array $values): ?array
    {
        if ($product === null || $values === null) {
            return null;
        }

        $clean = [];

        foreach (PersonalizationSchema::fields($product, $variant) as $field) {
            $value = $values[$field['key']] ?? null;

            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }

            $text = trim((string) $value);

            if ($field['type'] === 'choice') {
                if (in_array($text, array_column($field['options'], 'value'), true)) {
                    $clean[$field['key']] = $text;
                }

                continue;
            }

            // Como no carrinho: sem maxLength gravado, vale o teto.
            $limit = min($field['maxLength'] ?? CartService::MAX_PERSONALIZATION_LENGTH, CartService::MAX_PERSONALIZATION_LENGTH);
            $clean[$field['key']] = mb_substr($text, 0, $limit);
        }

        return $clean === [] ? null : $clean;
    }
}
