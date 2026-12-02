# Comunicações, Fase 3: automações — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A loja manda sozinha os emails que vendem com uma lista pequena,
todos desligados até o dono os ligar:
- pagamento abandonado e carrinho abandonado (com sessão);
- referência Multibanco a expirar;
- cuidados com a peça e pedido de opinião, depois do envio;
- saudades, ao fim de 120 dias sem comprar;
- "voltou ao stock", pedido na montra;
- encomenda em produção, cancelada e reembolsada;
- as ofertas para voltar a comprar passam pelo mesmo motor (e pelo gate);
- tudo visível e ligável no backoffice e pelo MCP.

**Architecture:**
- **Uma automação é uma classe** (`App\Automations\Automation`) com a chave, o
  rótulo, os templates, uma consulta **pura** dos candidatos (`due`), a
  verificação na hora de sair (`stillApplies`) e o Mailable (`mail`). A lista
  das automações vive no código; o estado (ligada, por quem, definições)
  vive na tabela `automations`. Sem linha, está desligada.
- **Uma corrida por (automação, sujeito, passo)**, com índice único em
  `automation_runs`. Agendar é uma transação: a corrida e a linha `queued` em
  `outbound_emails` (com `automation_run_id` e `next_attempt_at`). Duas
  corridas do varrimento ao mesmo tempo nunca dão dois emails.
- **Tudo sai pela caixa de saída**, com o `OutboxGate` (supressão, base,
  silêncio, limite diário), incluindo os transacionais das automações (que só
  passam pela supressão). O envio de um email (reserva, gate, `sendNow`,
  classificação dos erros, `unknown`) sai do `NewsletterSender` para uma peça
  partilhada, `App\Email\OutboxDelivery`.
- **Gatilhos:** o varrimento `automations:scan` (de 10 em 10 minutos) para o
  que depende do tempo; eventos do domínio, despachados depois do commit,
  para o que depende de uma mudança (estado da encomenda, produção, stock).
- `emails:send` (a cada minuto) manda primeiro as automações e depois a
  newsletter, com um só orçamento por minuto (`newsletter.per_minute`).

**Tech Stack:** Laravel 13.34, Inertia 3 + React/TS, SQLite (WAL), PHPUnit 12,
Laravel MCP, Wayfinder.

**Spec:** `docs/superpowers/specs/2026-11-30-comunicacoes-email-crm-design.md`
(as secções "Automações", "O motor de envio", "MCP" e a Fase 3 em "Fases").
Parte das Fases 1 e 2, já no `main` (a700366).

**Fora desta fase (decisões do plano):**
- **Boas-vindas da newsletter.** O texto de consentimento de hoje promete
  "1 por mês" (`newsletter_confirmation`). Uma série de boas-vindas precisa
  do consentimento v2 e do centro de preferências (D2), que são da Fase 4.
- **Os envios em linha que já existem ficam onde estão, menos o "enviada".**
  A confirmação da encomenda nasce com a encomenda (três sítios, com opção de
  não mandar) e o "pagamento recebido" depende de condições do Stripe. Só o
  `OrderShippedMail` passa para um listener do evento novo, onde tem o seu
  primeiro vizinho (os emails de cancelada e reembolsada).
- **O bloco `order_summary` editável.** Os itens do carrinho e do pagamento
  abandonados saem numa lista fixa no Blade, como o painel Multibanco.
- Desconto em qualquer automação nova (D4). Receita atribuída (Fase 5).
- O `offers:send` sai do agendador, mas o comando fica (corre o varrimento
  só das ofertas).

## Global Constraints

- **Migrações só aditivas. Sem `composer update`. Nenhum preenchimento.**
- **PHP, artisan, pint e phpstan só no PowerShell**, um processo pesado de cada
  vez. A suite Feature inteira é o controlador que a corre, no fim.
