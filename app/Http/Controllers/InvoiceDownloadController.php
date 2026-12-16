<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * O PDF da fatura, para o cliente: /fatura/{order}/{assinatura}.
 *
 * A assinatura e um HMAC do id e do caminho do PDF (`Order::invoiceDownloadUrl`):
 * vai no email "Fatura disponivel" e na conta, e morre quando o PDF muda. O
 * ficheiro vive no disco privado `local` e o caminho nunca sai.
 */
class InvoiceDownloadController extends Controller
{
    public function __invoke(string $order, string $signature): StreamedResponse
    {
        $model = Order::query()->find((int) $order);
        $path = $model?->invoice_path;
        $disk = Storage::disk('local');

        abort_if($model === null || $path === null || ! $model->hasInvoiceSignature($signature) || ! $disk->exists($path), 404);

        return $disk->download($path, 'fatura-'.$model->order_number.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
