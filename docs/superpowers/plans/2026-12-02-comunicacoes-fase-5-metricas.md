# Comunicações, Fase 5: métricas — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Sabe-se o que vendeu. Os links dos emails de marketing e de cliente
passam por `/e/{token}`, que conta o clique e redireciona. Uma compra na
montra até 7 dias depois de um clique fica atribuída a essa campanha ou
automação. O backoffice ganha um painel de Marketing com os números do mês.

**Architecture:**
- **Links com token** (`email_links`): uma linha por link e por email
  enviado, com o URL de destino, o número de cliques e o primeiro e o último
  clique. Não se guarda o IP, o browser, nem cada clique à parte.
- **Reescrita no último ponto antes do SMTP:** no `OutboxDelivery::attempt()`,
  pelo `withSymfonyMessage`, que corre depois de o HTML e o texto estarem
  montados (`Mailer::send` põe o conteúdo antes das callbacks). Serve as
  campanhas, cujo HTML é partilhado e congelado no início, e as automações,
  que montam o HTML por pessoa, no mesmo sítio.
- **Atribuição sem cookie novo:**
  - o clique grava `{link_id, clicked_at}` em `carts.attribution`, se o
    visitante já tiver carrinho. Não se cria carrinho nenhum;
  - ao pagar, o carrinho passa a atribuição para `checkouts.attribution`;
  - quando a encomenda fica paga, decide-se a atribuição uma vez. Conta o
    clique mais recente dos 7 dias antes, venha do checkout (o mesmo browser)
    ou de um link mandado ao mesmo email (outro aparelho);
  - a decisão fica em três colunas de `orders`.
- **Receita atribuída:** lê-se das encomendas válidas
  (`Purchases::validOrders()`). Um cancelamento ou um reembolso tira-a
  sozinho, sem nada gravado em agregados.
- **Nasce desligado.** Medir cliques é um interruptor
  (`marketing.click_tracking`, nas definições) no painel novo.
  - Desligado: nenhum link muda.
  - `/e/` continua a redirecionar os links já mandados, mas não conta nada.

**Tech Stack:** Laravel 13.34, Inertia 3 + React/TS, SQLite (WAL), PHPUnit 12,
Laravel MCP, Wayfinder.

**Spec:** `docs/superpowers/specs/2026-11-30-comunicacoes-email-crm-design.md`.
Secções: "Métricas e privacidade (decisão D3)", "Direitos do titular", "O
backoffice" (o Painel e a ficha), "MCP", e a Fase 5 em "Fases". Parte das
Fases 1–4, já no `main` (0c21c8b).

**Decisões deste plano (vão no relatório ao dono):**
- **Desligado até à política de privacidade.** O rascunho da privacidade diz
  "não sabemos se abres os nossos emails". Continua verdade, porque não há
  píxel de abertura. Mas não fala de cliques, e o anti-objetivo proíbe
  guardar o que a política não declara. Por isso o interruptor nasce
  desligado, e o dono liga-o depois de pôr o parágrafo dos cliques (fica nas
  notas de deploy).
- **Só links para o próprio site.** Um link para fora (o Google das
  opiniões, a transportadora) não muda: não traz receita e seria mais um
  rasto. Os links de saída e de preferências nunca mudam, nem no corpo nem
  no `List-Unsubscribe`.
- **Só as famílias marketing e cliente.** Os transacionais (Multibanco,
  encomenda em produção, cancelada, reembolsada) e o "voltou ao stock" (a
  família pedido) não são medidos.
- **Dois caminhos de atribuição:** o carrinho, que é o mesmo browser, e o
  mesmo email, que pode ser outro aparelho. O spec só fala do carrinho. Sem o
  email, quem clica no telemóvel e compra no computador nunca contava.
- **Só encomendas da montra** (`sales_channel = website`). As manuais, da
  Etsy ou da Vinted não são atribuídas.
