<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Models\Order;
use App\Shop\ShippingSwitchOffers;
use Illuminate\Http\RedirectResponse;
use RuntimeException;

/**
 * "Propor envio por CTT" na ficha de uma entrega em mao que nao se combinou, e
 * "Retirar proposta".
 */
class ShippingSwitchOfferController extends Controller
{
    public function __construct(private ShippingSwitchOffers $offers) {}

    public function offer(AdminActionRequest $request, Order $order): RedirectResponse
    {
        try {
            $this->offers->offer($order, $request->user());
        } catch (RuntimeException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return back();
        }

        $this->toast(filled($order->email)
            ? 'Proposta enviada ao cliente.'
            : 'Proposta criada. A encomenda não tem email: copia o link e envia-o ao cliente.');

        return back();
    }

    public function withdraw(AdminActionRequest $request, Order $order): RedirectResponse
    {
        $offer = $order->openShippingSwitchOffer();

        if ($offer === null) {
            $this->toast('Não há nenhuma proposta em aberto.', 'error');

            return back();
        }

        $this->offers->withdraw($offer, $request->user());

        $this->toast('Proposta retirada.');

        return back();
    }
}
