# Comunicações, Fase 1: motor de envio e contactos — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Todos os emails passam a sair por um caminho que respeita a base
legal, a supressão, as horas de silêncio e o limite diário, e ficam
registados. O backoffice ganha a lista de contactos e a ficha de cada um, com
notas, exportação e apagamento. O MCP passa a poder ler os contactos.

**Architecture:**
- **Supressão.** Uma tabela de supressões, com o email e um HMAC do email, e
  um serviço que diz se um endereço pode receber uma dada família de email.
- **Caixa de saída.** As `newsletter_deliveries` do ramo da newsletter
  generalizam-se em `outbound_emails`. O `NewsletterSender` passa a perguntar
  a um `OutboxGate`, antes de cada envio, se a linha sai, salta ou espera.
- **Emails diretos.** Os Mailables que saem diretamente pela fila do Laravel
  (encomendas, links, ofertas) declaram a família num cabeçalho. Dois listeners dos eventos de
  mail cancelam-nos para endereços suprimidos e registam-nos.
- **Devoluções e queixas.** Chegam por um webhook da Brevo.
- **Contactos.** São uma vista de leitura sobre `users`,
  `newsletter_subscriptions` e `orders`. Não há uma tabela de contactos.

**Tech Stack:** Laravel 13.34, Inertia 3 + React/TS, SQLite (WAL), PHPUnit 12,
Laravel MCP, agendador (`routes/console.php`).

**Spec:** `docs/superpowers/specs/2026-11-30-comunicacoes-email-crm-design.md`
(secções "Base legal", "Arquitetura", "Direitos do titular", "MCP" e a linha
da Fase 1 em "Fases"). Assume a Fase 0: o ramo `worktree-google-newsletter`
já está no `main` (merge de 2026-11-30).

**Desvio ao desenho, a confirmar na revisão do plano:** os eventos do domínio
(`OrderPaid`, `OrderShipped`, …) passam para a Fase 3. É lá que têm o primeiro
consumidor, as automações. Na Fase 1 os envios em linha ficam onde estão, e
o registo e a supressão fazem-se pelos eventos de mail do Laravel
(`MessageSending`, `MessageSent`). Assim a Fase 1 não mexe no caminho da
compra.

## Global Constraints

- **Migrações só aditivas.** A BD de produção tem dados: nada de `change()`,
  `dropColumn`, `rename` nem `migrate:fresh`. A tabela `newsletter_deliveries`
  fica, sem uso.
- **Sem `composer update`.** O Laravel está preso na 13.34. Esta fase não
  precisa de pacotes novos.
- **PHP, artisan, pint e phpstan só no PowerShell,** um processo pesado de cada
  vez. A suite Feature demora mais de 15 min e corre sempre em segundo plano.
- **Commits:**
  - em português, com a mensagem num ficheiro do scratchpad e
    `git commit -F`;
  - nunca `git add -A` nem `.omc/`;
  - terminam com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **Famílias de email** (constantes em `App\Email\EmailFamily`):
  `transactional`, `request`, `customer`, `marketing`, e mais `internal`
  (equipa, chaves API), que nunca se regista nem se bloqueia.
- **Supressão:**
  - nos transacionais, só o motivo `hard_bounce` bloqueia;
  - em `request`, `customer` e `marketing`, bloqueia qualquer motivo
    (`hard_bounce`, `complaint`, `manual`, `erasure`).
- **Horas de silêncio:** `marketing` e `customer` só saem entre as 09:00 e as
  20:00 de `Europe/Lisbon`. Fora disso, a linha espera pelas 09:00 seguintes.
- **Limite diário:** 1 email `marketing` ou `customer` por endereço e por dia
  de Lisboa. O segundo espera pelas 09:00 do dia seguinte. `request` e
  `transactional` não contam e não esperam.
- **A base `customer`** é sempre a de `App\Customers\CustomerBase` (Tarefa 2).
  Nunca se reescreve a regra noutro sítio.
- **Emails comparam-se normalizados** com `PromoCode::normalizeEmail()`
  (lower + trim).
- **Nada de emails nos logs, no Discord nem nos URLs.** Os logs levam ids e
  hashes. As fichas de contacto abrem por uma chave cifrada (`ContactKey`).
- **No MCP**, um contacto aparece só com o email mascarado (`a***@exemplo.pt`)
  e o primeiro nome com a inicial, como os clientes no `orders_list`. Nada de
  telefone, NIF nem morada.
- **Sem cores fixas do Tailwind**, só os tokens do tema. Depois de mexer em TSX
  corre também a suite Unit (`DesignTokensTest`).
- **Textos do backoffice em português**, no TSX, como nas outras páginas de
  admin.

## Review Focus

1. **Mudança da hora.** Uma linha adiada às 08:30 de Lisboa em julho (07:30
   UTC) sai às 08:00 UTC, e em dezembro às 09:00 UTC. (Tarefa 4)
2. **A mesma pessoa em três sítios,** com maiúsculas diferentes (conta,
   inscrição, encomenda), é um só contacto, com os totais certos. (Tarefa 7)
3. **Sair da newsletter entre o "Enviar" e o envio da linha:** a linha salta
   com `no_consent` e não sai. (Tarefa 4)
4. **Mails já na fila no momento do deploy** (um `RepeatOfferMail` serializado
   antes): ao sair, levam a família e passam pela supressão como os novos.
   (Tarefa 5)
5. **Uma devolução de um email enviado antes da Fase 1,** sem
   `provider_message_id` conhecido, suprime na mesma, pelo endereço.
   (Tarefa 6)

---

### Task 1: Famílias e supressões