- **Commits:**
  - em português;
  - a mensagem fica num ficheiro escrito com heredoc do Bash ou com a
    ferramenta Write, nunca com `Set-Content` do PowerShell 5.1;
  - terminam com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`;
  - `git add` só dos ficheiros nomeados.
- **Tudo nasce desligado.** Sem nenhuma automação ligada, nenhum email novo
  sai e nenhum envio de hoje muda. Os testes que já existem dos emails das
  encomendas ficam verdes **sem lhes tocar**. Os das ofertas mudam (passam a
  sair pela caixa de saída), e só esses.
- **Antes um email perdido do que um repetido.** Cada envio é uma linha de
  `outbound_emails`; a corrida é única; o envio usa `sendNow()` (nunca
  `send()`, que põe na fila um Mailable `ShouldQueue`, e o `--tries=3` do
  worker podia repeti-lo).
- **A consulta dos candidatos (`due`) não escreve nada.** O mesmo `due` dá a
  contagem "se ligares agora, saem N" do backoffice e do MCP. O que um
  agendamento cria (o código da oferta) vai em `scheduled()`, dentro da
  transação.
- **Na hora de sair, tudo se volta a perguntar:** o gate (supressão, base,
  silêncio, limite), a automação ainda ligada (senão `skipped` com
  `automation_off`) e o `stillApplies` (senão `skipped` com
  `no_longer_applies`). Um sujeito que desapareceu (checkout apagado aos 30
  dias) conta como `no_longer_applies`.
- **Famílias e base legal:**
  - pagamento e carrinho abandonados (D1(a)): `customer` se
    `CustomerBase::includes`, senão `marketing` se há inscrição confirmada,
    senão a corrida fica com `skip_reason = no_base` e sem email;
  - cuidados, opinião, saudades e ofertas: `customer`;
  - voltou ao stock: `request`;
  - Multibanco a expirar, em produção, cancelada, reembolsada:
    `transactional`, sem promoção nenhuma no corpo.
- **Cada email de `customer` e de `marketing` leva a saída de um clique** (no
  rodapé e no `List-Unsubscribe` com `List-Unsubscribe-Post`): `customer`
  usa o link das ofertas (`RepeatOffers::unsubscribeUrl`), `marketing` o da
  newsletter (`Subscriptions::unsubscribeUrl`). Quem não tem para onde sair
  não recebe (`no_base`).
- **Só encomendas com email e de `sales_channel` `website` ou `manual`**
  disparam emails de encomenda (as da Etsy, Vinted e Instagram nunca).
- **Templates:** cada email novo é uma entrada `layered` do `TemplateCatalog`
  (assunto, introdução, fecho), com pré-visualização no `TemplatePreview`,
  textos por omissão deste plano e o resto (listas, painel Multibanco,
  botões, saída) fixo no Blade. O nome do cliente segue a regra do
  `order_payment_received` (variável `nome`, recurso `cliente`), menos no
  pagamento abandonado, que não leva nome (foi escrito por quem comprou e o
  email pode não ser dele).
- **Privacidade:** nada de emails nos logs, no Discord, nos URLs nem nos
  erros reportados (só ids e a classe da exceção). `automation_runs` e
  `stock_alerts` entram no exportar e no apagar do `ContactPrivacy` e no
  `model:prune` (24 meses as corridas; os avisos ver Tarefa 10).
- **Links nos emails:** assinados sobre o caminho e na rota sem idioma, com o
  host do `APP_URL`, como o `RepeatOffers::unsubscribeUrl`. Na
  pré-visualização e no teste, `link()` torna-os inertes.
- **Frontend:** sem cores fixas do Tailwind. Depois de mexer em TSX, corre a
  suite Unit. Os textos do backoffice são em português; os da montra seguem
  as traduções que a montra já tem.
- **Etiquetas:** cada `kind` e cada `skip_reason` novos entram em
  `EMAIL_KINDS` e `SKIP_REASONS` (`resources/js/types/marketing.ts`).

## Review Focus

1. **O varrimento corre duas vezes ao mesmo tempo**, ou volta a correr na
   hora seguinte: uma só corrida e um só email por sujeito e passo. (Tarefa 2)
2. **A pessoa paga entre o agendamento e a saída** (ou desliga-se a
   automação, ou sai da newsletter): a linha salta com o motivo, não sai.
   (Tarefas 2 e 5)
3. **Ligar uma automação numa loja com histórico** não manda emails de
   encomendas antigas: cada `due` tem a sua janela. (Tarefas 4 a 9)
4. **Um erro SMTP a meio de uma corrida de automações** tem os mesmos
   estados da newsletter (`queued`, `failed`, `unknown`), e o erro nunca leva
   o email ao relatório. (Tarefa 1)
5. **O link de recuperar o carrinho aberto por outra pessoa, ou com o
   produto já arquivado**: assinado, sem dados pessoais no URL, e as linhas
   que já não se vendem ficam de fora com um aviso. (Tarefas 5 e 9)

---

### Task 1: `OutboxDelivery`: o envio de um email sai do `NewsletterSender`

**Files:**
- Create: `app/Email/OutboxDelivery.php`
- Create: `database/migrations/2026_12_03_000010_add_automation_columns_to_outbound_emails_table.php`
- Modify: `app/Newsletter/NewsletterSender.php`, `app/Models/OutboundEmail.php`, `app/Mail/Concerns/UsesEmailTemplate.php`
- Test: `tests/Feature/Email/OutboxDeliveryTest.php`; os testes da newsletter ficam como estão

**Interfaces:**
- Produces:
  - **Colunas novas em `outbound_emails`:** `automation_run_id` (unsigned
    big int, nullable, **unique**; a FK vem na Tarefa 2 com a tabela) e
    `template_version` (unsigned int, nullable).
  - `OutboundEmail::SOURCE_AUTOMATION = 'automation'`.
  - `UsesEmailTemplate::emailTemplateKey(): string` (público, devolve o
    `templateKey()`).
  - **`OutboxDelivery`:**
    - `deliver(int $outboundId, Closure $check, Closure $build, string $label): bool`
      - `$check(OutboundEmail $row): ?string` devolve um motivo de salto
        (`skip_reason`) ou `null`; corre depois do gate.
      - `$build(OutboundEmail $row): Mailable` monta o email.
      - `$label` é o prefixo dos logs (`'Newsletter'` mantém os textos de
        hoje).
      - Devolve `false` numa recusa temporária ou de sessão (a corrida
        para), `true` no resto.
    - `markStaleAsUnknown(): void`.
  - O que faz, por esta ordem (a lógica que hoje está no
    `NewsletterSender::deliver`, `release`, `failed` e `classify`, sem mudar o
    comportamento): reserva atómica `queued → sending` com `attempts + 1`;
    gate; `$check`; adiar devolve a tentativa e põe `next_attempt_at`;
    saltar grava `skip_reason`; monta e manda com `Mail::to($row->email)->sendNow($mail)`
    com o cabeçalho `X-Outbox-Id`; grava `sent`, `sent_at`,
    `provider_message_id` e `template_version` (a versão do
    `EmailTemplates::state($mail->emailTemplateKey())` quando o Mailable usa
    o template; `null` se não houver gravação).
- O `NewsletterSender` passa a usar o `OutboxDelivery`; o seu `$check` devolve
  `GateDecision::REASON_NO_CONSENT` quando a linha não tem inscrição.
  `sendBatch(?int $limit = null): int` aceita um limite (`null` =
  `newsletter.per_minute`; `0` = só marca os `unknown` e fecha a newsletter
  acabada) e devolve quantas linhas tratou.

- [ ] **Step 1: Testes que falham** (`OutboxDeliveryTest`, com uma linha
  `transactional` e um Mailable de teste):
  - `test_a_row_is_claimed_once`: duas chamadas com o mesmo id, um email.
  - `test_check_reason_skips_the_row`
  - `test_deferral_gives_the_attempt_back`
  - `test_a_5xx_fails_a_4xx_requeues_and_a_timeout_after_data_is_unknown`
  - `test_the_error_log_never_has_the_address`
  - `test_a_queued_mailable_is_sent_now_not_queued`: com `Mail::fake()`,
    `assertSent` e `assertNothingQueued`.
  - `test_the_template_version_is_recorded`
- [ ] **Step 2: Correr e ver falhar.** Run: `php artisan test tests/Feature/Email/OutboxDeliveryTest.php`
- [ ] **Step 3: Implementar** e mudar o `NewsletterSender` para o usar.
- [ ] **Step 4: Correr** o teste novo e `php artisan test tests/Feature/Newsletter tests/Feature/Email` (verdes sem tocar nos testes da newsletter), pint e phpstan.
- [ ] **Step 5: Commit** — "Emails: o envio de uma linha da caixa de saída
  passa a ser partilhado"

### Task 2: O motor das automações

**Files:**
- Create: `database/migrations/2026_12_03_000020_create_automations_tables.php`
- Create: `app/Models/{Automation,AutomationRun}.php` (+ factories)
- Create: `app/Automations/{Automation,AutomationCandidate,Automations,AutomationSender,OptOutLink}.php`
- Create: `app/Console/Commands/{ScanAutomationsCommand,SendEmailsCommand}.php`
- Modify: `app/Email/OutboxGate.php`, `app/Email/GateDecision.php`, `routes/console.php`, `app/Marketing/ContactPrivacy.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/AutomationsTest.php`, `tests/Feature/Automations/AutomationSenderTest.php`, `tests/Feature/Email/OutboxGateTest.php` (casos novos)

**Interfaces:**
- Produces:
  - **Tabela `automations`:** `id`, `key` (string 60, unique), `enabled_at`
    (nullable), `enabled_by` (FK users, nullable, `nullOnDelete`),
    `settings` (json, nullable), timestamps. Ligada = `enabled_at` não nulo.
  - **Tabela `automation_runs`:** `id`, `automation` (string 60),
    `subject_type` (string 30), `subject_id` (unsigned big int), `step`
    (unsigned small int, default 1), `email` (string 255, normalizado),
    `family` (string 20, nullable), `skip_reason` (string 40, nullable),
    timestamps. Único em (`automation`, `subject_type`, `subject_id`, `step`);
    índice em `email`. Prunable aos 24 meses.
    `outbound_emails.automation_run_id` ganha a FK (`nullOnDelete`) — numa
    migração aditiva separada se o SQLite não deixar na mesma.
  - **`AutomationCandidate`** (readonly): `subjectType`, `subjectId`,
    `step`, `email` (normalizado), `?family` (`null` = sem base), `runAt`
    (`CarbonImmutable`), `?skipReason`.
  - **`Automation`** (abstrata):
    - `key(): string`, `label(): string`, `description(): string`,
      `templateKeys(): list<string>`;
    - `due(CarbonImmutable $now): iterable<AutomationCandidate>` (default
      vazio; as dos eventos não varrem);
    - `scheduled(AutomationRun $run): void` (default nada; dentro da
      transação);
    - `stillApplies(AutomationRun $run): bool`;
    - `mail(AutomationRun $run): Mailable` (com `UsesEmailTemplate`);
    - `externalEnabled(): ?bool` (default `null` = usa a tabela) e
      `setExternalEnabled(bool $on): void` (default `LogicException`).
  - **`Automations`** (singleton; a lista das classes numa constante que
    cada tarefa acrescenta):
    - `all(): array<string, Automation>`, `get(string $key): Automation`
      (desconhecida: `InvalidArgumentException`);
    - `enabled(string $key): bool`, `enable(string $key, ?User $by): void`,
      `disable(string $key, ?User $by): void`;
    - `settings(string $key): array<string, mixed>`,
      `saveSettings(string $key, array $settings): void`;
    - `dueCount(string $key, CarbonImmutable $now): int` (candidatos com
      família, sem os que já têm corrida);
    - `scan(CarbonImmutable $now): array<string, int>` (só as ligadas;
      quantos emails agendou cada uma);
    - `schedule(Automation $a, AutomationCandidate $c): ?AutomationRun`
      (só se ligada; `insertOrIgnore` da corrida; se entrou e tem família,
      `scheduled()` e a linha `queued` com `source_type = automation`,
      `source_id` = id da corrida, `kind` = o primeiro de
      `templateKeys()` para o passo — ver cada tarefa —, `next_attempt_at
      = runAt`; tudo numa transação);
    - `stats(string $key, CarbonImmutable $since): array{scheduled: int, sent: int, waiting: int, skipped: array<string, int>}`.
  - **`AutomationSender::sendBatch(int $limit): int`**: marca os `unknown`
    (`OutboxDelivery::markStaleAsUnknown`), escolhe até `$limit` linhas
    `queued` com `automation_run_id` e `next_attempt_at` nulo ou passado
    (por `next_attempt_at`, depois `id`) e manda-as pelo `OutboxDelivery`,
    com o `$check` = automação desligada (`automation_off`), sujeito ou
    `stillApplies` falso (`no_longer_applies`). Em produção, com o mailer
    `log`, `array`, `failover` ou `roundrobin`, não manda nada (regra do
    `NewsletterSender`).
  - **`OptOutLink::for(string $family, string $email): ?string`** (e
    `headers(?string $url): array` com o `List-Unsubscribe` e o
    `List-Unsubscribe-Post`): `customer` → link das ofertas do utilizador
    desse email; `marketing` → link da inscrição confirmada; resto `null`.
  - **Comandos:** `automations:scan` (sai logo se `ShopGate::allows(null)`
    for falso; output só com contagens) de 10 em 10 minutos, e
    `emails:send` (`AutomationSender` com `newsletter.per_minute`, depois
    `NewsletterSender::sendBatch` com o que sobrar) a cada minuto, os dois
    `withoutOverlapping` e com o alerta de falha. O `emails:send` substitui
    o `newsletter:send` no agendador; o comando `newsletter:send` fica.
  - **Gate:** `GateDecision::REASON_AUTOMATION_FIRST = 'automation_first'`.
    Uma linha da newsletter (`source_type = newsletter`) espera pelas 09:00
    do dia seguinte se o mesmo endereço tem uma linha `queued` de automação
    `marketing` ou `customer` com `next_attempt_at` nulo ou antes do fim do
    dia de Lisboa.
  - Motivos novos de `skip_reason`: `automation_off`, `no_longer_applies`,
    `no_base`, `automation_first` (este é de espera).
  - `ContactPrivacy`: exportar inclui as corridas do email; apagar apaga-as.

- [ ] **Step 1: Testes que falham**, com uma automação de teste registada no
  container (`AutomationsTest`):
  - `test_everything_starts_disabled_and_scan_schedules_nothing`
  - `test_a_candidate_is_scheduled_once_even_if_scanned_twice`
  - `test_a_candidate_without_family_leaves_a_skipped_run_and_no_email`
  - `test_due_count_matches_what_scan_schedules`
  - `test_scheduled_runs_inside_the_transaction`: um `scheduled()` que lança
    não deixa corrida nem linha.
  - `test_external_toggle_is_used_when_the_automation_has_one`
  - `test_scan_does_nothing_when_the_shop_is_closed` (no comando)
  `AutomationSenderTest`:
  - `test_a_due_row_is_sent_and_a_future_one_waits`
  - `test_disabled_automation_skips_with_automation_off`
  - `test_subject_gone_or_not_applying_skips_with_no_longer_applies`
  - `test_customer_row_waits_for_quiet_hours_and_daily_cap`
  - `test_emails_send_shares_the_budget_with_the_newsletter`
  `OutboxGateTest`:
  - `test_a_newsletter_row_yields_to_an_automation_due_today`
  - `test_an_automation_row_does_not_yield_to_the_newsletter`
  E no `ContactPrivacyTest` existente, um caso para as corridas.
- [ ] **Step 2: Correr e ver falhar.** Run: `php artisan test tests/Feature/Automations tests/Feature/Email/OutboxGateTest.php`
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Correr** os testes desta tarefa, `tests/Feature/Newsletter`,
  `tests/Feature/Marketing`, os do agendador (`routes/console.php`), pint e
  phpstan.
- [ ] **Step 5: Commit** — "Automações: corridas únicas, varrimento e envio
  pela caixa de saída"

### Task 3: As ofertas para voltar a comprar passam pelo motor

**Files:**
- Create: `app/Automations/RepeatOfferAutomation.php`
- Modify: `app/Customers/RepeatOffers.php`, `app/Console/Commands/SendRepeatOffersCommand.php`, `routes/console.php`, `app/Automations/Automations.php`, `app/Mail/{RepeatOfferMail,RepeatOfferReminderMail}.php` (só se preciso para o `sendNow`)
- Test: `tests/Feature/Customers/RepeatOffersTest.php` (e os outros das ofertas) ajustados

**Interfaces:**
- Consumes: `Automation`, `Automations::schedule`, `AutomationSender`.
- Produces: automação `repeat_offer`:
  - `externalEnabled()` lê e `setExternalEnabled()` escreve
    `StoreSettings::offers()['enabled']` (uma só verdade);
  - `due()`: passo 1 a partir de `RepeatOffers::due()` (sujeito `order`) e
    passo 2 a partir de `RepeatOffers::remindersDue()` (sujeito `order`,
    `runAt` agora), família `customer`;
  - `scheduled()`: no passo 1, cria o código e a `RepeatOffer` (o que hoje
    faz o `send` antes do `Mail::queue`); no passo 2, marca `reminded_at`;
  - `kind` e template: `repeat_offer` no passo 1, `repeat_offer_reminder` no
    passo 2;
  - `stillApplies`: as condições de hoje (encomenda paga, sem compra paga
    depois, código ativo e por usar no passo 2);
  - `mail()`: os Mailables de hoje, com o link de recusa.
- `RepeatOffers::send` e `remind` deixam de mandar emails (ou saem, se nada
  mais os usar). O `offers:send` passa a correr só o varrimento desta
  automação e sai do agendador (o `automations:scan` cobre-a). As
  `repeat_offers` que já existem continuam a impedir uma segunda oferta: não
  há preenchimento de corridas.

- [ ] **Step 1: Testes** — ajustar os testes das ofertas para a linha da
  caixa de saída e o envio pelo `AutomationSender`, e acrescentar:
  - `test_an_offer_waits_for_quiet_hours_and_the_daily_cap` (hoje só
    respeitava a supressão)
  - `test_the_settings_toggle_is_the_automation_toggle`
  - `test_an_order_with_an_old_repeat_offer_row_gets_nothing`
- [ ] **Step 2: Correr e ver falhar.**
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Correr** `tests/Feature/Customers`, `tests/Feature/Automations`,
  `tests/Feature/Email`, pint e phpstan.
- [ ] **Step 5: Commit** — "Ofertas: saem pelo motor das automações e
  passam pelo gate"

### Task 4: Referência Multibanco a expirar

**Files:**
- Create: `app/Automations/MultibancoExpiringAutomation.php`, `app/Mail/MultibancoExpiringMail.php`, `resources/views/mail/orders/multibanco-expiring.blade.php`
- Create (se o painel ainda não for partilhado): `resources/views/mail/orders/partials/multibanco.blade.php`, usado também pela confirmação (o HTML da confirmação fica byte a byte igual: as fixtures da Fase 2 confirmam)
- Modify: `TemplateCatalog.php`, `TemplatePreview.php`, `Automations.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/MultibancoExpiringTest.php`

**Interfaces:**
- Automação `multibanco_expiring`, família `transactional`, sujeito `order`,
  passo 1, template `multibanco_expiring`.
- `due`: encomendas `pending_payment` com `payment_status = pending`, de um
  checkout da loja, com email, cujo `multibanco_reference.expires_at` está
  entre agora + 6 h e agora + 48 h; `runAt` agora.
- `stillApplies`: ainda por pagar e `MultibancoReference::current()` não
  nulo.
- O email leva o painel Multibanco (entidade, referência, valor, pagar até,
  botão do talão), lido na hora de sair.
- Template (variáveis `encomenda`, `total`, `validade`, `marca`):
  - assunto: `Encomenda {{encomenda}}: a referência Multibanco expira em breve`
  - introdução: `Olá, a referência Multibanco da encomenda **{{encomenda}}** expira a {{validade}}. Se ainda quiseres a encomenda, paga até lá com estes dados:`
  - fecho: `Obrigado,\n{{marca}}`

- [ ] **Step 1: Testes:**
  - `test_due_only_inside_the_window_and_only_shop_orders`
  - `test_paid_before_leaving_skips`
  - `test_the_mail_has_the_reference_panel`
  - `test_confirmation_html_is_unchanged` (as fixtures da Fase 2 ficam
    verdes)
  - `test_preview_with_sample_data`
- [ ] **Step 2–4:** ver falhar, implementar, correr
  `tests/Feature/Automations tests/Feature/Email/Templates tests/Feature/Shop`,
  pint e phpstan.
- [ ] **Step 5: Commit** — "Automações: aviso da referência Multibanco a
  expirar"

### Task 5: Pagamento abandonado e o link que volta a encher o carrinho

**Files:**
- Create: `app/Automations/AbandonedPaymentAutomation.php`, `app/Mail/AbandonedPaymentMail.php`, `resources/views/mail/automations/abandoned-payment.blade.php`, `resources/views/mail/automations/partials/{items,opt-out}.blade.php`
- Create: `app/Http/Controllers/Store/CartRecoveryController.php`
- Modify: `app/Shop/Reorder.php` (extrair a reposição de linhas), `routes/store.php`, `TemplateCatalog.php`, `TemplatePreview.php`, `Automations.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/AbandonedPaymentTest.php`, `tests/Feature/Shop/CartRecoveryTest.php`

**Interfaces:**
- `Reorder::lines(?Cart $cart, iterable $lines): array{cart: Cart, skipped: int}`
  — cada linha com `variant_id`, `qty` e `personalization`; o
  `Reorder::into` passa a usá-lo, sem mudar o comportamento.
- Rota `GET /carrinho/recuperar/{checkout}` (`store.cart.recover-checkout`),
  assinada sobre o caminho, válida 14 dias, sem sessão: junta as linhas do
  `items_snapshot` ao carrinho do cookie (com os preços de agora; as que já
  não se vendem saltam e a página do carrinho mostra um aviso traduzido) e
  redireciona para o carrinho. Um checkout que já não existe ou já tem
  encomenda: carrinho com o aviso, nunca um erro.
- Automação `abandoned_payment`, sujeito `checkout`, passo 1, template
  `abandoned_payment`.
- `due`: checkouts `open`, sem `order_id`, com email (`lower(json_extract(customer, '$.email'))`)
  e `expires_at` entre agora − 48 h e agora − 1 h; só o mais recente de cada
  email; sem encomenda paga desse email criada depois do checkout; sem outra
  corrida `abandoned_payment` desse email nos últimos 7 dias. Família pela
  regra D1(a) das Global Constraints.
- `stillApplies`: o checkout ainda existe, `open`, sem encomenda, e nenhuma
  encomenda paga do email desde a criação dele.
- O email: lista fixa dos itens (nome, variante, quantidade), o botão
  "Voltar ao carrinho" para o link assinado e a saída da família. Sem preços
  (podem ter mudado).
- Template (variáveis `marca`; sem nome):
  - assunto: `Ficou uma compra a meio na {{marca}}`
  - introdução: `Começaste uma compra na {{marca}} e o pagamento não chegou ao fim. Guardámos o que escolheste:`
  - fecho: `Se tiveres alguma dúvida, responde a este email.\n\nObrigado,\n{{marca}}`

- [ ] **Step 1: Testes:**
  - `test_due_window_newest_checkout_per_email_and_once_a_week`
  - `test_family_follows_d1a_and_without_base_no_email`
  - `test_paid_after_scheduling_skips`
  - `test_the_mail_lists_items_has_the_link_and_the_opt_out`
  - `CartRecoveryTest`: `test_a_signed_link_refills_the_cart`,
    `test_an_unsigned_or_expired_link_is_refused`,
    `test_archived_variants_are_skipped_with_a_notice`,
    `test_a_completed_or_pruned_checkout_shows_the_cart_without_error`
  - O `ReorderTest` que já existe fica verde.
- [ ] **Step 2–4:** ver falhar, implementar, correr
  `tests/Feature/Automations tests/Feature/Shop tests/Feature/Customers`,
  pint e phpstan.
- [ ] **Step 5: Commit** — "Automações: pagamento abandonado, com o link
  para voltar ao carrinho"

### Task 6: Cuidados com a peça e pedido de opinião

**Files:**
- Create: `app/Automations/{CareTipsAutomation,ReviewRequestAutomation}.php`, `app/Automations/Concerns/ShippedOrders.php` (a consulta comum), `app/Mail/{CareTipsMail,ReviewRequestMail}.php` e as vistas
- Modify: `TemplateCatalog.php`, `TemplatePreview.php`, `Automations.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/ShippedFollowUpsTest.php`

**Interfaces:**
- A consulta comum: encomendas pagas, nem canceladas nem reembolsadas, com
  email, de um checkout da loja com `marketing_opt_out = false`, de um
  utilizador da `CustomerBase`, com `shipped_at` numa janela.
- `care_tips` (sujeito `order`, família `customer`): `shipped_at` entre
  agora − 7 dias e agora − 3 dias; **uma vez por email, para sempre** (a
  primeira peça).
- `review_request` (sujeito `order`, família `customer`): `shipped_at` entre
  agora − 14 dias e agora − 10 dias; uma vez por email a cada 90 dias. A
  definição `url` (opcional, `https://` válido) em `Automations::settings`:
  com ela, o email leva o botão "Deixar a minha opinião"; sem ela, a linha
  fixa "Basta responder a este email." Nunca há prémio por opinar.
