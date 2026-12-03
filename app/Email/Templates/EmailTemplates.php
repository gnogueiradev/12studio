<?php

namespace App\Email\Templates;

use App\Email\Locale\MailLocale;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateRevision;
use App\Models\User;
use App\Newsletter\NewsletterSections;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;

/**
 * Le e grava os templates. Sem cache em memoria: o worker da fila vive muito
 * tempo e tem de ver sempre o que esta na BD.
 *
 * Cada escrita leva a `version` que se leu (0 se nada estava gravado) e corre
 * numa transacao: um `update ... where version = ?` (0 linhas = versao antiga)
 * ou, na primeira gravacao, um `insert` cuja chave unica apanha a corrida de
 * duas abas; depois a revisao e o corte nas ultimas 20. A BD presa por outra
 * escrita conta tambem como versao antiga.
 *
 * Os textos do catalogo guardam-se por lingua: uma linha por `(key, locale)`,
 * cada uma com a sua versao e as suas revisoes. Gravar o portugues nao muda o
 * ingles. Sem nada gravado numa lingua, o texto e o dessa lingua no
 * `lang/{locale}/emails.php` (o portugues fica no catalogo) e, na falta dele,
 * o portugues. Os modelos de newsletter (`blocks`) ficam em portugues.
 */
class EmailTemplates
{
    use DetectsConcurrencyErrors;

    public const MAX_LINE = 150;

    public const MAX_TEXT = 2000;

    public const MAX_NAME = 80;

    public const MAX_PREHEADER = 150;

    /** Os modelos de newsletter nao tem lingua: ficam na de omissao. */
    private const BLOCKS_LOCALE = 'pt';

    /** O texto gravado do campo nesta lingua, ou o por omissao dela se o campo nunca foi gravado (ou foi reposto). */
    public function value(string $key, string $field, string $locale = 'pt'): string
    {
        $definition = $this->definition($key, $field);
        $content = $this->find($key, $locale)->content ?? [];

        return array_key_exists($field, $content)
            ? (string) $content[$field]
            : TemplateCatalog::defaultText($definition, $field, $locale);
    }

    /**
     * @return array{fields: array<string, string>, saved: array<string, bool>, version: int, layout: list<array<string, mixed>>|null}
     */
    public function state(string $key, string $locale = 'pt'): array
    {
        $definition = TemplateCatalog::get($key);
        $template = $this->find($key, $locale);
        $content = $template->content ?? [];
        $fields = [];
        $saved = [];

        foreach ($definition->fieldNames() as $name) {
            $saved[$name] = array_key_exists($name, $content);
            $fields[$name] = $saved[$name] ? (string) $content[$name] : TemplateCatalog::defaultText($definition, $name, $locale);
        }

        $layout = $content['layout'] ?? null;

        return [
            'fields' => $fields,
            'saved' => $saved,
            'version' => $template->version ?? 0,
            'layout' => is_array($layout) ? array_values($layout) : null,
        ];
    }

    /**
     * Grava os campos dados, so nesta lingua; os outros ficam como estavam
     * (gravados ou por omissao). Um campo vazio (ou null) fica gravado vazio. Sem nada a mudar
     * nao escreve: devolve o que esta gravado (versao 0, por gravar, se nada).
     *
     * Com `$replaceLayout`, o `$layout` (ja limpo pelo `TemplateLayouts::clean`;
     * null tira-o) entra na mesma versao que os campos. Sem ele, o layout
     * gravado fica como esta.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array<string, mixed>>|null  $layout
     *
     * @throws ValidationException
     * @throws StaleTemplateException
     * @throws InvalidArgumentException uma lingua que o config nao conhece
     */
    public function saveLayered(string $key, array $fields, int $expectedVersion, ?User $by, string $locale = 'pt', ?array $layout = null, bool $replaceLayout = false): EmailTemplate
    {
        $this->assertKnownLocale($locale);
        $clean = $this->cleanLayered($key, $fields);

        if ($replaceLayout && $layout !== null && ! TemplateLayouts::supports($key)) {
            throw ValidationException::withMessages(['layout' => 'Este template não aceita layout.']);
        }

        $current = $this->find($key, $locale);
        $content = $current->content ?? [];
        $merged = $this->withLayout(array_merge($content, $clean), $layout, $replaceLayout);

        // Nada muda (nenhum campo nem layout, ou os mesmos valores ja gravados):
        // nem linha nova, nem revisao, nem versao.
        if ($current === null ? ($clean === [] && ! ($replaceLayout && $layout !== null)) : $merged === $content) {
            return $current ?? (new EmailTemplate)->forceFill([
                'key' => $key,
                'locale' => $locale,
                'type' => EmailTemplate::TYPE_LAYERED,
                'version' => 0,
                'content' => [],
            ]);
        }

        return $this->write(
            null,
            $key,
            $locale,
            EmailTemplate::TYPE_LAYERED,
            $expectedVersion,
            fn (?EmailTemplate $current): array => ['content' => $this->withLayout(array_merge($current->content ?? [], $clean), $layout, $replaceLayout)],
            $by,
        );
    }