**Files:**
- Create: `app/Email/EmailFamily.php`
- Create: `app/Email/Suppressions.php`
- Create: `app/Models/EmailSuppression.php`
- Create: `database/migrations/2026_12_01_000010_create_email_suppressions_table.php`
- Create: `database/factories/EmailSuppressionFactory.php`
- Test: `tests/Feature/Email/SuppressionsTest.php`

**Interfaces:**
- Produces:
  - `EmailFamily::TRANSACTIONAL|REQUEST|CUSTOMER|MARKETING|INTERNAL`
    (strings iguais aos nomes, em minúsculas) e `EmailFamily::ALL`.
  - `EmailSuppression::REASON_HARD_BOUNCE|REASON_COMPLAINT|REASON_MANUAL|REASON_ERASURE`.
  - Em `Suppressions`:
    - `hash(string $email): string`
    - `suppress(string $email, string $reason, ?string $source = null): void`
    - `blocks(string $email, string $family): bool`
    - `reasonFor(string $email): ?string`
    - `lift(string $email, string $reason): void`

- [ ] **Step 1: Migração.** Tabela `email_suppressions`, com **uma linha por
  motivo**:
  - `id`;
  - `email` (string 255, nullable);
  - `email_hash` (char 64);
  - `reason` (string 20);
  - `source` (string 40, nullable);
  - timestamps;
  - unique(`email_hash`, `reason`).

  O hash é `hash_hmac('sha256', normalizeEmail($email), config('app.key'))`,
  porque um sha256 simples revertia-se com um dicionário de emails. Rodar a
  `APP_KEY` deixa os apagamentos antigos sem efeito: fica escrito no
  docblock de `Suppressions::hash` e nas notas de deploy.

- [ ] **Step 2: Escrever os testes que falham**
  - `test_a_hard_bounce_blocks_every_family_but_internal`:
    - `blocks('Ana@X.pt ', f)` é `true` em todas as famílias menos
      `internal`.
  - `test_a_complaint_blocks_marketing_but_not_transactional`:
    - `complaint` → `blocks(..., MARKETING)` é `true`;
    - `blocks(..., TRANSACTIONAL)` é `false`.
  - `test_an_erasure_keeps_only_the_hash`:
    - depois de `suppress('ana@x.pt', ERASURE)`, a linha tem `email = null`;
    - `blocks('ANA@x.pt', CUSTOMER)` é `true`.
  - `test_the_same_reason_twice_keeps_one_row`.
  - `test_a_hard_bounce_after_a_complaint_still_blocks_transactional`:
    complaint e depois hard_bounce → 2 linhas, e
    `blocks(..., TRANSACTIONAL)` é `true`.
  - `test_an_erasure_clears_the_email_of_every_row_of_that_person`.
  - `test_lift_removes_only_that_reason`: com erasure e complaint, um
    `lift(email, ERASURE)` deixa o complaint, e `blocks(..., MARKETING)`
    continua `true`.
- [ ] **Step 3: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Email/SuppressionsTest.php`
  Expected: FAIL (a classe não existe)
- [ ] **Step 4: Implementar** `EmailFamily`, `EmailSuppression` e
  `Suppressions`.
  - `blocks` devolve sempre `false` para `INTERNAL`. Com `TRANSACTIONAL`, só
    `hard_bounce` bloqueia.
  - `suppress` é um `firstOrCreate` por (hash, motivo). Uma `erasure` põe o
    `email` a `null` em todas as linhas desse hash.
  - `reasonFor` devolve o motivo mais forte, por esta ordem: hard_bounce,
    complaint, erasure, manual.
- [ ] **Step 5: Correr e ver passar** (o mesmo comando)
- [ ] **Step 6: Commit** — "Emails: famílias e lista de supressão"

### Task 2: `CustomerBase`, a regra única do "cliente"

**Files:**
- Create: `app/Customers/CustomerBase.php`
- Modify: `app/Customers/RepeatOffers.php:204-214` (o `acceptsOffers` passa a
  delegar)
- Test: `tests/Feature/Customers/CustomerBaseTest.php`

**Interfaces:**
- Produces:
  - `CustomerBase::users(): Builder<User>`: clientes (`scopes('customers')`)
    com `marketing_opt_out_at` nulo e com pelo menos uma encomenda que
    cumpre três condições:
    - `payment_status = paid`;
    - `status` fora de `cancelled` e `refunded`;
    - um checkout (`checkouts.order_id`) com `marketing_opt_out = false`.
  - `CustomerBase::includes(string $email): bool`
  - `CustomerBase::constrainUser(Builder $query): Builder`: o filtro do
    utilizador sozinho, que é o que o `RepeatOffers::acceptsOffers` usa hoje.

- [ ] **Step 1: Testes que falham**
  - `test_a_store_purchase_without_the_box_counts`;
  - `test_backoffice_and_payment_link_orders_do_not_count`: a encomenda paga
    não tem checkout;
  - `test_a_checkout_from_before_the_box_does_not_count`:
    `marketing_opt_out = null`;
  - `test_an_opt_out_or_a_staff_account_does_not_count`;
  - `test_cancelled_and_refunded_orders_do_not_count`;
  - `test_includes_ignores_case_and_spaces`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Customers/CustomerBaseTest.php`
- [ ] **Step 3: Implementar** `CustomerBase`. O `RepeatOffers::acceptsOffers`
  passa a chamar `CustomerBase::constrainUser`. A consulta `due()` não muda,
  porque continua a exigir a caixa **naquela** encomenda.
