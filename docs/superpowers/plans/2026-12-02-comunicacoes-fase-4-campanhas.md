# Comunicações, Fase 4: campanhas — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O dono planeia campanhas com tempo, e cada pessoa escolhe o que
recebe:
- a newsletter passa a "campanha", com cinco tipos (newsletter, lançamento,
  promoção, clientes, aviso de serviço), cada um com a sua família;
- segmentos prontos, agendamento e cancelamento até ao início, com a frase
  "Vai para N pessoas, sábado às 10h00; M saltam (…)";
- consentimento v2 com temas e um centro de preferências sem sessão;
- formulário de inscrição no rodapé da montra;
- série de boas-vindas da newsletter (2 emails), como automação desligada;
- MCP das campanhas, com o agendamento em dois passos.

**Architecture:**
- **O modelo continua a ser `Newsletter`** (tabela `newsletters`), agora com
  `type`, `segment`, `scheduled_at` e `cancelled_at`. O tipo decide a
  família, o tema, o `kind` das linhas, os segmentos e os blocos permitidos
  (`App\Campaigns\CampaignType`). Linhas antigas sem `type` são `newsletter`.
- **Temas** (`App\Newsletter\NewsletterTopics`): `monthly`, `news`, `promos`,
  `reminders`. Uma inscrição guarda os seus em `topics` (json). Sem valor
  (inscrições v1) quer dizer só `monthly`, que é o que o texto v1 prometia.
  Cada linha de marketing da caixa de saída leva um `topic`. O gate só a
  deixa sair se a inscrição aceitar esse tema (sem tema na linha = `monthly`).
- **Destinatários** (`App\Campaigns\CampaignAudience`): uma consulta pura
  por tipo e segmento, usada para a frase do ecrã, para o MCP e, no início do
  envio, para escrever as linhas. A base volta a ser perguntada na hora de
  sair, pelo gate (como hoje).
- **Agendar** é só um estado: `emails:send` começa por
  `CampaignScheduler::startDue()`, que arranca a campanha agendada mais
  antiga já vencida quando nenhuma outra está a sair.
- **Envio:** o `NewsletterSender` continua a ser o remetente, generalizado
  por família (o link de saída vem do `OptOutLink`; o aviso de serviço não
  tem saída nem promoção).

**Tech Stack:** Laravel 13.34, Inertia 3 + React/TS, SQLite (WAL), PHPUnit 12,
Laravel MCP, Wayfinder.

