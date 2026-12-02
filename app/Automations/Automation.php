<?php

namespace App\Automations;

use App\Email\Templates\TemplateCatalog;
use App\Models\AutomationRun;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use LogicException;

/**
 * Uma automacao: um email que a loja manda sozinha quando acontece alguma
 * coisa (o tempo passou, a encomenda mudou de estado). A lista vive em
 * `Automations::AUTOMATIONS`; o estado (ligada, definicoes), na tabela
 * `automations`. Tudo nasce desligado.
 *
 * O ciclo de um email:
 *
 * 1. `due()` (o varrimento) ou um listener de um evento dao um
 *    `AutomationCandidate`. O `due()` so le: e o mesmo que conta o "se
 *    ligares agora, saem N" (`Automations::dueCount`);
 * 2. `Automations::schedule` cria a corrida (unica por sujeito e passo) e,
 *    se ha familia, o `scheduled()` e a linha da caixa de saida, tudo numa
 *    transacao;
 * 3. na hora de sair, o `AutomationSender` volta a perguntar: o gate, se a
 *    automacao ainda esta ligada e o `stillApplies()`. So depois o `mail()`.
 */
abstract class Automation
{
    /** A chave (unica, ate 60 caracteres): `automations.key` e `automation_runs.automation`. */
    abstract public function key(): string;

    /** O nome no backoffice. */
    abstract public function label(): string;

    /** Uma frase sobre quando sai e a quem. */
    abstract public function description(): string;

    /**
     * As chaves do `TemplateCatalog` dos emails desta automacao.
     *
     * @return list<string>
     */
    abstract public function templateKeys(): array;

    /**
     * As familias com que os emails desta automacao podem sair. Por omissao,
     * as dos templates do catalogo, sem repetir; quem escolhe a familia por
     * pessoa (`FamilyByLegalBase`) devolve todas as possiveis.
     *
     * @return list<string>
     */
    public function families(): array
    {
        $catalog = TemplateCatalog::all();
        $families = [];

        foreach ($this->templateKeys() as $template) {
            if (isset($catalog[$template]) && ! in_array($catalog[$template]->family, $families, true)) {
                $families[] = $catalog[$template]->family;
            }
        }

        return $families;
    }

    /**
     * O tema (`NewsletterTopics`) das linhas desta automacao com esta
     * familia, gravado em `outbound_emails.topic`: o gate so deixa sair uma
     * linha `marketing` a quem aceita o tema. Por omissao, nenhum (uma linha
     * `marketing` sem tema conta como o resumo mensal).
     */
    public function topicFor(string $family): ?string
    {
        return null;
    }

    /** O template (e o `kind` da caixa de saida) de um passo. Por omissao, o primeiro. */
    public function templateKey(int $step): string
    {
        return $this->templateKeys()[0];
    }

    /**
     * Os candidatos de agora. So le, nunca escreve: o que um agendamento
     * cria vai no `scheduled()`. As automacoes dos eventos nao varrem.
     *
     * @return iterable<AutomationCandidate>
     */
    public function due(CarbonImmutable $now): iterable
    {
        return [];
    }

    /**
     * O que o agendamento cria (o codigo de uma oferta, uma marca no
     * sujeito). Corre dentro da transacao da corrida e da linha da caixa de
     * saida: se lancar, nao fica nada.
     */
    public function scheduled(AutomationRun $run): void {}

    /**
     * Na hora de sair: o email ainda faz sentido? Um sujeito que desapareceu
     * nao faz (devolver false, ou deixar sair o `ModelNotFoundException`).
     */
    abstract public function stillApplies(AutomationRun $run): bool;

    /**
     * O email, para o endereco da corrida (com `UsesEmailTemplate`), na
     * lingua `$locale`: os links (com o prefixo `/en`, os assinados tambem) e
     * os nomes dos produtos montam-se nela, e o email leva-a (`->locale()`).
     * Sem lingua, a de omissao, como sempre. Quem manda (`AutomationSender`)
     * passa a que o `MailLocale` decidiu.
     */
    abstract public function mail(AutomationRun $run, ?string $locale = null): Mailable;

    /** O email com a lingua em que foi montado (ou sem ela, na de omissao). */
    protected function inLocale(Mailable $mail, ?string $locale): Mailable
    {
        return $locale === null ? $mail : $mail->locale($locale);
    }

    /**
     * Uma automacao com interruptor proprio (fora da tabela `automations`)
     * devolve-o aqui; `null` e "usa a tabela".
     */
    public function externalEnabled(): ?bool
    {
        return null;
    }

    /** Liga ou desliga o interruptor proprio. So existe se o `externalEnabled()` nao for null. */
    public function setExternalEnabled(bool $on): void
    {
        throw new LogicException("A automacao {$this->key()} nao tem interruptor proprio.");
    }
}
