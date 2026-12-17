<?php

namespace App\Http\Requests\Order;

use App\Models\Order;
use App\Models\Product;
use App\Models\Variant;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreManualOrderRequest extends FormRequest
{
    /**
     * Segunda camada de defesa por cima do middleware 'admin'.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items', []);

        if (is_array($items)) {
            foreach ($items as $index => $item) {
                if (isset($item['unit_price']) && is_string($item['unit_price'])) {
                    $items[$index]['unit_price'] = str_replace(',', '.', $item['unit_price']);
                }
            }

            $this->merge(['items' => $items]);
        }

        if (is_string($this->input('shipping_price'))) {
            $this->merge([
                'shipping_price' => str_replace(',', '.', (string) $this->input('shipping_price')),
            ]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Cliente registado e opcional: o canal Instagram e quase sempre
            // gente sem conta. customer_name, esse, e sempre obrigatorio.
            // So clientes: uma encomenda nunca fica presa a uma conta da equipa.
            // O is_admin vai num closure de proposito: ->where('is_admin', false)
            // passa a regra a texto, o false vira "" e `is_admin = ''` nao
            // apanha cliente nenhum. No closure o false segue como binding.
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')
                ->where(fn (Builder $query) => $query->where('is_admin', false))
                ->whereNull('staff_role')],
            'customer_name' => ['required', 'string', 'max:120'],
            // O canal `manual` e a venda em maos: o cliente esta a frente, leva
            // a peca e nao ha nada para lhe enviar. Nos outros canais o email e
            // como se acompanha a encomenda, e por isso continua obrigatorio.
            'email' => ['nullable', 'email', 'max:255', 'required_unless:sales_channel,manual'],
            'phone' => ['nullable', 'string', 'max:30'],
            'nif' => ['nullable', 'string', 'max:20'],

            'sales_channel' => ['required', Rule::in(Order::MANUAL_SALES_CHANNELS)],
            'external_order_reference' => ['nullable', 'string', 'max:100'],
            'payment_method' => ['required', Rule::in(Order::MANUAL_PAYMENT_METHODS)],
            'payment_status' => ['required', Rule::in(['pending', 'paid'])],

            'shipping_price' => ['required', 'numeric', 'min:0', 'max:9999.99'],
            'shipping_method_name' => ['nullable', 'string', 'max:120'],
            // Quem decide se serve e o OrderService, que conhece o subtotal.
            'promo_code' => ['nullable', 'string', 'max:40'],

            'line1' => ['nullable', 'string', 'max:190'],
            'line2' => ['nullable', 'string', 'max:190'],
            // A forma 1234-567 so em Portugal: um envio para fora (um pedido
            // de envio vindo do /finalizar) leva o codigo postal do pais.
            'postal_code' => ['nullable', 'string', 'max:20', Rule::when($this->shipsToPortugal(), ['regex:/^\d{4}-\d{3}$/'])],
            'city' => ['nullable', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'size:2'],

            'admin_note' => ['nullable', 'string', 'max:2000'],
            'send_confirmation' => ['boolean'],

            // Rascunho de onde esta encomenda saiu, para o controller o apagar
            // depois de a criar. Sem Rule::exists: um rascunho ja apagado
            // noutro separador nao e motivo para recusar a encomenda.
            'draft_id' => ['nullable', 'integer'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.variant_id' => ['nullable', 'integer', Rule::exists('variants', 'id')],
            'items.*.product_name' => ['nullable', 'string', 'max:120'],
            'items.*.variant_label' => ['nullable', 'string', 'max:120'],
            'items.*.sku' => ['nullable', 'string', 'max:60'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999.99'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.price_override_reason' => ['nullable', 'string', 'max:200'],
            // Uma linha livre leva o modo que vier; fora da lista ficava
            // gravada com um modo que o stock, o quadro de producao e os
            // prazos nao reconhecem.
            'items.*.fulfillment_mode' => ['nullable', 'string', Rule::in(Product::FULFILLMENT_MODES)],
            'items.*.vat_rate' => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /** Sem pais e Portugal, como o formulario o abre. */
    private function shipsToPortugal(): bool
    {
        $country = $this->input('country');

        return ! is_string($country) || $country === '' || strtoupper($country) === 'PT';
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach ($this->input('items', []) as $index => $item) {
                    $hasVariant = ! empty($item['variant_id']);

                    // Linha livre: sem variante, a descricao e a unica coisa
                    // que sobrevive na fatura e no quadro de producao.
                    if (! $hasVariant && blank($item['product_name'] ?? null)) {
                        $validator->errors()->add(
                            "items.{$index}.product_name",
                            'Escolhe uma variante ou escreve a descrição do artigo.',
                        );
                    }

                    $variant = $hasVariant
                        ? Variant::query()->with('product')->find((int) $item['variant_id'])
                        : null;

                    // A variante de um produto apagado continua a existir por
                    // id — o seletor ja nao a mostra, mas um rascunho de
                    // encomenda guardado antes ainda a traz.
                    if ($variant !== null && $variant->product->trashed()) {
                        $validator->errors()->add(
                            "items.{$index}.variant_id",
                            'Este produto foi apagado. Recupera-o antes de o vender.',
                        );
                    }

                    // Preco alterado face ao catalogo exige justificacao —
                    // e o que permite auditar margens mais tarde.
                    if ($hasVariant && blank($item['price_override_reason'] ?? null)) {
                        $unitPriceCents = (int) round(((float) ($item['unit_price'] ?? 0)) * 100);

                        if ($variant !== null && $variant->price_cents !== $unitPriceCents) {
                            $validator->errors()->add(
                                "items.{$index}.price_override_reason",
                                'Indica o motivo do preço diferente do catálogo.',
                            );
                        }
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'A encomenda precisa de pelo menos um artigo.',
            'items.min' => 'A encomenda precisa de pelo menos um artigo.',
            'postal_code.regex' => 'O código postal tem de ter o formato 1234-567.',
            'email.required_unless' => 'Fora das vendas em mão, o email é como se acompanha a encomenda.',
        ];
    }
}
