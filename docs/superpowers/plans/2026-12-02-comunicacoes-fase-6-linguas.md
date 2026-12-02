# Comunicações, Fase 6: emails noutras línguas — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Quem compra ou se inscreve na montra em espanhol, inglês ou
francês passa a receber os emails nessa língua: os transacionais, as
automações e as campanhas escritas para essa língua. Em português fica tudo
igual, byte a byte.

**Architecture:**
- **A língua de cada pessoa guarda-se onde ela dá o email:**
  - o checkout já a guarda;
  - passam a guardá-la a conta, a inscrição na newsletter, o "avisa-me", a lista de espera e a encomenda da montra.

  É sempre a língua do site naquele momento (`app()->getLocale()`, que vem
  do prefixo do URL). Nada é preenchido para trás: quem não tem língua
  recebe em português.
- **Um só ponto decide a língua de um email,** `MailLocale`:
  - escolhe o primeiro candidato que a loja tem ligado (`StoreSettings::hasLocale`), ou o português;
  - com o interruptor desligado, devolve sempre o português.
- **Os emails diretos** (confirmação da encomenda, envio, login, newsletter)
  levam `->locale($x)` ao serem postos na fila, como já fazem as conversas.
  **Os da caixa de saída** (automações e campanhas) guardam a língua em
  `outbound_emails.locale` quando a linha nasce. O `OutboxDelivery` aplica-a
  ao mandar, através do `MailLocale`, por isso ligar ou desligar o
  interruptor vale também para o que já está na fila.
- **Templates por língua:**
  - `email_templates` ganha `locale` (o que já existe fica `pt`), e a chave única passa a ser `(key, locale)`;
  - o português continua a vir do `TemplateCatalog`;
  - es/en/fr vêm de `lang/{es,en,fr}/emails.php` (`templates.<key>.<campo>`);
  - um texto gravado no backoffice vale só para a sua língua.
- **A moldura** (títulos, tabelas, botões, rodapés de saída) passa para
  `__('emails.…')`. `lang/pt/emails.php` tem exatamente o texto de hoje.
  Os preços e as datas passam por `MailFormat`. Os nomes dos produtos usam a
  tradução quando existe. Os links levam o prefixo da língua (`/en/…`),
  incluindo os assinados de saída e de preferências.
- **Campanhas:** cada campanha tem uma língua (`newsletters.locale`):
  - sem língua, é como hoje: todos, em português;
  - com língua, vai só a quem tem essa língua e sai toda nela.

  Para falar com todos em várias línguas, faz-se uma campanha por língua.
- **Nasce desligado.** O interruptor `emails.localized` fica em Marketing → Templates, só para o dono e com a password. O dono liga-o depois de rever as traduções.

**Tech Stack:** Laravel 13.34, Inertia 3 + React/TS, SQLite (WAL), PHPUnit 12,
Laravel MCP, Wayfinder.

**Spec:** `docs/superpowers/specs/2026-11-30-comunicacoes-email-crm-design.md`.
O spec deixava "emails noutras línguas" em "Para depois". O dono pediu-os
como Fase 6 a 2026-12-02, e este plano é o desenho dela; a tabela de fases
do spec ganha a linha. Parte das Fases 1–5, já no `main` (c88b27b).

**Decisões deste plano (vão no relatório ao dono):**
- **A língua é a do site onde a pessoa deu o email.** Não se pergunta, e não
  se adivinha pelo browser. A conta fica com a língua da última vez que a
  pessoa comprou, entrou ou se registou.
- **Quem já existe fica em português** até voltar a comprar, entrar ou se
  inscrever. Não há preenchimento para trás.
- **As traduções de es, en e fr são escritas por nós, a partir dos textos de
  hoje.** O dono revê-as antes de ligar o interruptor (fica nas notas de
  deploy).
- **Editar um texto no backoffice muda só essa língua.** Mudar o português
  não muda o inglês, e o editor mostra que línguas têm texto gravado.
