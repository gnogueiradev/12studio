<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\SaveCheckoutEmailRequest;
use App\Http\Requests\Shop\StartCheckoutRequest;
use App\Marketing\CampaignOrigin;
use App\Marketing\MetaPixel;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\User;
use App\Shop\CartEmail;
use App\Shop\CartPresenter;
use App\Shop\CartService;
use App\Shop\CheckoutService;
use App\Shop\Countries;
use App\Shop\HandDelivery;
use App\Shop\MultibancoPolicy;
use App\Shop\PromoEmailProbes;
use App\Shop\Quote;
use App\Shop\ReminderOffer;
use App\Store\Seo;
use App\Stripe\StripeException;
use App\Support\ClientIp;
use App\Support\LocalizedUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * O /finalizar: os dados de quem compra, o resumo e o "Pagar". Abrir a pagina
 * nao cria nada (nem e indexada); so o "Pagar" congela a compra e abre a
 * sessao do Stripe (CheckoutService). Um carrinho que ainda nao se pode pagar
 * volta ao /carrinho, que explica porque.
 */
class CheckoutController extends Controller
{
    public function __construct(
        private CartService $carts,
        private PromoEmailProbes $probes,
        private MultibancoPolicy $multibanco,
        private HandDelivery $handDelivery,
        private CartEmail $emails,
        private ReminderOffer $reminders,
    ) {}

