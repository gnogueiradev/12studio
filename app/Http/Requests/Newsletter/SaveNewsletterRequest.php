<?php

namespace App\Http\Requests\Newsletter;

use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Http\Requests\AdminFormRequest;
use App\Models\Newsletter;
use App\Newsletter\NewsletterSections;
use Illuminate\Validation\Rule;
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
            'type' => ['sometimes', 'nullable', 'string', Rule::in(CampaignType::ALL)],
            'segment' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /**
     * Sem tipo, o que esta gravado (ou a newsletter, numa nova); sem
     * segmento, o gravado se o tipo nao mudou (senao o primeiro do tipo).
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException com o caminho do campo (`segment.key`,
     *                             `sections.3.url`...)
     */
    public function attributesForModel(): array
    {
        $saved = $this->route('newsletter');
        $saved = $saved instanceof Newsletter ? $saved : null;
        $preheader = trim((string) $this->validated('preheader'));

        $type = $this->validated('type');
        $type = is_string($type) ? $type : ($saved?->campaignType() ?? CampaignType::NEWSLETTER);

        $segment = $this->has('segment')
            ? $this->validated('segment')
            : ($saved?->campaignType() === $type ? $saved->segment : null);

        return [
            'subject' => trim((string) $this->validated('subject')),
            'preheader' => $preheader === '' ? null : $preheader,
            'type' => $type,
            'segment' => CampaignSegment::clean($type, is_array($segment) ? $segment : null),
            'sections' => NewsletterSections::clean((array) $this->validated('sections'), $type),
        ];
    }
}
