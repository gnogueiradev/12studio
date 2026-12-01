<?php

namespace App\Email\Templates;

/**
 * Um email editavel do catalogo: os campos que o dono muda, as variaveis que
 * pode usar e o texto de hoje, que e o que sai sem gravacoes.
 */
final readonly class TemplateDefinition
{
    public const KIND_LINE = 'line';

    public const KIND_TEXT = 'text';

    /**
     * @param  string  $family  uma das constantes de App\Email\EmailFamily
     * @param  list<array{name: string, label: string, kind: 'line'|'text'}>  $fields
     * @param  array<string, array{label: string, example: string, fallback: string}>  $variables
     * @param  array<string, string>  $defaults
     */
    public function __construct(
        public string $key,
        public string $family,
        public string $label,
        public array $fields,
        public array $variables,
        public array $defaults,
    ) {}

    /** @return list<string> */
    public function fieldNames(): array
    {
        return array_column($this->fields, 'name');
    }

    public function hasField(string $name): bool
    {
        return in_array($name, $this->fieldNames(), true);
    }

    /** @return array<string, string> */
    public function fallbacks(): array
    {
        return array_map(fn (array $variable): string => $variable['fallback'], $this->variables);
    }
}