- [ ] **Step 4: Correr os testes novos e os das ofertas**

  Run:
  `php artisan test tests/Feature/Customers/CustomerBaseTest.php tests/Feature/Customers/RepeatOffersTest.php`
  Expected: PASS. Se o ficheiro das ofertas tiver outro nome, encontrá-lo com
  `grep -rl RepeatOffers tests/`.
- [ ] **Step 5: Commit** — "Clientes: uma só regra para quem pode receber
  ofertas"

### Task 3: A caixa de saída substitui as entregas da newsletter

**Files:**
- Create: `database/migrations/2026_12_01_000020_create_outbound_emails_table.php`
- Create: `app/Models/OutboundEmail.php`
- Create: `database/factories/OutboundEmailFactory.php`
- Modify: `app/Models/Newsletter.php` (`deliveries()` e `deliveryCounts()`)
- Modify: `app/Newsletter/NewsletterSender.php` (troca `NewsletterDelivery` por
  `OutboundEmail`)
- Modify: `app/Http/Controllers/Admin/NewsletterController.php` (onde ler as
  entregas)
- Delete: `app/Models/NewsletterDelivery.php`,
  `database/factories/NewsletterDeliveryFactory.php` (se existir)
- Modify: `tests/Feature/Newsletter/*.php` (troca o modelo)
- Test: `tests/Feature/Email/OutboundEmailMigrationTest.php`

**Interfaces:**
- Produces:
  - Tabela `outbound_emails`:
    - `id`;
    - `email` (string 255);
    - `family` (string 20);
    - `kind` (string 60, ex. `newsletter`, `order_confirmation`);
    - `source_type` (string 40, nullable) e `source_id` (nullable);
    - `newsletter_subscription_id` (nullable, FK `nullOnDelete`);
    - `status` (string 20, default `queued`);
    - `skip_reason` (string 40, nullable);
    - `attempts` (unsigned tinyint);
    - `next_attempt_at`, `reserved_at`, `sent_at` (nullable);
    - `provider_message_id` (string 255, nullable, index);
    - `problem` (string 20, nullable: `hard_bounce` ou `complaint`);
    - timestamps.
  - Índices:
    - unique(`source_type`, `source_id`, `email`): o SQLite deixa repetir
      quando `source_id` é nulo, que é o caso dos emails diretos;
    - index(`status`, `next_attempt_at`);
    - index(`email`, `sent_at`).
  - `OutboundEmail::STATUS_QUEUED|SENDING|SENT|FAILED|UNKNOWN|SKIPPED` e
    `OutboundEmail::SOURCE_NEWSLETTER = 'newsletter'`.
  - `Newsletter::deliveries(): HasMany<OutboundEmail>` (`source_id`, com
    `source_type = newsletter`).

- [ ] **Step 1: Teste que falha.**
  `test_the_migration_copies_existing_deliveries`:
  - cria uma newsletter, duas inscrições e duas `newsletter_deliveries`
    (por `DB::table`, uma `sent` e uma `unknown`);
  - chama o método público `copyDeliveries()` da migração (`require` do
    ficheiro);
  - confere duas `outbound_emails` com o email da inscrição,
    `family = marketing`, `kind = newsletter`, e o estado, as tentativas, o
    `reserved_at` e o `sent_at` iguais;
  - uma entrega `sending` passa a `unknown`, para nunca ficar presa nem
    bloquear newsletters futuras pelo `anotherIsSending`;
  - chamá-lo outra vez não duplica nada (`insertOrIgnore`).
- [ ] **Step 1b: Teste da retenção.**
  `test_emails_older_than_24_months_are_pruned`. O `OutboundEmail` usa
  `Prunable`, com `sent_at` ou `created_at` anteriores a 24 meses, e entra na
  lista do `model:prune` em `routes/console.php`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Email/OutboundEmailMigrationTest.php`
- [ ] **Step 3: Implementar.**
  - **Migração:** o `up()` cria a tabela e chama `copyDeliveries()`.
  - **Modelo:** `OutboundEmail`, com `subscription()` belongsTo.
  - **`NewsletterSender`:**
    - o `start` insere linhas com `email`, `family`, `kind`, `source_*` e
      `newsletter_subscription_id`;
    - o `finishIfDone` lê `outbound_emails` com
      `source_type/source_id`;
    - o `markStaleAsUnknown` passa a valer para toda a tabela.
- [ ] **Step 4: Trocar o modelo nos testes da newsletter.** Os testes têm de
  passar sem outra mudança de comportamento.

  Run: `php artisan test tests/Feature/Newsletter tests/Feature/Email`
  Expected: PASS
- [ ] **Step 5: Commit** — "Newsletter: as entregas passam a ser a caixa de
  saída"

### Task 4: As regras do motor (`OutboxGate`)

**Files:**
- Create: `app/Email/OutboxGate.php`
- Create: `app/Email/GateDecision.php`
- Create: `config/email.php`
- Modify: `app/Newsletter/NewsletterSender.php` (`sendBatch` e `deliver`)
- Test: `tests/Feature/Email/OutboxGateTest.php`
- Test: `tests/Feature/Newsletter/NewsletterSendingTest.php` (dois testes
  novos)

**Interfaces:**
- Consumes:
  - `Suppressions::blocks` (Tarefa 1);
  - `CustomerBase::includes` (Tarefa 2);
  - `OutboundEmail` (Tarefa 3).
- Produces:
  - `GateDecision`, um readonly com:
    - `action`: `send`, `skip` ou `defer`;
    - `?string $reason`;
    - `?CarbonImmutable $until`.

    Tem os construtores estáticos `send()`, `skip(string $reason)` e
    `defer(CarbonImmutable $until, string $reason)`.
  - `OutboxGate::check(OutboundEmail $email, CarbonImmutable $now): GateDecision`
  - Os motivos são `suppressed`, `no_consent`, `no_customer_base`,
    `quiet_hours` e `daily_cap`.
  - `config('email.timezone')` = `Europe/Lisbon`,
    `config('email.quiet_hours')` = `[9, 20]`,
    `config('email.daily_cap')` = `1`.

- [ ] **Step 1: Testes que falham** (`OutboxGateTest`, com
  `CarbonImmutable::setTestNow` explícito):
  - `test_a_suppressed_address_is_skipped`;
  - `test_marketing_needs_a_confirmed_subscription_now`: uma inscrição
    `unsubscribed` dá `skip('no_consent')`;
  - `test_customer_family_needs_the_customer_base`;
  - `test_marketing_at_21h30_in_december_waits_for_9h_lisbon`:
    - `now` = `2026-12-05 21:30` (UTC = Lisboa);
    - resultado: `defer`, com `until` = `2026-12-06 09:00:00` UTC;
  - `test_marketing_at_8h30_in_july_waits_for_9h_lisbon`:
    - `now` = `2027-07-01 07:30` UTC;
    - resultado: `until` = `2027-07-01 08:00:00` UTC;
  - `test_a_second_marketing_or_customer_email_the_same_lisbon_day_waits`:
    - já há uma linha `sent` às 10:00 do mesmo dia;
    - resultado: `defer`, com `until` às 09:00 de Lisboa do dia seguinte;
  - `test_request_and_transactional_ignore_quiet_hours_and_the_cap`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Email/OutboxGateTest.php`