    /**
     * Poe o layout no conteudo, ou tira-o (null); sem `$replace` nao mexe.
     *
     * @param  array<string, mixed>  $content
     * @param  list<array<string, mixed>>|null  $layout
     * @return array<string, mixed>
     */
    private function withLayout(array $content, ?array $layout, bool $replace): array
    {
        if (! $replace) {
            return $content;
        }

        if ($layout === null) {
            unset($content['layout']);
        } else {
            $content['layout'] = $layout;
        }

        return $content;
    }

    /**
     * Cria (`$template` null) ou muda um modelo de newsletter.
     *
     * @param  array<mixed>  $sections
     *
     * @throws ValidationException
     * @throws StaleTemplateException
     */
    public function saveBlocks(?EmailTemplate $template, string $name, ?string $subject, ?string $preheader, array $sections, int $expectedVersion, ?User $by): EmailTemplate
    {
        if ($template !== null && $template->type !== EmailTemplate::TYPE_BLOCKS) {
            throw new InvalidArgumentException('Este template não é um modelo de newsletter.');
        }

        $errors = [];
        $name = trim($name);
        $subject = trim((string) $subject);
        $preheader = trim((string) $preheader);

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            $errors['name'] = 'O nome do modelo tem de ter entre 1 e '.self::MAX_NAME.' caracteres.';
        }

        if (mb_strlen($subject) > self::MAX_LINE) {
            $errors['subject'] = 'O assunto tem no máximo '.self::MAX_LINE.' caracteres.';
        }

        if (mb_strlen($preheader) > self::MAX_PREHEADER) {
            $errors['preheader'] = 'O pré-cabeçalho tem no máximo '.self::MAX_PREHEADER.' caracteres.';
        }

        try {
            $sections = NewsletterSections::clean($sections);
        } catch (ValidationException $e) {
            $errors += array_map(fn (array $messages): string => (string) $messages[0], $e->errors());
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $attributes = [
            'name' => $name,
            'subject' => $subject === '' ? null : $subject,
            'preheader' => $preheader === '' ? null : $preheader,
            'content' => ['sections' => $sections],
        ];

        return $this->write($template, null, self::BLOCKS_LOCALE, EmailTemplate::TYPE_BLOCKS, $expectedVersion, fn (): array => $attributes, $by);
    }

