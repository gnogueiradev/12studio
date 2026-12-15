<?php

namespace App\Marketing;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Store\CookieConsent;
use Illuminate\Http\Request;

/**
 * O Pixel da Meta na montra e a Conversions API (CAPI) no servidor.
 *
 * Tudo depende do consentimento: sem a categoria `marketing` aceite no aviso
 * de cookies o script nao carrega (resources/js/lib/meta-pixel.ts) e o
 * servidor nao manda nada. O que o browser tinha no "Pagar" (os cookies
 * `_fbp`/`_fbc` que o proprio Pixel pos e o user agent) fica no checkout
 * (`meta_signals`), porque o pagamento confirma-se depois, no aviso do
 * Stripe, sem browser nenhum (MB WAY, Multibanco).
 *
 * A compra vai pelos dois lados com o mesmo `event_id` (eventId()): a Meta
 * conta-a uma vez.
 */
final class MetaPixel
{
    /** O `_fbp` que o Pixel escreve: fb.1.<ms>.<aleatorio>. */
    private const FBP_PATTERN = '/^fb\.\d\.\d{10,16}\.\d{1,20}$/';

    /** O `_fbc`: fb.1.<ms>.<fbclid>. */
    private const FBC_PATTERN = '/^fb\.\d\.\d{10,16}\.[A-Za-z0-9_\-]{1,500}$/';

    public static function pixelId(): ?string
    {
        $id = config('services.meta.pixel_id');

        return is_string($id) && preg_match('/^\d{5,20}$/', $id) === 1 ? $id : null;
    }

    public static function enabled(): bool
    {
        return self::pixelId() !== null;
    }

    /** A Conversions API so com Pixel e token. */
    public static function serverEnabled(): bool
    {
        $token = config('services.meta.capi_token');

        return self::enabled() && is_string($token) && $token !== '';
    }

    /** O mesmo nos dois lados, para a Meta juntar o Pixel e o servidor. */
    public static function eventId(Order $order): string
    {
        return 'order-'.$order->order_number;
    }

    /**
     * O que guardar no checkout, ou null sem consentimento de publicidade.
     * So valores com a forma certa: os cookies vem do browser.
     *
     * @return array{fbp: string|null, fbc: string|null, user_agent: string|null}|null
     */
    public static function signals(Request $request): ?array
    {
        if (! self::enabled() || ! app(CookieConsent::class)->allows($request, CookieConsent::MARKETING)) {
            return null;
        }

        $fbp = $request->cookie('_fbp');
        $fbc = $request->cookie('_fbc');
        $agent = $request->userAgent();

        return [
            'fbp' => is_string($fbp) && preg_match(self::FBP_PATTERN, $fbp) === 1 ? $fbp : null,
            'fbc' => is_string($fbc) && preg_match(self::FBC_PATTERN, $fbc) === 1 ? $fbc : null,
            'user_agent' => is_string($agent) && $agent !== '' ? mb_substr($agent, 0, 512) : null,
        ];
    }

    /**
     * O evento Purchase para a Conversions API, ou null quando nao se manda:
     * sem consentimento guardado no checkout, ou a encomenda nao e da montra.
     *
     * Email e telefone vao com SHA-256, como a Meta pede; nunca em claro.
     *
     * @return array<string, mixed>|null
     */
    public static function purchaseEvent(Order $order): ?array
    {
        if ($order->sales_channel !== 'website' || $order->created_by_user_id !== null || $order->paid_at === null) {
            return null;
        }

        $signals = Checkout::query()->where('order_id', $order->getKey())->value('meta_signals');
        $signals = is_string($signals) ? json_decode($signals, true) : $signals;

        if (! is_array($signals)) {
            return null;
        }

        $userData = array_filter([
            'em' => self::hashed(self::normalizedEmail($order->email)),
            'ph' => self::hashed(self::normalizedPhone($order->phone)),
            'country' => self::hashed('pt'),
            'external_id' => $order->user_id === null ? null : self::hashed((string) $order->user_id),
            'fbp' => is_string($signals['fbp'] ?? null) ? $signals['fbp'] : null,
            'fbc' => is_string($signals['fbc'] ?? null) ? $signals['fbc'] : null,
            'client_user_agent' => is_string($signals['user_agent'] ?? null) ? $signals['user_agent'] : null,
        ], fn (mixed $value): bool => $value !== null);

        $order->loadMissing('items');

        return [
            'event_name' => 'Purchase',
            'event_time' => $order->paid_at->getTimestamp(),
            'event_id' => self::eventId($order),
            'action_source' => 'website',
            'event_source_url' => url('/finalizar'),
            'user_data' => $userData,
            'custom_data' => [
                'currency' => 'EUR',
                'value' => round($order->total_cents / 100, 2),
                'order_id' => $order->order_number,
                'content_type' => 'product',
                'contents' => $order->items
                    // A variante, como no browser (buy-box): o mesmo id dos dois lados.
                    ->filter(fn (OrderItem $item): bool => $item->variant_id !== null)
                    ->map(fn (OrderItem $item): array => [
                        'id' => (string) $item->variant_id,
                        'quantity' => (int) $item->qty,
                    ])
                    ->values()
                    ->all(),
                'num_items' => (int) $order->items->sum('qty'),
            ],
        ];
    }

    private static function hashed(?string $value): ?string
    {
        return $value === null || $value === '' ? null : hash('sha256', $value);
    }

    private static function normalizedEmail(?string $email): ?string
    {
        return $email === null ? null : strtolower(trim($email));
    }

    /** So digitos e com o indicativo: 912 345 678 -> 351912345678. */
    private static function normalizedPhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $digits = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;

        if (strlen($digits) === 9) {
            $digits = '351'.$digits;
        }

        return strlen($digits) >= 8 ? $digits : null;
    }
}
