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
        $definitions = [
            new TemplateDefinition(
                key: 'order_shipped',
                family: EmailFamily::TRANSACTIONAL,
                label: 'Encomenda enviada',
                fields: self::layeredFields(),
                variables: [
                    'nome' => self::variable('Nome do cliente', 'Ana Silva', 'cliente'),
                    'encomenda' => self::variable('Número da encomenda', '2026-0042'),
                    'total' => self::variable('Total da encomenda', '42,50 €'),
                    'marca' => self::variable('Nome da loja', '12studio', app(BrandSettings::class)->name()),
                ],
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
