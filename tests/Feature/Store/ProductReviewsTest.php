<?php

namespace Tests\Feature\Store;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\User;
use App\Models\Variant;
use App\Store\VerifiedReviews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductReviewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_reviewed_purchases_can_submit_and_only_moderated_reviews_are_public(): void
    {
        config(['access.store_open' => true]);
        $product = Product::factory()->create();
        $variant = Variant::factory()->for($product)->isDefault()->create();
        $otherVariant = Variant::factory()->for($product)->create();
        $unbought = Product::factory()->create();
        $order = Order::factory()->paid()->channel('website')->create([
            'status' => 'delivered', 'delivered_at' => now(), 'email' => 'cliente@example.test',
        ]);
        OrderItem::factory()->for($order)->for($variant)->create();
        OrderItem::factory()->for($order)->for($otherVariant, 'variant')->create();

        $url = VerifiedReviews::link($order);
        $this->assertNotNull($url);
        $this->get((string) parse_url($url, PHP_URL_PATH))->assertForbidden();
        $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page->has('products', 1)->where('products.0.id', $product->id));
        $this->post($url, ['product_id' => $unbought->id, 'rating' => 5])->assertNotFound();
        $this->from($url)->post($url, ['product_id' => $product->id, 'rating' => 8])
            ->assertSessionHasErrorsIn('review-'.$product->id, ['rating']);

        $this->post($url, ['product_id' => $product->id, 'rating' => 4, 'comment' => 'Boa peça.'])->assertStatus(303);
        $this->post($url, ['product_id' => $product->id, 'rating' => 1])->assertStatus(303);
        $review = ProductReview::query()->sole();
        $this->assertSame(4, $review->rating);
        $this->assertSame('pending', $review->status);
        $this->assertNull(VerifiedReviews::link($order));
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('products.0.submitted', true));
        $order->update(['email' => 'novo@example.test']);
        $this->get($url)->assertForbidden();

        $pageUrl = route('store.product', $product->slug);
        $this->get($pageUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->has('productReviews.data', 0));
        $moderate = route('admin.avaliacoes.update', $review);
        $publish = ['status' => 'approved', 'expected_status' => 'pending'];
        $this->actingAs(User::factory()->production()->create())->patch($moderate, $publish)->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('admin.avaliacoes.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('reviews.data', 1));
        $this->patch($moderate, $publish)->assertSessionHasNoErrors();
        $this->get($pageUrl)->assertInertia(fn (Assert $page) => $page
            ->where('productReviews.data.0.comment', 'Boa peça.')
            ->where('productReviews.data.0.rating', 4)
            ->missing('productReviews.data.0.order_id')->missing('productReviews.data.0.email'));
        $this->patch($moderate, ['status' => 'rejected', 'expected_status' => 'approved']);
        $this->patch($moderate, $publish);
        $this->get($pageUrl)->assertInertia(fn (Assert $page) => $page->has('productReviews.data', 0));
    }
}
