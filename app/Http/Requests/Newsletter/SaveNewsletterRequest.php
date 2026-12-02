<?php

namespace App\Http\Requests\Newsletter;

use App\Campaigns\CampaignTarget;
use App\Http\Requests\AdminFormRequest;
use App\Models\Newsletter;
use App\Newsletter\NewsletterSections;
use Illuminate\Validation\ValidationException;

class SaveNewsletterRequest extends AdminFormRequest
{
    /**
     * So um admin, e so enquanto a campanha e rascunho ou agendada: depois
     * de sair (ou a meio de sair) fica como foi enviada. O controlador volta
     * a confirmar numa leitura fresca, dentro da transacao em que grava.
     */
    public function authorize(): bool
    {
        $newsletter = $this->route('newsletter');

        return parent::authorize()
            && (! $newsletter instanceof Newsletter || $newsletter->isEditable());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:150'],
            'preheader' => ['nullable', 'string', 'max:150'],
            'sections' => ['present', 'array'],
        ];
    }

    /**
     * O tipo e o segmento pelo `CampaignTarget` (a mesma regra da contagem
     * do painel de envio); as seccoes pelos blocos desse tipo.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException com o caminho do campo (`type`,
     *                             `segment.key`, `sections.3.url`...)
     */
    public function attributesForModel(): array
    {
        $saved = $this->route('newsletter');
        $preheader = trim((string) $this->validated('preheader'));
        $target = CampaignTarget::resolve(
            $saved instanceof Newsletter ? $saved : null,
            $this->only(['type', 'segment', 'locale']),
        );

        return [
            'subject' => trim((string) $this->validated('subject')),
            'preheader' => $preheader === '' ? null : $preheader,
            'type' => $target['type'],
            'segment' => $target['segment'],
            'locale' => $target['locale'],
            'sections' => NewsletterSections::clean((array) $this->validated('sections'), $target['type']),
        ];
    }
}
