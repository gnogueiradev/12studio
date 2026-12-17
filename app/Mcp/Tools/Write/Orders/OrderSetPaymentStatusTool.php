<?php

namespace App\Mcp\Tools\Write\Orders;

use App\Http\Requests\Order\UpdateOrderPaymentRequest;
use App\Mcp\CurrentToken;
use App\Mcp\FormRequestRunner;
use App\Mcp\McpFormat;
use App\Mcp\Presenters\OrderPresenter;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\Write\Orders\Concerns\FindsOrders;
use App\Mcp\Tools\WriteTool;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use App\Support\LisbonTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use RuntimeException;

#[Name('order_set_payment_status')]
#[Title('Marcar pagamento')]
#[Description('Marca o pagamento de uma encomenda como recebido (paid) — o que a faz avançar sozinha para produção ou expedição — ou volta a pendente. Podes indicar também o método de pagamento. Falhas e reembolsos fazem-se no backoffice. Marcar como paga funciona em dois passos. 1) Sem "confirmacao": devolve a encomenda (número, canal, total, método) e o que vai acontecer, e uma "confirmacao" — e NÃO muda nada. Mostra isso ao dono. 2) Só se o dono disser claramente que recebeu o dinheiro, repete a chamada igual e com essa "confirmacao". A confirmação vale uma vez, durante 10 minutos; se a encomenda mudar entretanto, recusa e nada muda. Voltar a pendente faz-se numa chamada.')]
#[IsDestructive(false)]
class OrderSetPaymentStatusTool extends WriteTool
{
    use FindsOrders;

    /** "failed" cancela a encomenda e "refunded" reembolsa: ficam no backoffice. */
    public const ALLOWED = ['paid', 'pending'];

    public const EXPIRED_MESSAGE = 'A confirmação já não vale (expirou, foi usada, ou a encomenda, o total ou o método mudaram entretanto). Nada mudou. Pede de novo o primeiro passo e mostra ao dono o que está em jogo.';

    /** Partilhado com o order_create_manual: a mesma decisao, "o dinheiro entrou". */
    public const CONFIRMATION_PURPOSE = 'order-mark-paid';

    public function __construct(
        private FormRequestRunner $runner,
        private OrderService $orders,
        private ConfirmationTokens $confirmations,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->orderLookupSchema($schema),
            'payment_status' => $schema->string()->enum(self::ALLOWED)->required(),
            'payment_method' => $schema->string()->enum(Order::MANUAL_PAYMENT_METHODS),
            'note' => $schema->string()->max(300),
            'confirmacao' => $schema->string()->max(100)->description('Só no segundo passo de marcar como paga: a "confirmacao" da primeira resposta, depois de o dono dizer que recebeu o dinheiro.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $order = $this->findOrder($request);

        if ($order === null) {
            return Response::error('Encomenda não encontrada (indica order_id ou order_number).');
        }

        $status = (string) $request->get('payment_status');

        if (! in_array($status, self::ALLOWED, true)) {
            return Response::error('Por aqui só se marca como pago ou pendente. Falhas e reembolsos fazem-se no backoffice.');
        }

        $data = $this->runner->validate(UpdateOrderPaymentRequest::class, [
            'payment_status' => $status,
            'payment_method' => $request->get('payment_method'),
            'note' => $request->get('note'),
        ], $user, ['order' => $order]);

        if ($order->payment_status === $status && empty($data['payment_method'])) {
            return Response::error("O pagamento já está como {$status}.");
        }

        // Marcar como paga manda a encomenda para producao e conta como
        // receita: e o dono que diz que o dinheiro entrou, nunca o Claude
        // sozinho (achado M4 da auditoria de 11 dez). Voltar a pendente nao
        // precisa: so trava. Corrigir so o metodo de uma ja paga tambem nao.
        if ($status === 'paid' && $order->payment_status !== 'paid') {
            $method = empty($data['payment_method']) ? $order->payment_method : (string) $data['payment_method'];
            $fingerprint = $this->fingerprint($order, $method, $user);
            $confirmation = $request->get('confirmacao');

            if (! is_string($confirmation) || $confirmation === '') {
                return $this->ask($order, $method, $fingerprint);
            }

            if (! $this->confirmations->consume(self::CONFIRMATION_PURPOSE, $confirmation, $fingerprint)) {
                return Response::error(self::EXPIRED_MESSAGE);
            }
        }

        $before = ['payment_status' => $order->payment_status, 'payment_method' => $order->payment_method, 'status' => $order->status];

        try {
            if (! empty($data['payment_method'])) {
                $order->update(['payment_method' => $data['payment_method']]);
            }

            $order = $this->orders->setPaymentStatus($order, $status, $user, $data['note'] ?? null);
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }

        $order->refresh()->load(['items', 'statusHistories', 'tags']);
        $this->changes = [
            'order_id' => $order->id,
            'before' => $before,
            'after' => ['payment_status' => $order->payment_status, 'payment_method' => $order->payment_method, 'status' => $order->status],
        ];

        return Response::structured([
            'message' => "Pagamento de {$order->order_number}: {$before['payment_status']} → {$order->payment_status}; a encomenda está em {$order->status}.",
            'order' => OrderPresenter::detail($order),
        ]);
    }

    private function ask(Order $order, ?string $method, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();

        $warnings = [];

        // A loja online e o Stripe que a marca paga, sozinho, quando o
        // dinheiro chega. Marcar aqui nao cobra nada ao cliente.
        if ($order->stripe_session_id !== null || $order->stripe_payment_intent_id !== null) {
            $warnings[] = 'Esta encomenda é da loja online: o Stripe marca-a paga sozinho quando recebe o pagamento. Se ainda está pendente, confirma primeiro no painel do Stripe que o dinheiro entrou — marcar aqui não cobra nada ao cliente.';
        }

        if ($order->stock_issue) {
            $warnings[] = 'Esta encomenda tem um problema de stock por resolver.';
        }

        return Response::structured([
            'message' => 'Nada mudou. Mostra isto ao dono: ao marcar como paga, a encomenda avança sozinha para produção ou expedição. Só repete a chamada, igual e com esta "confirmacao", se ele disser claramente que recebeu o dinheiro.',
            'order' => OrderPresenter::summary($order),
            'payment_method' => $method,
            'total' => McpFormat::money($order->total_cents),
            'warnings' => $warnings,
            'confirmacao' => $this->confirmations->issue(self::CONFIRMATION_PURPOSE, $fingerprint),
            'expira_em' => LisbonTime::format($expires),
        ]);
    }

    /**
     * O que o sim autoriza: esta encomenda, neste estado, com este total e
     * este metodo, por esta conta e este token.
     */
    private function fingerprint(Order $order, ?string $method, User $user): string
    {
        return hash('sha256', json_encode([
            'order' => $order->id,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'total_cents' => $order->total_cents,
            'payment_method' => $method,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }
}
