<?php

namespace Tests\Feature\Email\Templates;

use App\Email\EmailFamily;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Mail\RepeatOfferMail;
use App\Mail\RepeatOfferReminderMail;
use App\Mail\WelcomePromoCodeMail;
use App\Models\PromoCode;
use App\Services\BrandSettings;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * As ofertas, as boas-vindas e os dois emails da newsletter leem o assunto, a
 * introducao e o fecho do template. Sem gravacoes, saem como hoje (os
 * instantaneos em tests/Fixtures/mail/other).
 */
class OtherMailTemplatesTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    private const UNSUBSCRIBE_URL = 'https://loja.test/ofertas/sair/7?signature=abc123';

    private const CONFIRM_URL = 'https://loja.test/newsletter/confirmar/tok123';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->fixMailEnvironment();
    }

    /** Dados fixos, sem aspas nem apostrofos. */
    private function repeatCode(): PromoCode
    {
        return PromoCode::factory()->percent(10)->create([
            'code' => 'VOLTA-ABCD1234',
            'expires_at' => Carbon::parse('2026-12-16 10:00:00'),
            'single_use_per_email' => true,
            'channel' => PromoCode::CHANNEL_REPEAT,
            'email' => 'ana@example.com',
        ]);
    }

    private function welcomeCode(): PromoCode
    {
        return PromoCode::factory()->create([
            'code' => 'BEMVINDO-XY12',
            'value' => 500,
            'min_subtotal_cents' => 2000,
            'expires_at' => Carbon::parse('2027-01-24 10:00:00'),
            'single_use_per_email' => true,
            'channel' => PromoCode::CHANNEL_WELCOME,
            'email' => 'ana@example.com',
        ]);
    }

    public function test_without_saves_the_five_mails_are_unchanged(): void
    {
        $repeatCode = $this->repeatCode();
        $mails = [
            'other/repeat' => [new RepeatOfferMail($repeatCode, '2026-0042', self::UNSUBSCRIBE_URL), 'Obrigado pela tua compra: 10 % na próxima'],
            'other/repeat-reminder' => [new RepeatOfferReminderMail($repeatCode, '2026-0042', self::UNSUBSCRIBE_URL), 'O teu código de 10 % está quase a expirar'],
            'other/welcome' => [new WelcomePromoCodeMail($this->welcomeCode()), 'Tens um desconto de boas-vindas na 12studio'],
            'other/newsletter-confirmation' => [new NewsletterConfirmationMail(self::CONFIRM_URL), 'Confirma a tua inscrição na newsletter'],
            'other/newsletter-invite' => [new NewsletterInviteMail(self::CONFIRM_URL), 'A loja abriu: queres receber as novidades?'],
        ];

        foreach ($mails as $fixture => [$mail, $subject]) {
            $this->assertMatchesMailFixture($mail, $fixture);
            $mail->assertHasSubject($subject);
        }

        // A recusa de um clique continua no cabecalho das ofertas.
        foreach (['other/repeat', 'other/repeat-reminder'] as $offer) {
            $headers = $mails[$offer][0]->headers()->text;
            $this->assertSame('<'.self::UNSUBSCRIBE_URL.'>', $headers['List-Unsubscribe']);
            $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
            $this->assertSame('customer', $headers['X-Email-Family']);
        }
    }

    public function test_the_catalog_has_the_five_mails_and_the_offers_have_no_name(): void
    {
        $this->assertSame(['encomenda', 'codigo', 'valor', 'validade', 'marca'], array_keys(TemplateCatalog::get('repeat_offer')->variables));
        $this->assertSame(['encomenda', 'codigo', 'valor', 'validade', 'marca'], array_keys(TemplateCatalog::get('repeat_offer_reminder')->variables));
        $this->assertSame(['codigo', 'valor', 'validade'], array_keys(TemplateCatalog::get('welcome_promo_code')->variables));
        $this->assertSame(['marca'], array_keys(TemplateCatalog::get('newsletter_confirmation')->variables));
        $this->assertSame(['marca'], array_keys(TemplateCatalog::get('newsletter_invite')->variables));

        // A familia do catalogo e a do Mailable.
        $this->assertSame(EmailFamily::CUSTOMER, TemplateCatalog::get('repeat_offer')->family);
        $this->assertSame(EmailFamily::CUSTOMER, TemplateCatalog::get('repeat_offer_reminder')->family);
        $this->assertSame(EmailFamily::REQUEST, TemplateCatalog::get('welcome_promo_code')->family);
        $this->assertSame(EmailFamily::TRANSACTIONAL, TemplateCatalog::get('newsletter_confirmation')->family);
        $this->assertSame(EmailFamily::REQUEST, TemplateCatalog::get('newsletter_invite')->family);

        // Sem nome nas ofertas: o RepeatOffersTest confere que o nome nao vai.
        $this->expectException(ValidationException::class);
        $this->templates()->saveLayered('repeat_offer', ['intro' => 'Olá {{nome}}'], 0, null);
    }

    public function test_edited_offer_text_uses_order_code_value_and_validity(): void
    {
        $this->templates()->saveLayered('repeat_offer', [
            'subject' => '{{valor}} com o {{codigo}} até {{validade}}',
            'intro' => "Gostaste da **{{encomenda}}**?\n\nO **{{codigo}}** vale {{valor}} até {{validade}}.",
            'outro' => "Até breve,\n{{marca}}",
        ], 0, null);

        $mail = new RepeatOfferMail($this->repeatCode(), '2026-0042', self::UNSUBSCRIBE_URL);
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        $mail->assertHasSubject('10 % com o VOLTA-ABCD1234 até 16/12/2026');
        $this->assertMatchesRegularExpression('~>Gostaste da <strong[^>]*>2026-0042</strong>\?</p>~', $html);
        $this->assertMatchesRegularExpression('~>O <strong[^>]*>VOLTA-ABCD1234</strong> vale 10 % até 16/12/2026\.</p>~', $html);
        $this->assertStringContainsString("Gostaste da **2026-0042**?\n\nO **VOLTA-ABCD1234** vale 10 % até 16/12/2026.", $text);
        $this->assertStringContainsString("Até breve,\n12studio", $text);
        $this->assertStringNotContainsString('Esperamos que estejas', $html);
        // As partes fixas continuam.
        $this->assertStringContainsString('não acumula com outros códigos', $html);
        $this->assertStringContainsString(self::UNSUBSCRIBE_URL, $html);

        $this->templates()->saveLayered('repeat_offer_reminder', [
            'subject' => 'Últimos dias para o {{codigo}}',
            'intro' => 'A oferta da {{encomenda}} ({{valor}}) acaba a {{validade}}.',
        ], 0, null);

        $reminder = new RepeatOfferReminderMail(PromoCode::query()->sole(), '2026-0042', self::UNSUBSCRIBE_URL);
        ['text' => $text] = $this->renderMail($reminder);

        $reminder->assertHasSubject('Últimos dias para o VOLTA-ABCD1234');
        $this->assertStringContainsString('A oferta da 2026-0042 (10 %) acaba a 16/12/2026.', $text);

        $this->templates()->saveLayered('welcome_promo_code', [
            'subject' => 'Um presente de {{valor}}',
            'intro' => 'Usa o **{{codigo}}** ({{valor}}) até {{validade}}.',
        ], 0, null);

        $welcome = new WelcomePromoCodeMail($this->welcomeCode());
        ['html' => $html, 'text' => $text] = $this->renderMail($welcome);

        $welcome->assertHasSubject('Um presente de 5,00 €');
        $this->assertStringContainsString('Usa o **BEMVINDO-XY12** (5,00 €) até 24/01/2027.', $text);
        $this->assertMatchesRegularExpression('~>Usa o <strong[^>]*>BEMVINDO-XY12</strong> \(5,00 €\) até 24/01/2027\.</p>~', $html);
        // O nome da loja do fecho por omissao continua escrito.
        $this->assertStringContainsString("Obrigado,\n12studio", $text);
    }

    public function test_the_newsletter_text_uses_the_brand(): void
    {
        app(SettingService::class)->set(BrandSettings::KEY_NAME, 'Loja Nova');
        $this->templates()->saveLayered('newsletter_confirmation', [
            'subject' => 'A {{marca}} quer saber se és tu',
            'intro' => 'Confirmas a newsletter da **{{marca}}**?',
        ], 0, null);

        $mail = new NewsletterConfirmationMail(self::CONFIRM_URL);
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        $mail->assertHasSubject('A Loja Nova quer saber se és tu');
        $this->assertStringContainsString('Confirmas a newsletter da **Loja Nova**?', $text);
        $this->assertStringContainsString("Obrigado,\nLoja Nova", $text);
        $this->assertStringContainsString('Confirmar inscrição: '.self::CONFIRM_URL, $text);
        $this->assertStringContainsString('href="'.self::CONFIRM_URL.'"', $html);
    }

    public function test_the_unsubscribe_and_confirm_links_survive_an_empty_intro_and_outro(): void
    {
        foreach (['repeat_offer', 'repeat_offer_reminder', 'welcome_promo_code', 'newsletter_confirmation', 'newsletter_invite'] as $key) {
            $this->templates()->saveLayered($key, ['intro' => '', 'outro' => null], 0, null);
        }

        $repeatCode = $this->repeatCode();

        foreach ([
            new RepeatOfferMail($repeatCode, '2026-0042', self::UNSUBSCRIBE_URL),
            new RepeatOfferReminderMail($repeatCode, '2026-0042', self::UNSUBSCRIBE_URL),
        ] as $offer) {
            ['html' => $html, 'text' => $text] = $this->renderMail($offer);

            $this->assertStringNotContainsString('2026-0042', $html, $offer::class);
            $this->assertStringNotContainsString('Obrigado,', $html, $offer::class);
            // O codigo, o desconto, a validade, o botao da loja e a recusa ficam.
            foreach (['VOLTA-ABCD1234', '10 %', '16/12/2026', 'Ver a loja', self::UNSUBSCRIBE_URL] as $fixed) {
                $this->assertStringContainsString($fixed, $html, $offer::class);
                $this->assertStringContainsString($fixed, $text, $offer::class);
            }
            $this->assertStringContainsString('href="'.self::UNSUBSCRIBE_URL.'"', $html);
            $this->assertSame('<'.self::UNSUBSCRIBE_URL.'>', $offer->headers()->text['List-Unsubscribe']);
        }

        ['html' => $html, 'text' => $text] = $this->renderMail(new WelcomePromoCodeMail($this->welcomeCode()));

        $this->assertStringNotContainsString('criado conta', $html);
        $this->assertStringNotContainsString('Obrigado,', $html);
        foreach (['BEMVINDO-XY12', '5,00 €', '20,00 €', '24/01/2027', 'não acumula'] as $fixed) {
            $this->assertStringContainsString($fixed, $html);
            $this->assertStringContainsString($fixed, $text);
        }

        foreach ([
            new NewsletterConfirmationMail(self::CONFIRM_URL),
            new NewsletterInviteMail(self::CONFIRM_URL),
        ] as $newsletter) {
            ['html' => $html, 'text' => $text] = $this->renderMail($newsletter);

            $this->assertStringNotContainsString('1 por mês', $html, $newsletter::class);
            $this->assertStringNotContainsString('Obrigado,', $html, $newsletter::class);
            // O botao de confirmar e o prazo do link ficam.
            $this->assertStringContainsString('href="'.self::CONFIRM_URL.'"', $html, $newsletter::class);
            $this->assertStringContainsString(self::CONFIRM_URL, $text, $newsletter::class);
            $this->assertStringContainsString('O link vale 7 dias', $html, $newsletter::class);
        }
    }

    public function test_the_subject_prefix_comes_before_the_template(): void
    {
        $mail = new NewsletterInviteMail(self::CONFIRM_URL);
        $mail->subjectPrefix = '[Teste] ';
        $mail->render();

        $mail->assertHasSubject('[Teste] A loja abriu: queres receber as novidades?');
    }

    public function test_inert_links_leave_only_the_shop_address(): void
    {
        $repeatCode = $this->repeatCode();

        foreach ([
            new RepeatOfferMail($repeatCode, '2026-0042', self::UNSUBSCRIBE_URL),
            new RepeatOfferReminderMail($repeatCode, '2026-0042', self::UNSUBSCRIBE_URL),
            new WelcomePromoCodeMail($this->welcomeCode()),
            new NewsletterConfirmationMail(self::CONFIRM_URL),
            new NewsletterInviteMail(self::CONFIRM_URL),
        ] as $mail) {
            $mail->inertLinks = true;
            ['html' => $html, 'text' => $text] = $this->renderMail($mail);

            preg_match_all('/\bhref="([^"]*)"/', $html, $hrefs);
            $this->assertNotEmpty($hrefs[1]);
            $this->assertSame(['https://loja.test'], array_values(array_unique($hrefs[1])), $mail::class);

            preg_match_all('~https?://[^\s)<>"]+~', $text, $urls);
            $this->assertSame(['https://loja.test'], array_values(array_unique($urls[0])), $mail::class);

            $this->assertStringNotContainsString('/ofertas/sair/', $html.$text, $mail::class);
            $this->assertStringNotContainsString('/newsletter/confirmar/', $html.$text, $mail::class);

            $headers = $mail->headers()->text;

            if ($mail instanceof RepeatOfferMail || $mail instanceof RepeatOfferReminderMail) {
                // O cabecalho continua, mas tambem so leva a loja.
                $this->assertSame('<https://loja.test>', $headers['List-Unsubscribe'], $mail::class);
                $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post'], $mail::class);
                $this->assertSame(EmailFamily::CUSTOMER, $headers[EmailFamily::HEADER], $mail::class);
            } else {
                $this->assertArrayNotHasKey('List-Unsubscribe', $headers, $mail::class);
            }
        }
    }

    private function templates(): EmailTemplates
    {
        return app(EmailTemplates::class);
    }
}