- **Os pedidos HEAD não contam.** Os antivírus que abrem os links com GET
  contam: é um limite conhecido, fica nas notas.
- **Um registo por link e por email, não por clique.** Chega para "clicou
  em" na ficha e para o número de pessoas que clicaram, com o mínimo de dados.

## Global Constraints

- A BD de produção tem dados. As migrações são só aditivas:
  - tabelas novas;
  - colunas anuláveis em tabelas existentes, sem chave estrangeira (o SQLite
    reconstruía a tabela);
  - índices.

  Nada é preenchido para trás.
- Nada de pessoal em logs, Discord, URLs ou erros reportados: só ids e a
  classe da exceção. O token de `/e/` é aleatório e não leva o id da linha.
- Retenção: as `email_links` apagam-se aos 24 meses
  (`OutboundEmail::RETENTION_MONTHS`), pelo `model:prune` das 04:45.
- Textos do backoffice em português. A montra não ganha textos. Sem cores
  fixas do Tailwind: usar os tokens do tema.
- Valores fixos:

  | Valor | |
  |---|---|
  | janela de atribuição | `Attribution::WINDOW_DAYS = 7` |
  | token | 32 caracteres `[A-Za-z0-9]` |
  | limitador `email-links` | 60 por minuto por IP (`ClientIp::key`) |
  | chave da definição | `marketing.click_tracking` (bool, por omissão `false`) |
- MCP: leitura acrescenta números. Não há ferramenta para ligar a medição:
  fica só no backoffice, só para o dono.
- Os testes atuais dos emails de compra, do checkout e do webhook do Stripe
  continuam verdes sem alterações.

## Review Focus

1. **`&amp;` nos links assinados.** O link de recuperação do carrinho leva
   `?expires=…&signature=…`, e no HTML aparece como `&amp;`. O redirect tem
   de levar ao URL exato e válido. Teste: o carrinho recuperado pelo `/e/`
   abre (Tarefa 2).
2. **Saída e preferências nunca reescritas,** e nenhum transacional
   reescrito. Testes na Tarefa 1.
3. **Medição desligada:** o email sai byte a byte igual ao de hoje, sem
   linhas em `email_links`. O `/e/` de um link antigo redireciona e não
   conta. Testes nas Tarefas 1 e 2.
4. **Janela e validade:**
   - uma compra 8 dias depois do clique não é atribuída;
   - uma encomenda paga, atribuída e depois reembolsada sai da receita;
   - pagar duas vezes (webhook repetido) não muda a atribuição.

   Testes nas Tarefas 3 e 4.
5. **A rota `/e/{token}` antes do catch-all** das landing pages (`e` casa com
   o regex do slug), a funcionar com a loja fechada. Um token desconhecido
   vai para a página inicial, sem erro. Testes na Tarefa 2.

---

### Task 1: Links com token na caixa de saída

**Files:**
- Create: migração `database/migrations/2026_12_05_000010_create_email_links_and_attribution_columns.php`
- Create: `app/Models/EmailLink.php`, `database/factories/EmailLinkFactory.php`
- Create: `app/Email/Tracking/ClickTracking.php`, `app/Email/Tracking/TrackedLinks.php`
- Modify: `app/Email/OutboxDelivery.php` (a callback do `withSymfonyMessage` em `attempt()`)
- Test: `tests/Feature/Email/TrackedLinksTest.php`

