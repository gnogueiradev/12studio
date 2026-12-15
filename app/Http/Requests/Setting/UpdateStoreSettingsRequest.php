<?php

namespace App\Http\Requests\Setting;

use App\Http\Requests\AdminFormRequest;
use App\Services\StoreSettings;
use Closure;
use Illuminate\Validation\Rule;

class UpdateStoreSettingsRequest extends AdminFormRequest
{
    /**
     * As paginas das Definicoes (Estado, Montra, Promocoes) enviam so os campos
     * da sua parte, com a `section`; o resto vem do que esta gravado agora.
     * Mandar o formulario inteiro a partir das props nao chegava: o Inertia
     * repoe props velhas do historico no Back do browser, e gravar as
     * Promocoes a seguir voltava a fechar a loja aberta noutra pagina.
     *
     * Sem `section` (o MCP, um cliente antigo) nada se completa: o pedido vale
     * como veio, como sempre valeu.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->filled('section')) {
            return;
        }

        $this->replace($this->fillIn(app(StoreSettings::class)->toForm(), $this->all()));
    }

    /**
     * O array_replace_recursive() sem o defeito das listas: esse fundia os
     * `locales` indice a indice, e ['pt', 'fr'] por cima de ['pt', 'es', 'en',
     * 'fr'] dava ['pt', 'fr', 'en', 'fr'] — desligar um idioma nao o
     * desligava. Uma lista que vem no pedido substitui a gravada por inteiro;
     * so os grupos com chaves (`social`, `announcement`, `offers`) se fundem.
     *
     * @param  array<array-key, mixed>  $saved
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    private function fillIn(array $saved, array $sent): array
    {
        foreach ($sent as $key => $value) {
            $current = $saved[$key] ?? null;

            $saved[$key] = is_array($value) && is_array($current) && ! array_is_list($value) && ! array_is_list($current)
                ? $this->fillIn($current, $value)
                : $value;
        }

        return $saved;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'open' => ['required', 'boolean'],
            'shop' => ['required', Rule::in(StoreSettings::SHOP_MODES)],
            'contact_email' => ['nullable', 'string', 'email:rfc', 'max:120'],
            // Algarismos, espacos, hifens, parenteses e o "+" do indicativo —
            // vai num link tel: e tem de ser marcavel.
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9\s\-()]{6,}$/'],
            'address' => ['nullable', 'string', 'max:200'],
            'opening_hours' => ['nullable', 'string', 'max:120'],
            // Ate uma semana. "Respondemos normalmente em 0 horas" nao promete
            // nada que se cumpra.
            'response_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'social' => ['nullable', 'array'],
            'locales' => ['nullable', 'array'],
            'locales.*' => ['string', 'in:'.implode(',', array_keys((array) config('locales.available')))],
            'announcement' => ['nullable', 'array'],
            'announcement.enabled' => ['required_with:announcement', 'boolean'],
            'announcement.text' => ['nullable', 'array'],
            // Um caminho da propria montra ("/envios-e-devolucoes") ou um
            // endereco https. "//outro.site" e "/\outro.site" seriam lidos
            // pelo browser como outro dominio (o mesmo cuidado do StoreMenus).
            // Sem /i: "HTTPS://" passava aqui e o StoreSettings lia-o como um
            // caminho da montra.
            'announcement.link' => ['nullable', 'string', 'max:255', 'regex:#^(/(?![/\\\\])\S*|https://\S+)$#'],
            // As ofertas para voltar a comprar. O lembrete sai antes de o
            // codigo expirar, por isso cabe na validade.
            'offers' => ['nullable', 'array'],
            'offers.enabled' => ['required_with:offers', 'boolean'],
            'offers.percent' => ['required_with:offers', 'integer', 'min:1', 'max:50'],
            'offers.days_after_shipping' => ['required_with:offers', 'integer', 'min:1', 'max:120'],
            'offers.valid_days' => ['required_with:offers', 'integer', 'min:7', 'max:365'],
            'offers.reminder_days' => ['required_with:offers', 'integer', 'min:1', 'max:30', 'lt:offers.valid_days'],
            // A entrega em mao: ligada, precisa de pelo menos um codigo postal
            // (4 digitos = todo o prefixo, 7 = so esse).
            'hand_delivery' => ['nullable', 'array'],
            'hand_delivery.enabled' => ['required_with:hand_delivery', 'boolean'],
            'hand_delivery.postal_codes' => ['array', 'required_if_accepted:hand_delivery.enabled'],
            'hand_delivery.postal_codes.*' => ['string', 'regex:/^\d{4}(-\d{3})?$/'],
            // A pagina das Definicoes de onde veio o pedido, so para lhe
            // voltar. Nao se grava.
            'section' => ['nullable', 'in:estado,montra,promocoes'],
        ];

        foreach (array_keys((array) config('locales.available')) as $locale) {
            $rules["announcement.text.$locale"] = ['nullable', 'string', 'max:'.StoreSettings::ANNOUNCEMENT_MAX];
        }

        // Ligada, tem de ter pelo menos o portugues: e o que os outros idiomas
        // mostram quando estao vazios.
        $rules['announcement.text.'.config('locales.default')][] = 'required_if_accepted:announcement.enabled';

        foreach (StoreSettings::SOCIAL_NETWORKS as $network => [, $hosts]) {
            $rules["social.$network"] = [
                'nullable', 'string', 'max:255', 'url:https', $this->onHosts($hosts),
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [
            'open' => 'montra aberta',
            'shop' => 'compras na montra',
            'contact_email' => 'email de contacto',
            'phone' => 'telefone',
            'address' => 'morada',
            'opening_hours' => 'horário',
            'response_hours' => 'tempo de resposta',
            'locales' => 'idiomas',
            'locales.*' => 'idioma',
            'announcement.link' => 'link da faixa',
            'offers.enabled' => 'ofertas ligadas',
            'offers.percent' => 'desconto da oferta',
            'offers.days_after_shipping' => 'dias depois do envio',
            'offers.valid_days' => 'validade do código',
            'offers.reminder_days' => 'dias do lembrete',
            'hand_delivery.enabled' => 'entrega em mão ligada',
            'hand_delivery.postal_codes' => 'códigos postais da entrega em mão',
            'hand_delivery.postal_codes.*' => 'código postal da entrega em mão',
        ];

        foreach ((array) config('locales.available') as $locale => ['name' => $name]) {
            $attributes["announcement.text.$locale"] = "texto da faixa ($name)";
        }

        foreach (StoreSettings::SOCIAL_NETWORKS as $network => [$label]) {
            $attributes["social.$network"] = "link do $label";
        }

        return $attributes;
    }

    /**
     * O link tem de ser da rede do proprio campo (www. e subdominios incluidos).
     *
     * @param  array<int, string>  $hosts
     */
    private function onHosts(array $hosts): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($hosts): void {
            $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));

            foreach ($hosts as $allowed) {
                if ($host === $allowed || str_ends_with($host, ".$allowed")) {
                    return;
                }
            }

            $fail("O :attribute tem de ser um endereço de {$hosts[0]}.");
        };
    }
}