- **Uma língua por campanha.** Não há uma campanha com quatro versões.
- **Os nomes das variantes** (tamanho, cor) ficam como no registo da encomenda, em português. Os nomes dos produtos são traduzidos quando há tradução; se não houver, ou se o produto já não existir, fica o do registo.
- **Os emails para a equipa ficam em português.**
- **Uma língua desligada na loja** faz o email sair em português, nunca com
  um link para uma página que dá 404.

## Global Constraints

- A BD de produção tem dados. As migrações são só aditivas:
  - colunas anuláveis em tabelas existentes, sem chave estrangeira;
  - `email_templates.locale` com o valor constante `'pt'`;
  - índices.

  A única exceção é a troca do índice único `email_templates_key_unique` por
  `(key, locale)`, com `DROP INDEX` e `CREATE UNIQUE INDEX`, sem reconstruir
  a tabela. Confirma-se com `php artisan migrate --pretend`, cuja saída vai
  para o relatório. Nada é preenchido para trás.
- **Português byte a byte:** os 18 ficheiros de `tests/Fixtures/mail/*`
  continuam a passar sem serem regravados, com o interruptor ligado e com
  ele desligado.
- Nada de pessoal em logs, Discord, URLs ou erros reportados: só ids e a
  classe da exceção.
- Textos do backoffice em português. Os textos dos emails ficam num grupo
  novo, `lang/{pt,es,en,fr}/emails.php`, e não no `store.php`, que vai
  inteiro para o browser. Há um teste de paridade das quatro línguas, como o
  `StoreTranslationsTest`. Sem cores fixas do Tailwind: usar os tokens do
  tema.
- Valores fixos:

  | Valor | |
  |---|---|
  | chave da definição | `emails.localized` (bool, por omissão `false`) |
  | línguas | as de `config/locales.php` (`pt`, `es`, `en`, `fr`); por omissão `config('locales.default')` = `pt` |
  | coluna | `locale` string(5) |
  | dinheiro | `pt`/`es`/`fr`: `number_format($c/100, 2, ',', ' ').' €'` (o de hoje); `en`: `'€'.number_format($c/100, 2, '.', ',')` |
  | data curta | `d/m/Y` em todas |
- MCP: as ferramentas dos templates e das campanhas ganham `locale`
  (opcional, por omissão `pt`). Não há ferramenta para o interruptor: fica
  só no backoffice, só para o dono.
- Os testes atuais dos emails de compra, do checkout, das automações e das
  campanhas continuam verdes sem alterações, exceto os que testam o que
  esta fase muda de propósito (dizer quais no relatório).

## Review Focus

1. **O interruptor desligado deixa tudo como hoje.** Mesmo com a língua
   guardada (`en`), sai o português de hoje, com os links sem prefixo. Teste
   na Tarefa 4.
2. **Língua desligada na loja.** Uma pessoa com `fr`, numa loja sem `fr`,
   recebe em português e com links sem `/fr`. Teste na Tarefa 1 e na
   Tarefa 4.
3. **Links assinados com prefixo.** `/en/newsletter/sair/…` e
   `/en/email/preferencias/…` validam e funcionam. A Fase 5 nunca os
   reescreve (`TrackedLinks::KEPT_PATHS` já aceita o prefixo). Testes na
   Tarefa 3.
4. **Tradução em falta não dá assunto vazio.** Um campo sem tradução cai no
   português. A paridade das línguas é verificada por um teste. Testes na
   Tarefa 2.
5. **A confirmação do `template_save` está presa à língua.** Uma
   confirmação pedida para `en` não grava em `pt`. Teste na Tarefa 6.

---

### Task 1: A língua de cada pessoa

**Files:**
- Create: migração `database/migrations/2026_12_06_000010_add_locale_columns_for_emails.php`
- Create: `app/Email/Locale/MailLocale.php`, `app/Email/Locale/LocalizedEmails.php` (o interruptor)
- Modify: os pontos onde a pessoa dá o email:
  - `Store\Auth\…` (registo, login por link, login Google);
  - `app/Shop/CheckoutService.php` (conta da pessoa);
  - `app/Newsletter/Subscriptions.php`;
  - `StockAlertController`;
  - `NotifyController`;
  - a criação da encomenda da montra (`OrderService::createFromStore` ou o sítio onde a encomenda nasce do checkout);
  - os modelos (`fillable`/`@property`).