- [ ] **Step 3: Implementar `OutboxGate`** com esta ordem:
  1. supressão → `skip`;
  2. base → `skip`;
  3. silêncio → `defer`;
  4. limite → `defer`.

  O limite é **um só, partilhado por `marketing` e `customer`**, e o dia
  conta-se em Lisboa. Conta as linhas `sent` e `sending` dessas duas
  famílias, para esse email, menos a própria. A data é
  `coalesce(sent_at, reserved_at)`, porque uma linha `sending` ainda não tem
  `sent_at`.
- [ ] **Step 3b: Fixar a hora nos testes que enviam.** Com o gate, um envio
  entre as 20:00 e as 09:00 de Lisboa espera. Por isso, todas as classes de
  teste que chamam `sendBatch` (`grep -rl sendBatch tests/`) fazem
  `CarbonImmutable::setTestNow('2026-12-02 10:00:00')` no `setUp`, e os
  `travel()` que já existem continuam a partir daí.
- [ ] **Step 4: Ligar ao `NewsletterSender`.**
  - O `sendBatch` só escolhe linhas `queued` com `next_attempt_at` nulo ou já
    passado.
  - O `deliver`, depois de reservar a linha, pergunta ao gate:
    - `skip` → `status = skipped` e `skip_reason`;
    - `defer` → volta a `queued`, com `attempts - 1` e `next_attempt_at`,
      e a corrida continua com a seguinte.
  - O antigo salto por inscrição não confirmada passa a ser o `no_consent`
    do gate.
- [ ] **Step 5: Dois testes novos em `NewsletterSendingTest`:**
  - `test_a_deferred_row_spends_no_attempt_and_goes_out_after_9h`;
  - `test_someone_who_unsubscribes_after_send_is_pressed_is_skipped`.
- [ ] **Step 5b: A página da newsletter mostra a espera.** No
  `NewsletterController` e no `send-panel.tsx`, uma newsletter `sending` com
  linhas adiadas mostra "N à espera das 09:00 (horas de silêncio ou limite
  diário)", em vez de parecer presa. Teste:
  `test_the_admin_sees_how_many_are_waiting`.
- [ ] **Step 6: Correr**

  Run: `php artisan test tests/Feature/Email tests/Feature/Newsletter`
  Expected: PASS
- [ ] **Step 7: Commit** — "Emails: regras do motor, com espera em vez de
  salto"

### Task 5: Os emails diretos declaram a família, são registados e respeitam a supressão

"Diretos" quer dizer os que não passam pela caixa de saída: saem pela fila
do Laravel (são todos `ShouldQueue`), a partir do código que os dispara.

**Files:**
- Create: `app/Mail/Concerns/DeclaresEmailFamily.php`
- Create: `app/Email/Listeners/GuardDirectMail.php` (sobre `MessageSending`)
- Create: `app/Email/Listeners/RecordDirectMail.php` (sobre `MessageSent`)
- Modify: todos os Mailables de `app/Mail` (usam o trait e declaram a família)
- Modify: `app/Newsletter/NewsletterSender.php` (marca os seus envios e guarda o
  `provider_message_id`)
- Modify: `app/Providers/AppServiceProvider.php`: regista os dois listeners
  com `Event::listen`. O auto-discovery só vê `app/Listeners`.
- Test: `tests/Feature/Email/DirectMailTest.php`

**Interfaces:**
- Consumes:
  - `Suppressions::blocks` (Tarefa 1);
  - `OutboundEmail` (Tarefa 3).
- Produces:
  - Cabeçalhos `X-Email-Family`, `X-Email-Kind` e, nos envios da caixa,
    `X-Outbox-Id`.
  - O trait `DeclaresEmailFamily` tem:
    - `abstract protected function emailFamily(): string`;
    - `abstract protected function emailKind(): string`;
    - `familyHeaders(): array`;
    - `headers(): Headers`.

    Os Mailables que já têm `headers()` (`NewsletterMail`, `RepeatOfferMail`,
    `RepeatOfferReminderMail`) juntam `...$this->familyHeaders()` aos seus.