**Interfaces:**
- Produces:
  - **Tabela `email_links`:** `id`; `outbound_email_id` (unsignedBigInteger, index, sem FK); `token` (string 32, unique); `url` (text); `url_hash` (char 64); `clicks` (unsignedInteger, default 0); `first_clicked_at` e `last_clicked_at` (timestamp, null); `timestamps`. Unique `(outbound_email_id, url_hash)`.
  - **Colunas novas, todas anuláveis e sem FK, na mesma migração:**
    - `carts.attribution` (json);
    - `checkouts.attribution` (json);
    - `orders.attribution_link_id` (unsignedBigInteger, index);
    - `orders.attribution_source_type` (string 40);
    - `orders.attribution_source_id` (unsignedBigInteger);
    - índice `(attribution_source_type, attribution_source_id)`.
  - **`EmailLink`:** `Prunable` com `created_at < now()->subMonths(OutboundEmail::RETENTION_MONTHS)`; `outboundEmail(): BelongsTo`; `OutboundEmail::links(): HasMany`.
  - **`ClickTracking`:** `enabled(): bool`, `enable(): void` e `disable(): void`, sobre `SettingService` com a chave `KEY = 'marketing.click_tracking'`.
  - **`TrackedLinks`:**
    - `rewrite(OutboundEmail $row, Email $message): void` muda o HTML e o texto da mensagem Symfony;
    - `applies(OutboundEmail $row): bool` é verdade quando a medição está ligada, a família é `marketing` ou `customer` e `source_type` não é nulo;
    - `url(EmailLink $link): string` devolve `rtrim(APP_URL,'/').'/e/'.$token`.

- [ ] **Step 1: Testes que falham** (com o `ScriptedTransport`, como no `OutboxDeliveryTest`):
  - `test_marketing_links_to_the_shop_go_through_e_tokens_in_html_and_text`
  - `test_opt_out_and_preferences_links_are_never_rewritten`: corpo e `List-Unsubscribe`, com e sem prefixo de língua.
  - `test_external_and_mailto_links_are_kept`
  - `test_transactional_and_request_rows_are_not_rewritten`
  - `test_tracking_off_sends_the_same_bytes_and_writes_no_links`
  - `test_the_same_url_twice_gets_one_link_and_a_retry_reuses_it`
  - `test_signed_urls_with_amp_entities_are_stored_decoded`: a URL guardada tem `&` e é igual à de origem.
  - `test_tokens_are_random_32_chars_and_carry_no_row_id`
  - `test_email_links_are_pruned_after_24_months`
- [ ] **Step 2: Migração e modelo.**
- [ ] **Step 3: `TrackedLinks::rewrite`.**
  - Procura os `href="…"` do HTML e descodifica as entidades.
  - Fica só com `http`/`https` cujo host é o do `APP_URL`.
  - Tira os caminhos de saída e de preferências, com ou sem prefixo
    `/{xx}`: `newsletter/sair`, `email/preferencias`, `ofertas/sair`. Tira
    também o próprio `/e/`.
  - Um `EmailLink` por URL único (`firstOrCreate` por `url_hash`).
  - Troca no HTML (a forma crua e a codificada) e no texto (a forma crua),
    do URL mais comprido para o mais curto.
- [ ] **Step 4: Ligar no `attempt()`.** Na callback que já põe o
  `OUTBOX_HEADER`, chama `rewrite` quando `applies($row)`. Um erro a
  reescrever segue o caminho de "nada saiu" que já existe (a linha volta à
  fila), sem mandar o email sem medição.
- [ ] **Step 5: Correr** `tests/Feature/Email`, `tests/Feature/Campaigns/CampaignSendingTest.php` e `tests/Feature/Automations/AutomationSenderTest.php`.
- [ ] **Step 6: Commit:** "Métricas: links com token na caixa de saída".

### Task 2: O clique (`/e/{token}`)

**Files:**
- Create: `app/Http/Controllers/Store/EmailLinkController.php`, `app/Email/Tracking/Clicks.php`
- Modify: `routes/store.php` (antes dos catch-all, fora do prefixo de língua e do `store.open`), `app/Providers/AppServiceProvider.php` (limitador `email-links`)
- Test: `tests/Feature/Email/EmailLinkClickTest.php`

