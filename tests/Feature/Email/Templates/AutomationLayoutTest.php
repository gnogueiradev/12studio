<?php

namespace Tests\Feature\Email\Templates;

use App\Automations\Automations;
use App\Automations\NewsletterWelcomeAutomation;
use App\Automations\ReviewRequestAutomation;
use App\Email\EmailFamily;
use App\Email\Sections\SectionRenderer;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateLayouts;
use App\Email\Templates\TemplatePreview;
use App\Mail\AbandonedCartMail;
use App\Mail\AbandonedPaymentMail;
use App\Mail\BackInStockMail;
use App\Mail\BrowseAbandonmentMail;
use App\Mail\CareTipsMail;
use App\Mail\FirstOrderAnniversaryMail;
use App\Mail\NewsletterWelcomeMail;
use App\Mail\ReviewRequestMail;
use App\Mail\WinBackMail;
use App\Models\Checkout;
use App\Models\EmailTemplate;
use App\Models\Media;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Os emails das automacoes com um layout gravado (seccoes das campanhas e
 * blocos dinamicos) e sem ele, onde tem de sair o de hoje, byte a byte.
 *
 * Os instantaneos `automations/without-layout/*` foram gravados com o codigo
 * de antes do layout (so os que faltavam; os de hoje nao mudam).
 */
class AutomationLayoutTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    private const RECOVER = 'https://loja.test/carrinho/retomar/abc123';

    private const SHOP = 'https://loja.test/?origem=email';

    private const OPT_OUT = 'https://loja.test/sair/xyz789';

    private const PREFERENCES = 'https://loja.test/preferencias/xyz789';

    private const PRODUCT = 'https://loja.test/produtos/vaso-geometrico';

    private const REVIEW = 'https://g.page/r/12studio/review';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->fixMailEnvironment();
        app(Automations::class)->saveSettings(ReviewRequestAutomation::KEY, ['url' => self::REVIEW]);
    }

    /** O cliente, so em memoria. */
    private function customer(string $name = 'Ana Silva'): User
    {
        return (new User)->forceFill(['name' => $name, 'email' => 'cliente@exemplo.pt']);
    }

    private function shippedOrder(): Order
    {
        $order = (new Order)->forceFill([
            'order_number' => '2026-0042',
            'customer_name' => 'Ana Silva',
            'email' => 'cliente@exemplo.pt',
            'status' => 'shipped',
            'payment_status' => 'paid',
        ]);
        $order->setRelation('user', $this->customer());

        return $order;
    }

    /** Um email de cada template, com dados fixos e links distintos. */
    private function mail(string $key, ?User $customer = null): Mailable
    {
        $customer ??= $this->customer();

        return match ($key) {
            'abandoned_cart' => new AbandonedCartMail($customer, [
                ['name' => 'Vaso Geométrico', 'label' => 'Grande', 'qty' => 2],
                ['name' => 'Marcador de livro', 'label' => null, 'qty' => 1],
            ], EmailFamily::MARKETING, self::RECOVER, self::OPT_OUT, self::PREFERENCES),
            'abandoned_payment' => new AbandonedPaymentMail((new Checkout)->forceFill([
                'status' => 'open',
                'items_snapshot' => [
                    ['product_name' => 'Vaso Geométrico', 'variant_label' => 'Grande', 'qty' => 2],
                    ['product_name' => 'Marcador de livro', 'variant_label' => null, 'qty' => 1],
                ],
            ]), EmailFamily::CUSTOMER, self::RECOVER, self::OPT_OUT),
            'browse_abandonment' => new BrowseAbandonmentMail($customer, [
                ['name' => 'Vaso Geométrico', 'url' => self::PRODUCT, 'image' => 'https://loja.test/storage/media/vaso.jpg', 'price' => '12,90 €'],
                ['name' => 'Marcador de livro', 'url' => 'https://loja.test/produtos/marcador', 'image' => null, 'price' => '4,50 €'],
            ], EmailFamily::CUSTOMER, self::SHOP, self::OPT_OUT),
            'care_tips' => new CareTipsMail($this->shippedOrder(), self::OPT_OUT),
            'review_request' => new ReviewRequestMail($this->shippedOrder(), self::OPT_OUT),
            'win_back' => new WinBackMail($customer, self::SHOP, self::OPT_OUT),
            'first_order_anniversary' => new FirstOrderAnniversaryMail($customer, 2, self::SHOP, self::OPT_OUT),
            'back_in_stock' => new BackInStockMail($this->variant(), self::PRODUCT),
            'newsletter_welcome_1' => new NewsletterWelcomeMail(NewsletterWelcomeAutomation::STEP_STORY, [], false, self::SHOP, self::OPT_OUT, self::PREFERENCES),
            'newsletter_welcome_2' => new NewsletterWelcomeMail(NewsletterWelcomeAutomation::STEP_BEST_SELLERS, [
                ['name' => 'Vaso Geométrico', 'url' => self::PRODUCT],
                ['name' => 'Marcador de livro', 'url' => 'https://loja.test/produtos/marcador'],
            ], true, self::SHOP, self::OPT_OUT, self::PREFERENCES),
        };
    }

    private function variant(): Variant
    {
        $variant = (new Variant)->forceFill(['size_label' => 'Grande', 'color_id' => null, 'material_id' => null]);
        $variant->setRelation('product', (new Product)->forceFill(['name' => 'Vaso Geométrico', 'slug' => 'vaso-geometrico']));
        $variant->setRelation('color', null);
        $variant->setRelation('material', null);

        return $variant;
    }

    /** @param  list<array<string, mixed>>  $layout */
    private function saveLayout(string $key, array $layout, string $locale = 'pt'): void
    {
        app(EmailTemplates::class)->saveLayered($key, [], 0, null, $locale, TemplateLayouts::clean($key, $layout), true);
    }

    /**
     * O corpo do email ja passado pelo markdown, sem o CSS em linha (que
     * reescreve os `style`): o que se compara com o html de cada seccao.
     */
    private function markdownBody(Mailable $mail): string
    {
        $mail->render();

        return (string) app(Markdown::class)->render((string) $mail->markdown, $mail->buildViewData(), new class
        {
            public function convert(string $html, string $css = ''): string
            {
                return $html;
            }
        });
    }

    private function coupon(): PromoCode
    {
        return PromoCode::factory()->create(['code' => 'VOLTA10', 'expires_at' => Carbon::parse('2026-12-31 23:59:00')]);
    }

    public function test_without_layout_every_automation_is_unchanged(): void
    {
        foreach (TemplateLayouts::KEYS as $key) {
            $this->assertMatchesMailFixture($this->mail($key), "automations/without-layout/{$key}");
        }

        $this->assertMatchesMailFixture($this->mail('abandoned_cart')->locale('en'), 'en/automations/without-layout/abandoned_cart');

        // Sem o link das opinioes, a linha de responder.
        app(Automations::class)->saveSettings(ReviewRequestAutomation::KEY, ['url' => null]);
        $this->assertMatchesMailFixture($this->mail('review_request'), 'automations/without-layout/review_request_reply');
    }

    public function test_default_layout_renders_every_automation(): void
    {
        $links = [
            'abandoned_cart' => self::RECOVER,
            'abandoned_payment' => self::RECOVER,
            'browse_abandonment' => self::SHOP,
            'care_tips' => null,
            'review_request' => self::REVIEW,
            'win_back' => self::SHOP,
            'first_order_anniversary' => self::SHOP,
            'back_in_stock' => self::PRODUCT,
            'newsletter_welcome_1' => self::SHOP,
            'newsletter_welcome_2' => self::SHOP,
        ];

        foreach (TemplateLayouts::KEYS as $key) {
            $this->saveLayout($key, TemplateLayouts::default($key));
            $mail = $this->mail($key);

            ['html' => $html, 'text' => $text] = $this->renderMail($mail);

            $this->assertSame('mail.automations.layout', $mail->markdown, $key);
            $this->assertStringContainsString(e(__("emails.automations.{$this->titleKey($key)}")), $html, $key);

            if ($links[$key] !== null) {
                $this->assertStringContainsString(e($links[$key]), $html, $key);
                $this->assertStringContainsString($links[$key], $text, $key);
            }

            if ($key === 'back_in_stock') {
                $this->assertStringContainsString(e(__('emails.automations.back_in_stock.why')), $html);
                $this->assertStringNotContainsString(self::OPT_OUT, $html);
            } else {
                $this->assertStringContainsString(self::OPT_OUT, $html, $key);
                $this->assertStringContainsString(self::OPT_OUT, $text, $key);
            }
        }
    }

    private function titleKey(string $key): string
    {
        return match ($key) {
            'newsletter_welcome_1' => 'newsletter_welcome.story',
            'newsletter_welcome_2' => 'newsletter_welcome.best_sellers',
            default => "{$key}.title",
        };
    }

    public function test_cart_layout_with_image_and_coupon(): void
    {
        Media::factory()->create(['id' => 7, 'path' => 'media/foto.jpg']);
        $this->coupon();

        $image = ['type' => 'image', 'media_id' => 7, 'alt' => 'O vaso'];
        $coupon = ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Só para ti'];
        $button = ['type' => 'button', 'label' => 'Ver novidades', 'url' => 'https://loja.test/novidades'];

        $this->saveLayout('abandoned_cart', [
            ['type' => 'title'],
            $image,
            ['type' => 'intro'],
            ['type' => 'cart_items'],
            $coupon,
            ['type' => 'recover_button'],
            $button,
            ['type' => 'columns', 'columns' => [['title' => 'Para {{nome}}', 'text' => 'Um'], ['title' => 'Dois', 'text' => 'Mais']]],
            ['type' => 'outro'],
        ]);

        ['html' => $html, 'text' => $text] = $this->renderMail($this->mail('abandoned_cart'));

        $this->assertStringContainsString('src="https://loja.test/storage/media/foto.jpg"', $html);
        $this->assertStringContainsString('VOLTA10', $html);
        $this->assertStringContainsString('Vaso Geométrico', $html);
        $this->assertStringContainsString('Marcador de livro', $html);
        $this->assertStringContainsString(e(__('emails.common.cart_prices_note')), $html);
        $this->assertStringContainsString(self::RECOVER, $html);
        $this->assertStringContainsString(self::OPT_OUT, $html);
        // Com colunas, o CSS que as empilha vai no cabecalho.
        $this->assertStringContainsString('@media only screen and (max-width: 600px) { .newsletter-column', $html);
        $this->assertStringContainsString('Para Ana Silva', $html);

        $this->assertStringContainsString('VOLTA10', $text);
        $this->assertStringContainsString(self::RECOVER, $text);
        $this->assertStringContainsString('O vaso: https://loja.test/storage/media/foto.jpg', $text);
        $this->assertStringContainsString('Ver novidades: https://loja.test/novidades', $text);
        $this->assertStringContainsString('Vaso Geométrico', $text);
        $this->assertStringNotContainsString('<table', $text);

        // A ordem e a do layout: a nota dos precos com os artigos, o cupao antes do botao.
        $this->assertLessThan(strpos($text, 'VOLTA10'), strpos($text, (string) __('emails.common.cart_prices_note')));
        $this->assertLessThan(strpos($text, self::RECOVER), strpos($text, 'VOLTA10'));

        // O markdown deixa o html de cada seccao intacto.
        $body = $this->markdownBody($this->mail('abandoned_cart'));
        $renderer = app(SectionRenderer::class);

        foreach ([$image, $coupon, $button] as $section) {
            $fragment = $renderer->render($section, 'pt', new Collection)['html'] ?? null;
            $this->assertNotNull($fragment);
            $this->assertStringContainsString($fragment, $body, $section['type']);
        }
    }

    public function test_variables_in_sections_use_fallbacks(): void
    {
        $this->saveLayout('abandoned_cart', [
            ['type' => 'heading', 'text' => 'Olá {{nome}}'],
            ['type' => 'text', 'html' => '<p>Até já, {{nome|amigo}}. A {{marca}}.</p>'],
            ['type' => 'cart_items'],
            ['type' => 'recover_button'],
        ]);

        $mail = $this->mail('abandoned_cart', (new User)->forceFill(['name' => 'cliente', 'email' => 'cliente@exemplo.pt']));
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        $this->assertStringContainsString('Olá cliente</h2>', $html);
        $this->assertStringContainsString('Até já, amigo. A 12studio.', $html);
        $this->assertStringContainsString('OLÁ CLIENTE', $text);
        $this->assertStringContainsString('Até já, amigo. A 12studio.', $text);
        $this->assertStringNotContainsString('{{', $html.$text);
        $this->assertStringNotContainsString('.newsletter-column {', $html);
    }

    public function test_a_hostile_name_in_a_text_section_is_escaped(): void
    {
        $this->saveLayout('abandoned_cart', [
            ['type' => 'text', 'html' => '<p>Olá {{nome}}</p>'],
            ['type' => 'cart_items'],
            ['type' => 'recover_button'],
        ]);

        $body = $this->markdownBody($this->mail('abandoned_cart', $this->customer('<b>x</b>')));

        $this->assertStringContainsString('<p>Olá &lt;b&gt;x&lt;/b&gt;</p>', $body);
        $this->assertStringNotContainsString('<b>x</b>', $body);
        $this->assertStringContainsString('Olá <b>x</b>', $this->renderMail($this->mail('abandoned_cart', $this->customer('<b>x</b>')))['text']);
    }

    public function test_an_apostrophe_in_a_heading_is_escaped_once(): void
    {
        $this->saveLayout('abandoned_cart', [
            ['type' => 'heading', 'text' => 'Olá {{nome}}'],
            ['type' => 'cart_items'],
            ['type' => 'recover_button'],
        ]);

        $body = $this->markdownBody($this->mail('abandoned_cart', $this->customer("O'Neil")));

        $this->assertStringContainsString('>Olá O&#039;Neil</h2>', $body);
        $this->assertStringNotContainsString('&amp;#039;', $body);
        $this->assertStringContainsString("OLÁ O'NEIL", $this->renderMail($this->mail('abandoned_cart', $this->customer("O'Neil")))['text']);
    }

    public function test_layout_in_pt_does_not_reach_en(): void
    {
        $this->saveLayout('abandoned_cart', [
            ['type' => 'heading', 'text' => 'Só em português'],
            ['type' => 'cart_items'],
            ['type' => 'recover_button'],
        ]);

        $this->assertStringContainsString('Só em português', $this->renderMail($this->mail('abandoned_cart'))['html']);
        $this->assertMatchesMailFixture($this->mail('abandoned_cart')->locale('en'), 'en/automations/without-layout/abandoned_cart');
    }

    public function test_layout_in_en_reaches_en_and_pt_keeps_the_blade(): void
    {
        $this->saveLayout('abandoned_cart', [
            ['type' => 'heading', 'text' => 'Only in English, {{nome}}'],
            ['type' => 'cart_items'],
            ['type' => 'recover_button'],
        ], 'en');

        $english = $this->mail('abandoned_cart')->locale('en');
        ['html' => $html, 'text' => $text] = $this->renderMail($english);

        $this->assertSame('mail.automations.layout', $english->markdown);
        $this->assertStringContainsString('Only in English, Ana Silva', $html);
        $this->assertStringContainsString(self::RECOVER, $html);
        $this->assertStringContainsString('ONLY IN ENGLISH, ANA SILVA', $text);

        $this->assertMatchesMailFixture($this->mail('abandoned_cart'), 'automations/without-layout/abandoned_cart');
    }

    public function test_variables_in_button_coupon_and_columns_use_fallbacks(): void
    {
        $this->coupon();
        $this->saveLayout('abandoned_cart', [
            ['type' => 'cart_items'],
            ['type' => 'button', 'label' => 'Volta, {{nome|amigo}}', 'url' => 'https://loja.test/novidades'],
            ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Só para {{nome}}, da {{marca}}'],
            ['type' => 'columns', 'columns' => [
                ['title' => 'Para {{nome|ti}}', 'text' => 'Escolhido pela {{marca}}'],
                ['title' => 'Mais', 'text' => 'Olá {{nome}}', 'button_label' => 'Ver {{nome|tudo}}', 'button_url' => '/loja'],
            ]],
            ['type' => 'recover_button'],
        ]);

        // Um nome que nao serve (como no teste dos recursos): o recurso escrito, ou o do catalogo.
        $mail = $this->mail('abandoned_cart', (new User)->forceFill(['name' => 'cliente', 'email' => 'cliente@exemplo.pt']));
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        foreach (['Volta, amigo', 'Só para cliente, da 12studio', 'Para ti', 'Escolhido pela 12studio', 'Olá cliente', 'Ver tudo'] as $expected) {
            $this->assertStringContainsString($expected, $html, $expected);
        }

        // No texto simples, os titulos das colunas saem em maiusculas.
        foreach (['Volta, amigo', 'Só para cliente, da 12studio', 'PARA TI', 'Escolhido pela 12studio', 'Olá cliente', 'Ver tudo'] as $expected) {
            $this->assertStringContainsString($expected, $text, $expected);
        }

        $this->assertStringNotContainsString('{{', $html.$text);
    }

    public function test_an_empty_layout_falls_back_to_the_blade(): void
    {
        // O `[]` ja nao se grava, mas uma pre-visualizacao (ou uma linha antiga) pode traze-lo.
        $empty = app(TemplatePreview::class)->build('abandoned_cart', null, layout: [])['mail'];
        $today = app(TemplatePreview::class)->build('abandoned_cart', null)['mail'];

        $this->assertSame($this->renderMail($today), $this->renderMail($empty));
        $this->assertNotSame('mail.automations.layout', $empty->markdown);

        EmailTemplate::query()->create([
            'key' => 'care_tips',
            'locale' => 'pt',
            'type' => EmailTemplate::TYPE_LAYERED,
            'version' => 1,
            'content' => ['layout' => []],
        ]);

        $this->assertMatchesMailFixture($this->mail('care_tips'), 'automations/without-layout/care_tips');
    }

    public function test_a_layout_whose_entries_all_died_falls_back_to_the_blade(): void
    {
        $promoCode = $this->coupon();
        Media::factory()->create(['id' => 7, 'path' => 'media/foto.jpg']);
        $this->saveLayout('care_tips', [
            ['type' => 'image', 'media_id' => 7, 'alt' => 'O vaso'],
            ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Só para ti'],
        ]);

        $this->assertStringContainsString('VOLTA10', $this->renderMail($this->mail('care_tips'))['html']);

        // A imagem apagada e o cupao que deixou de servir: nada para mostrar.
        Media::query()->whereKey(7)->delete();
        $promoCode->update(['is_active' => false]);

        $this->assertMatchesMailFixture($this->mail('care_tips'), 'automations/without-layout/care_tips');
    }

    public function test_disabled_coupon_renders_empty_block(): void
    {
        $promoCode = $this->coupon();
        $this->saveLayout('abandoned_cart', [
            ['type' => 'cart_items'],
            ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Só para ti'],
            ['type' => 'recover_button'],
        ]);

        $promoCode->update(['is_active' => false]);

        ['html' => $html, 'text' => $text] = $this->renderMail($this->mail('abandoned_cart'));

        $this->assertStringNotContainsString('VOLTA10', $html.$text);
        $this->assertStringNotContainsString('Só para ti', $html.$text);
        $this->assertStringContainsString(self::RECOVER, $html);
        $this->assertStringContainsString('Vaso Geométrico', $html);
    }

    public function test_review_request_without_link_shows_reply_text(): void
    {
        app(Automations::class)->saveSettings(ReviewRequestAutomation::KEY, ['url' => null]);
        $this->saveLayout('review_request', [
            ['type' => 'heading', 'text' => 'Gostaste?'],
            ['type' => 'review_button'],
        ]);

        ['html' => $html, 'text' => $text] = $this->renderMail($this->mail('review_request'));

        $this->assertStringContainsString('Gostaste?', $html);
        $this->assertStringContainsString(e(__('emails.automations.review_request.reply')), $html);
        $this->assertStringContainsString((string) __('emails.automations.review_request.reply'), $text);
        $this->assertStringNotContainsString(self::REVIEW, $html);
    }

    public function test_an_entry_the_template_does_not_allow_is_skipped(): void
    {
        $this->coupon();
        // Gravado a mao, sem passar pela validacao: um cupao e um bloco de outro template.
        EmailTemplate::query()->create([
            'key' => 'review_request',
            'locale' => 'pt',
            'type' => EmailTemplate::TYPE_LAYERED,
            'version' => 1,
            'content' => ['layout' => [
                ['type' => 'heading', 'text' => 'Gostaste?'],
                ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Prémio'],
                ['type' => 'cart_items'],
                ['type' => 'review_button'],
            ]],
        ]);

        ['html' => $html, 'text' => $text] = $this->renderMail($this->mail('review_request'));

        $this->assertStringContainsString('Gostaste?', $html);
        $this->assertStringContainsString(self::REVIEW, $html);
        $this->assertStringNotContainsString('VOLTA10', $html.$text);
        $this->assertStringNotContainsString((string) __('emails.common.cart_prices_note'), $html.$text);
    }

    public function test_preview_uses_the_given_layout(): void
    {
        $layout = [
            ['type' => 'heading', 'text' => 'Ainda a pensar, {{nome}}?'],
            ['type' => 'cart_items'],
            ['type' => 'recover_button'],
        ];

        $mail = app(TemplatePreview::class)->build('abandoned_cart', null, layout: $layout)['mail'];
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        $this->assertStringContainsString('Ainda a pensar, Ana Silva?', $html);
        $this->assertStringContainsString('AINDA A PENSAR, ANA SILVA?', $text);
        $this->assertSame(0, EmailTemplate::query()->count());
        $this->assertNull(app(EmailTemplates::class)->state('abandoned_cart')['layout']);

        // Sem layout, a pre-visualizacao e a de hoje.
        $today = app(TemplatePreview::class)->build('abandoned_cart', null)['mail'];
        $this->assertStringNotContainsString('Ainda a pensar', $this->renderMail($today)['html']);
    }
}