    /**
     * Volta a uma revisao, como uma gravacao nova (com a sua propria revisao).
     * `$locale` e a lingua que quem pede esta a ver: um template de outra
     * lingua recusa-se, como uma revisao de outro template.
     *
     * @throws ValidationException
     * @throws StaleTemplateException
     */
    public function restore(EmailTemplate $t, EmailTemplateRevision $r, int $expectedVersion, ?User $by, string $locale = 'pt'): EmailTemplate
    {
        if ($r->email_template_id !== $t->id) {
            throw ValidationException::withMessages(['revision' => 'Esta versão não é deste template.']);
        }

        if ($t->locale !== $locale) {
            throw ValidationException::withMessages(['revision' => 'Esta versão não é desta língua.']);
        }

        if ($t->type === EmailTemplate::TYPE_BLOCKS) {
            // De novo pelas regras: uma imagem ou um produto pode ter saido.
            $sections = $r->content['sections'] ?? [];
            $attributes = [
                'subject' => $r->subject,
                'preheader' => $r->preheader,
                'content' => ['sections' => NewsletterSections::clean(is_array($sections) ? $sections : [])],
            ];
        } else {
            $names = TemplateCatalog::get((string) $t->key)->fieldNames();
            $content = array_map(
                fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
                array_intersect_key($r->content, array_flip($names)),
            );

            // O layout vai com a revisao (de novo pelas regras); sem ele na
            // revisao, o atual sai.
            $layout = $r->content['layout'] ?? null;

            if (is_array($layout) && TemplateLayouts::supports((string) $t->key)) {
                $content['layout'] = TemplateLayouts::clean((string) $t->key, $layout);
            }

            $attributes = ['content' => $content];
        }

        return $this->write($t, $t->key, $t->locale, $t->type, $expectedVersion, fn (): array => $attributes, $by);
    }

    /**
     * "Repor o original", so nesta lingua: os campos saem das gravacoes e o
     * texto volta a ser o por omissao (com as correcoes que la entrarem
     * depois).
     *
     * @throws StaleTemplateException
     * @throws InvalidArgumentException uma lingua que o config nao conhece
     */
    public function reset(string $key, int $expectedVersion, ?User $by, string $locale = 'pt'): void
    {
        $this->assertKnownLocale($locale);
        $names = array_flip(TemplateCatalog::get($key)->fieldNames());

        if ($expectedVersion === 0) {
            // Nada gravado, nada a repor; se entretanto alguem gravou, avisa.
            if ($this->find($key, $locale) !== null) {
                throw new StaleTemplateException;
            }

            return;
        }

        $this->write(
            null,
            $key,
            $locale,
            EmailTemplate::TYPE_LAYERED,
            $expectedVersion,
            fn (?EmailTemplate $current): array => ['content' => array_diff_key($current->content ?? [], $names)],
            $by,
        );
    }

    /**
     * "Repor o layout", so nesta lingua: sai o layout e os textos ficam. Sem
     * layout gravado nao cria versao.
     *
     * @throws StaleTemplateException
     * @throws InvalidArgumentException uma lingua que o config nao conhece
     */
    public function resetLayout(string $key, int $expectedVersion, ?User $by, string $locale = 'pt'): void
    {
        $this->assertKnownLocale($locale);
        $current = $this->find($key, $locale);

        if ($expectedVersion === 0) {
            if ($current !== null) {
                throw new StaleTemplateException;
            }

            return;
        }

        if ($current === null || $current->version !== $expectedVersion) {
            throw new StaleTemplateException;
        }

        if (! array_key_exists('layout', $current->content ?? [])) {
            return;
        }

        $this->write(
            null,
            $key,
            $locale,
            EmailTemplate::TYPE_LAYERED,
            $expectedVersion,
            fn (?EmailTemplate $current): array => ['content' => array_diff_key($current->content ?? [], ['layout' => true])],
            $by,
        );
    }

    /** A linha gravada desta lingua (cada lingua tem a sua). */
    public function find(string $key, string $locale = 'pt'): ?EmailTemplate
    {
        return EmailTemplate::query()->where('key', $key)->where('locale', $locale)->first();
    }

    /** So se grava numa lingua que o config conhece. */
    private function assertKnownLocale(string $locale): void
    {
        if (! MailLocale::isKnown($locale)) {
            throw new InvalidArgumentException("Língua desconhecida: {$locale}");
        }
    }

    private function definition(string $key, string $field): TemplateDefinition
    {
        $definition = TemplateCatalog::get($key);

        if (! $definition->hasField($field)) {
            throw new InvalidArgumentException("O template {$key} não tem o campo {$field}.");
        }

        return $definition;
    }

