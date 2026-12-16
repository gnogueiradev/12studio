<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * O PDF da fatura, para o cliente: /fatura/{token}.
 *
 * O token e o guest_access_token da encomenda, o mesmo do /pagar: quem tem o
 * link (o email "Fatura disponivel", a conta, a pagina da compra) descarrega
 * a fatura. O ficheiro vive no disco privado `local` e o caminho nunca sai.
 */
class InvoiceDownloadController extends Controller
{
    public function __invoke(string $token): StreamedResponse
    {
        $order = Order::query()->where('guest_access_token', $token)->first();
        $path = $order?->invoice_path;
        $disk = Storage::disk('local');

        abort_if($order === null || $path === null || ! $disk->exists($path), 404);

        return $disk->download($path, 'fatura-'.$order->order_number.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