- Test: `tests/Feature/Email/MailLocaleTest.php`, `tests/Feature/Email/LocaleCaptureTest.php`

**Interfaces:**
- Produces:
  - **Colunas** `locale` string(5), anuláveis, em:
    - `users`, `orders`, `newsletter_subscriptions`, `stock_alerts`, `notify_subscriptions`, `outbound_emails`, `newsletters`.

    Mais:
    - `email_templates.locale` string(5), `default('pt')`, não anulável;
    - trocar `unique(key)` por `unique(['key', 'locale'])`.
  - **`LocalizedEmails`:** `KEY = 'emails.localized'`; `enabled(): bool`, `enable(): void` e `disable(): void`, sobre o `SettingService`, como o `ClickTracking`.
  - **`MailLocale`:** classe `final` com métodos estáticos.
    - `pick(?string ...$candidates): string`: a língua guardada a usar, ignorando o interruptor. É o primeiro candidato não nulo que existe em `config('locales.available')` e que a loja tem ligado; senão, `config('locales.default')`.
    - `effective(?string $stored): string`: com `LocalizedEmails` desligado devolve o default; senão, `pick($stored)`.
    - `forOrder(Order $o): ?string`: `orders.locale`, depois o `checkouts.locale` do checkout com `order_id`, depois a `users.locale` do mesmo email normalizado; `null` se nada.
    - `forCheckout(Checkout $c): ?string`.
    - `forUser(User $u): ?string`.
    - `forSubscription(NewsletterSubscription $s): ?string`: a da inscrição, depois a do utilizador.
    - `forEmail(string $email): ?string`: utilizador pelo email normalizado (`Purchases::emailExpression()`), depois a inscrição.
    - `isDefault(string $locale): bool`.

    Os `for…` devolvem a língua guardada (pode ser nula ou de uma língua desligada). Quem manda passa-a por `effective()`.
- **Captura** (sempre a língua do pedido, `app()->getLocale()`, e só em pedidos da montra):
  - a conta: no registo, no login por link, no login Google (usa a língua que a sessão guarda para a volta do OAuth) e ao iniciar o pagamento com sessão iniciada;
  - a inscrição: ao inscrever, e ao reinscrever pelo rodapé ou pela confirmação;
  - o "avisa-me" e a lista de espera: ao criar;
  - a encomenda da montra: copia `checkouts.locale`.

  Uma pessoa que já tem língua e volta noutra fica com a nova.

- [ ] **Step 1: Testes que falham:**
  - `test_pick_returns_the_first_enabled_known_locale_or_the_default`: `pick(null, 'xx', 'fr')` dá `fr` com `fr` ligado, e `pt` com `fr` desligado na loja.
  - `test_effective_is_always_the_default_while_the_switch_is_off`
  - `test_for_order_falls_back_from_order_to_checkout_to_user`
  - `test_for_email_matches_a_non_normalised_stored_email`
  - `test_checkout_in_english_stores_en_on_the_order_and_the_user`: passa pelo `/en/finalizar` e pelo webhook reais, como o `AttributionTest`.
  - `test_newsletter_signup_in_spanish_stores_es`: `/es/…`.
  - `test_stock_alert_and_waitlist_store_the_request_locale`
  - `test_login_by_link_in_french_updates_the_user_locale`
  - `test_a_cli_invite_stores_no_locale`: o `InviteWaitlistCommand` não tem pedido.
- [ ] **Step 2: Migração.** Correr `php artisan migrate --pretend` e confirmar que não aparece `create table "__temp__…"` nem `insert into "__temp__…"`, ou seja, que nenhuma tabela é reconstruída. A saída vai para o relatório.
- [ ] **Step 3: `LocalizedEmails`, `MailLocale` e a captura.**
- [ ] **Step 4: Correr** os testes novos, `tests/Feature/Shop`, `tests/Feature/Newsletter`, `tests/Feature/Automations/BackInStockTest.php` (ou o teste do avisa-me que existir), os testes de login de cliente e a suite Unit.
- [ ] **Step 5: Commit:** "Línguas: a língua de cada pessoa".

