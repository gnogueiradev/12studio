<?php

namespace App\Email\Templates;

use App\Email\EmailFamily;
use App\Services\BrandSettings;
use InvalidArgumentException;

/**
 * O que se pode editar em cada email. O texto por omissao reproduz byte a
 * byte o de hoje: sem gravacoes, nada muda. Vive no codigo (e nao na BD) para
 * que uma correcao aqui chegue a quem nunca gravou o campo, ou o repos.
 */
final class TemplateCatalog
{
    /**
     * @return array<string, TemplateDefinition>
     */
    public static function all(): array
    {
        $brand = app(BrandSettings::class)->name();
        $order = [
            'encomenda' => self::variable('Número da encomenda', '2026-0042'),
            'total' => self::variable('Total da encomenda', '42,50 €'),
            'marca' => self::variable('Nome da loja', '12studio', $brand),
        ];
        $customer = ['nome' => self::variable('Nome do cliente', 'Ana Silva', 'cliente')];

        $definitions = [
            new TemplateDefinition(
                key: 'order_confirmation',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda registada',
                fields: [
                    ['name' => 'subject', 'label' => 'Assunto', 'kind' => TemplateDefinition::KIND_LINE],
                    ['name' => 'subject_multibanco', 'label' => 'Assunto (por pagar no Multibanco)', 'kind' => TemplateDefinition::KIND_LINE],
                    ['name' => 'intro', 'label' => 'Introdução', 'kind' => TemplateDefinition::KIND_TEXT],
                    ['name' => 'outro', 'label' => 'Fecho', 'kind' => TemplateDefinition::KIND_TEXT],
                ],
                // Sem nome: numa compra sem conta e o que quem comprou
                // escreveu, e o email pode nao ser o dele (reverificacao de
                // 2026-11-28). O painel Multibanco fica fixo no Blade.
                variables: $order,
                defaults: [
                    'subject' => 'Encomenda {{encomenda}} confirmada',
                    'subject_multibanco' => 'Encomenda {{encomenda}}: falta o pagamento',
                    'intro' => 'Olá, registámos a encomenda **{{encomenda}}**.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'order_payment_received',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Pagamento recebido',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'Pagamento recebido: encomenda {{encomenda}}',
                    'intro' => "Olá {{nome}}, o pagamento da encomenda **{{encomenda}}** ({{total}}) chegou.\n\nJá estamos a preparar tudo. Avisamos-te quando a encomenda seguir.",
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
            new TemplateDefinition(
                key: 'order_shipped',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda enviada',
                fields: self::layeredFields(),
                variables: $customer + $order,
                defaults: [
                    'subject' => 'A tua encomenda {{encomenda}} seguiu viagem',
                    'intro' => 'Olá {{nome}}, a encomenda **{{encomenda}}** já saiu daqui.',
                    'outro' => "Obrigado,\n{{marca}}",
                ],
            ),
        ];

        $all = [];

        foreach ($definitions as $definition) {
            $all[$definition->key] = $definition;
        }

        return $all;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function get(string $key): TemplateDefinition
    {
        return self::all()[$key] ?? throw new InvalidArgumentException("Template desconhecido: {$key}");
    }

    /**
     * O assunto, a introducao e o fecho dos transacionais por camadas.
     *
     * @return list<array{name: string, label: string, kind: 'line'|'text'}>
     */
    private static function layeredFields(): array
    {
        return [
            ['name' => 'subject', 'label' => 'Assunto', 'kind' => TemplateDefinition::KIND_LINE],
            ['name' => 'intro', 'label' => 'Introdução', 'kind' => TemplateDefinition::KIND_TEXT],
            ['name' => 'outro', 'label' => 'Fecho', 'kind' => TemplateDefinition::KIND_TEXT],
        ];
    }

    /**
     * @return array{label: string, example: string, fallback: string}
     */
    private static function variable(string $label, string $example, string $fallback = ''): array
    {
        return ['label' => $label, 'example' => $example, 'fallback' => $fallback];
    }
}
