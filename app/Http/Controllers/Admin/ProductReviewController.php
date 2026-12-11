<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductReview;
use App\Support\QueryText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProductReviewController extends Controller
{
    public function index(Request $request): Response
    {
        $status = QueryText::query($request, 'estado', 'pending');
        abort_unless(in_array($status, ProductReview::STATUSES, true), 404);

        return Inertia::render('admin/avaliacoes/index', [
            'status' => $status,
            'reviews' => ProductReview::query()->with('product')->where('status', $status)->latest('id')
                ->paginate(25)->withQueryString()->through(fn (ProductReview $review): array => [
                    'id' => $review->id,
                    'product' => $review->product->name,
                    'orderUrl' => route('admin.encomendas.show', $review->order_id, false),
                    'rating' => $review->rating,
                    'comment' => $review->comment,
                ]),
        ]);
    }

    public function update(Request $request, ProductReview $review): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'expected_status' => ['required', Rule::in(ProductReview::STATUSES)],
        ]);

        // Uma página desatualizada não deve sobrepor a decisão de outro administrador.
        $updated = ProductReview::query()->whereKey($review->id)
            ->where('status', $data['expected_status'])->where('status', '<>', $data['status'])
            ->update(['status' => $data['status'], 'moderated_by' => $request->user()?->getKey(), 'moderated_at' => now()]);

        if ($updated === 1) {
            Log::info('Avaliação moderada.', [
                'review_id' => $review->id, 'product_id' => $review->product_id, 'user_id' => $request->user()?->getKey(),
                'from_status' => $data['expected_status'], 'to_status' => $data['status'],
            ]);
            $this->toast($data['status'] === 'approved' ? 'Avaliação publicada.' : 'Avaliação retirada da loja.');
        }

        return back();
    }
}