- `stillApplies` nas duas: a encomenda continua paga e não cancelada nem
  reembolsada.
- Templates (variáveis `nome`, `encomenda`, `marca`):
  - `care_tips`
    - assunto: `Como cuidar da tua peça da {{marca}}`
    - introdução: `Olá {{nome}}, a encomenda **{{encomenda}}** já deve ter chegado. Ficam aqui uns cuidados para a peça durar muitos anos:\n\n– Longe do sol direto e de fontes de calor, como radiadores ou um carro ao sol: o plástico pode deformar.\n– Para limpar, chega um pano macio e ligeiramente húmido. Evita álcool e produtos agressivos.\n– Se a peça tiver partes que encaixam, encaixa e desencaixa com calma.`
    - fecho: `Qualquer dúvida, responde a este email.\n\nObrigado,\n{{marca}}`
  - `review_request`
    - assunto: `O que achaste da encomenda {{encomenda}}?`
    - introdução: `Olá {{nome}}, já passaram uns dias desde que a encomenda **{{encomenda}}** chegou. Gostávamos muito de saber o que achaste: a tua opinião ajuda-nos a melhorar e ajuda outras pessoas a escolher.`
    - fecho: `Obrigado,\n{{marca}}`

- [ ] **Step 1: Testes:**
  - `test_windows_and_once_per_email_rules`
  - `test_only_customer_base_orders`
  - `test_review_button_only_with_a_url_and_the_url_is_validated`
  - `test_refunded_after_scheduling_skips`
  - `test_both_carry_the_opt_out`