**Spec:** `docs/superpowers/specs/2026-11-30-comunicacoes-email-crm-design.md`
(as secções "Base legal", "Campanhas", "Inscrição e preferências", "O
backoffice", "MCP" e a Fase 4 em "Fases"). Parte das Fases 1–3, já no `main`
(b0c1baa).

**Decisões deste plano (vão no relatório ao dono):**
- **Quatro temas, não dois.** Além de novidades e promoções, há o resumo
  mensal (o que os inscritos v1 aceitaram) e "lembretes de compras por
  acabar". O carrinho e o pagamento abandonados só vão como marketing a quem
  tem `reminders`. Isto resolve a decisão I-2 da Fase 3 do lado seguro: os
  inscritos v1 (só `monthly`) deixam de os receber como marketing.
- **Tipo = tema.** `newsletter` → `monthly`, `launch` → `news`,
  `promo` → `promos`. Não há escolha de tema à parte.
- **"Sair de tudo"** no centro de preferências sai da newsletter **e** marca
  `users.marketing_opt_out_at` da conta cliente com o mesmo email (se houver),
  como o link das ofertas.
- **Hora de agendar:** só entre as 9h00 e as 19h59 de Lisboa, entre 10
  minutos e 90 dias a partir de agora.
- **Os textos por omissão** de `newsletter_confirmation` e
  `newsletter_invite` deixam de dizer "1 por mês". Os fixtures desses dois
  mudam (a Fase 2 ainda não está em produção, por isso nenhum template
  editado depende deles).
- **Sem desconto novo** na série de boas-vindas (D4).
- **Fora desta fase:** construtor de segmentos livre, parar uma campanha já
  a sair, cliques e receita (Fase 5), emails noutras línguas.

## Global Constraints

- **Migrações só aditivas** (`ADD COLUMN` anulável ou com valor constante, e
  índices). Sem `composer update`. Nenhum preenchimento de dados antigos.
- **PHP, artisan, pint e phpstan só no PowerShell**, um processo pesado de
  cada vez. Cada tarefa corre os testes que tocou e os vizinhos; a suite
  Feature inteira corre o controlador, no fim.
- **Commits:**
  - em português;
  - a mensagem fica num ficheiro escrito com heredoc do Bash ou com a
    ferramenta Write, nunca com `Set-Content` do PowerShell 5.1;
  - terminam com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`;
  - `git add` só dos ficheiros nomeados (nunca `-A`).
- **Nada muda para quem não mexe.** Uma newsletter enviada hoje, sem tipo nem
  segmento, sai para os mesmos inscritos confirmados que hoje (todos aceitam
  `monthly`). Os testes atuais do envio da newsletter só mudam onde este
  plano o diz.
- **Antes um email perdido do que um repetido.** O índice único
  (source_type, source_id, email) continua a ser a garantia. Arrancar uma
  campanha é uma transação com claim atómico do estado (`scheduled` ou
  `draft` → `sending`).
- **Na hora de sair, tudo se volta a perguntar** (gate): supressão, base da
  família, tema da inscrição, silêncio, limite diário.
- **Privacidade:** nada de emails nos logs, no Discord, nos URLs nem nos
  erros reportados (só ids e a classe da exceção). Os links de preferências
  e de saída são assinados sobre o id, sem email.
- **Formulários públicos:** honeypot `website`, o token `started` (o padrão do
  `OpenConversationRequest`), limite por IP com `ClientIp::key`, e a mesma
  resposta quer o email exista, quer não.
- **Frontend:** sem cores fixas do Tailwind. Depois de mexer em TSX, corre a
  suite Unit (inclui o `StoreTranslationsTest`). Textos do backoffice em
  português; os da montra nas quatro línguas (`lang/{pt,es,en,fr}/store.php`).
- **Etiquetas:** cada `kind`, `skip_reason`, estado, fonte e tema novos
  entram nos mapas de `resources/js/types/marketing.ts` e
  `resources/js/types/newsletter.ts`.

## Review Focus

1. **Uma campanha agendada que vence enquanto outra está a sair**, ou duas
   corridas do `emails:send` ao mesmo tempo: arranca uma vez, mais tarde, e
   nunca duas. (Tarefa 5)
2. **Uma pessoa muda os temas ou sai entre o agendamento e a saída:** a
   linha salta com `no_topic` ou `no_consent`, não sai. (Tarefas 1 e 5)
3. **Inscritos v1 (sem `topics`)** recebem a newsletter mensal como hoje e
   nada mais: nem lançamentos, nem promoções, nem lembretes, nem
   boas-vindas. (Tarefas 1, 5 e 8)
4. **O formulário do rodapé usado para chatear outra pessoa** (muitos
   pedidos com o email dela, ou um bot): limite por IP, honeypot, e um email
   já confirmado não recebe nada. (Tarefa 3)
5. **Um link de preferências aberto por outra pessoa ou adulterado:** sem
   assinatura válida dá 403; com assinatura, só mexe naquela inscrição e não
   mostra o email inteiro (mascarado). (Tarefa 2)

---

### Task 1: Temas e consentimento v2

**Files:**
- Create: `database/migrations/2026_12_04_000010_add_topics_to_newsletter_subscriptions_and_outbound_emails.php`
- Create: `app/Newsletter/NewsletterTopics.php`
- Modify: `app/Models/NewsletterSubscription.php`, `app/Models/OutboundEmail.php`
- Modify: `app/Newsletter/Subscriptions.php`
- Modify: `app/Email/OutboxGate.php`, `app/Email/GateDecision.php`
- Modify: `app/Automations/Automation.php`, `app/Automations/Automations.php`, `app/Automations/Concerns/FamilyByLegalBase.php`
- Modify: `app/Email/Templates/TemplateCatalog.php` (textos de `newsletter_confirmation` e `newsletter_invite`), `tests/Fixtures/mail/other/newsletter-{confirmation,invite}.{html,txt}`
- Modify: `lang/{pt,es,en,fr}/store.php` (`newsletter.consent`, `confirm_text`, `join_text`, `account.newsletter_on`)
- Modify: `app/Marketing/ContactPrivacy.php` (export leva `topics`)
- Modify: `resources/js/types/marketing.ts` (`no_topic`, `topics` em `ContactSubscription`)
- Test: `tests/Feature/Newsletter/NewsletterTopicsTest.php`, `tests/Feature/Email/OutboxGateTest.php`, os testes de abandono da Fase 3

**Interfaces:**
- Produces:
  - `NewsletterTopics::MONTHLY='monthly'`, `NEWS='news'`, `PROMOS='promos'`, `REMINDERS='reminders'`, `ALL` (por esta ordem), `LEGACY=[MONTHLY]`, `static normalize(array $topics): list<string>` (só valores de `ALL`, sem repetidos, pela ordem de `ALL`), `static label(string $topic): string` (rótulo em português para o backoffice).
  - `NewsletterSubscription`: cast `topics` array; `topicList(): list<string>` (null → `LEGACY`); `accepts(string $topic): bool`. `CONSENT_VERSION = 2`. Fonte nova `SOURCE_FOOTER = 'footer'`.
  - `Subscriptions::request(string $email, string $source, ?User $user = null, ?array $topics = null): void` e `subscribeVerified(..., ?array $topics = null)`: ao criar, ou ao voltar de `pending`/`unsubscribed`, gravam `consent_version = 2` e `topics = normalize($topics ?? ALL)`. Uma inscrição já confirmada não muda (como hoje).
  - `Subscriptions::updateTopics(NewsletterSubscription $s, array $topics): void`: normaliza; lista vazia = `unsubscribe`; senão grava os temas e `consent_version = 2`.
  - `outbound_emails.topic` (string 20, anulável), fillable.
  - `GateDecision::REASON_NO_TOPIC = 'no_topic'`.
  - `Automation::topicFor(string $family): ?string` (por omissão `null`); `FamilyByLegalBase` devolve `REMINDERS` para `MARKETING`.

- [ ] **Step 1: Migração.** `newsletter_subscriptions.topics` (json, anulável) e `outbound_emails.topic` (string 20, anulável). `down()` tira as duas colunas.
- [ ] **Step 2: Testes que falham** em `NewsletterTopicsTest`:
  - `test_v1_subscriptions_accept_only_the_monthly_topic`: `topics = null` → `topicList() === ['monthly']`, `accepts('news') === false`.
  - `test_new_requests_record_consent_v2_and_all_topics`: `request()` cria com `consent_version 2` e os quatro temas; `request(..., ['news','x','news'])` grava `['news']`.
  - `test_a_confirmed_subscription_keeps_its_topics_on_a_new_request`.
  - `test_update_topics_with_an_empty_list_unsubscribes`.
- [ ] **Step 3: Testes que falham** no `OutboxGateTest`:
  - `test_marketing_row_skips_with_no_topic_when_the_subscription_does_not_accept_it` (linha `topic = 'promos'`, inscrição v1 → `skip`, `no_topic`).
  - `test_marketing_row_without_topic_counts_as_monthly` (inscrição só com `['news']` → `no_topic`; v1 → `send`).
  - A ordem do gate fica: supressão → consentimento (`no_consent`) → tema (`no_topic`) → base do cliente → silêncio → `automation_first` → limite.
- [ ] **Step 4: Implementar** modelo, `Subscriptions`, gate e o `topic` nas linhas das automações: `Automations::schedule` grava `'topic' => $automation->topicFor($family)`; `FamilyByLegalBase::familyFor` só dá `MARKETING` a uma inscrição confirmada que `accepts(REMINDERS)`.
- [ ] **Step 5: Os testes de abandono** (`AbandonedCartTest`, `AbandonedPaymentTest`): onde criam uma inscrição para o caminho de marketing, passam a criá-la com `topics` que incluem `reminders`. Acrescenta `test_v1_subscribers_get_no_abandoned_reminder` num dos dois (corrida com `no_base`).
- [ ] **Step 6: Textos v2.**
  - `lang/pt/store.php`:
    - `newsletter.consent`: `Quero receber emails da 12studio: o resumo mensal, novidades, promoções e lembretes de compras por acabar. Escolho os temas ou saio quando quiser.`
    - `newsletter.confirm_text`: `Carrega no botão para confirmares que queres receber os emails da 12studio. Em cada email podes escolher os temas ou sair.`
    - `newsletter.join_text`: `O resumo do mês, novidades e promoções. Enviamos um link para o email da compra para confirmares, e escolhes os temas quando quiseres.`
    - `account.newsletter_on`: `Pronto: vais receber os emails da 12studio. Escolhes os temas em cada email.`
  - es, en e fr: a mesma ideia, no registo que cada ficheiro já usa.
  - `TemplateCatalog` (`intro` por omissão):
    - `newsletter_confirmation`: `Pediste para receber os emails da {{marca}}: o resumo mensal, novidades, promoções e lembretes. Em cada email podes escolher os temas ou sair. Carrega no botão para confirmares:`
    - `newsletter_invite`: troca só a frase do meio por `Se quiseres, também podes receber os emails da {{marca}}: o resumo mensal, novidades e promoções, e escolhes os temas quando quiseres. Carrega no botão para confirmares:`
  - Regenera os quatro fixtures pelo mesmo caminho que a Fase 2 usou (o teste que os compara diz como). O `InviteWaitlistTest:96` deixa de procurar `1 por mês`.
- [ ] **Step 7: Export** do `ContactPrivacy` leva `topics` (a lista de `topicList()`). `marketing.ts`: `no_topic` em `SKIP_REASONS` ("Tema não escolhido"), `footer` em `SUBSCRIPTION_SOURCES` ("Rodapé"), `topics: string[]` em `ContactSubscription`, e o controlador/ficha dos Contactos passa-os (mostra os rótulos na ficha).
- [ ] **Step 8: Correr** `tests/Feature/Newsletter`, `tests/Feature/Email`, `tests/Feature/Automations`, `tests/Feature/Marketing`, `tests/Feature/Email/Templates` e a suite Unit. Verdes.
- [ ] **Step 9: Commit** — "Newsletter: temas e consentimento v2".

### Task 2: Centro de preferências

**Files:**
- Create: `app/Http/Controllers/Store/NewsletterPreferencesController.php`
- Create: `resources/js/pages/store/newsletter/preferences.tsx`
- Modify: `routes/store.php` (no fecho `$conversations`, ao lado das rotas `newsletter/…`), `app/Providers/AppServiceProvider.php` (limitador)
- Modify: `app/Newsletter/Subscriptions.php`, `app/Mail/NewsletterMail.php`, `resources/views/mail/newsletter/*` (rodapé), `resources/views/mail/automations/partials/opt-out.blade.php`, `app/Automations/OptOutLink.php`
- Modify: `lang/{pt,es,en,fr}/store.php` (grupo `newsletter.preferences`)
- Test: `tests/Feature/Newsletter/NewsletterPreferencesTest.php`

**Interfaces:**
- Consumes: `NewsletterTopics`, `Subscriptions::updateTopics` (Tarefa 1).
- Produces:
  - Rotas `GET|POST email/preferencias/{subscription}` com `signed:relative` e `throttle:newsletter-links`, nomes `store.newsletter.preferences` e `store.newsletter.preferences.store`. Excluídas do CSRF como as de `newsletter/sair/*` (`bootstrap/app.php`).
  - `Subscriptions::preferencesUrl(NewsletterSubscription $s): string` (host do `APP_URL`, assinatura sem prazo, como `unsubscribeUrl`).
  - `Subscriptions::unsubscribeEverything(NewsletterSubscription $s): void`: `unsubscribe($s)` e, se houver um utilizador cliente (`User::customers()`) com esse email normalizado e `marketing_opt_out_at` nulo, marca-o agora.
  - `OptOutLink::preferencesFor(string $family, string $email): ?string` (só `MARKETING`; senão `null`).
  - Limitador `newsletter-links`: 30 por minuto por IP. Aplica-se também às quatro rotas `newsletter/confirmar|sair` que hoje não têm limite.

- [ ] **Step 1: Testes que falham:**
  - `test_preferences_page_needs_a_valid_signature` (sem assinatura ou com o id trocado → 403).
  - `test_page_shows_masked_email_and_current_topics` (props `email` mascarado como `a***@exemplo.pt`, `topics`, `allTopics`, `status`).
  - `test_saving_topics_updates_the_subscription` (POST `topics[]` → gravados; `consent_version` 2).
  - `test_saving_no_topics_unsubscribes`.
  - `test_leave_everything_also_opts_out_the_customer_account` (POST `leave_all = 1` → inscrição `unsubscribed` e `users.marketing_opt_out_at` preenchido; um utilizador da equipa com esse email não é tocado).
  - `test_an_unsubscribed_person_can_choose_topics_again` (volta a `confirmed` com os temas escolhidos, sem nova confirmação: o link assinado prova o email).
  - `test_preferences_routes_are_throttled` (31.º pedido no minuto → 429).
- [ ] **Step 2: Implementar** controlador (Inertia `store/newsletter/preferences`, cabeçalhos `noindex` e `no-referrer` como o `NewsletterSubscriptionController`), rotas, limitador e a página React: uma caixa por tema (rótulos traduzidos em `newsletter.preferences.topics.*`), "Guardar", e um botão à parte "Sair de tudo". Depois de guardar, mostra a confirmação na própria página.
- [ ] **Step 3: Links nos emails.** O rodapé da newsletter (e de qualquer campanha de marketing) e o parcial `opt-out` das automações de marketing passam a ter "Escolher os temas" (preferências) ao lado de "Sair". O `List-Unsubscribe` continua a ser o link de sair. Na pré-visualização e no teste, o link fica inerte como os outros.
- [ ] **Step 4: Teste** no `NewsletterSendingTest` (ou no teste do `NewsletterMail`): o HTML tem o URL de preferências assinado da inscrição.
- [ ] **Step 5: Correr** `tests/Feature/Newsletter`, `tests/Feature/Automations`, `tests/Feature/Email/Templates`, a suite Unit e `npm run types:check`.
- [ ] **Step 6: Commit** — "Newsletter: centro de preferências".

### Task 3: Formulário no rodapé da montra

**Files:**
- Create: `app/Http/Controllers/Store/NewsletterSignupController.php`, `app/Http/Requests/Store/NewsletterSignupRequest.php`
- Create: `resources/js/components/store/newsletter-signup-form.tsx`
- Modify: `resources/js/components/store/store-footer.tsx`, `routes/store.php`, `app/Providers/AppServiceProvider.php`, `lang/{pt,es,en,fr}/store.php`
- Test: `tests/Feature/Newsletter/NewsletterSignupTest.php`

**Interfaces:**
- Consumes: `Subscriptions::request(..., SOURCE_FOOTER)` (Tarefa 1).
- Produces: `POST newsletter` → `store.newsletter.signup`, no fecho `$conversations` (funciona com a loja fechada), com `throttle:newsletter-signup` (5 por minuto e 20 por dia por IP, chaves distintas como o `stock-alert`).

- [ ] **Step 1: Testes que falham:**
  - `test_signup_sends_a_confirmation_and_creates_a_pending_v2_subscription` (`Mail::fake`; fonte `footer`; quatro temas).
  - `test_signup_requires_the_consent_box` (`consent` aceite, senão erro no campo).
  - `test_honeypot_and_too_fast_submissions_pretend_to_succeed` (mesma resposta, nada gravado, nenhum email).
  - `test_an_already_confirmed_email_gets_the_same_answer_and_no_email`.
  - `test_signup_is_limited_per_ip` (6.º no minuto → 429; o 21.º no dia → 429).
  - `test_the_answer_never_echoes_the_email` (a flash/prop não leva o endereço).
- [ ] **Step 2: Implementar** o pedido (email `required|email:rfc|max:255`, normalizado; `consent` `accepted`; `website` e `started` como o `OpenConversationRequest`), o controlador (redirect back com a flash `newsletter.signup_done`: "Se o email ainda não estiver inscrito, enviámos um link para confirmares.") e o limitador.
- [ ] **Step 3: Componente** `NewsletterSignupForm` no `StoreFooter`, numa coluna própria: título, email, a caixa por marcar com o texto `newsletter.consent`, honeypot escondido, o `started` de `storefront.form.started`, botão, e a mensagem de sucesso no lugar do formulário. Acessível (rótulos, `aria-live` na mensagem).
- [ ] **Step 4: Correr** `tests/Feature/Newsletter`, a suite Unit, `npm run types:check` e `npm run lint`.
- [ ] **Step 5: Commit** — "Montra: inscrição na newsletter no rodapé".

### Task 4: Tipos de campanha, segmentos e destinatários

**Files:**
- Create: `database/migrations/2026_12_04_000020_add_campaign_columns_to_newsletters_table.php`
- Create: `app/Campaigns/CampaignType.php`, `app/Campaigns/CampaignSegment.php`, `app/Campaigns/CampaignAudience.php`, `app/Marketing/Purchases.php`
- Modify: `app/Models/Newsletter.php`, `app/Marketing/Contacts.php` (usa `Purchases`)
- Test: `tests/Feature/Campaigns/CampaignAudienceTest.php`, `tests/Unit/Campaigns/CampaignTypeTest.php`

**Interfaces:**
- Produces:
  - Migração: `newsletters.type` (string 20, anulável), `segment` (json, anulável), `scheduled_at` (timestamp, anulável, com índice), `cancelled_at` (timestamp, anulável).
  - `Newsletter`: `STATUS_SCHEDULED='scheduled'`, `STATUS_CANCELLED='cancelled'`; casts `segment` array, `scheduled_at`/`cancelled_at` datetime; `campaignType(): string` (null → `newsletter`); `isEditable()` passa a ser `draft` **ou** `scheduled`.
  - `CampaignType`: constantes `NEWSLETTER='newsletter'`, `LAUNCH='launch'`, `PROMO='promo'`, `CUSTOMERS='customers'`, `SERVICE='service'`, `ALL`; e, por tipo:
    - `family(string $type): string` — newsletter/launch/promo → `MARKETING`, customers → `CUSTOMER`, service → `TRANSACTIONAL`;
    - `topic(string $type): ?string` — `monthly`, `news`, `promos`, `null`, `null`;
    - `kind(string $type): string` — `newsletter` para o tipo newsletter (o `KIND_NEWSLETTER` de hoje), senão `campaign_<tipo>`;
    - `segments(string $type): list<string>` — marketing: `all`, `never_bought`, `category`, `inactive_90`; customers: `all`, `category`, `inactive_90`; service: `open_orders`;
    - `blocks(string $type): list<string>` — service sem `coupon` nem `products`; os outros, todos;
    - `label(string $type): string` em português.
  - `CampaignSegment::clean(string $type, ?array $segment): array{key:string, category_id?:int}` — null → o primeiro de `segments($type)`; `category` exige `category_id` de uma categoria que existe; outra chave → `ValidationException` em `segment.key`.
  - `Purchases::validOrders(): Builder<Order>` (a regra que hoje é privada no `Contacts::validOrders`: paga, nem cancelada nem reembolsada, com email) e `Purchases::emailExpression(): string` (`lower(trim(email))`).
  - `CampaignAudience`:
    - `recipients(Newsletter $n): LazyCollection<int, array{email:string, subscription_id:?int}>` — emails normalizados e únicos;
    - `estimate(Newsletter $n): array{recipients:int, skipped:array{suppressed:int, no_base:int}}` — quantos saem e quantos saltam já agora (suprimidos pela família; sem base = no segmento mas fora da `CustomerBase`, para o tipo clientes, ou fora do tema, para os de marketing).
  - Regras dos segmentos (todas por email normalizado):
    - marketing: inscrições `confirmed` que aceitam o tema do tipo; `never_bought` = sem nenhuma `Purchases::validOrders`; `category` = com uma compra válida com um item cuja `variant → product.category_id` é a escolhida; `inactive_90` = com compras válidas e a última `paid_at` há mais de 90 dias;
    - customers: os emails de `CustomerBase::users()`, com os mesmos filtros `category` e `inactive_90`;
    - service `open_orders`: emails de encomendas com `payment_status = 'paid'`, `status` em `paid`, `in_production` ou `ready_to_ship`, `sales_channel` `website` ou `manual`.

- [ ] **Step 1: Migração** e modelo.
- [ ] **Step 2: Teste Unit** `CampaignTypeTest`: a tabela família/tema/kind/segmentos/blocos de cada tipo, exatamente como acima.
- [ ] **Step 3: Testes que falham** em `CampaignAudienceTest`:
  - `test_newsletter_all_reaches_every_confirmed_subscription` (v1 incluídas; pendentes e saídas fora).
  - `test_promo_reaches_only_subscriptions_with_the_promos_topic`.
  - `test_never_bought_excludes_anyone_with_a_valid_order_by_email` (encomenda cancelada não conta).
  - `test_category_segment_follows_order_items_to_the_product_category`.
  - `test_inactive_90_takes_only_buyers_whose_last_paid_order_is_older`.
  - `test_customers_type_reaches_the_customer_base_only` (conta da equipa e conta com `marketing_opt_out_at` fora).
  - `test_service_reaches_emails_with_paid_orders_not_yet_shipped` (Etsy fora; enviada fora; duas encomendas = um email).
  - `test_estimate_counts_suppressed_and_no_base` (um suprimido por `complaint` sai de `recipients` e conta em `suppressed`; para o aviso de serviço, só o `hard_bounce` conta).
  - `test_unknown_segment_or_missing_category_is_a_validation_error`.
- [ ] **Step 4: Implementar.** `Contacts` passa a usar `Purchases::validOrders()` sem mudar de comportamento (os testes dos Contactos ficam verdes sem lhes tocar).
- [ ] **Step 5: Correr** `tests/Feature/Campaigns`, `tests/Feature/Marketing`, `tests/Unit/Campaigns`, phpstan nos ficheiros novos.
- [ ] **Step 6: Commit** — "Campanhas: tipos, segmentos e destinatários".

### Task 5: Envio por tipo, agendamento e cancelamento

**Files:**
- Create: `app/Campaigns/CampaignScheduler.php`
- Modify: `app/Newsletter/NewsletterSender.php`, `app/Newsletter/NewsletterRenderer.php`, `app/Newsletter/NewsletterSections.php`, `app/Mail/NewsletterMail.php`, `resources/views/mail/newsletter/*`
- Modify: `app/Console/Commands/SendEmailsCommand.php`
- Test: `tests/Feature/Campaigns/CampaignSendingTest.php`, `tests/Feature/Campaigns/CampaignSchedulerTest.php`, `tests/Feature/Newsletter/NewsletterSendingTest.php`

**Interfaces:**
- Consumes: `CampaignType`, `CampaignSegment`, `CampaignAudience` (Tarefa 4); `OptOutLink::for` e `preferencesFor` (Tarefa 2).
- Produces:
  - `NewsletterSections::clean(array $sections, string $type = CampaignType::NEWSLETTER): array` — um bloco fora de `CampaignType::blocks($type)` dá erro em `sections.N.type`.
  - `NewsletterSender::start(Newsletter $n): void` aceita `draft` **ou** `scheduled` (claim atómico para `sending`), escreve as linhas a partir de `CampaignAudience::recipients` com `family`, `kind`, `topic` e `newsletter_subscription_id` do tipo, e grava o `segment` limpo.
  - `NewsletterSender::schedule(Newsletter $n, CarbonImmutable $at): void` — valida (`ensureCanStart` sem o "outra a sair"; hora entre 9h00 e 19h59 de Lisboa; entre 10 minutos e 90 dias) e passa a `scheduled`.
  - `NewsletterSender::cancel(Newsletter $n): void` — só `scheduled` → `cancelled` (com `cancelled_at`); outro estado → `ValidationException`.
  - `NewsletterSender::touchedWhileScheduled(Newsletter $n): void` — chamado por quem grava conteúdo, tipo ou segmento: uma campanha `scheduled` volta a `draft` e perde o `scheduled_at`.
  - `NewsletterSender::monthlyWarning(Newsletter $n): ?int` — dias desde a última `monthly` arrancada, se for `monthly` e menos de `newsletter.warn_days`; senão `null` (o aviso `confirm_recent` passa a valer só para o tipo newsletter).
  - `NewsletterMail::__construct(..., string $family = EmailFamily::MARKETING, ?string $kind = null, ?string $preferencesUrl = null)`; sem URL de saída (aviso de serviço), não há `List-Unsubscribe` nem linha de sair no rodapé.
  - `CampaignScheduler::startDue(CarbonImmutable $now): ?int` — arranca a `scheduled` mais antiga com `scheduled_at <= now` se nenhuma estiver em `sending`; devolve o id ou `null`. Um erro ao arrancar deixa-a `scheduled`, faz `report()` no máximo uma vez por hora por campanha (`Cache::add`) e não para o `emails:send`.

- [ ] **Step 1: Testes que falham** em `CampaignSendingTest`:
  - `test_launch_rows_carry_the_news_topic_and_campaign_kind`.
  - `test_customers_campaign_goes_as_customer_family_with_the_offers_opt_out_link` (sem conta cliente na hora de sair → `skipped`, `no_base`).
  - `test_service_notice_is_transactional_without_unsubscribe_and_skips_when_no_order_is_open_anymore` (`no_longer_applies`).
  - `test_service_notice_rejects_coupon_and_products_blocks`.
  - `test_a_v1_subscriber_does_not_get_a_promo` (linha `skipped` `no_topic`, se mudou de temas depois do arranque; não é destinatário, se já não aceitava antes).
- [ ] **Step 2: Testes que falham** em `CampaignSchedulerTest`:
  - `test_schedule_validates_the_hour_and_window` (8h59 e 20h00 de Lisboa recusados; menos de 10 min e mais de 90 dias recusados).
  - `test_due_campaign_starts_once_even_if_called_twice`.
  - `test_due_campaign_waits_while_another_is_sending`.
  - `test_editing_a_scheduled_campaign_returns_it_to_draft`.
  - `test_cancel_only_from_scheduled`.
  - `test_a_failing_start_is_reported_once_per_hour_and_stays_scheduled` (mailer inapto).
  - `test_emails_send_starts_due_campaigns_before_sending`.
- [ ] **Step 3: Implementar.** O `$check` do `sendBatch` passa a ser por família: marketing exige inscrição (como hoje); cliente exige `OptOutLink::for(CUSTOMER, email)`; transacional exige ainda uma encomenda aberta com esse email (a regra `open_orders`). O `$build` usa o URL de saída do `OptOutLink` e o de preferências; o renderer recebe a família (sem rodapé de saída no transacional). O `SendEmailsCommand` chama `CampaignScheduler::startDue` antes dos lotes, dentro de um `try` que só faz `report()`.
- [ ] **Step 4: `NewsletterSendingTest`:** só muda onde o aviso `confirm_recent` passa a depender do tipo, e o que este plano acrescentou (preferências). Todos os outros ficam como estão.
- [ ] **Step 5: Correr** `tests/Feature/Campaigns`, `tests/Feature/Newsletter`, `tests/Feature/Email`, `tests/Feature/Automations`.
- [ ] **Step 6: Commit** — "Campanhas: envio por tipo, agendar e cancelar".

### Task 6: Backoffice das campanhas

**Files:**
- Modify: `app/Http/Controllers/Admin/NewsletterController.php`, `app/Http/Requests/Newsletter/SaveNewsletterRequest.php`, `routes/web.php`
- Modify: `resources/js/pages/admin/newsletter/{index,create,edit}.tsx`, `resources/js/components/admin/newsletter/{newsletter-editor,section-editor,send-panel}.tsx`, `resources/js/components/app-sidebar.tsx`, `resources/js/types/newsletter.ts`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Campaigns/CampaignAdminTest.php`

**Interfaces:**
- Consumes: Tarefas 4 e 5.
- Produces:
  - Rotas novas no grupo admin: `POST newsletter/{newsletter}/agendar` → `admin.newsletter.schedule` (`scheduled_at` em hora de Lisboa, `Y-m-d\TH:i`; `confirm_recent` como o enviar), `POST newsletter/{newsletter}/cancelar` → `admin.newsletter.cancel`, `GET newsletter/{newsletter}/destinatarios` → `admin.newsletter.audience` (JSON do `estimate` mais a frase).
  - `SaveNewsletterRequest`: `type` em `CampaignType::ALL`, `segment` limpo pelo `CampaignSegment`, secções pelo `NewsletterSections::clean($sections, $type)`. Gravar uma `scheduled` chama `touchedWhileScheduled`.
  - A frase, montada no servidor (`CampaignAudience::sentence(array $estimate, ?CarbonImmutable $at): string`): `Vai para 312 pessoas, sábado, 12 de dezembro, às 10h00; 14 saltam (8 sem base, 6 suprimidas).` Sem data: `Vai para 312 pessoas agora; …`. Sem saltos, sem a parte depois do ponto e vírgula. Singular certo ("1 pessoa", "1 salta", "1 suprimida").
  - Props do `edit`: `campaign` (com `type`, `segment`, `scheduledAt`, `cancelledAt`), `types` (valor, rótulo, segmentos, blocos), `categories` (id, nome; só `visible` e `hidden`), `audience` (o estimate e a frase).

- [ ] **Step 1: Testes que falham:**
  - `test_create_and_update_store_type_and_segment`.
  - `test_schedule_route_schedules_and_shows_the_sentence`.
  - `test_schedule_asks_for_confirm_recent_only_for_the_newsletter_type`.
  - `test_cancel_route_cancels_a_scheduled_campaign`.
  - `test_saving_a_scheduled_campaign_returns_it_to_draft`.
  - `test_audience_endpoint_returns_counts_without_emails`.
  - `test_sentence_wording` (plural, singular, sem data, sem saltos; dia da semana e mês em português).
- [ ] **Step 2: Implementar** controlador e pedido.
- [ ] **Step 3: React.**
  - Lista: coluna Tipo e a data agendada; estados `scheduled` ("Agendada") e `cancelled` ("Cancelada").
  - Editor:
    - o tipo no topo (enquanto for editável);
    - o segmento por baixo, com a categoria quando `category`;
    - o seletor de blocos mostra só os do tipo;
    - o tipo clientes mostra um aviso fixo: "Só produtos análogos ao que estas pessoas compraram (é a regra que deixa escrever-lhes sem consentimento).".
  - Painel de envio:
    - a frase, atualizada quando o tipo ou o segmento mudam (pede `audience`);
    - "Enviar agora";
    - "Agendar", com data e hora em Lisboa;
    - "Cancelar agendamento".
  - Barra lateral: "Newsletter" passa a "Campanhas" (o caminho fica `/admin/newsletter`).
  - Tipos TS: `NEWSLETTER_STATUSES` com os dois estados novos, `CAMPAIGN_TYPES`, `CAMPAIGN_SEGMENTS`, os `kind` `campaign_*` em `EMAIL_KINDS`.
- [ ] **Step 4: Correr** `tests/Feature/Campaigns`, `tests/Feature/Newsletter`, a suite Unit, `npm run types:check`, `npm run lint`.
- [ ] **Step 5: Commit** — "Campanhas: backoffice com tipos, segmentos e agendamento".

### Task 7: MCP das campanhas

**Files:**
- Create: `app/Mcp/Tools/Read/CampaignsListTool.php`, `app/Mcp/Tools/Read/CampaignGetTool.php`
- Create: `app/Mcp/Tools/Write/CampaignSaveDraftTool.php`, `CampaignSendTestTool.php`, `CampaignScheduleTool.php`, `CampaignCancelTool.php`
- Modify: `app/Mcp/Servers/StudioServer.php` (registo e a secção "Emails:" das `INSTRUCTIONS`), `app/Mcp/Tools/Read/MarketingOverviewTool.php` (`campaigns_scheduled`), `tests/Feature/Mcp/McpSecurityTest.php` (41 → 43 de leitura, 95 → 101 no total)
- Test: `tests/Feature/Mcp/CampaignToolsTest.php`

**Interfaces:**
- Consumes: Tarefas 4 a 6; `ConfirmationTokens` (como o `AutomationEnableTool`).
- Produces:
  - `campaigns_list` (paginado; id, tipo, estado, assunto, `scheduled_at`, contagens) e `campaign_get` (o conteúdo, o segmento, as contagens e o `estimate` com a frase; nunca emails).
  - `campaign_save_draft`: `id` opcional, `type`, `subject`, `preheader`, `sections`, `segment`. Cria ou atualiza com as mesmas validações do backoffice. Uma `scheduled` volta a `draft` (e a resposta diz isso).
  - `campaign_send_test`: manda `[Teste] …` só para o email do utilizador do token. Limite próprio: 10 por hora por token.
  - `campaign_schedule`: `id`, `scheduled_at` (ISO 8601; sem fuso = Lisboa) e `confirmacao`.
    - Primeira chamada: não escreve nada. Devolve a frase, a data, o aviso mensal (se houver), `confirmacao` e `expira_em`.
    - Propósito `campaign-schedule`. Impressão digital = sha256 de: id, número de destinatários, `scheduled_at`, hash do conteúdo (tipo, assunto, pré-cabeçalho, secções, segmento), id do utilizador e id do token.
    - Segunda chamada: só passa com o token certo e nada mudado.
  - `campaign_cancel`: `id` → cancela uma `scheduled`.
  - "Enviar agora" **não** existe no MCP.

- [ ] **Step 1: Testes que falham:**
  - `test_read_tools_never_return_email_addresses`.
  - `test_save_draft_validates_like_the_backoffice` (bloco proibido no aviso de serviço; segmento desconhecido).
  - `test_schedule_first_call_writes_nothing_and_returns_a_token`.
  - `test_schedule_second_call_with_the_token_schedules`.
  - `test_schedule_token_fails_if_content_or_count_or_date_changed`.
  - `test_schedule_token_is_single_use_and_expires_in_ten_minutes`.
  - `test_send_test_goes_only_to_the_token_owner`.
  - `test_cancel_tool_cancels_only_scheduled`.
  - `test_read_key_sees_the_read_tools_only` (contagens do `McpSecurityTest`).
- [ ] **Step 2: Implementar**, registar e acrescentar às `INSTRUCTIONS`: "As campanhas agendam-se em dois passos, como o `automation_enable`; o MCP não envia agora."
- [ ] **Step 3: Correr** `tests/Feature/Mcp`.
- [ ] **Step 4: Commit** — "MCP: campanhas".

### Task 8: Série de boas-vindas da newsletter

**Files:**
- Create: `app/Automations/NewsletterWelcomeAutomation.php`, `app/Mail/NewsletterWelcomeMail.php`
- Create: `resources/views/mail/automations/newsletter-welcome.blade.php`
- Modify: `app/Automations/Automations.php` (registo), `app/Email/Templates/TemplateCatalog.php`, `app/Email/Templates/TemplatePreview.php`, `resources/js/types/marketing.ts`
- Test: `tests/Feature/Automations/NewsletterWelcomeTest.php`

**Interfaces:**
- Consumes: o motor da Fase 3 (`Automation`, `AutomationCandidate`, `Automations::schedule`, `OptOutLink`), `topicFor` (Tarefa 1).
- Produces:
  - Chave `newsletter_welcome`, rótulo "Boas-vindas da newsletter", família `MARKETING`, `topicFor` → `NEWS`, sujeito `newsletter_subscription`, dois passos.
  - Passo 1: inscrição `confirmed` que aceita `news`, com `confirmed_at` nos últimos 7 dias e depois de a automação ter sido ligada (as anteriores nunca recebem).
  - Passo 2: 4 dias depois de o passo 1 ter **saído** (`sent_at`), com a inscrição ainda a aceitar `news`.
  - `stillApplies`: inscrição ainda `confirmed` e a aceitar `news`.
  - Templates `layered` `newsletter_welcome_1` ("A história da 12studio") e `newsletter_welcome_2` ("Os mais procurados").
    - O passo 2 leva, fixos no Blade, até 4 produtos visíveis, os mais vendidos dos últimos 90 dias. Se não houver vendas, os mais recentes. Sem preço riscado e sem código.
    - Os textos por omissão são curtos e sem promessas. Ficam num fixture, como os da Fase 3.

- [ ] **Step 1: Testes que falham:**
  - `test_only_v2_subscriptions_with_news_are_due` (v1 nunca).
  - `test_subscriptions_confirmed_before_enabling_are_not_due`.
  - `test_step_two_waits_four_days_after_step_one_was_sent`.
  - `test_unsubscribing_or_dropping_news_skips_the_pending_step`.
  - `test_rows_carry_the_news_topic_and_the_preferences_link`.
  - `test_best_sellers_fall_back_to_newest_products`.
- [ ] **Step 2: Implementar** seguindo uma automação da Fase 3 de dois passos (as ofertas, `RepeatOfferAutomation`, para o passo que espera pelo `sent_at` do anterior).
- [ ] **Step 3: Pré-visualização e catálogo.** As duas entradas aparecem em Templates e na página das Automações (nasce desligada). Os `kind` vão para `EMAIL_KINDS`.
- [ ] **Step 4: Correr** `tests/Feature/Automations`, `tests/Feature/Email/Templates`, `tests/Feature/Admin/AutomationAdminTest.php`, `tests/Feature/Mcp/AutomationToolsTest.php`.
- [ ] **Step 5: Commit** — "Automações: boas-vindas da newsletter".