    /**
     * Os campos dados, validados e limpos como na gravacao. So os que vieram
     * (`['intro' => '']` nao e o mesmo que `[]`), pela ordem do catalogo; os
     * nomes que o template nao tem ficam de fora.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public function cleanLayered(string $key, array $fields): array
    {
        $definition = TemplateCatalog::get($key);
        $clean = [];
        $errors = [];
        $allowed = array_keys($definition->variables);

        foreach ($definition->fields as $field) {
            $name = $field['name'];

            if (! array_key_exists($name, $fields)) {
                continue;
            }

            $value = $fields[$name];

            if ($value !== null && ! is_scalar($value)) {
                $errors[$name] = 'Este campo tem de ser texto.';

                continue;
            }

            // O ConvertEmptyStringsToNull faz do campo apagado um null: e o vazio do dono.
            $value = (string) $value;

            if ($field['kind'] === TemplateDefinition::KIND_LINE) {
                $value = trim($value);

                if ($value === '' || mb_strlen($value) > self::MAX_LINE) {
                    $errors[$name] = "{$field['label']}: tem de ter entre 1 e ".self::MAX_LINE.' caracteres.';

                    continue;
                }
            } elseif (mb_strlen($value) > self::MAX_TEXT) {
                $errors[$name] = "{$field['label']}: tem no máximo ".self::MAX_TEXT.' caracteres.';

                continue;
            }

            try {
                TemplateText::validate($value, $allowed, $name);
            } catch (ValidationException $e) {
                $errors[$name] = (string) $e->errors()[$name][0];

                continue;
            }

            $clean[$name] = $value;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * @param  Closure(?EmailTemplate): array<string, mixed>  $changes
     *
     * @throws StaleTemplateException
     */
    private function write(?EmailTemplate $template, ?string $key, string $locale, string $type, int $expectedVersion, Closure $changes, ?User $by): EmailTemplate
    {
        try {
            return DB::transaction(function () use ($template, $key, $locale, $type, $expectedVersion, $changes, $by): EmailTemplate {
                if ($expectedVersion === 0) {
                    // Quem leu "nada gravado" so pode criar. Se outra aba criou
                    // primeiro (nesta lingua), a chave unica `(key, locale)`
                    // recusa o insert.
                    if ($template !== null) {
                        throw new StaleTemplateException;
                    }

                    $current = EmailTemplate::query()->create([
                        ...$changes(null),
                        'key' => $key,
                        'locale' => $locale,
                        'type' => $type,
                        'version' => 1,
                        'updated_by' => $by?->id,
                    ]);
                } else {
                    $current = $template !== null
                        ? EmailTemplate::query()->find($template->id)
                        : ($key !== null ? $this->find($key, $locale) : null);

                    if ($current === null || $current->version !== $expectedVersion) {
                        throw new StaleTemplateException;
                    }

                    $current->forceFill([
                        ...$changes($current),
                        'version' => $expectedVersion + 1,
                        'updated_by' => $by?->id,
                    ]);

                    $updated = EmailTemplate::query()
                        ->whereKey($current->id)
                        ->where('version', $expectedVersion)
                        ->update($current->getDirty());

                    if ($updated !== 1) {
                        throw new StaleTemplateException;
                    }

                    $current = $current->fresh() ?? throw new StaleTemplateException;
                }

                $current->revisions()->create([
                    'version' => $current->version,
                    'subject' => $current->subject,
                    'preheader' => $current->preheader,
                    'content' => $current->content,
                    'user_id' => $by?->id,
                    'created_at' => Carbon::now(),
                ]);

                $keep = $current->revisions()->limit(EmailTemplateRevision::KEEP)->pluck('id');
                $current->revisions()->getQuery()->whereNotIn('id', $keep)->delete();

                return $current;
            });
        } catch (UniqueConstraintViolationException) {
            throw new StaleTemplateException;
        } catch (PDOException $e) {
            // A BD presa por outra escrita (SQLite BUSY_SNAPSHOT, "database is
            // locked") e outra gravacao ao mesmo tempo: o dono recarrega, nao
            // ve um 500. Dentro de outra transacao chega como DeadlockException,
            // que tambem e uma PDOException.
            if ($this->causedByConcurrencyError($e)) {
                throw new StaleTemplateException;
            }

            throw $e;
        }
    }
}