- As famílias:
  - `transactional`: `OrderConfirmationMail`, `OrderPaymentReceivedMail`,
    `OrderShippedMail`, `CustomerLoginLinkMail`, `Conversation*Mail`, e a
    confirmação da newsletter;
  - `customer`: `RepeatOfferMail`, `RepeatOfferReminderMail`;
  - `request`: `WelcomePromoCodeMail` e o convite da lista "em breve";
  - `marketing`: `NewsletterMail`;
  - `internal`: `ApiKeyCreatedMail`, `StaffAccountChangedMail`.

  O `kind` é o nome da classe em snake_case, sem `_mail`.

- [ ] **Step 1: Testes que falham.** Usam o mailer `array`, não `Mail::fake`,
  porque o fake não dispara os eventos. Todos estes Mailables são
  `ShouldQueue`, e com `QUEUE_CONNECTION=sync` (`phpunit.xml`) saem logo.
  - `test_every_mailable_declares_a_family`: percorre `app/Mail/*.php` por
    reflexão e salta as classes abstratas (`ConversationMail`). Cada classe
    concreta tem o trait (`class_uses_recursive`), e uma família fora de
    `EmailFamily::ALL` falha.
  - `test_mailables_with_their_own_headers_keep_the_family_header`: o
    `headers()->text` de `NewsletterMail`, `RepeatOfferMail` e
    `RepeatOfferReminderMail` tem `X-Email-Family` **e** o
    `List-Unsubscribe`.
  - `test_an_order_confirmation_is_recorded_as_transactional`: uma linha
    `sent`, com `kind = order_confirmation`, `source_type` nulo e o
    `provider_message_id` igual ao Message-ID do email enviado.
  - `test_a_hard_bounced_address_gets_no_order_email_but_a_complaint_still_does`.
  - `test_a_queued_repeat_offer_to_a_complained_address_is_cancelled_at_send_time`:
    - `Queue::fake()`, depois `Mail::queue`, depois `suppress`;
    - corre-se à mão o `SendQueuedMailable` que ficou na fila;
    - não sai nada e não fica nenhuma linha `sent`.
  - `test_staff_and_unlabelled_mail_is_neither_recorded_nor_blocked`: um
    `internal`, um email para uma conta da equipa e a notificação de reset
    da password (sem cabeçalho).
  - `test_outbox_sends_are_not_recorded_twice`: um envio da newsletter deixa
    uma só linha, e o teste da newsletter (`NewsletterController::test`)
    não deixa nenhuma.
  - `test_the_recorded_email_is_normalized`: uma encomenda com
    `' Ana@X.pt'` fica registada como `ana@x.pt`.
  - `test_a_failure_to_record_never_fails_the_send`: o
    `OutboundEmail::creating` lança. O email sai, o job não falha e o log só
    tem a classe.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Email/DirectMailTest.php`
- [ ] **Step 3: Implementar.**
  - **`GuardDirectMail`:**
    - devolve `null` quando há `X-Outbox-Id`, porque o gate já decidiu.
      Nunca devolve `true`: o `until` do dispatcher para no primeiro valor
      não nulo;
    - lê a família do cabeçalho; sem cabeçalho, conta como
      `transactional`;
    - devolve `false` (o Laravel cancela o envio) se algum destinatário
      estiver bloqueado para essa família;
    - regista um `Log::info` só com a classe e o hash.
  - **`RecordDirectMail`:** só regista mail com cabeçalho de família, sem
    `X-Outbox-Id`, de família diferente de `internal`, e destinatários que
    não sejam da equipa.
    - Cria uma `OutboundEmail` `sent` por destinatário, com o email
      normalizado.
    - Corre todo dentro de um `try/catch (Throwable)` que só regista ids e
      nunca relança. O email já saiu, e um erro aqui faria o worker repeti-lo.
  - **`NewsletterSender`:** junta `X-Outbox-Id` com `withSymfonyMessage` e
    guarda o `getMessageId()` do `SentMessage` devolvido.
- [ ] **Step 4: Correr os testes novos e as suites que enviam mail**

  Run:
  `php artisan test tests/Feature/Email tests/Feature/Newsletter tests/Feature/Customers tests/Feature/Shop`
  Expected: PASS
- [ ] **Step 5: Commit** — "Emails: os diretos declaram a família, ficam
  registados e respeitam a supressão"

### Task 6: O webhook de devoluções e queixas (Brevo)

**Files:**
- Create: `app/Http/Controllers/EmailWebhookController.php`
- Create: `app/Email/Webhooks/BrevoEvents.php`
- Modify: `routes/webhooks.php`, `config/services.php` (`brevo.webhook_secret`
  ← `BREVO_WEBHOOK_SECRET`), `.env.example`
- Modify: `app/Providers/AppServiceProvider.php` (limite `email-webhook`: 300
  por minuto por `ClientIp::key`)
- Test: `tests/Feature/Email/EmailWebhookTest.php`

**Interfaces:**
- Consumes:
  - `Suppressions::suppress` (Tarefa 1);
  - `OutboundEmail.provider_message_id` e `problem` (Tarefa 3).
- Produces:
  - A rota `POST /webhooks/email/{secret}`, com o nome `webhooks.email`.
  - `BrevoEvents::handle(array $payload): void`. Aceita um evento ou uma
    lista.

**Antes de implementar:** confirmar na documentação atual da Brevo
(transactional webhooks) os nomes dos eventos e dos campos. Este plano
assume:
- `event` ∈ {`hard_bounce`, `invalid_email`, `spam`, `soft_bounce`,
  `blocked`, `unsubscribed`, …};
- `email`;
- `message-id`.

Se mudarem, ajustam-se o parser e os testes. Se o dono escolher outro
fornecedor na Fase 0, só muda esta classe.

- [ ] **Step 1: Testes que falham**
  - `test_a_wrong_or_missing_secret_is_404`: também com
    `BREVO_WEBHOOK_SECRET` vazio.
  - `test_a_hard_bounce_suppresses_and_marks_the_sent_email`:
    `problem = hard_bounce` na linha com o mesmo `provider_message_id`.
  - `test_invalid_email_counts_as_a_hard_bounce`.
  - `test_a_spam_complaint_suppresses_as_complaint`: depois disto,
    `blocks(..., TRANSACTIONAL)` é `false`.
  - `test_an_unknown_message_id_still_suppresses_by_address`.
  - `test_soft_bounces_blocked_and_unknown_events_change_nothing`.
  - `test_a_repeated_event_is_harmless`.
  - `test_the_address_never_reaches_the_log`: com `Log::spy`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Email/EmailWebhookTest.php`
