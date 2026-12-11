/**
 * Os templates dos emails (`App\Email\Templates`): a lista, o editor e o
 * "ver como".
 */

/** Uma linha da lista: um email do catálogo. */
export type TemplateRow = {
    key: string;
    label: string;
    family: string;
    /** Há pelo menos um campo ou um layout gravado; sem isso é o original. */
    changed: boolean;
    changedAt: string | null;
    /** Null quando a conta saiu, ou quando foi o MCP sem conta. */
    changedBy: string | null;
    /** Os códigos das línguas com texto ou layout gravado (`pt`, `en`...). */
    languages: string[];
    /** Tem um layout próprio em alguma língua. */
    hasLayout: boolean;
};

/** Uma língua do seletor do editor: o português e as que a loja tem ligadas. */
export type TemplateLocale = {
    value: string;
    label: string;
};

/** Um modelo de newsletter (EmailTemplate do tipo `blocks`). */
export type NewsletterModelRow = {
    id: number;
    name: string;
    subject: string | null;
    updatedAt: string | null;
    updatedBy: string | null;
};

export type TemplateField = {
    name: string;
    label: string;
    /** `line`: uma linha (o assunto); `text`: parágrafos. */
    kind: 'line' | 'text';
};

export type TemplateVariable = {
    name: string;
    label: string;
    example: string;
};

export type TemplateDefinition = {
    key: string;
    label: string;
    family: string;
    fields: TemplateField[];
    variables: TemplateVariable[];
};

export type TemplateRevision = {
    id: number;
    version: number;
    createdAt: string | null;
    author: string | null;
    /** O layout desta versão difere do da anterior. */
    layoutChanged: boolean;
};

export type TemplateVariant = {
    value: string;
    label: string;
};

/** Um resultado da pesquisa do "ver como": a chave cifrada, nunca o email no URL. */
export type TemplateContactOption = {
    key: string;
    label: string;
};

/** Os limites do `App\Email\Templates\EmailTemplates`. */
export const MAX_LINE = 150;
export const MAX_TEXT = 2000;

/** As cores do `App\Services\EmailAppearance` (sempre #rrggbb). */
export type EmailAppearanceColor =
    | 'background'
    | 'card'
    | 'text'
    | 'heading'
    | 'link'
    | 'button'
    | 'button_text'
    | 'muted'
    | 'border';

/** O aspeto de todos os emails: cores, letra, cantos, topo e rodapé. */
export type EmailAppearanceValues = Record<EmailAppearanceColor, string> & {
    font: string;
    radius: string;
    header: string;
    footer_text: string;
};

export type EmailAppearanceOption = { value: string; label: string };

export type EmailAppearanceOptions = {
    colors: (EmailAppearanceOption & {
        value: EmailAppearanceColor;
        help: string;
    })[];
    fonts: EmailAppearanceOption[];
    radii: EmailAppearanceOption[];
    headers: EmailAppearanceOption[];
    footer_max: number;
    footer_max_lines: number;
};