- [ ] **Step 2–4:** ver falhar, implementar, correr
  `tests/Feature/Automations tests/Feature/Email/Templates`, pint e phpstan.
- [ ] **Step 5: Commit** — "Automações: cuidados com a peça e pedido de
  opinião"

### Task 7: Saudades

**Files:**
- Create: `app/Automations/WinBackAutomation.php`, `app/Mail/WinBackMail.php` e a vista
- Modify: `TemplateCatalog.php`, `TemplatePreview.php`, `Automations.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/WinBackTest.php`

**Interfaces:**
- `win_back`, sujeito `user`, família `customer`, **passo = o ano de Lisboa**
  (uma por pessoa e por ano, pelo índice único).
- `due`: utilizadores da `CustomerBase` cuja última encomenda paga (nem
  cancelada nem reembolsada) tem `created_at` entre agora − 365 dias e
  agora − 120 dias.
- `stillApplies`: nenhuma encomenda paga do utilizador depois da criação da
  corrida, e ainda na `CustomerBase`.
- O email: botão "Ver a loja" (página inicial da montra) e a saída.
- Template (variáveis `nome`, `marca`):
  - assunto: `Há novidades na {{marca}}`
  - introdução: `Olá {{nome}}, já há algum tempo que não passas pela {{marca}}. Entretanto chegaram peças novas à loja.`
  - fecho: `Obrigado,\n{{marca}}`