### Task 2: Templates por língua

**Files:**
- Create: `lang/pt/emails.php` (só com `[]` de `templates`; a moldura vem na Tarefa 3), `lang/es/emails.php`, `lang/en/emails.php`, `lang/fr/emails.php`
- Modify:
  - `app/Email/Templates/EmailTemplates.php`;
  - `app/Email/Templates/TemplateCatalog.php` (só se precisar de um acesso aos defaults por língua);
  - `app/Mail/Concerns/UsesEmailTemplate.php`;
  - `app/Email/OutboxDelivery.php` (`template_version` por língua);
  - `app/Models/EmailTemplate.php`.
- Test: `tests/Feature/Email/Templates/LocalizedTemplatesTest.php`, `tests/Unit/EmailTranslationsTest.php`

**Interfaces:**
- Consumes: `email_templates.locale` (Tarefa 1).
- Produces:
  - **`EmailTemplates`:** `value`, `state`, `find`, `saveLayered`, `restore` e `reset` ganham um último argumento `string $locale = 'pt'`.
    - A leitura junta o gravado de `(key, locale)` com os defaults dessa língua. Para `pt` são os do `TemplateCatalog`; para as outras, `__("emails.templates.{key}.{field}", [], $locale)`.
    - Uma chave sem tradução cai no default português, nunca numa string vazia nem na própria chave.
    - A concorrência otimista e as revisões continuam iguais, agora por linha `(key, locale)`.
    - Os modelos de newsletter (`type = blocks`, `key` nulo) ficam em `pt`.
  - **`UsesEmailTemplate`:** usa `$this->locale ?? config('locales.default')` em todas as leituras.
  - **`lang/{es,en,fr}/emails.php`:** `templates.<key>.<campo>` para todas as chaves e todos os campos com default no `TemplateCatalog`.
    - É a tradução do texto de hoje.
    - Mantém as variáveis `{{…}}` com os mesmos nomes, e o `**negrito**`.
    - Não traduz a marca nem os nomes das variáveis.
  - **`EmailTranslationsTest`:**
    - as quatro línguas têm as mesmas chaves fora de `templates`;
    - es, en e fr têm `templates.<key>.<campo>` para cada default do catálogo;
    - cada tradução usa só as variáveis que o template declara (valida com o `TemplateText` que já existe).

- [ ] **Step 1: Testes que falham:**
  - `test_english_defaults_come_from_the_lang_file`
  - `test_a_saved_portuguese_text_does_not_change_english`
  - `test_a_saved_english_text_is_used_only_for_english`
  - `test_a_missing_translation_falls_back_to_portuguese_not_to_the_key`: um campo tirado do `lang` em runtime.
  - `test_two_tabs_saving_english_at_once_still_conflict`: o `StaleTemplateException` com `(key, 'en')`.
  - `test_revisions_and_restore_are_per_language`
  - `test_the_mail_renders_the_template_in_its_locale`: `OrderConfirmationMail` com `->locale('en')` tem o assunto em inglês.
  - `test_outbox_records_the_template_version_of_the_language_sent`
- [ ] **Step 2: Implementar.**
- [ ] **Step 3: Correr** `tests/Feature/Email`, `tests/Feature/Admin/TemplateAdminTest.php` (ou o nome que tiver), os testes MCP dos templates e a suite Unit.

  Os fixtures portugueses **não podem ser regravados**.
- [ ] **Step 4: Commit:** "Línguas: templates por língua".

### Task 3: Moldura, formatos, nomes e links

