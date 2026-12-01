<?php

namespace Tests\Feature\Email\Templates;

use App\Email\EmailFamily;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateCatalog;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateRevision;
use App\Models\User;
use App\Services\BrandSettings;
use App\Services\SettingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;
use Tests\TestCase;

class EmailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private function templates(): EmailTemplates
    {
        return app(EmailTemplates::class);
    }

    public function test_without_saves_the_catalog_text_is_used(): void
    {
        $definition = TemplateCatalog::get('order_shipped');

        $this->assertSame('order_shipped', $definition->key);
        $this->assertSame(EmailFamily::TRANSACTIONAL, $definition->family);
        $this->assertSame(['subject', 'intro', 'outro'], array_column($definition->fields, 'name'));
        $this->assertSame(['nome', 'encomenda', 'total', 'marca'], array_keys($definition->variables));
        $this->assertArrayHasKey('order_shipped', TemplateCatalog::all());

        $templates = $this->templates();

        $this->assertSame('A tua encomenda {{encomenda}} seguiu viagem', $templates->value('order_shipped', 'subject'));
        $this->assertSame('Olá {{nome}}, a encomenda **{{encomenda}}** já saiu daqui.', $templates->value('order_shipped', 'intro'));
        $this->assertSame("Obrigado,\n{{marca}}", $templates->value('order_shipped', 'outro'));

        $this->assertSame([
            'fields' => [
                'subject' => 'A tua encomenda {{encomenda}} seguiu viagem',
                'intro' => 'Olá {{nome}}, a encomenda **{{encomenda}}** já saiu daqui.',
                'outro' => "Obrigado,\n{{marca}}",
            ],
            'saved' => ['subject' => false, 'intro' => false, 'outro' => false],
            'version' => 0,
        ], $templates->state('order_shipped'));

        $this->expectException(InvalidArgumentException::class);
        TemplateCatalog::get('nao_existe');
    }

    public function test_saving_with_nothing_changed_writes_nothing(): void
    {
        $templates = $this->templates();

        // Nada gravado e nada para gravar: nem linha nem revisao.
        $state = $templates->saveLayered('order_shipped', [], 0, null);
        $this->assertSame(0, $state->version);
        $this->assertFalse($state->exists);
        $this->assertDatabaseCount('email_templates', 0);

        $templates->saveLayered('order_shipped', ['subject' => 'A caminho', 'intro' => ''], 0, null);

        // Os mesmos textos (o editor manda os campos ja gravados), ou nenhum.
        foreach ([[], ['subject' => 'A caminho'], ['subject' => ' A caminho ', 'intro' => null]] as $fields) {
            $same = $templates->saveLayered('order_shipped', $fields, 1, null);
            $this->assertSame(1, $same->version);
        }

        $template = EmailTemplate::query()->sole();
        $this->assertSame(1, $template->version);
        $this->assertSame(1, $template->revisions()->count());

        // Um campo vazio novo e uma mudanca.
        $this->assertSame(2, $templates->saveLayered('order_shipped', ['outro' => ''], 1, null)->version);
    }

    public function test_the_brand_fallback_comes_from_the_brand_settings(): void
    {
        app(SettingService::class)->set(BrandSettings::KEY_NAME, 'Loja Nova');

        $this->assertSame('Loja Nova', TemplateCatalog::get('order_shipped')->variables['marca']['fallback']);
    }

    public function test_a_locked_database_on_save_is_stale_not_a_500(): void
    {
        $templates = $this->templates();
        $templates->saveLayered('order_shipped', ['intro' => 'Primeira'], 0, null);

        // Outra escrita tem a BD presa (SQLite BUSY_SNAPSHOT) quando esta grava.
        $armed = true;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_starts_with($query, 'update "email_templates"')) {
                $armed = false;

                throw new QueryException('sqlite', $query, $bindings, new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
            }
        });

        try {
            $templates->saveLayered('order_shipped', ['intro' => 'Segunda'], 1, null);
            $this->fail('Devia recusar com a versão antiga.');
        } catch (StaleTemplateException $e) {
            $this->assertSame(StaleTemplateException::MESSAGE, $e->getMessage());
        }

        $this->assertFalse($armed);
        $this->assertSame('Primeira', $templates->value('order_shipped', 'intro'));
        $this->assertSame(1, EmailTemplate::query()->sole()->version);
        $this->assertSame(1, EmailTemplateRevision::query()->count());
    }

    public function test_an_unknown_field_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->templates()->value('order_shipped', 'xpto');
    }

    public function test_an_empty_saved_field_stays_empty_and_reset_brings_the_original_back(): void
    {
        $templates = $this->templates();
        $user = User::factory()->create();

        $saved = $templates->saveLayered('order_shipped', ['intro' => null, 'outro' => ''], 0, $user);

        $this->assertSame(1, $saved->version);
        $this->assertSame('layered', $saved->type);
        $this->assertSame($user->id, $saved->updated_by);
        $this->assertSame('', $templates->value('order_shipped', 'intro'));
        $this->assertSame('', $templates->value('order_shipped', 'outro'));
        $this->assertSame('A tua encomenda {{encomenda}} seguiu viagem', $templates->value('order_shipped', 'subject'));
        $this->assertSame(
            ['subject' => false, 'intro' => true, 'outro' => true],
            $templates->state('order_shipped')['saved'],
        );

        $templates->reset('order_shipped', 1, $user);

        $state = $templates->state('order_shipped');
        $this->assertSame(2, $state['version']);
        $this->assertSame(['subject' => false, 'intro' => false, 'outro' => false], $state['saved']);
        $this->assertSame('Olá {{nome}}, a encomenda **{{encomenda}}** já saiu daqui.', $templates->value('order_shipped', 'intro'));
        $this->assertSame([], EmailTemplate::query()->sole()->content);

        $revisions = EmailTemplateRevision::query()->orderBy('id')->get();
        $this->assertSame([1, 2], $revisions->pluck('version')->all());
        $this->assertSame(['intro' => '', 'outro' => ''], $revisions[0]->content);
        $this->assertSame([], $revisions[1]->content);
        $this->assertSame($user->id, $revisions[1]->user_id);
    }

    public function test_a_save_validates_variables_and_limits_per_field(): void
    {
        try {
            $this->templates()->saveLayered('order_shipped', [
                'subject' => '',
                'intro' => 'Olá {{xpto}}',
                'outro' => str_repeat('a', 2001),
            ], 0, null);
            $this->fail('Devia recusar.');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(['subject', 'intro', 'outro'], array_keys($e->errors()));
        }

        $this->templates()->saveLayered('order_shipped', [
            'subject' => str_repeat('a', 150),
            'outro' => str_repeat('a', 2000),
        ], 0, null);

        $this->assertSame(1, EmailTemplateRevision::query()->count());
        $this->assertDatabaseCount('email_templates', 1);
    }

    public function test_save_writes_a_revision_and_keeps_the_last_20(): void
    {
        $templates = $this->templates();

        for ($i = 1; $i <= 22; $i++) {
            $template = $templates->saveLayered('order_shipped', ['intro' => "Versão {$i}"], $i - 1, null);
            $this->assertSame($i, $template->version);
        }

        $this->assertSame(EmailTemplateRevision::KEEP, EmailTemplateRevision::query()->count());
        $this->assertSame(range(3, 22), EmailTemplateRevision::query()->orderBy('id')->pluck('version')->all());
        $this->assertSame(['intro' => 'Versão 22'], EmailTemplateRevision::query()->latest('id')->first()?->content);
        $this->assertSame('Versão 22', $templates->value('order_shipped', 'intro'));
    }

    public function test_later_saves_merge_into_the_saved_fields(): void
    {
        $templates = $this->templates();

        $templates->saveLayered('order_shipped', ['intro' => 'A'], 0, null);
        $templates->saveLayered('order_shipped', ['subject' => 'B {{encomenda}}', 'xpto' => 'ignorado'], 1, null);

        $this->assertSame(['intro' => 'A', 'subject' => 'B {{encomenda}}'], EmailTemplate::query()->sole()->content);
    }

    public function test_a_stale_version_is_refused_on_save_restore_and_reset(): void
    {
        $templates = $this->templates();
        $template = $templates->saveLayered('order_shipped', ['intro' => 'Primeira'], 0, null);
        $revision = $template->revisions()->firstOrFail();

        $attempts = [
            'save 0' => fn () => $templates->saveLayered('order_shipped', ['intro' => 'Outra'], 0, null),
            'save 2' => fn () => $templates->saveLayered('order_shipped', ['intro' => 'Outra'], 2, null),
            'restore 0' => fn () => $templates->restore($template, $revision, 0, null),
            'restore 3' => fn () => $templates->restore($template, $revision, 3, null),
            'reset 0' => fn () => $templates->reset('order_shipped', 0, null),
            'reset 2' => fn () => $templates->reset('order_shipped', 2, null),
        ];

        foreach ($attempts as $label => $attempt) {
            try {
                $attempt();
                $this->fail("Devia recusar: {$label}");
            } catch (StaleTemplateException $e) {
                $this->assertSame('Alguém gravou este template entretanto. Recarrega a página.', $e->getMessage(), $label);
            }
        }

        $this->assertSame(1, $template->fresh()?->version);
        $this->assertSame(['intro' => 'Primeira'], $template->fresh()?->content);
        $this->assertSame(1, EmailTemplateRevision::query()->count());
    }

    public function test_two_first_saves_race_and_the_second_is_stale(): void
    {
        $templates = $this->templates();

        // As duas abas leem "nada gravado".
        $this->assertSame(0, $templates->state('order_shipped')['version']);

        // A outra aba grava primeiro.
        DB::table('email_templates')->insert([
            'key' => 'order_shipped',
            'type' => 'layered',
            'content' => json_encode(['intro' => 'Da outra aba']),
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $templates->saveLayered('order_shipped', ['intro' => 'Desta aba'], 0, null);
            $this->fail('Devia recusar a segunda primeira gravação.');
        } catch (StaleTemplateException) {
            // esperado
        }

        $this->assertSame('Da outra aba', $templates->value('order_shipped', 'intro'));
        $this->assertSame(1, EmailTemplate::query()->sole()->version);
        $this->assertSame(0, EmailTemplateRevision::query()->count());
    }

    public function test_restore_brings_a_revision_back_as_a_new_version(): void
    {
        $templates = $this->templates();
        $template = $templates->saveLayered('order_shipped', ['intro' => 'X'], 0, null);
        $first = $template->revisions()->firstOrFail();
        $templates->saveLayered('order_shipped', ['intro' => 'Y', 'outro' => 'Z'], 1, null);

        $restored = $templates->restore($template, $first, 2, null);

        $this->assertSame(3, $restored->version);
        $this->assertSame(['intro' => 'X'], $restored->content);
        $this->assertSame("Obrigado,\n{{marca}}", $templates->value('order_shipped', 'outro'));
        $this->assertSame(3, EmailTemplateRevision::query()->count());
    }

    public function test_restore_refuses_a_revision_of_another_template(): void
    {
        $templates = $this->templates();
        $layered = $templates->saveLayered('order_shipped', ['intro' => 'X'], 0, null);
        $model = $templates->saveBlocks(null, 'Natal', null, null, [['type' => 'heading', 'text' => 'Olá']], 0, null);
        $foreign = $model->revisions()->firstOrFail();

        try {
            $templates->restore($layered, $foreign, 1, null);
            $this->fail('Devia recusar uma revisão de outro template.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('revision', $e->errors());
        }

        $this->assertSame(1, $layered->fresh()?->version);
        $this->assertSame(['intro' => 'X'], $layered->fresh()?->content);
        $this->assertSame(2, EmailTemplateRevision::query()->count());
    }

    public function test_block_templates_reuse_newsletter_section_rules(): void
    {
        $templates = $this->templates();

        try {
            $templates->saveBlocks(null, '', str_repeat('a', 151), str_repeat('a', 151), [
                ['type' => 'heading', 'text' => ''],
                ['type' => 'xpto'],
            ], 0, null);
            $this->fail('Devia recusar.');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(
                ['name', 'subject', 'preheader', 'sections.0.text', 'sections.1.type'],
                array_keys($e->errors()),
            );
        }

        $this->assertDatabaseCount('email_templates', 0);

        $user = User::factory()->create();
        $model = $templates->saveBlocks(null, ' Natal ', ' ', '', [
            ['type' => 'heading', 'text' => ' <i>Olá</i> '],
        ], 0, $user);

        $this->assertNull($model->key);
        $this->assertSame('blocks', $model->type);
        $this->assertSame('Natal', $model->name);
        $this->assertNull($model->subject);
        $this->assertNull($model->preheader);
        $this->assertSame(['sections' => [['type' => 'heading', 'text' => 'Olá']]], $model->content);
        $this->assertSame(1, $model->version);

        $updated = $templates->saveBlocks($model, 'Natal 2026', 'Boas festas', 'Até já', [], 1, $user);

        $this->assertSame(2, $updated->version);
        $this->assertSame('Boas festas', $updated->subject);
        $this->assertSame(['sections' => []], $updated->content);

        $revision = $updated->revisions()->firstOrFail();
        $this->assertSame(2, $revision->version);
        $this->assertSame('Boas festas', $revision->subject);
        $this->assertSame('Até já', $revision->preheader);

        $this->expectException(StaleTemplateException::class);
        $templates->saveBlocks($updated, 'Natal', null, null, [], 1, $user);
    }
}
