<?php

namespace App\Store;

use App\Email\Locale\MailLocale;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\PromoCode;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;

final class VerifiedReviews
{
    /** @return Builder<Product> */
    public static function products(Order $order): Builder
    {
        return Product::query()->whereIn('id', Variant::query()->select('product_id')
            ->whereIn('id', $order->items()->select('variant_id')));
    }

    /** @return Builder<Product> */
    public static function remaining(Order $order): Builder
    {
        return self::products($order)->whereNotIn('id', ProductReview::query()
            ->where('order_id', $order->id)->select('product_id'));
    }

    public static function canReview(Order $order): bool
    {
        return $order->status === 'delivered'
            && $order->delivered_at !== null
            && $order->isPaid()
            && PromoCode::normalizeEmail($order->email) !== null;
    }

    public static function recipient(Order $order): string
    {
        // Vincula o link ao destinatário sem pôr o email ou o token da encomenda no URL.
        return hash_hmac('sha256', $order->id.':'.PromoCode::normalizeEmail($order->email), (string) config('app.key'));
    }

    public static function link(Order $order, ?string $locale = null): ?string
    {
        if (! self::canReview($order) || ! self::remaining($order)->exists()) {
            return null;
        }

        $parameters = ['order' => $order->id, 'recipient' => self::recipient($order)];
        $route = 'store.product-reviews.show';
        if ($locale !== null && MailLocale::isOffered($locale) && ! MailLocale::isDefault($locale)) {
            $parameters['locale'] = $locale;
            $route = 'i18n.'.$route;
        }

        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute(
            $route,
            now()->addDays(30),
            $parameters,
            absolute: false,
        );
    }
}