- [ ] **Step 3: Implementar.**
  - O segredo compara-se com `hash_equals`. Com o segredo errado ou vazio, a
    resposta é 404.
  - `hard_bounce` e `invalid_email` → `REASON_HARD_BOUNCE`.
  - `spam` → `REASON_COMPLAINT`.
  - O resto ignora-se.
  - O `message-id` da Brevo vem entre `<…>` e o `getMessageId()` do Symfony
    não. Os dois comparam-se sem `<>` e sem espaços, e o Task 5 já guarda
    assim.
  - O SMTP pode trocar o id pelo da fila do servidor. Por isso marcar o
    `problem` é um extra: a supressão faz-se sempre pelo endereço. Antes de
    ligar em produção, confirmar com um envio real à Brevo que os ids
    batem.
  - A resposta é sempre 200 com o segredo certo, para a Brevo não repetir.
- [ ] **Step 4: Correr e ver passar** (o mesmo comando)
- [ ] **Step 5: Commit** — "Emails: devoluções e queixas pelo webhook da
  Brevo"

### Task 7: Contactos, a vista de leitura

**Files:**
- Create: `app/Marketing/Contacts.php`
- Create: `app/Marketing/ContactRow.php`
- Create: `app/Marketing/ContactProfile.php`
- Create: `database/migrations/2026_12_01_000030_create_contact_notes_table.php`
- Create: `app/Models/ContactNote.php`
- Test: `tests/Feature/Marketing/ContactsTest.php`

**Interfaces:**
- Consumes:
  - `CustomerBase::includes` (Tarefa 2);
  - `Suppressions::reasonFor` (Tarefa 1);
  - `OutboundEmail` (Tarefa 3).
- Produces:
  - **`ContactRow`** (readonly):
    - `email`, `?name`;
    - `subscribed` (bool: inscrição `confirmed`);
    - `inCustomerBase` (bool);
    - `?suppression` (motivo);
    - `ordersCount`, `totalCents`, `?lastOrderAt`.
  - **`Contacts::list(?string $search, int $page, int $perPage = 25): LengthAwarePaginator<ContactRow>`.**
    Os emails vêm da união, normalizada, de:
    - `users` clientes;
    - `newsletter_subscriptions`;
    - `orders.email` pagas.

    Saem os emails da equipa. Os totais contam só as encomendas pagas fora
    de `cancelled` e `refunded`, e calculam-se ao ler. Ordena pela última
    encomenda (as nulas no fim) e depois pelo email. A pesquisa procura no
    email ou no nome.
  - **`ContactProfile`** (readonly):
    - a linha (`ContactRow`);
    - `?User`;
    - `?NewsletterSubscription`;
    - as encomendas: número, data, total, estado;
    - os emails: as últimas 100 `OutboundEmail`;
    - as notas: `ContactNote` com o autor.
  - **`Contacts::find(string $email): ?ContactProfile`.** Devolve `null`
    quando o email não está na união.
  - **Tabela `contact_notes`:**
    - `id`;
    - `email` (string 255, index; guardado normalizado);
    - `user_id` (o autor, nullable, `nullOnDelete`);
    - `body` (text);
    - timestamps.

