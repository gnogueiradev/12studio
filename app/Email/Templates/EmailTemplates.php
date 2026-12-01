<?php

namespace App\Email\Templates;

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
 */
class EmailTemplates
{
    use DetectsConcurrencyErrors;

    public const MAX_LINE = 150;

    public const MAX_TEXT = 2000;

    public const MAX_NAME = 80;

    public const MAX_PREHEADER = 150;

    /** O texto gravado do campo, ou o do catalogo se o campo nunca foi gravado (ou foi reposto). */
    public function value(string $key, string $field): string
    {
        $definition = $this->definition($key, $field);
        $content = $this->find($key)->content ?? [];

        return array_key_exists($field, $content)
            ? (string) $content[$field]
            : $definition->defaults[$field] ?? '';
    }

    /**
     * @return array{fields: array<string, string>, saved: array<string, bool>, version: int}
     */
    public function state(string $key): array
    {
        $definition = TemplateCatalog::get($key);
        $template = $this->find($key);
        $content = $template->content ?? [];
        $fields = [];
        $saved = [];

        foreach ($definition->fieldNames() as $name) {
            $saved[$name] = array_key_exists($name, $content);
            $fields[$name] = $saved[$name] ? (string) $content[$name] : $definition->defaults[$name] ?? '';
        }

        return ['fields' => $fields, 'saved' => $saved, 'version' => $template->version ?? 0];
    }

    /**
     * Grava os campos dados; os outros ficam como estavam (gravados ou do
     * catalogo). Um campo vazio (ou null) fica gravado vazio. Sem nada a mudar
     * nao escreve: devolve o que esta gravado (versao 0, por gravar, se nada).
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     * @throws StaleTemplateException
     */
    public function saveLayered(string $key, array $fields, int $expectedVersion, ?User $by): EmailTemplate
    {
        $clean = $this->cleanLayered($key, $fields);
        $current = $this->find($key);
        $content = $current->content ?? [];

        // Nada muda (nenhum campo, ou os mesmos textos ja gravados): nem linha
        // nova, nem revisao, nem versao.
        if ($clean === [] || ($current !== null && array_merge($content, $clean) === $content)) {
            return $current ?? (new EmailTemplate)->forceFill([
                'key' => $key,
                'type' => EmailTemplate::TYPE_LAYERED,
                'version' => 0,
                'content' => [],
            ]);
        }

        return $this->write(
            null,
            $key,
            EmailTemplate::TYPE_LAYERED,
            $expectedVersion,
            fn (?EmailTemplate $current): array => ['content' => array_merge($current->content ?? [], $clean)],
            $by,
        );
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

        return $this->write($template, null, EmailTemplate::TYPE_BLOCKS, $expectedVersion, fn (): array => $attributes, $by);
    }

    /**
     * Volta a uma revisao, como uma gravacao nova (com a sua propria revisao).
     *
     * @throws ValidationException
     * @throws StaleTemplateException
     */
    public function restore(EmailTemplate $t, EmailTemplateRevision $r, int $expectedVersion, ?User $by): EmailTemplate
    {
        if ($r->email_template_id !== $t->id) {
            throw ValidationException::withMessages(['revision' => 'Esta versão não é deste template.']);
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
            $attributes = ['content' => array_map(
                fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
                array_intersect_key($r->content, array_flip($names)),
            )];
        }

        return $this->write($t, $t->key, $t->type, $expectedVersion, fn (): array => $attributes, $by);
    }

    /**
     * "Repor o original": os campos saem das gravacoes e o texto volta a ser o
     * do catalogo (com as correcoes que la entrarem depois).
     *
     * @throws StaleTemplateException
     */
    public function reset(string $key, int $expectedVersion, ?User $by): void
    {
        $names = array_flip(TemplateCatalog::get($key)->fieldNames());

        if ($expectedVersion === 0) {
            // Nada gravado, nada a repor; se entretanto alguem gravou, avisa.
            if ($this->find($key) !== null) {
                throw new StaleTemplateException;
            }

            return;
        }

        $this->write(
            null,
            $key,
            EmailTemplate::TYPE_LAYERED,
            $expectedVersion,
            fn (?EmailTemplate $current): array => ['content' => array_diff_key($current->content ?? [], $names)],
            $by,
        );
    }

    private function find(string $key): ?EmailTemplate
    {
        return EmailTemplate::query()->where('key', $key)->first();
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
    private function write(?EmailTemplate $template, ?string $key, string $type, int $expectedVersion, Closure $changes, ?User $by): EmailTemplate
    {
        try {
            return DB::transaction(function () use ($template, $key, $type, $expectedVersion, $changes, $by): EmailTemplate {
                if ($expectedVersion === 0) {
                    // Quem leu "nada gravado" so pode criar. Se outra aba criou
                    // primeiro, a chave unica recusa o insert.
                    if ($template !== null) {
                        throw new StaleTemplateException;
                    }

                    $current = EmailTemplate::query()->create([
                        ...$changes(null),
                        'key' => $key,
                        'type' => $type,
                        'version' => 1,
                        'updated_by' => $by?->id,
                    ]);
                } else {
                    $current = $template !== null
                        ? EmailTemplate::query()->find($template->id)
                        : ($key !== null ? $this->find($key) : null);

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