- [ ] **Step 1: Testes:** `test_window_120_to_365_days`,
  `test_once_per_person_per_year`, `test_a_new_purchase_skips`,
  `test_not_customer_base_gets_nothing`
- [ ] **Step 2–5:** como as anteriores. Commit — "Automações: saudades, ao
  fim de 120 dias sem comprar"

### Task 8: Eventos da encomenda: enviada, em produção, cancelada e reembolsada

**Files:**
- Create: `app/Events/{OrderStatusChanged,OrderItemProductionChanged}.php` (os dois `ShouldDispatchAfterCommit`)
- Create: `app/Listeners/{SendOrderShippedMail,TriggerOrderAutomations}.php`
- Create: `app/Automations/{OrderInProductionAutomation,OrderCancelledAutomation,OrderRefundedAutomation}.php`, `app/Mail/{OrderInProductionMail,OrderCancelledMail,OrderRefundedMail}.php` e as vistas
- Modify: `app/Services/OrderService.php` (`transitionOrder` despacha o evento no lugar do envio em linha; `setItemProductionStatus` despacha o seu), `TemplateCatalog.php`, `TemplatePreview.php`, `Automations.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/OrderEventsTest.php`; **os testes do "enviada" ficam como estão**

**Interfaces:**
- `OrderStatusChanged(Order $order, string $from, string $to)` em cada
  transição feita; `OrderItemProductionChanged(OrderItem $item, string $from, string $to)`.