- [ ] **Step 1: Testes que falham**
  - `test_a_person_in_three_places_is_one_contact`: `Ana@X.pt` na conta,
    `ana@x.pt ` na inscrição e `ANA@x.pt` numa encomenda dão 1 linha, com
    `ordersCount = 1`.
  - `test_staff_and_order_less_checkouts_are_not_contacts`.
  - `test_totals_ignore_unpaid_cancelled_and_refunded_orders`.
  - `test_search_matches_email_or_name`.
  - `test_the_profile_has_flags_orders_emails_and_notes`.
  - `test_an_unknown_email_has_no_profile`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Marketing/ContactsTest.php`
- [ ] **Step 3: Implementar.**
  - A união faz-se com `DB::query()->fromSub(...)`.
  - Os agregados vêm de um `LEFT JOIN` a uma subconsulta das encomendas
    agrupada por `lower(trim(email))`, não de subconsultas correlacionadas
    por linha.
  - O nome é o da conta. Sem conta, é o da encomenda mais recente.
  - As flags (`inCustomerBase`, `suppression`) calculam-se só para a página
    que se mostra.
  - Limite conhecido: o `lower()` do SQLite só trata ASCII, e o
    `normalizeEmail` também faz NFC e minúsculas multibyte. Um email com
    acentos na parte local pode aparecer em duas linhas. Fica escrito no
    docblock e não se resolve nesta fase.
- [ ] **Step 4: Correr e ver passar** (o mesmo comando)
- [ ] **Step 5: Commit** — "Marketing: contactos como vista sobre clientes,
  inscrições e encomendas"

### Task 8: Backoffice — lista, ficha e notas

**Files:**
- Create: `app/Marketing/ContactKey.php`
- Create: `app/Http/Controllers/Admin/Marketing/ContactController.php`
- Create: `app/Http/Controllers/Admin/Marketing/ContactNoteController.php`
- Modify: `routes/web.php` (grupo `admin`)
- Create: `resources/js/pages/admin/marketing/contacts/index.tsx`
- Create: `resources/js/pages/admin/marketing/contacts/show.tsx`
- Create: `resources/js/types/marketing.ts`
- Modify: `resources/js/components/app-sidebar.tsx`: "Contactos"
  (`/admin/marketing/contactos`) junto da "Newsletter"
- Test: `tests/Feature/Marketing/ContactAdminTest.php`

**Interfaces:**
- Consumes: `Contacts::list`, `Contacts::find`, `ContactNote` (Tarefa 7).
- Produces:
  - `ContactKey::encode(string $email): string`: `Crypt::encryptString` do
    email normalizado, em base64url.
  - `ContactKey::decode(string $key): string`: 404 numa chave inválida.
  - As rotas (nomes `admin.marketing.contacts.*`):
    - `GET marketing/contactos`: `index`, com `?q=` e `?page=`;
    - `GET marketing/contactos/{key}`: `show`;
    - `POST marketing/contactos/{key}/notas`: `notes.store` (`body`
      obrigatório, máx. 2000);
    - `DELETE marketing/contactos/{key}/notas/{note}`: `notes.destroy`.

- [ ] **Step 1: Testes que falham**
  - `test_production_staff_customers_and_guests_cannot_see_contacts`;
  - `test_the_list_and_the_profile_render`: com `assertInertia`, nos
    componentes `admin/marketing/contacts/index` e `show`;
  - `test_links_to_a_profile_never_contain_the_email`: a `key` de cada linha
    não contém `@` nem a parte local do email;
  - `test_a_tampered_key_is_404`;
  - `test_a_note_is_added_with_its_author_and_removed`;
  - `test_a_note_on_one_contact_cannot_be_deleted_through_another`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Marketing/ContactAdminTest.php`
- [ ] **Step 3: Implementar os controladores, as rotas e as páginas.**
  - **Lista:** tabela com as colunas Email, Nome, Newsletter, Cliente,
    Supressão, Encomendas, Total e Última, mais uma pesquisa.
  - **Ficha:** cabeçalho com as flags e a prova do consentimento (origem,
    data de confirmação, versão), depois as encomendas, os emails com
    estado e motivo, e as notas.
  - Os componentes de tabela e de cartão são os mesmos das páginas de
    Clientes.
- [ ] **Step 4: Gerar as rotas e correr os portões do frontend**

  Run:
  `php artisan wayfinder:generate --with-form ; npm run lint:check ; npm run format:check ; npm run types:check ; php artisan test --testsuite=Unit`
  Expected: tudo verde
- [ ] **Step 5: Correr os testes da tarefa** (o comando do Step 2)
- [ ] **Step 6: Commit** — "Marketing: contactos no backoffice, com ficha e
  notas"

### Task 9: Exportar e apagar um contacto

**Files:**
- Create: `app/Marketing/ContactPrivacy.php`
- Modify: `app/Http/Controllers/Admin/Marketing/ContactController.php`
  (`export` e `destroy`)
- Modify: `routes/web.php`:
  - o `export` fica no grupo `admin`;
  - o `destroy` vai para dentro de `owner` + `password.confirm`.
- Modify: `app/Newsletter/Subscriptions.php`: os dois caminhos que confirmam,
  `confirm()` e `saveVerified()`, chamam
  `Suppressions::lift($email, REASON_ERASURE)`.
- Modify: `resources/js/pages/admin/marketing/contacts/show.tsx` (os botões
  "Exportar dados" e "Apagar dados de marketing", este com confirmação)
- Test: `tests/Feature/Marketing/ContactPrivacyTest.php`

**Interfaces:**
- Consumes: as Tarefas 1, 3 e 7.
- Produces:
  - `ContactPrivacy::export(string $email): array`. As chaves são
    `email`, `account`, `newsletter`, `waitlist` (`notify_subscriptions`),
    `customer_base`, `orders`, `offers` (`repeat_offers`), `promo_codes`
    (os pessoais, `promo_codes.email`), `emails`, `notes` e `suppression`.
  - O que o `erase` faz a cada um:
    - **apaga** a inscrição, os `notify_subscriptions`, as notas e as
      `outbound_emails`;
    - **desativa** os códigos pessoais por usar (`is_active = false`);
    - **mantém** os códigos usados e os `repeat_offers`, porque estão
      ligados a encomendas, que são registo fiscal até ao
      `orders:anonymize`.
  - `ContactPrivacy::erase(string $email): void`. Lança
    `ValidationException` se o email for de uma conta da equipa.
  - As rotas:
    - `GET marketing/contactos/{key}/exportar`: devolve o JSON para
      descarregar;
    - `DELETE marketing/contactos/{key}`.

