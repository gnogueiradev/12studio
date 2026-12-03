<?php

namespace Tests\Feature\Email\Templates;

use App\Email\EmailFamily;
use App\Email\OutboxDelivery;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateCatalog;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderShippedMail;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateRevision;
use App\Models\Order;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Cada lingua tem o seu texto: o gravado dessa lingua, senao o do
 * `lang/{locale}/emails.php` (o portugues continua no catalogo), senao o
 * portugues. Gravar, repor e restaurar mexe so na linha `(key, locale)`.
 */
class LocalizedTemplatesTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const PT_SUBJECT = 'A tua encomenda {{encomenda}} seguiu viagem';

    private function templates(): EmailTemplates
    {
        return app(EmailTemplates::class);
    }

    public function test_english_defaults_come_from_the_lang_file(): void
    {
        $templates = $this->templates();

        $this->assertSame('Your order {{encomenda}} is on its way', $templates->value('order_shipped', 'subject', 'en'));
        $this->assertSame(__('emails.templates.order_shipped.intro', [], 'en'), $templates->value('order_shipped', 'intro', 'en'));

        $this->assertSame([
            'fields' => [
                'subject' => 'Your order {{encomenda}} is on its way',
                'intro' => (string) __('emails.templates.order_shipped.intro', [], 'en'),
                'outro' => "Thank you,\n{{marca}}",
            ],
            'saved' => ['subject' => false, 'intro' => false, 'outro' => false],
            'version' => 0,
            'layout' => null,
        ], $templates->state('order_shipped', 'en'));

        // O portugues continua a vir do catalogo, com ou sem a lingua dita.
        $this->assertSame(self::PT_SUBJECT, $templates->value('order_shipped', 'subject'));
        $this->assertSame(self::PT_SUBJECT, $templates->value('order_shipped', 'subject', 'pt'));
        $this->assertSame(TemplateCatalog::get('order_shipped')->defaults, $templates->state('order_shipped', 'pt')['fields']);
    }

    public function test_a_saved_portuguese_text_does_not_change_english(): void
    {
        $templates = $this->templates();
        $templates->saveLayered('order_shipped', ['subject' => 'A caminho'], 0, null);

        $this->assertSame('A caminho', $templates->value('order_shipped', 'subject'));
        $this->assertSame('Your order {{encomenda}} is on its way', $templates->value('order_shipped', 'subject', 'en'));

        $english = $templates->state('order_shipped', 'en');
        $this->assertSame(0, $english['version']);
        $this->assertSame(['subject' => false, 'intro' => false, 'outro' => false], $english['saved']);
        $this->assertSame('pt', EmailTemplate::query()->sole()->locale);
    }

    public function test_a_saved_english_text_is_used_only_for_english(): void
    {
        $templates = $this->templates();
        $saved = $templates->saveLayered('order_shipped', ['subject' => 'On its way: {{encomenda}}'], 0, null, 'en');

        $this->assertSame('en', $saved->locale);
        $this->assertSame(1, $saved->version);
        $this->assertSame('On its way: {{encomenda}}', $templates->value('order_shipped', 'subject', 'en'));
        $this->assertSame(['subject' => true, 'intro' => false, 'outro' => false], $templates->state('order_shipped', 'en')['saved']);

        // O portugues e o espanhol nao mudam, e o portugues nao tem nada gravado.
        $this->assertSame(self::PT_SUBJECT, $templates->value('order_shipped', 'subject'));
        $this->assertSame(__('emails.templates.order_shipped.subject', [], 'es'), $templates->value('order_shipped', 'subject', 'es'));
        $this->assertSame(0, $templates->state('order_shipped')['version']);

        // A primeira gravacao do portugues e outra linha, com a sua versao.
        $portuguese = $templates->saveLayered('order_shipped', ['subject' => 'A caminho'], 0, null);
        $this->assertSame('pt', $portuguese->locale);
        $this->assertSame(1, $portuguese->version);
        $this->assertSame(2, EmailTemplate::query()->count());
        $this->assertSame('On its way: {{encomenda}}', $templates->value('order_shipped', 'subject', 'en'));

        // Uma lingua que o config nao conhece nao se grava.
        try {
            $templates->saveLayered('order_shipped', ['subject' => 'X'], 0, null, 'de');
            $this->fail('Devia recusar uma língua desconhecida.');
        } catch (InvalidArgumentException) {
            // esperado
        }

        $this->assertSame(2, EmailTemplate::query()->count());
    }

    public function test_a_missing_translation_falls_back_to_portuguese_not_to_the_key(): void
    {
        // Tirados em runtime, so em frances: o assunto e a introducao. O
        // `fallback_locale` da app e `en`, e o ingles continua a ter o
        // assunto: o frances cai no portugues, nunca no ingles.
        $english = require lang_path('en/emails.php');
        $french = require lang_path('fr/emails.php');
        $french['templates']['order_shipped']['intro'] = '';
        unset($french['templates']['order_shipped']['subject']);

        $translator = app('translator');
        $this->assertInstanceOf(Translator::class, $translator);
        $translator->setLoaded(['*' => ['emails' => ['en' => $english, 'fr' => $french]]]);

        $templates = $this->templates();
        $portuguese = TemplateCatalog::get('order_shipped')->defaults;
        $englishSubject = $english['templates']['order_shipped']['subject'];

        $this->assertSame($englishSubject, $templates->value('order_shipped', 'subject', 'en'));
        $this->assertSame(self::PT_SUBJECT, $templates->value('order_shipped', 'subject', 'fr'));
        $this->assertSame($portuguese['intro'], $templates->value('order_shipped', 'intro', 'fr'));
        $this->assertSame([
            'subject' => self::PT_SUBJECT,
            'intro' => $portuguese['intro'],
            'outro' => $french['templates']['order_shipped']['outro'],
        ], $templates->state('order_shipped', 'fr')['fields']);

        // E no email: nunca um assunto vazio, nem a propria chave, nem o ingles.
        $order = Order::factory()->create(['order_number' => '2026-0042', 'status' => 'shipped']);
        $subject = (new OrderShippedMail($order))->locale('fr')->envelope()->subject;
        $this->assertSame('A tua encomenda 2026-0042 seguiu viagem', $subject);
        $this->assertSame('Your order 2026-0042 is on its way', (new OrderShippedMail($order))->locale('en')->envelope()->subject);
    }

    public function test_two_tabs_saving_english_at_once_still_conflict(): void
    {
        $templates = $this->templates();
        $templates->saveLayered('order_shipped', ['intro' => 'Em portugues'], 0, null);

        // As duas abas leem "nada gravado" em ingles (o portugues nao conta).
        $this->assertSame(0, $templates->state('order_shipped', 'en')['version']);

        // A outra aba grava primeiro.
        DB::table('email_templates')->insert([
            'key' => 'order_shipped',
            'locale' => 'en',
            'type' => 'layered',
            'content' => json_encode(['intro' => 'From the other tab']),
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([0, 2] as $version) {
            try {
                $templates->saveLayered('order_shipped', ['intro' => 'From this tab'], $version, null, 'en');
                $this->fail("Devia recusar a versão {$version}.");
            } catch (StaleTemplateException $e) {
                $this->assertSame(StaleTemplateException::MESSAGE, $e->getMessage());
            }
        }

        $this->assertSame('From the other tab', $templates->value('order_shipped', 'intro', 'en'));
        $this->assertSame('Em portugues', $templates->value('order_shipped', 'intro'));
        $this->assertSame(1, $templates->state('order_shipped')['version']);

        // Com a versao certa, grava so a linha inglesa.
        $this->assertSame(2, $templates->saveLayered('order_shipped', ['intro' => 'From this tab'], 1, null, 'en')->version);
        $this->assertSame('Em portugues', $templates->value('order_shipped', 'intro'));
    }

    public function test_revisions_and_restore_are_per_language(): void
    {
        $templates = $this->templates();
        $portuguese = $templates->saveLayered('order_shipped', ['intro' => 'PT 1'], 0, null);
        $english = $templates->saveLayered('order_shipped', ['intro' => 'EN 1'], 0, null, 'en');
        $templates->saveLayered('order_shipped', ['intro' => 'EN 2'], 1, null, 'en');

        $this->assertSame(1, $portuguese->revisions()->count());
        $this->assertSame([2, 1], $english->revisions()->pluck('version')->all());

        $first = $english->revisions()->where('version', 1)->firstOrFail();

        // Uma revisao portuguesa nao entra no ingles; o template ingles nao
        // se restaura pedido como portugues.
        foreach ([
            'outra linha' => fn () => $templates->restore($english, $portuguese->revisions()->firstOrFail(), 2, null, 'en'),
            'outra língua' => fn () => $templates->restore($english, $first, 2, null),
        ] as $label => $attempt) {
            try {
                $attempt();
                $this->fail("Devia recusar: {$label}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('revision', $e->errors(), $label);
            }
        }

        $restored = $templates->restore($english, $first, 2, null, 'en');

        $this->assertSame(3, $restored->version);
        $this->assertSame('EN 1', $templates->value('order_shipped', 'intro', 'en'));
        $this->assertSame('PT 1', $templates->value('order_shipped', 'intro'));
        $this->assertSame(1, $portuguese->fresh()?->version);

        // Repor o ingles deixa o portugues gravado.
        $templates->reset('order_shipped', 3, null, 'en');

        $this->assertSame(__('emails.templates.order_shipped.intro', [], 'en'), $templates->value('order_shipped', 'intro', 'en'));
        $this->assertSame(4, $templates->state('order_shipped', 'en')['version']);
        $this->assertSame('PT 1', $templates->value('order_shipped', 'intro'));

        // Em espanhol nada esta gravado: repor a versao 0 nao e uma corrida.
        $templates->reset('order_shipped', 0, null, 'es');

        $this->assertSame(4, EmailTemplateRevision::query()->where('email_template_id', $english->id)->count());
        $this->assertSame(1, EmailTemplateRevision::query()->where('email_template_id', $portuguese->id)->count());
    }

    public function test_the_mail_renders_the_template_in_its_locale(): void
    {
        $this->fakeStripe();
        $order = Order::factory()->create([
            'order_number' => '2026-0042',
            'status' => 'pending_payment',
            'payment_status' => 'pending',
            'payment_method' => 'bank_transfer',
            'stripe_payment_intent_id' => null,
        ]);

        $this->assertSame('Encomenda 2026-0042 confirmada', (new OrderConfirmationMail($order))->envelope()->subject);

        $english = (new OrderConfirmationMail($order))->locale('en');
        $this->assertSame('Order 2026-0042 confirmed', $english->envelope()->subject);
        // A moldura do Blade ainda e portuguesa (Tarefa 3); o template ja nao.
        $html = $english->render();
        $this->assertStringContainsString('Hello, we’ve received your order <strong', $html);
        $this->assertStringContainsString('2026-0042</strong>.</p>', $html);
        $this->assertStringContainsString("Thank you,<br>\n12studio", $html);
        $this->assertStringNotContainsString('registámos', $html);

        // O texto gravado em ingles, so no email em ingles.
        $this->templates()->saveLayered('order_confirmation', ['subject' => 'Thanks for order {{encomenda}}'], 0, null, 'en');

        $this->assertSame('Thanks for order 2026-0042', (new OrderConfirmationMail($order))->locale('en')->envelope()->subject);
        $this->assertSame('Pedido 2026-0042 confirmado', (new OrderConfirmationMail($order))->locale('es')->envelope()->subject);
        $this->assertSame('Encomenda 2026-0042 confirmada', (new OrderConfirmationMail($order))->envelope()->subject);
    }

    public function test_outbox_records_the_template_version_of_the_language_sent(): void
    {
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        $transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $transport);
        config([
            'mail.mailers.scripted' => ['transport' => 'scripted'],
            'mail.default' => 'scripted',
        ]);

        $order = Order::factory()->create([
            'order_number' => '2026-0042',
            'email' => 'ana@exemplo.pt',
            'status' => 'shipped',
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        $templates = $this->templates();
        $templates->saveLayered('order_shipped', ['subject' => 'A caminho'], 0, null);
        $templates->saveLayered('order_shipped', ['subject' => 'Ja vai a caminho'], 1, null);

        $deliver = function (string $email, ?string $locale) use ($order): OutboundEmail {
            $row = OutboundEmail::factory()->create([
                'email' => $email,
                'family' => EmailFamily::TRANSACTIONAL,
                'kind' => 'outbox_test',
            ]);

            app(OutboxDelivery::class)->deliver(
                $row->id,
                fn (): ?string => null,
                fn (): Mailable => $locale === null ? new OrderShippedMail($order) : (new OrderShippedMail($order))->locale($locale),
                'Teste',
            );

            return $row->refresh();
        };

        // Ingles sem nada gravado: o texto do lang, sem versao (nao a 2 do portugues).
        $catalog = $deliver('ana@exemplo.pt', 'en');
        $this->assertSame(OutboundEmail::STATUS_SENT, $catalog->status);
        $this->assertNull($catalog->template_version);
        $this->assertSame('Your order 2026-0042 is on its way', $transport->sent[0]->getSubject());

        $templates->saveLayered('order_shipped', ['subject' => 'Shipped: {{encomenda}}'], 0, null, 'en');

        $english = $deliver('rui@exemplo.pt', 'en');
        $this->assertSame(1, $english->template_version);
        $this->assertSame('Shipped: 2026-0042', $transport->sent[1]->getSubject());

        // Sem lingua no email: o portugues de omissao.
        $portuguese = $deliver('carla@exemplo.pt', null);
        $this->assertSame(2, $portuguese->template_version);
        $this->assertSame('Ja vai a caminho', $transport->sent[2]->getSubject());
    }
}