**Files:**
- Create: `app/Email/Locale/MailFormat.php`
- Modify:
  - todas as views em `resources/views/mail/**` com texto fixo, e os parciais de saída;
  - as classes Mail com assunto ou texto fixo (por exemplo `CustomerLoginLinkMail`) e com dinheiro ou datas em `templateValues`;
  - `app/Stripe/MultibancoReference.php` (o prazo);
  - as automações e o `NewsletterRenderer` (nomes dos produtos e links);
  - `Subscriptions::unsubscribeUrl/preferencesUrl` e `RepeatOffers::unsubscribeUrl` (versão com língua);
  - `lang/{pt,es,en,fr}/emails.php`.
- Test: `tests/Feature/Email/LocalizedMailChromeTest.php`, novos fixtures em `tests/Fixtures/mail/en/` para `orders/confirmation` e `other/newsletter-confirmation`.

**Interfaces:**
- Consumes: `MailLocale` (Tarefa 1); templates por língua (Tarefa 2).
- Produces:
  - **`MailFormat`:**
    - `money(int $cents, string $locale): string`, com os formatos da tabela;
    - `date(CarbonInterface $d, string $locale): string`, que é `d/m/Y`;
    - `deadline(CarbonInterface $d, string $locale): string`, com o formato longo do prazo Multibanco: em `pt`, exatamente o de hoje; em `es`, `j \d\e F \d\e Y, H:i`; em `en` e `fr`, `j F Y, H:i`; sempre `translatedFormat` com o Carbon na língua.
  - **`lang/pt/emails.php`:** o texto fixo das views, **exatamente** como está hoje. Todas as views passam a usar `__('emails.…')`; es, en e fr levam a tradução.
  - **Nomes dos produtos:**
    - nas automações e nas campanhas, `translated('name', $locale)`;
    - nas encomendas, o nome traduzido do produto quando o produto ainda existe e a língua não é `pt`; senão, o `product_name` do registo.
  - **Links na língua do email:**
    - `LocalizedUrl::path($path, $locale)` para a loja e os produtos;
    - os assinados de saída e de preferências pela rota `i18n.*` quando a língua não é a de omissão (`unsubscribeUrl(…, ?string $locale = null)`);
    - os links de recuperação e o `/e/` ficam sem prefixo, porque já redirecionam para a língua certa.
  - A língua usada é sempre `$this->locale ?? default` da Mailable, ou o argumento `locale` de quem monta o link. **Nunca** `app()->getLocale()` dentro de um link, para não herdar a língua do pedido que pôs o email na fila.

- [ ] **Step 1: Testes que falham:**
  - `test_portuguese_fixtures_are_unchanged`: correr os testes de fixtures existentes, que não podem ser regravados.
  - `test_english_order_confirmation_matches_its_fixture`
  - `test_english_newsletter_confirmation_matches_its_fixture`
  - `test_money_and_dates_follow_the_locale`
  - `test_product_names_are_translated_when_there_is_a_translation`
  - `test_signed_unsubscribe_and_preferences_links_with_en_prefix_validate`: segue o link, o pedido dá 200 e a saída fica feita.
  - `test_links_in_an_english_email_point_to_en_pages`
  - `test_a_queued_mail_does_not_take_the_language_of_the_request_that_queued_it`: o pedido em `/en/` e a mail com `->locale('pt')` dão links sem prefixo.
  - `test_tracked_links_keep_the_prefixed_opt_out_links_untouched`: com a medição da Fase 5 ligada.
- [ ] **Step 2: Implementar.** Os fixtures `en` gravam-se com `RECORD_MAIL_FIXTURES=1` só para os ficheiros novos, e revêem-se à mão antes do commit.
- [ ] **Step 3: Correr** `tests/Feature/Email`, `tests/Feature/Automations`, `tests/Feature/Newsletter`, `tests/Feature/Campaigns`, `tests/Feature/Conversations` e a suite Unit.
- [ ] **Step 4: Commit:** "Línguas: moldura, formatos, nomes e links".

### Task 4: Mandar na língua certa

**Files:**
- Modify:
  - os sítios que põem os emails diretos na fila: `CheckoutCompletion`, `StripeEvents` (pagamento recebido), `SendOrderShippedMail`, `CustomerLoginLinks`, `Subscriptions` (confirmação e convite), `IssueWelcomePromoCode`;
  - `app/Automations/Automations.php`, onde nasce a linha da caixa de saída;
  - `app/Email/OutboxDelivery.php`.
