<?php

namespace App\Http\Requests\Newsletter;

use App\Campaigns\AbTest;
use App\Campaigns\CampaignTarget;
use App\Email\Tracking\ClickTracking;
use App\Http\Requests\AdminFormRequest;
use App\Models\Newsletter;
use App\Newsletter\NewsletterSections;
use Illuminate\Contracts\Validation\Validator;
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
            // O teste A/B do assunto (`AbTest`): um segundo assunto liga-o.
            'subject_b' => ['nullable', 'string', 'max:150'],
            'ab_share' => ['nullable', 'integer', Rule::in(AbTest::SHARES)],
            'ab_wait_hours' => ['nullable', 'integer', 'min:'.AbTest::MIN_WAIT_HOURS, 'max:'.AbTest::MAX_WAIT_HOURS],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ab_share.integer' => 'Escolhe 10, 20, 30, 40 ou 50 por cento.',
            'ab_share.in' => 'Escolhe 10, 20, 30, 40 ou 50 por cento.',
            'ab_wait_hours.integer' => 'Escolhe entre 1 e 24 horas.',
            'ab_wait_hours.min' => 'Escolhe entre 1 e 24 horas.',
            'ab_wait_hours.max' => 'Escolhe entre 1 e 24 horas.',
        ];
    }

    /**
     * Um segundo assunto so com a medicao de cliques ligada: sem ela nao ha
     * como escolher o vencedor.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->secondSubject() !== null && ! app(ClickTracking::class)->enabled()) {
                $validator->errors()->add('subject_b', AbTest::NEEDS_TRACKING);
            }
        }];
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
            ...$this->abAttributes($saved instanceof Newsletter ? $saved : null),
        ];
    }

    /** O segundo assunto pedido, aparado; null se vazio ou se o pedido nao o traz. */
    private function secondSubject(): ?string
    {
        $subject = trim((string) $this->input('subject_b'));

        return $subject === '' ? null : $subject;
    }

    /**
     * O teste A/B. Um pedido sem nenhum dos tres campos (os clientes de antes)
     * nao lhe toca. Com `subject_b` vazio, o teste desfaz-se (e a percentagem
     * e as horas com ele). Com ele, a percentagem e as horas que faltarem
     * ficam as gravadas, ou as de omissao.
     *
     * @return array<string, mixed>
     */
    private function abAttributes(?Newsletter $saved): array
    {
        if (! $this->hasAny(['subject_b', 'ab_share', 'ab_wait_hours'])) {
            return [];
        }

        $subject = $this->has('subject_b') ? $this->secondSubject() : ($saved?->subject_b);

        if (blank($subject)) {
            return ['subject_b' => null, 'ab_share' => null, 'ab_wait_hours' => null];
        }

        return [
            'subject_b' => $subject,
            'ab_share' => $this->filled('ab_share') ? (int) $this->validated('ab_share') : ($saved?->ab_share ?? AbTest::DEFAULT_SHARE),
            'ab_wait_hours' => $this->filled('ab_wait_hours') ? (int) $this->validated('ab_wait_hours') : ($saved?->ab_wait_hours ?? AbTest::DEFAULT_WAIT_HOURS),
        ];
    }
}
