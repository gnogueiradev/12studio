<?php

namespace App\Http\Controllers\Admin;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductionFileController
{
    public function __invoke(Request $request, Order $order, int $attachment): StreamedResponse
    {
        $file = $order->approvedQuote?->attachments()->find($attachment);
        abort_if($file === null, 404);

        $response = Storage::disk('local')->download($file->path, $file->original_name, [
            'Cache-Control' => 'no-store, private',
            'Content-Type' => 'application/octet-stream',
        ]);

        Log::info('Ficheiro aprovado descarregado para produção.', [
            'order_id' => $order->id, 'attachment_id' => $file->id, 'user_id' => $request->user()?->getKey(),
        ]);

        return $response;
    }
}