**Interfaces:**
- Consumes: `EmailLink`, `ClickTracking` (Tarefa 1); o cookie do carrinho, lido como `CartService::fromRequest`.
- Produces:
  - **Rota `GET e/{token}`:** `where token [A-Za-z0-9]{32}`, nome `store.email-link`, `throttle:email-links`.
  - **`Clicks::record(EmailLink $link, ?Cart $cart, CarbonImmutable $now): void`:**
    - `clicks + 1`, e `first_clicked_at` só da primeira vez, `last_clicked_at`;
    - se houver carrinho, `carts.attribution = {"link_id": id, "clicked_at": ISO-8601}` por um `update` direto, que não mexe no `updated_at` (não estica a vida do carrinho).
  - **Resposta:** `302` para `$link->url`, com `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow` e `Cache-Control: no-store, private`.

- [ ] **Step 1: Testes que falham:**
  - `test_a_click_counts_and_redirects_to_the_stored_url`
  - `test_a_click_sets_the_attribution_on_the_existing_cart_without_touching_updated_at`
  - `test_a_click_without_a_cart_creates_no_cart_and_sets_no_cookie`
  - `test_tracking_off_redirects_without_counting`
  - `test_head_requests_do_not_count`
  - `test_unknown_or_malformed_token_redirects_home`
  - `test_the_route_wins_over_the_landing_page_catch_all_and_works_with_the_store_closed`
  - `test_a_recovered_cart_link_still_opens_through_e`: o URL assinado com `&` chega válido.
  - `test_clicks_are_throttled_per_ip`
- [ ] **Step 2: Implementar.** Um token desconhecido vai para `route('home')`.
  Nenhum log leva o token nem o email.
- [ ] **Step 3: Correr** os testes novos, `tests/Feature/Shop/CartRecoveryTest.php`, `tests/Feature/SecurityHeadersTest.php` e `tests/Feature/ResponseHeaderSizeTest.php`.
- [ ] **Step 4: Commit:** "Métricas: o clique conta e redireciona".

### Task 3: Atribuição ao pagar

**Files:**
- Create: `app/Marketing/Attribution.php`
- Modify:
  - `app/Shop/CheckoutService.php` (`startLocked`: copia `carts.attribution` para o checkout);
  - `app/Shop/CartService.php` (`clear()` limpa também `attribution`);
  - `app/Services/OrderService.php` (`setPaymentStatus`, quando passa a `paid` pela primeira vez);
  - `app/Models/Cart.php`, `Checkout.php` e `Order.php` (casts e fillable).
- Test: `tests/Feature/Marketing/AttributionTest.php`

**Interfaces:**
- Consumes: `EmailLink`, as colunas da Tarefa 1.
- Produces:
  - **`Attribution::WINDOW_DAYS = 7`.**
  - **`Attribution::assign(Order $order): void`:**
    - só para `sales_channel = website` com `attribution_link_id` nulo;
    - os candidatos são o `link_id` do `checkouts.attribution` (pelo `order_id`) e os `email_links` com `last_clicked_at` cujo `outbound_emails.email` normalizado (`Purchases::emailExpression()`) é o da encomenda;
    - entram os cliques entre `paid_at − 7 dias` e `paid_at`, e fica o mais recente;
    - grava `attribution_link_id`, `attribution_source_type` e `attribution_source_id` (copiados da linha da caixa de saída).
  - **`Attribution::label(Order $order): ?string`:** o assunto da campanha ou o rótulo da automação, para a ficha (Tarefa 6).

- [ ] **Step 1: Testes que falham:**
  - `test_a_cart_click_follows_to_the_checkout_and_the_paid_order`
  - `test_a_click_on_the_same_email_from_another_device_is_attributed`
  - `test_the_most_recent_click_wins`
  - `test_a_purchase_eight_days_after_the_click_is_not_attributed`
  - `test_paying_twice_does_not_change_the_attribution` (webhook repetido)
  - `test_manual_and_etsy_orders_are_not_attributed`
  - `test_clearing_the_cart_after_payment_clears_its_attribution`
  - `test_checkout_tests_still_pass_unchanged`: correr `CheckoutTest` e `CheckoutWebhookTest` sem os editar.