- `SendOrderShippedMail`: quando `to = shipped` e há email, o
  `OrderShippedMail` de hoje, nas mesmas condições.
- `TriggerOrderAutomations` chama `Automations::schedule` (só faz algo se a
  automação estiver ligada), para encomendas com email e de `sales_channel`
  `website` ou `manual`, `runAt` agora, sujeito `order`, passo 1:
  - `order_in_production`: o primeiro item a passar para `printing`, numa
    encomenda paga;
  - `order_cancelled`: `to = cancelled`;
  - `order_refunded`: `to = refunded`.
- `stillApplies`: em produção — não cancelada nem reembolsada; cancelada —
  ainda `cancelled`; reembolsada — ainda `refunded`.
- Templates (variáveis `nome`, `encomenda`, `total`, `marca`; fecho
  `Obrigado,\n{{marca}}` nos três):
  - `order_in_production`: `A encomenda {{encomenda}} já está a ser feita` /
    `Olá {{nome}}, começámos a fazer a encomenda **{{encomenda}}**. Avisamos-te quando seguir.`
  - `order_cancelled`: `A encomenda {{encomenda}} foi cancelada` /
    `Olá {{nome}}, a encomenda **{{encomenda}}** foi cancelada.\n\nSe não pediste o cancelamento ou tens alguma dúvida, responde a este email.`
  - `order_refunded`: `Reembolso da encomenda {{encomenda}}` /
    `Olá {{nome}}, fizemos o reembolso da encomenda **{{encomenda}}** ({{total}}). Conforme o meio de pagamento, pode demorar uns dias a aparecer na tua conta.`