- [ ] **Step 1: Testes que falham**
  - `test_export_has_everything_the_crm_keeps`: as chaves e os valores de
    uma pessoa com conta, inscrição, encomenda, email enviado e nota.
  - `test_erase_removes_marketing_data_and_keeps_orders_and_the_account`:
    - saem a inscrição, as notas e as `outbound_emails`;
    - fica uma supressão `erasure` com `email = null`;
    - `users.marketing_opt_out_at` fica preenchido;
    - a encomenda fica igual, com o email e a morada intactos.
  - `test_staff_cannot_be_erased_here`.
  - `test_only_the_owner_with_a_recent_password_can_erase`.
  - `test_a_new_confirmed_subscription_lifts_an_erasure_but_not_a_complaint`:
    pelos dois caminhos, `confirm()` e `saveVerified()`.
  - `test_erase_clears_the_waitlist_and_disables_unused_personal_codes`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Marketing/ContactPrivacyTest.php`
- [ ] **Step 3: Implementar.** O `erase` corre numa transação. Regista um
  `Log::info` só com o hash (`Suppressions::hash`) e o id de quem apagou.
- [ ] **Step 4: Correr e ver passar**, e os testes da newsletter:

  Run:
  `php artisan test tests/Feature/Marketing tests/Feature/Newsletter`
- [ ] **Step 5: Commit** — "Marketing: exportar e apagar os dados de um
  contacto"

### Task 10: MCP — ler os contactos e o resumo

**Files:**
- Create: `app/Mcp/Tools/Read/ContactsListTool.php` (`contacts_list`)
- Create: `app/Mcp/Tools/Read/ContactGetTool.php` (`contact_get`)
- Create: `app/Mcp/Tools/Read/MarketingOverviewTool.php` (`marketing_overview`)
- Create: `app/Mcp/Presenters/ContactPresenter.php`
- Modify: `app/Mcp/Servers/StudioServer.php` (regista as três)
- Test: `tests/Feature/Mcp/MarketingToolsTest.php`

**Interfaces:**
- Consumes:
  - `Contacts::list` e `Contacts::find` (Tarefa 7);
  - `ContactKey` (Tarefa 8).
- Produces:
  - **`contacts_list`:**
    - entrada: só os filtros `subscribed?`, `in_customer_base?` e
      `suppressed?`, e a paginação de `Paginates`. **Não há pesquisa por
      email nem por nome:** com prefixos, o modelo desmascarava um email uma
      letra de cada vez. É a mesma regra do `orders_list`
      (`OrdersListTool.php:65-67`);
    - por linha: `key`, o email mascarado, o primeiro nome com a inicial,
      `subscribed`, `in_customer_base`, `suppression`, `orders_count`,
      `total` (em euros, como os outros) e `last_order_at`.
  - **`contact_get`:**
    - entrada: `key`;
    - saída: os campos da linha, a prova do consentimento, as últimas 20
      encomendas (número, data, total, estado), os últimos 20 emails
      (`kind`, `family`, `status`, `skip_reason`, `sent_at`) e as notas.
  - **`marketing_overview`:**
    - inscrições `confirmed` e `pending`;
    - o tamanho da `CustomerBase`;
    - as supressões por motivo;
    - os emails `sent` dos últimos 30 dias, por família;
    - as newsletters em `sending`.
  - As três são `#[IsReadOnly]` e `#[IsIdempotent]` e herdam de
    `StudioTool`.

- [ ] **Step 1: Testes que falham** (no mesmo estilo do `ReadToolsTest`,
  `StudioServer::actingAs`)
  - `test_contacts_list_masks_emails_and_names_and_pages`: a resposta não
    contém o email completo, o apelido completo, o telefone nem o NIF.
  - `test_contact_get_opens_by_key_and_rejects_a_bad_key`.
  - `test_marketing_overview_counts`.
  - `test_read_only_tokens_see_the_three_tools`.
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Mcp/MarketingToolsTest.php`
- [ ] **Step 3: Implementar** as três ferramentas e o presenter.
  - A máscara usa `McpFormat::mask` e `McpFormat::shortName`.
  - As notas da equipa passam por `McpFormat::untrusted`, porque são texto
    livre que chega ao modelo.
  - Teste a juntar:
    `test_notes_reach_the_model_marked_as_untrusted`.
- [ ] **Step 4: Correr e ver passar**:

  Run:
  `php artisan test tests/Feature/Mcp/MarketingToolsTest.php tests/Feature/Mcp/McpSecurityTest.php`
- [ ] **Step 5: Commit** — "MCP: contactos e resumo de marketing, só leitura"

### Task 11: Portões finais

- [ ] **Step 1:** `vendor\bin\pint --parallel --test` → `passed`
- [ ] **Step 2:** `vendor\bin\phpstan analyse --no-progress` → 0 erros
- [ ] **Step 3:**
  `npm run lint:check ; npm run format:check ; npm run types:check ; npm run build`
  → tudo verde
- [ ] **Step 4:** `php artisan test --testsuite=Unit` → verde
- [ ] **Step 5:** Suite Feature em segundo plano, com um `.env.testing` só
  com a `APP_KEY`, como o Jenkins.

  Run: `php artisan test --testsuite=Feature *> storage\logs\fase1-feature.txt`

  Expected: sem falhas. Apagar o `.env.testing` no fim.
- [ ] **Step 6:** Rever o diff do ramo inteiro com um revisor independente e
  corrigir o que ele achar.
- [ ] **Step 7:** Anotar para o deploy, que **não se faz sem o dono pedir**:
  - `BREVO_WEBHOOK_SECRET` no `.env`;
  - o webhook configurado na Brevo para
    `https://<domínio>/webhooks/email/<segredo>`, com os eventos
    `hard_bounce`, `invalid_email` e `spam`;
  - a política de privacidade fala da lista de supressão e do registo dos
    emails enviados (24 meses);
  - avisar que a migração copia as entregas da newsletter para
    `outbound_emails`;
  - não fazer deploy com uma newsletter em `sending`;
  - `php artisan queue:restart` depois do deploy, para o worker carregar os
    listeners;
  - não rodar a `APP_KEY`, porque desfaz os hashes dos apagamentos.