- Test: `tests/Feature/Email/SendsInTheRightLanguageTest.php`

**Interfaces:**
- Consumes: `MailLocale`, `LocalizedEmails` (Tarefa 1).
- Produces:
  - **Emails diretos:** `Mail::to(...)->locale(MailLocale::effective(<o for… certo>))->queue(...)`.
    - O login, a confirmação e o convite da newsletter usam a língua do pedido, quando há pedido da montra. Sem pedido, usam a guardada.
    - As encomendas usam `forOrder`.
    - As encomendas manuais e da Etsy não têm língua e saem em português.
  - **Caixa de saída:**
    - as linhas de automação gravam `outbound_emails.locale` ao nascer, com o `for…` do sujeito da corrida (checkout, carrinho → utilizador, encomenda, aviso de stock, utilizador, inscrição);
    - o `OutboxDelivery::attempt()` faz `$mail->locale(MailLocale::effective($row->locale))` antes do `sendNow`;
    - uma linha antiga (`locale` nulo) sai em português.
  - Os emails para a equipa não mudam.

- [ ] **Step 1: Testes que falham:**
  - `test_an_english_buyer_gets_the_confirmation_payment_and_shipping_mails_in_english`
  - `test_switch_off_sends_portuguese_even_with_a_stored_locale`: compara com o fixture português.
  - `test_a_locale_the_shop_turned_off_sends_portuguese_with_unprefixed_links`
  - `test_the_abandoned_cart_mail_goes_in_the_users_language`
  - `test_an_outbox_row_queued_before_the_switch_goes_out_in_the_language_once_it_is_on`
  - `test_a_manual_order_confirmation_is_portuguese`
  - `test_internal_mails_stay_portuguese`
- [ ] **Step 2: Implementar.**
- [ ] **Step 3: Correr** `tests/Feature/Email`, `tests/Feature/Automations`, `tests/Feature/Shop`, `tests/Feature/Stripe`, `tests/Feature/Newsletter` e a suite Unit.
- [ ] **Step 4: Commit:** "Línguas: cada email sai na língua da pessoa".

### Task 5: Campanhas por língua

**Files:**
- Modify:
  - `app/Campaigns/CampaignAudience.php`;
  - `app/Newsletter/NewsletterSender.php`;
  - `app/Newsletter/NewsletterRenderer.php` (o rodapé, o cupão, o "desde" e os produtos na língua da campanha);
  - `resources/views/mail/newsletter/issue.blade.php`;
  - o controlador e a página de edição das campanhas;
  - `app/Mcp/Tools/…/CampaignSaveDraftTool.php`, `CampaignGetTool.php` e `CampaignsListTool.php`.
- Test: `tests/Feature/Campaigns/CampaignLanguageTest.php`, mais os testes MCP das campanhas.

**Interfaces:**
- Consumes: `newsletters.locale`, `outbound_emails.locale`, `MailLocale::pick` / `forSubscription` / `forEmail` (Tarefa 1); `lang/*/emails.php` (Tarefa 3).
- Produces:
  - **`newsletters.locale`:**
    - nulo quer dizer "todos, em português", que é o de hoje;
    - preenchido quer dizer só os destinatários cuja língua (`MailLocale::pick` da língua guardada, ignorando o interruptor) é essa;
    - `pt` apanha também quem não tem língua.
  - **`CampaignAudience::recipients()` e a frase dos destinatários** respeitam a língua. A frase diz, por exemplo, "em inglês".
  - **`NewsletterSender::begin`:**
    - monta e congela o HTML na língua da campanha (`default` se for nula);
    - grava `outbound_emails.locale` = a língua da campanha.
  - **Backoffice:**
    - um campo "Língua" ("Todas, em português", mais uma opção por cada língua ligada na loja);
    - pode mudar-se até a campanha começar a sair, como o resto.
  - **MCP:** `campaign_save_draft` aceita `locale` (`null` ou uma língua ligada), e o `get`/`list` mostra-a. O passo 1 do `campaign_schedule` mostra a língua, e a impressão da confirmação inclui-a.
  - As campanhas não dependem do interruptor: a língua é escolha explícita do dono.

