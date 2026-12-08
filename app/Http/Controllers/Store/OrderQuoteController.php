<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\ConversationAttachment;
use App\Models\OrderQuote;
use App\Services\OrderQuoteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderQuoteController extends Controller
{
    public function show(Request $request, OrderQuote $quote): Response
    {
        abort_if($quote->revoked_at !== null, 410, 'O orçamento foi cancelado.');
        $status = $quote->status();

        $response = Inertia::render('store/order-quote', [
            'status' => $status,
            'scope' => $quote->scope,
            'promisedOn' => $quote->promised_ship_on?->format('Y-m-d'),
            'snapshot' => $quote->snapshot,
            // Um orcamento que caducou sem aprovacao deixa de partilhar os ficheiros.
            'files' => $status === 'expired' ? [] : $quote->attachments->map(fn (ConversationAttachment $file): array => [
                'id' => $file->id,
                'name' => $file->original_name,
                'url' => URL::temporarySignedRoute('order-quotes.attachment', $quote->linkExpiresAt(), [
                    'quote' => $quote->public_id, 'attachment' => $file->id,
                ], absolute: false),
            ]),
            'expiresAt' => $quote->expires_at->toIso8601String(),
            'action' => $this->signedPath($request, $quote),
        ])->toResponse($request);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    public function accept(Request $request, OrderQuote $quote, OrderQuoteService $quotes): RedirectResponse
    {
        $quotes->accept($quote);

        return (new RedirectResponse($this->signedPath($request, $quote), 303))
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store, private');
    }

    public function attachment(OrderQuote $quote, int $attachment): StreamedResponse
    {
        abort_if(in_array($quote->status(), ['revoked', 'expired'], true), 410);
        $file = $quote->attachments()->findOrFail($attachment);

        return Storage::disk('local')->download($file->path, $file->original_name, [
            'Cache-Control' => 'no-store, private',
            'Content-Type' => 'application/octet-stream',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function signedPath(Request $request, OrderQuote $quote): string
    {
        return route('order-quotes.show', [
            'quote' => $quote->public_id,
            'expires' => $request->query('expires'),
            'signature' => $request->query('signature'),
        ], absolute: false);
    }
}