- [ ] **Step 2: Implementar.**
  - Em `setPaymentStatus`, depois de gravar o `paid_at` e dentro da mesma
    transação, chama `Attribution::assign`.
  - Um erro a atribuir é reportado (só o id da encomenda e a classe) e
    nunca impede o pagamento.
- [ ] **Step 3: Correr** `tests/Feature/Shop`, `tests/Feature/Stripe`, `tests/Feature/Orders` (ou a pasta dos testes do `OrderService`) e os testes novos.
- [ ] **Step 4: Commit:** "Métricas: atribuição ao pagar".

### Task 4: Números das campanhas e das automações

**Files:**
- Create: `app/Marketing/MarketingStats.php`
- Modify:
  - `app/Http/Controllers/Admin/NewsletterController.php` (lista e edição);
  - `resources/js/pages/admin/newsletter/index.tsx` e `edit.tsx`;
  - `app/Http/Controllers/Admin/Marketing/AutomationController.php`;
  - `resources/js/pages/admin/automacoes/index.tsx`;
  - `app/Mcp/Tools/Read/CampaignGetTool.php`, `CampaignsListTool.php` e `AutomationsListTool.php`.
- Test: `tests/Feature/Marketing/MarketingStatsTest.php`, mais os testes de admin e de MCP que já existem.

**Interfaces:**
- Produces:
  - `MarketingStats::campaign(Newsletter $n): array{clickers: int, clicks: int, orders: int, revenue_cents: int}`
  - `MarketingStats::campaigns(list<int> $ids): array<int, …>`, a mesma forma, numa consulta, para a lista.
  - `MarketingStats::automation(string $key, CarbonImmutable $since): array{clickers: int, clicks: int, orders: int, revenue_cents: int}`. Encomendas pela `automation_runs.automation` da linha atribuída, com `paid_at >= $since`.
  - Receita = soma de `total_cents` das encomendas atribuídas em `Purchases::validOrders()`.

- [ ] **Step 1: Testes que falham:**
  - `test_campaign_numbers_count_unique_clickers_clicks_orders_and_revenue`
  - `test_a_refunded_or_cancelled_attributed_order_leaves_the_revenue`
  - `test_automation_numbers_use_the_window`
  - `test_the_list_runs_one_query_for_all_campaigns` (contar as consultas)
  - Nos testes de admin e de MCP: as chaves novas aparecem, e não aparece nenhum `@`.