- [ ] **Step 1: Testes:**
  - `test_events_fire_after_commit_and_not_on_rollback`
  - `test_shipped_mail_still_goes_through_the_listener`
  - `test_in_production_once_per_order_and_only_when_paid`
  - `test_cancelled_and_refunded_only_for_website_and_manual_with_email`
  - `test_disabled_automations_do_nothing`
  - `test_etsy_import_never_triggers`
- [ ] **Step 2–4:** ver falhar, implementar, correr `tests/Feature/Admin`,
  `tests/Feature/Mcp`, `tests/Feature/Shop`, `tests/Feature/Stripe`,
  `tests/Feature/Etsy`, `tests/Feature/Automations`, pint e phpstan.
- [ ] **Step 5: Commit** — "Encomendas: eventos de estado; emails de
  produção, cancelamento e reembolso"

### Task 9: Carrinho abandonado com sessão

**Files:**
- Create: `database/migrations/2026_12_03_000030_add_user_id_to_carts_table.php`
- Create: `app/Automations/AbandonedCartAutomation.php`, `app/Mail/AbandonedCartMail.php` e a vista (reusa as partes da Tarefa 5)
- Modify: `app/Models/Cart.php`, `app/Shop/CartService.php` (a escrita do carrinho por um cliente com sessão grava o `user_id`; a equipa nunca), `app/Http/Controllers/Store/CartRecoveryController.php`, `routes/store.php`, `TemplateCatalog.php`, `TemplatePreview.php`, `Automations.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/AbandonedCartTest.php`, `tests/Feature/Shop/CartRecoveryTest.php`

**Interfaces:**
- `carts.user_id` (FK users, nullable, `nullOnDelete`, indexado).
- Rota `GET /carrinho/retomar/{cart}` (`store.cart.recover-cart`), assinada
  e válida 14 dias: junta as linhas desse carrinho ao carrinho do cookie
  pelo `Reorder::lines` (o token do carrinho original nunca vai para o
  browser).
- `abandoned_cart`, sujeito `cart`, passo 1, família pela regra D1(a).
- `due`: carrinhos com `user_id` de um cliente, com itens, `updated_at` entre
  agora − 72 h e agora − 24 h, sem checkout desse carrinho nas últimas 72 h,
  sem encomenda paga do utilizador depois do `updated_at`, e sem outra
  corrida `abandoned_cart` desse email nos últimos 14 dias.
- `stillApplies`: o carrinho existe, tem itens, não mudou de dono, não houve
  checkout nem compra paga depois da corrida.
- Template (variáveis `nome`, `marca`):
  - assunto: `Deixaste peças no carrinho da {{marca}}`
  - introdução: `Olá {{nome}}, guardámos o teu carrinho. Quando quiseres, é só voltar:`
  - fecho: `Obrigado,\n{{marca}}`

- [ ] **Step 1: Testes:** `test_a_customer_cart_gets_the_user_and_staff_never`,
  `test_due_window_and_exclusions`, `test_checkout_after_scheduling_skips`,
  `test_the_recovery_link_copies_lines_without_exposing_the_token`
- [ ] **Step 2–5:** como as anteriores. Commit — "Automações: carrinho
  abandonado de quem tem sessão"

### Task 10: "Avisa-me quando voltar"

**Files:**
- Create: `database/migrations/2026_12_03_000040_create_stock_alerts_table.php`, `app/Models/StockAlert.php`
- Create: `app/Events/VariantRestocked.php` (`ShouldDispatchAfterCommit`), `app/Listeners/TriggerBackInStock.php`
- Create: `app/Automations/BackInStockAutomation.php`, `app/Mail/BackInStockMail.php` e a vista
- Create: `app/Http/Controllers/Store/StockAlertController.php` e o formulário na página do produto da montra (o componente da variante)
- Modify: `app/Services/StockService.php`, `routes/store.php`, `app/Marketing/ContactPrivacy.php`, `routes/console.php` (prune), as traduções da montra, `TemplateCatalog.php`, `TemplatePreview.php`, `Automations.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/BackInStockTest.php`, `tests/Feature/Shop/StockAlertTest.php`

**Interfaces:**
- Tabela `stock_alerts`: `id`, `variant_id` (FK, `cascadeOnDelete`), `email`
  (normalizado), `notified_at` (nullable), timestamps; único
  (`variant_id`, `email`). Prunable: avisados há mais de 30 dias e por
  avisar há mais de 12 meses.
- `POST /avisar-stock/{variant}` (throttle 5 por minuto por IP, `honeypot`
  como o formulário "avisar" da lista "em breve"): só para variantes de
  produtos `in_stock`, sem `allow_backorder`, ativos e sem stock disponível;
  responde sempre o mesmo ("Avisamos-te quando voltar."), quer o email já lá
  estivesse quer não. Sem confirmação dupla: é um pedido de um só email.
- O formulário aparece na montra só nessas variantes (email e botão
  "Avisa-me").
- `VariantRestocked(Variant $variant)`: o `StockService` despacha-o quando o
  disponível (`stock − reserved_stock`) passa de 0 para mais de 0.
- `back_in_stock`, sujeito `stock_alert`, passo 1, família `request`: o
  listener agenda uma corrida por aviso por avisar (se a automação estiver
  ligada) e o `scheduled()` marca o `notified_at`.
