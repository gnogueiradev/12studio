<?php

namespace Tests\Feature\Email\Templates;

use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Mail\RepeatOfferMail;
use App\Mail\RepeatOfferReminderMail;
use App\Mail\WelcomePromoCodeMail;
use App\Models\PromoCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
}