- [ ] **Step 2: Implementar.**
  - Mostrar "N pessoas clicaram · M compras · X €" nas campanhas
    enviadas e a enviar, e na linha de cada automação ("nos últimos 30
    dias").
  - Com a medição desligada e sem cliques, a interface mostra "—" e "a
    medição de cliques está desligada", e não "0".
- [ ] **Step 3: Correr** `tests/Feature/Campaigns`, `tests/Feature/Admin/AutomationAdminTest.php`, `tests/Feature/Mcp/CampaignToolsTest.php`, `tests/Feature/Mcp/AutomationToolsTest.php`, `npm run types:check`, `npm run lint` e a suite Unit.
- [ ] **Step 4: Commit:** "Métricas: números das campanhas e das automações".

### Task 5: Painel de Marketing e o interruptor

**Files:**
- Create: `app/Http/Controllers/Admin/Marketing/DashboardController.php`, `resources/js/pages/admin/marketing/painel.tsx`
- Modify:
  - `routes/web.php`: `GET admin/marketing`, nome `admin.marketing.dashboard`; `POST admin/marketing/medicao` (`admin.marketing.tracking`), só para o dono, com `password.confirm` e `throttle:10,1`, como os interruptores das automações;
  - `resources/js/components/app-sidebar.tsx`: entrada "Marketing", antes de "Campanhas";
  - `app/Mcp/Tools/Read/MarketingOverviewTool.php`.
- Test: `tests/Feature/Marketing/MarketingDashboardTest.php`, `tests/Feature/Mcp/MarketingToolsTest.php`

**Interfaces:**
- Consumes: `MarketingStats` (Tarefa 4), `ClickTracking` (Tarefa 1), `Automations::stats`.
- Produces:
  - **`MarketingStats::month(CarbonImmutable $monthStartLisbon): array`**, com:
    - `sent_by_family`;
    - `clickers`;
    - `orders`;
    - `revenue_cents`;
    - `new_subscriptions` (confirmadas no mês);
    - `unsubscribes` (`unsubscribed_at` no mês).

    O mês é o de calendário em Lisboa.
  - **Props do painel:**
    - `month` (o atual e o anterior, para comparar);
    - `scheduled` (as próximas campanhas, à hora de Lisboa);
    - `automations` (as ligadas, com `stats` e os números da Tarefa 4);
    - `clickTracking` (bool);
    - `canToggle` (só o dono).
  - **`marketing_overview`** ganha `click_tracking` (bool) e `month` (a mesma forma, com o mês atual).

- [ ] **Step 1: Testes que falham:**
  - `test_the_dashboard_shows_this_and_last_month`
  - `test_only_the_owner_can_switch_click_tracking_and_it_asks_for_the_password`
  - `test_staff_sees_the_dashboard_without_the_switch`
  - `test_the_dashboard_has_no_personal_data`: nenhum `@` nas props.
  - `test_marketing_overview_reports_tracking_and_the_month`
- [ ] **Step 2: Implementar.**
  - Ao lado do interruptor, o texto: "Liga só depois de a política de
    privacidade falar dos cliques nos emails."
  - O interruptor desligado diz que os links já mandados continuam a abrir.
- [ ] **Step 3: Correr** os testes novos, `tests/Feature/Mcp/MarketingToolsTest.php`, `tests/Feature/Mcp/McpSecurityTest.php`, `npm run types:check`, `npm run lint` e a suite Unit.
- [ ] **Step 4: Commit:** "Métricas: painel de Marketing".

### Task 6: Contactos, direitos do titular e retenção

**Files:**
- Modify:
  - `app/Marketing/Contacts.php` e `ContactProfile.php` (cliques por email);
  - `app/Http/Controllers/Admin/Marketing/ContactController.php`;
  - `resources/js/pages/admin/contactos/show.tsx`;
  - `app/Marketing/ContactPrivacy.php` (`export` e `erase`);
  - `routes/console.php` (`EmailLink` na lista do `model:prune`);
  - `app/Mcp/Tools/Read/ContactGetTool.php` (se mostrar os emails da ficha).
- Test: `tests/Feature/Marketing/ContactPrivacyTest.php`, `ContactAdminTest.php`, os testes de MCP dos contactos e um teste da lista do prune.

**Interfaces:**
- Consumes: `EmailLink`, `Attribution::label` (Tarefa 3).
- Produces:
  - **Na ficha:**
    - cada email ganha `clickedAt` (o primeiro clique de qualquer link dele) e `clicks`;
    - cada encomenda ganha `attribution` (o rótulo ou `null`).
  - **Exportar:**
    - `emails[].clicks` como `{count, first_clicked_at, last_clicked_at}`, sem URLs (levam tokens e links assinados);
    - `orders[].attribution` com o rótulo.
  - **Apagar:** apaga as `email_links` das linhas da pessoa antes de apagar as linhas, na mesma transação.

- [ ] **Step 1: Testes que falham:**
  - `test_the_contact_page_shows_clicks_and_attributed_orders`
  - `test_export_includes_clicks_and_attribution_without_urls`
  - `test_erase_deletes_the_email_links`
  - `test_email_links_are_in_the_prune_list`
- [ ] **Step 2: Implementar.**
- [ ] **Step 3: Correr** `tests/Feature/Marketing`, os testes de MCP dos contactos, `npm run types:check`, `npm run lint` e a suite Unit.
- [ ] **Step 4: Commit:** "Métricas: cliques na ficha, no exportar e no apagar".