- `stillApplies`: a variante continua ativa e com stock disponível.
- `ContactPrivacy`: exportar e apagar incluem os avisos do email.
- Template (variáveis `produto`, `marca`):
  - assunto: `Voltou: {{produto}}`
  - introdução: `Pediste para te avisarmos: **{{produto}}** já está disponível na {{marca}}.`
  - fecho: `Obrigado,\n{{marca}}`
  - fixo no Blade: o botão "Ver a peça" e "Recebes este email porque pediste
    o aviso. Não voltamos a escrever sobre esta peça."

- [ ] **Step 1: Testes:**
  - `test_form_only_for_out_of_stock_in_stock_variants`
  - `test_same_answer_whether_new_or_repeated`
  - `test_honeypot_and_throttle`
  - `test_restock_from_zero_schedules_one_email_per_alert`
  - `test_restock_while_still_in_stock_does_nothing`
  - `test_sold_out_again_before_leaving_skips`
  - `test_privacy_export_and_erase_include_alerts`
- [ ] **Step 2–4:** ver falhar, implementar, correr
  `tests/Feature/Automations tests/Feature/Shop tests/Feature/Marketing`,
  a suite Unit (TSX), pint e phpstan.
- [ ] **Step 5: Commit** — "Automações: avisa-me quando voltar ao stock"

### Task 11: Backoffice das automações

**Files:**
- Create: `app/Http/Controllers/Admin/Marketing/AutomationController.php`, `resources/js/pages/admin/automacoes/index.tsx`
- Modify: `routes/web.php`, `resources/js/components/app-sidebar.tsx`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Admin/AutomationAdminTest.php`

**Interfaces:**
- Rotas (grupo `admin`, prefixo `marketing/automacoes`):
  `GET` (`marketing.automations.index`), `POST {key}/ligar`
  (`…enable`, com `dueCount` esperado), `POST {key}/desligar` (`…disable`),
  `PUT {key}/definicoes` (`…settings`, só o `url` do `review_request`). Uma
  chave fora da lista dá 404.
- A página: para cada automação, rótulo, descrição, família, estado, os
  números dos últimos 30 dias (`stats`), quantas sairiam agora se ligada
  (`dueCount`) e links para os templates dela.
- **Ligar pede confirmação** num diálogo: "Ao ligar, saem já N emails" (o
  `dueCount` do servidor). O `POST` leva esse N; se o número mudou, recusa
  com "O número mudou entretanto. Vê outra vez." e nada muda.
- Menu: "Automações", entre "Contactos" e "Templates".

- [ ] **Step 1: Testes:** `test_lists_every_automation_with_numbers`,
  `test_enable_with_the_same_count_and_refuse_when_it_changed`,
  `test_disable`, `test_review_url_is_validated`,
  `test_unknown_key_is_404`, `test_staff_without_admin_cannot`
- [ ] **Step 2–4:** ver falhar, implementar, correr o teste, a suite Unit,
  `npm run types` e `npm run lint`, pint e phpstan.
- [ ] **Step 5: Commit** — "Backoffice: página das automações"

### Task 12: MCP das automações

**Files:**
- Create: `app/Mcp/Tools/Read/AutomationsListTool.php`, `app/Mcp/Tools/Write/{AutomationEnableTool,AutomationDisableTool}.php`, `app/Mcp/Support/ConfirmationTokens.php`
- Modify: `app/Mcp/Tools/Write/TemplateSaveTool.php` (passa a usar o `ConfirmationTokens`, sem mudar o comportamento), o registo das ferramentas no servidor MCP
- Test: `tests/Feature/Mcp/AutomationToolsTest.php`; o teste do `template_save` fica verde sem mudanças

**Interfaces:**
- `ConfirmationTokens`: `issue(string $purpose, string $fingerprint): string`
  (40 caracteres, 10 minutos, na cache) e
  `consume(string $purpose, string $token, string $fingerprint): bool` (uso
  único, sai da cache mesmo quando não bate certo).
- `automations_list` (ler): chave, rótulo, descrição, família, ligada, os
  `stats` de 30 dias e o `dueCount`. Sem emails.
- `automation_enable` (escrever, `WriteTool`), em dois passos como o
  `template_save`: sem `confirmacao`, devolve o que está em jogo (rótulo,
  `dueCount`, os assuntos de exemplo dos templates) e a confirmação; com
  ela, liga só se a impressão bater (chave, `dueCount`, as versões dos
  templates, a conta e o `CurrentToken`).
- `automation_disable` (escrever): desliga num só passo.

- [ ] **Step 1: Testes:** `test_list_has_no_emails`,
  `test_enable_needs_the_second_call_with_the_token`,
  `test_token_is_single_use_and_bound_to_count_and_templates`,
  `test_disable_in_one_call`, `test_write_scope_is_required`
- [ ] **Step 2–4:** ver falhar, implementar, correr `tests/Feature/Mcp`,
  pint e phpstan.
- [ ] **Step 5: Commit** — "MCP: listar, ligar e desligar automações"

### Task 13: Portões finais e notas de deploy (o controlador)

- [ ] Acrescentar às notas de deploy (`2026-12-01-comunicacoes-fase-1-deploy.md`,
  secção nova "Fase 3"): o `emails:send` substitui o `newsletter:send` no
  agendador; o `automations:scan` corre de 10 em 10 minutos e só com a loja
  a vender; tudo nasce desligado; o `offers:send` saiu do agendador; ligar
  primeiro uma de cada vez e ver os números; o `url` das opiniões.
- [ ] Correr, um de cada vez: `vendor/bin/pint --test`, `vendor/bin/phpstan`,
  `npm run lint`, `npm run types`, `npm run build`, a suite Unit e a suite
  Feature inteira.
- [ ] Revisão final do ramo, correções, e só depois perguntar ao dono pelo
  merge.
