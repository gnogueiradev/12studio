<?php

namespace App\Http\Controllers\Store;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Store\VerifiedReviews;
use App\Support\QueryText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class ProductReviewController
{
    public function show(Request $request, Order $order): Response
    {
        $this->checkPurchase($request, $order);
        $reviewed = ProductReview::query()->where('order_id', $order->id)->pluck('status', 'product_id');

        return $this->private(Inertia::render('store/product-reviews', [
            'products' => VerifiedReviews::products($order)->orderBy('id')->get()->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => (string) $product->translated('name', app()->getLocale()),
                'submitted' => $reviewed->has($product->id),
            ]),
            'action' => $request->getRequestUri(),
        ])->toResponse($request));
    }

    public function store(Request $request, Order $order): Response
    {
        $this->checkPurchase($request, $order);
        $data = $request->validateWithBag('review-'.$request->integer('product_id'), [
            'product_id' => ['required', 'integer'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1500'],
        ]);

        DB::transaction(function () use ($request, $order, $data): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->checkPurchase($request, $order);
            abort_unless(VerifiedReviews::products($order)->whereKey((int) $data['product_id'])->exists(), 404);

            $review = ProductReview::query()->firstOrCreate(
                ['order_id' => $order->id, 'product_id' => (int) $data['product_id']],
                ['rating' => (int) $data['rating'], 'comment' => $data['comment'] ?? null, 'status' => 'pending'],
            );
            if ($review->wasRecentlyCreated) {
                Log::info('Avaliação de compra recebida para moderação.', [
                    'review_id' => $review->id, 'order_id' => $order->id, 'product_id' => $review->product_id,
                ]);
            }
        });

        return $this->private(new RedirectResponse($request->getRequestUri(), 303));
    }

    private function checkPurchase(Request $request, Order $order): void
    {
        abort_unless(VerifiedReviews::canReview($order)
            && hash_equals(VerifiedReviews::recipient($order), QueryText::input($request, 'recipient')), 403);
    }

    private function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
