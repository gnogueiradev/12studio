<?php

namespace App\Campaigns;

use App\Email\EmailFamily;
use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\User;
use App\Newsletter\NewsletterRenderer;
use Illuminate\Support\Facades\Mail;

/**
 * O email de teste de uma campanha, so para o admin que o pede, e na hora:
 * o do backoffice ("Enviar teste") e o do MCP (`campaign_send_test`). Nao
 * toca em destinatarios, em inscricoes nem na caixa de saida.
 *
 * Sai com a familia e o `kind` do tipo, e com os links que essa familia tem
 * (o aviso de servico, nenhum); como o admin nao tem inscricao, apontam para
 * a loja.
 */
class CampaignTestSend
{
    public const SUBJECT_PREFIX = '[Teste] ';

    public function __construct(private readonly NewsletterRenderer $renderer) {}

    public function send(Newsletter $campaign, User $admin): void
    {
        $rendered = $this->renderer->render($campaign, CampaignLanguage::renderable($campaign));
        $type = $campaign->campaignType();
        $family = CampaignType::family($type);
        $shop = rtrim((string) config('app.url'), '/').'/';

        // Um teste A/B (segundo assunto) manda um email de cada assunto, para o
        // admin ver os dois.
        $subjects = $campaign->hasAbTest()
            ? [self::SUBJECT_PREFIX.'[A] '.$campaign->subject, self::SUBJECT_PREFIX.'[B] '.$campaign->subject_b]
            : [self::SUBJECT_PREFIX.$campaign->subject];

        foreach ($subjects as $subject) {
            Mail::to($admin->email)->send(new NewsletterMail(
                $subject,
                (string) $campaign->preheader,
                $rendered['html'],
                $rendered['text'],
                $family === EmailFamily::TRANSACTIONAL ? null : $shop,
                $family === EmailFamily::MARKETING ? $shop : null,
                $family,
                CampaignType::kind($type),
            ));
        }
    }
}