    public function show(Request $request): SymfonyResponse
    {
        $current = $this->carts->fromRequest($request);
        // Com sessao, as contas (codigo pessoal, escalao do brinde) ja sao as do email da conta.
        $cart = CartPresenter::make($current, Auth::guard('customer')->user()?->email);

        if (! $cart['canCheckout']) {
            return redirect(LocalizedUrl::path('/carrinho'));
        }

        $account = Auth::guard('customer')->user();
        $emailGiven = $this->emailGiven($request, $current, $account);

        $response = Inertia::render('store/checkout', [
            'cart' => $cart,
            // Com sessao, a conta manda: e o que o cliente guardou, nao o
            // que ficou de um "Pagar" abandonado.
            'customer' => $account !== null
                ? $this->accountCustomer($account)
                : ($current === null ? null : $this->lastCustomer($current)),
            'account' => $account === null ? null : ['email' => $account->email],
            'marketing_opt_out' => $account?->marketing_opt_out_at !== null,
            // O 1.o passo: o email ja dado nesta sessao e a caixa do lembrete.
            'email_given' => $emailGiven,
            'reminder' => $this->reminders->for($current, $account, $emailGiven),
            // O "Moras fora de Portugal?" (ShippingAbroadController).
            'countries' => Countries::options(app()->getLocale()),
            // A entrega em mao em Gaia, ou null se esta desligada. O correio
            // entra no texto "se nao conseguirmos combinar"; o minimo do
            // Stripe tira a mao quando um codigo deixa o total sem portes
            // abaixo dele.
            'handDelivery' => $this->handDelivery->available() ? [
                'postalCodes' => $this->handDelivery->postalCodes(),
                'shippingCents' => (int) config('shop.shipping.national_cents'),
                'minimumCents' => Quote::MINIMUM_TOTAL_CENTS,
                // O "(gratis a partir de ...)" do rotulo do correio.
                'freeAboveCents' => (int) config('shop.shipping.free_above_cents'),
            ] : null,
            // Porque o Multibanco nao vai aparecer na pagina do Stripe, ou
            // null (MultibancoPolicy). O "Pagar" decide outra vez, com as
            // contas desse momento.
            'multibanco_notice' => MultibancoPolicy::message($this->multibanco->refusal(
                MultibancoPolicy::linesOf($cart['lines']),
                CheckoutService::ipHash(ClientIp::key($request)),
                CheckoutService::ipHash(ClientIp::wideKey($request)),
                $current?->id,
            )),
        ])->withViewData(['seo' => Seo::make(
            path: '/finalizar',
            title: trans('store.checkout.title'),
            index: false,
        )])->toResponse($request);

        // Nome, email, telefone, NIF e morada: sem copia em cache (revisao de
        // seguranca de 2026-12-10). A rota leva tambem `inertia.encrypt`.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * O email do 1.o passo: o da conta; senao o do carrinho, so se foi esta
     * sessao que o deu (o cookie do carrinho dura 60 dias e o email de uma
     * pessoa nao se mostra a quem abrir o /finalizar noutro browser).
     */
    private function emailGiven(Request $request, ?Cart $cart, ?User $account): ?string
    {
        if ($account !== null) {
            return $account->email;
        }

        if ($cart === null || $cart->email === null || $request->session()->get('checkout.email_cart') !== $cart->id) {
            return null;
        }

        return $cart->email;
    }

    /**
     * O 1.o passo: grava o email no carrinho (e o consentimento do lembrete).
     * A resposta e a mesma seja quem for o email, e passado qualquer teto o
     * passo continua sem gravar e sem erro: nao diz se o email e conhecido.
     */
    public function email(SaveCheckoutEmailRequest $request): RedirectResponse
    {
        $cart = $this->carts->fromRequest($request) ?? abort(404);

        $account = Auth::guard('customer')->user();
        // Com sessao, o email e sempre o da conta (e e provado).
        $email = $account !== null ? $account->email : (string) $request->validated('email');
        $saved = false;

        $rendered = $request->validated('reminder_mode');
        $rendered = is_string($rendered) ? $rendered : null;

        if (Auth::guard('web')->user()?->isStaff() !== true) {
            // Com codigo, o email tambem diz se ja o usou: o mesmo teto do /finalizar/codigo.
            if ($cart->promo_code === null || $this->probes->allow($request, $cart->id, $email)) {
                $saved = $this->save($cart, $email, $request->boolean('reminder'), $rendered, $account);
            }
        }

        if ($saved) {
            $request->session()->put('checkout.email_cart', $cart->id);
        } else {
            // Nao gravou, por qualquer razao: se o email e outro, o do
            // carrinho deixa de ter o lembrete (R17). A resposta nao muda.
            $this->emails->abandon($cart, $email, app()->getLocale(), $rendered === ReminderOffer::OPT_OUT);
        }

        Inertia::flash('cart', CartPresenter::make($cart, $saved ? $email : null));

        return back();
    }

    /**
     * Grava o email e o que a caixa quer dizer. O que conta e a caixa que a
     * pagina mostrou (`$rendered`, R15), conferida com a de agora: o dono
     * pode ter mudado o interruptor (ou a automacao) entretanto.
     *
     * - a caixa de recusa (`opt_out`) marcada recusa sempre, seja qual for o
     *   modo de agora; desmarcada so desfaz a recusa com o servidor tambem
     *   em `opt_out`;
     * - a caixa de pedido (`opt_in`) marcada so concede com o servidor a
     *   oferecer a mesma caixa; senao nao concede nem retira. Desmarcada
     *   retira sempre;
     * - sem caixa, nada se pede nem se recusa.
     */
    private function save(Cart $cart, string $email, bool $ticked, ?string $rendered, ?User $account): bool
    {
        $locale = app()->getLocale();
        $offer = $this->reminders->for($cart, $account);
        $server = $offer['offered'] ? $offer['mode'] : null;
        $verified = $account !== null;

        if ($rendered === ReminderOffer::OPT_OUT) {
            // Nunca se pede consentimento aqui (remember com false guarda so
            // o email e retira o que houver).
            $saved = $this->emails->remember($cart, $email, false, $locale, $verified, $rendered);

            if ($saved && $ticked) {
                $this->emails->refuse($cart, $email, $locale);
            } elseif ($saved && $server === ReminderOffer::OPT_OUT) {
                $this->emails->unrefuse($cart, $email, $locale);
            }

            return $saved;
        }

        if ($rendered === ReminderOffer::OPT_IN && $ticked) {
            // So concede se o servidor oferece a mesma caixa; senao o pedido
            // fica sem efeito (nem e um desmarcar).
            return $this->emails->remember($cart, $email, $server === ReminderOffer::OPT_IN ? true : null, $locale, $verified, $rendered);
        }

        return $this->emails->remember($cart, $email, false, $locale, $verified, $rendered);
    }

    /**
     * Os dados guardados na conta: contacto e a morada por omissao. Sem
     * morada guardada os campos vem vazios, para escrever.
     *
     * @return array{name: string, email: string, phone: string, nif: string, line1: string, line2: string, postal_code: string, city: string}
     */
    private function accountCustomer(User $account): array
    {
        $address = $account->addresses()->where('is_default', true)->first();

        return [
            // Vazio enquanto for so a parte do email antes do @.
            'name' => $account->givenName(),
            'email' => $account->email,
            'phone' => (string) $account->phone,
            'nif' => (string) $account->nif,
            'line1' => (string) $address?->line1,
            'line2' => (string) $address?->line2,
            'postal_code' => (string) $address?->postal_code,
            'city' => (string) $address?->city,
        ];
    }

    /**
     * Os dados do ultimo "Pagar" deste carrinho ainda em aberto: quem volta
     * atras na pagina do Stripe (o cancel_url e este) nao escreve tudo outra
     * vez. So durante a vida da sessao do Stripe (`expires_at`): e a unica
     * janela em que se volta de la, e passada ela o cookie do carrinho (60
     * dias) podia mostrar os dados de uma pessoa a quem abrisse o /finalizar
     * num browser partilhado. Uma compra concluida ja nao os tem. So le.
     *
     * @return array{name: string, email: string, phone: string, nif: string, line1: string, line2: string, postal_code: string, city: string}|null
     */
    private function lastCustomer(Cart $cart): ?array
    {
        $checkout = Checkout::query()
            ->where('cart_id', $cart->id)
            ->where('status', 'open')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        $customer = $checkout?->customer;
        $address = $checkout?->shipping_address;

        if ($customer === null || $address === null) {
            return null;
        }

        return [
            'name' => $customer['name'],
            'email' => $customer['email'],
            'phone' => $customer['phone'],
            'nif' => $customer['nif'] ?? '',
            'line1' => $address['line1'],
            'line2' => $address['line2'] ?? '',
            'postal_code' => $address['postalCode'],
            'city' => $address['city'],
        ];
    }

    /**
     * Um codigo pessoal so se confirma com o email, que o cliente escreve
     * aqui. Nao grava nada: devolve o carrinho feito conta com esse email,
     * para a pagina mostrar (e o "Pagar" mandar) o total com o desconto.
     */
    public function promo(Request $request): RedirectResponse
    {
        $cart = $this->carts->fromRequest($request) ?? abort(404);

        $email = $request->validate(
            ['email' => ['required', 'string', 'email:rfc', 'max:255']],
            [],
            ['email' => trans('store.attributes.email')],
        )['email'];

        // Um codigo "um por email" diz se o email ja o usou, ou seja, se ja e
        // cliente: poucos emails diferentes por visitante e por carrinho
        // (App\Shop\PromoEmailProbes, revisao de seguranca de 2026-12-10).
        if (! $this->probes->allow($request, $cart->id, (string) $email)) {
            throw ValidationException::withMessages(['email' => trans('store.checkout.errors.promo_emails')]);
        }

        Inertia::flash('cart', CartPresenter::make($cart, (string) $email));

        return back();
    }

    public function pay(StartCheckoutRequest $request, CheckoutService $checkouts): SymfonyResponse|RedirectResponse
    {
        $cart = $this->carts->fromRequest($request);

        if ($cart === null) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.cart')]);
        }

        $account = Auth::guard('customer')->user();
        $customer = $request->customer();

        // Com sessao, a compra liga-se a esta conta: o email e o dela, seja
        // o que for que o pedido traga.
        if ($account !== null) {
            $customer['email'] = $account->email;
        }

        // Com codigo de desconto, o "Pagar" tambem diz se o email ja o usou:
        // conta para o mesmo teto de emails do /finalizar/codigo.
        if ($cart->promo_code !== null && ! $this->probes->allow($request, $cart->id, (string) $customer['email'])) {
            throw ValidationException::withMessages(['email' => trans('store.checkout.errors.promo_emails')]);
        }

        try {
            $url = $checkouts->start(
                $cart,
                $customer,
                $request->address(),
                app()->getLocale(),
                $request->integer('expected_total_cents'),
                $account,
                $request->marketingOptOut(),
                ClientIp::key($request),
                ClientIp::wideKey($request),
                $request->expectedGiftVariantId(),
                CampaignOrigin::fromSession($request),
                MetaPixel::signals($request),
                $request->delivery(),
                $request->contactPreference(),
            );
        } catch (ValidationException $exception) {
            // As contas mudaram (um preco, o stock, ou um codigo pessoal que
            // este email confirmou): a pagina mostra as de agora, ja com este
            // email, e o proximo "Pagar" leva o total que la esta.
            Inertia::flash('cart', CartPresenter::make($cart, $customer['email']));

            throw $exception;
        } catch (StripeException $exception) {
            // O cliente nao precisa de saber o que o Stripe disse; o dono sim.
            report($exception);

            return redirect(LocalizedUrl::path('/finalizar'))
                ->withErrors(['payment' => trans('store.checkout.errors.payment')]);
        }

        // Para o Inertia, um 409 que o leva para fora; para um formulario
        // normal, um redirect.
        return Inertia::location($url);
    }
}