- [ ] **Step 1: Testes que falham:**
  - `test_a_campaign_without_language_goes_to_everyone_in_portuguese_as_before`
  - `test_an_english_campaign_goes_only_to_english_recipients_and_renders_in_english`: o rodapé, o "desde", os nomes dos produtos e os links `/en/`.
  - `test_a_portuguese_campaign_includes_people_without_a_language`
  - `test_the_recipients_sentence_mentions_the_language`
  - `test_scheduling_confirmation_breaks_when_the_language_changes`
  - `test_mcp_campaign_save_draft_rejects_a_language_the_shop_does_not_have`
- [ ] **Step 2: Implementar.**
- [ ] **Step 3: Correr** `tests/Feature/Campaigns`, `tests/Feature/Newsletter`, `tests/Feature/Mcp/CampaignToolsTest.php`, `npm run types:check`, `npm run lint` e a suite Unit.
- [ ] **Step 4: Commit:** "Línguas: campanhas por língua".

### Task 6: Backoffice e MCP dos templates

**Files:**
- Modify:
  - `app/Http/Controllers/Admin/Marketing/EmailTemplateController.php`;
  - `routes/web.php`: `POST admin/marketing/templates/linguas`, com o nome `admin.marketing.templates.languages`, só para o dono, com `['owner','password.confirm','throttle:10,1']`, como o interruptor da medição;
  - `resources/js/pages/admin/templates/index.tsx` e `edit.tsx`;
  - `app/Mcp/Tools/Read/TemplatesListTool.php`, `TemplateGetTool.php`, `TemplatePreviewTool.php` e `app/Mcp/Tools/Write/TemplateSaveTool.php`;
  - a ficha de contacto (`ContactController`, `show.tsx`, `ContactPresenter`), que passa a mostrar a língua.
- Test: os testes de admin e de MCP dos templates, `tests/Feature/Marketing/ContactAdminTest.php`

**Interfaces:**
- Consumes: tudo o que vem antes.
- Produces:
  - **Editor:** um seletor de língua com o português e as línguas ligadas na loja, por `?locale=en`.
    - Editar, pré-visualizar, mandar teste, repor e as revisões são todos dessa língua.
    - A lista mostra em cada template que línguas têm texto gravado.
  - **Interruptor** "Emails na língua do cliente":
    - fica no topo da lista de templates;
    - o texto ao lado diz "Liga depois de rever os textos em espanhol, inglês e francês.";
    - quando está desligado, diz que tudo sai em português;
    - `canToggle` só para o dono.
  - **MCP:**
    - `templates_list` mostra as línguas gravadas;
    - `template_get` e `template_preview` aceitam `locale`;
    - `template_save` aceita `locale`, e a impressão da confirmação passa a incluir a língua;
    - uma língua que a loja não tem é recusada.
  - **Ficha de contacto:** a língua guardada, ou "—", e o MCP `contact_get` também a mostra.

- [ ] **Step 1: Testes que falham:**
  - `test_the_editor_saves_and_previews_english_separately`
  - `test_the_test_mail_goes_in_the_selected_language`
  - `test_only_the_owner_can_switch_localized_emails_and_it_asks_for_the_password`
  - `test_template_save_confirmation_for_en_cannot_save_pt`
  - `test_template_tools_reject_a_language_the_shop_does_not_have`
  - `test_the_contact_page_shows_the_language`
- [ ] **Step 2: Implementar.**
- [ ] **Step 3: Correr** os testes de admin e de MCP dos templates, `tests/Feature/Marketing`, `tests/Feature/Mcp/McpSecurityTest.php`, `npm run types:check`, `npm run lint` e a suite Unit.

  Antes do `lint`, correr `php artisan wayfinder:generate --with-form`.
- [ ] **Step 4: Commit:** "Línguas: backoffice e MCP dos templates".
