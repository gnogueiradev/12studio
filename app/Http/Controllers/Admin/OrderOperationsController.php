<?php

namespace App\Http\Controllers\Admin;

use App\Email\Locale\MailLocale;
use App\Http\Controllers\Controller;
use App\Mail\InvoiceAvailableMail;
use App\Models\Order;
use App\Services\OrderOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OrderOperationsController extends Controller
{
    public function deadlines(OrderOperations $operations): Response
    {
        $orders = $operations->deadlineQueue()->with('items.productionBatches')->paginate(30);

        return Inertia::render('admin/encomendas/prazos', [
            'orders' => $orders->through(fn (Order $order): array => [
                'id' => $order->id,
                'number' => $order->order_number,
                'status' => $order->status,
                'promisedOn' => $order->promised_ship_on?->format('Y-m-d'),
                ...$operations->deadline($order),
            ]),
        ]);
    }

    public function update(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'promised_ship_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'shipping_cost_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:99999999'],
            'payment_fee_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:99999999'],
            'other_cost_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:99999999'],
        ]);
        $order->update($data);
        Log::info('Prazo e custos da encomenda atualizados.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey()]);
        $this->toast('Dados operacionais guardados.');

        return back();
    }

    public function invoice(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'invoice_provider' => ['required', 'string', 'max:30'],
            'invoice_number' => ['required', 'string', 'max:60'],
            'invoice_external_id' => ['nullable', 'string', 'max:100'],
            'invoice_url' => ['nullable', 'url:https', 'max:255'],
            'invoiced_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'invoice_pdf' => ['nullable', 'file', 'mimes:pdf', 'mimetypes:application/pdf', 'max:5120'],
            'notify_customer' => ['sometimes', 'boolean'],
        ]);

        // O PDF vai para o disco privado com um nome gerado (nunca o original).
        // Fora da transacao; se ela falhar, sai outra vez.
        $file = $request->file('invoice_pdf');
        $newPath = $file instanceof UploadedFile
            ? $file->storeAs('invoices/'.$order->id, Str::random(40).'.pdf', 'local')
            : null;
        if ($newPath === false) {
            throw ValidationException::withMessages(['invoice_pdf' => 'Não foi possível guardar o PDF.']);
        }

        try {
            $oldPath = DB::transaction(function () use ($order, $data, $newPath): ?string {
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                if ($order->invoice_number === null && $order->paid_at === null && ! $order->isPaid()) {
                    throw ValidationException::withMessages(['invoice_number' => 'A encomenda precisa de um pagamento registado.']);
                }

                $oldPath = $order->invoice_path;

                // Guarda a referência de um documento efetivamente emitido fora do 12studio.
                $order->update([
                    'invoice_provider' => $data['invoice_provider'],
                    'invoice_number' => $data['invoice_number'],
                    'invoice_external_id' => $data['invoice_external_id'] ?? null,
                    'invoice_url' => $data['invoice_url'] ?? null,
                    'invoiced_at' => $data['invoiced_on'],
                    ...($newPath === null ? [] : ['invoice_path' => $newPath]),
                ]);

                return $newPath === null ? null : $oldPath;
            });
        } catch (Throwable $exception) {
            if ($newPath !== null) {
                $this->deletePdf($order, $newPath);
            }

            throw $exception;
        }

        // O antigo so se apaga depois do commit: ate la a encomenda aponta-lhe.
        if ($oldPath !== null && $oldPath !== $newPath) {
            $this->deletePdf($order, $oldPath);
        }

        Log::info('Referência de faturação guardada.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey(), 'pdf' => $newPath !== null]);

        $order->refresh();
        $emailed = $request->boolean('notify_customer') ? $this->emailInvoice($order) : null;

        match ($emailed) {
            true => $this->toast('Fatura guardada. O email ao cliente vai seguir dentro de momentos.'),
            false => $this->toast('Fatura guardada, mas o email não seguiu — tenta outra vez.', 'error'),
            null => $this->toast('Referência da fatura guardada.'),
        };

        return back();
    }

    /** O PDF carregado, para o backoffice o ver (inline, nunca em cache). */
    public function invoicePdf(Request $request, Order $order): StreamedResponse
    {
        $path = $order->invoice_path;
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        Log::info('PDF da fatura aberto no backoffice.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey()]);

        return Storage::disk('local')->response($path, 'fatura-'.$order->order_number.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroyInvoicePdf(Request $request, Order $order): RedirectResponse
    {
        $path = DB::transaction(function () use ($order): ?string {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $path = $order->invoice_path;
            // Sem PDF, o envio volta a ser sugerido para a fatura seguinte.
            $order->update(['invoice_path' => null, 'invoice_emailed_at' => null]);

            return $path;
        });

        if ($path === null) {
            $this->toast('Não havia PDF para remover.', 'info');

            return back();
        }

        $this->deletePdf($order, $path);
        Log::info('PDF da fatura removido.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey()]);
        $this->toast('PDF da fatura removido.');

        return back();
    }

    public function invoiceData(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->paid_at !== null || $order->isPaid(), 409);

        Log::info('Dados para faturação exportados.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey()]);

        return response()->json([
            'order_reference' => $order->order_number,
            'paid_on' => $order->paid_at?->toDateString(),
            'currency' => $order->currency,
            'customer' => ['name' => $order->customer_name, 'nif' => $order->nif, 'email' => $order->email, 'billing_address' => $order->billing_address],
            'items' => $order->items()->get(['product_name', 'variant_label', 'sku', 'qty', 'unit_price_cents', 'line_total_cents', 'vat_rate']),
            'shipping_cents' => $order->shipping_cents,
            'discount_cents' => $order->discount_cents,
            'adjustment_cents' => $order->adjustment_cents,
            'total_cents' => $order->total_cents,
        ])->header('Cache-Control', 'no-store, private')
            ->header('Content-Disposition', 'attachment; filename="dados-faturacao-'.$order->id.'.json"');
    }

    /**
     * O email "Fatura disponivel", so com PDF e quando a encomenda o pode
     * receber (`Order::canReceiveInvoiceEmail`). Null quando nao ha nada a
     * enviar; false quando nao entrou na fila (a fatura fica guardada). Como o
     * aviso de expedicao: a falha vai ao relatorio de erros, so com o id e a
     * classe.
     */
    private function emailInvoice(Order $order): ?bool
    {
        if ($order->invoice_path === null || ! $order->canReceiveInvoiceEmail()) {
            return null;
        }

        try {
            Mail::to($order->email)->locale(MailLocale::effective(MailLocale::forOrder($order)))->send(new InvoiceAvailableMail($order));
        } catch (Throwable $exception) {
            report(new RuntimeException("A fatura da encomenda #{$order->id} nao seguiu por email: ".class_basename($exception)));

            return false;
        }

        // A data do envio grava-se quando o email sai mesmo
        // (InvoiceAvailableMail::send, no worker), nao ao pôr na fila.
        Log::info('Email da fatura posto na fila.', ['order_id' => $order->id]);

        return true;
    }

    /** Apaga um PDF do disco privado; se nao sair, fica no log (so o id). */
    private function deletePdf(Order $order, string $path): void
    {
        if (! Storage::disk('local')->delete($path)) {
            Log::warning('O PDF da fatura nao saiu do disco.', ['order_id' => $order->id]);
        }
    }
}
