# Entrar com o Google e newsletter mensal — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Os clientes entram na montra também com o Google. Quem aceita recebe
uma newsletter mensal, escrita e enviada pelo dono no backoffice.

**Architecture:**
- **Inscrições:** uma tabela própria, `newsletter_subscriptions`, separada das
  ofertas automáticas. Há confirmação dupla quando o email não está provado e
  saída por link assinado.
- **Google:** o Socialite, por cima das contas de cliente que já existem
  (guarda `customer`). A "primeira prova do email" passa a viver num sítio só,
  partilhado com o link por email.
- **Envio:** um comando agendado a cada minuto manda até `per_minute` emails de
  uma newsletter congelada. Cada email passa por estados atómicos e prefere-se
  perder um a repeti-lo.

**Tech Stack:** Laravel 13.34, Inertia 3 + React/TS, SQLite (WAL), PHPUnit 12,
`laravel/socialite`, `mews/purifier`, o agendador (`routes/console.php`,
`schedule:work`).

**Spec:** `docs/superpowers/specs/2026-11-19-google-e-newsletter-design.md`

## Global Constraints

- **Migrações só aditivas.** A BD de produção tem dados: nada de `change()`,
  `dropColumn` nem `migrate:fresh`.
- **Sem `composer update`.** O Socialite instala-se com
  `composer require laravel/socialite`, sem `-W`. No fim, `composer.lock` tem
  de manter o `laravel/framework` na mesma versão 13.34.x. Se não der, para e
  reporta BLOCKED.
- **PHP, artisan, pint e phpstan só no PowerShell.** Um processo pesado de cada
  vez. O `composer test` estoura o próprio timeout: corre as peças à mão.
- **Commits:** a mensagem vai num ficheiro do scratchpad e entra com
  `git commit -F`, em português. Nunca `git add -A`, nunca `.omc/`.
  Termina com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **Sem cores fixas do Tailwind**, só os tokens do tema. Quando o contraste
  WCAG e a cor da marca chocam, ganha o contraste.
- **Textos da montra** em `lang/{pt,en,es,fr}/store.php`, num grupo novo
  `newsletter`. O `StoreTranslationsTest` e o `StoreTranslationKeysTest` têm de
  passar.
- **Emails só em português**, em markdown, com `<x-mail::message>`.
- **Nada de dados de clientes no Discord nem no log:** nem emails, nem
  mensagens de servidores SMTP (regra de `fa15b66`).
- **O texto da caixa** é exatamente "Quero receber novidades e promoções da
  12studio por email (1 por mês)". Nunca vem marcada.
  `NewsletterSubscription::CONSENT_VERSION = 1`.
- **Emails comparam-se em minúsculas**, com `PromoCode::normalizeEmail()`.
- **Valores fixos:**
  - a confirmação vale 7 dias;
  - as inscrições `pending` apagam-se aos 30 dias;
  - uma linha em `sending` há mais de 15 minutos passa a `unknown`;
  - há até 5 tentativas por email;
  - um envio com menos de 25 dias desde o anterior dá aviso.
- **Contas da equipa** (`User::isStaff()`), contas desativadas e emails
  ambíguos nunca entram pelo Google.
- **Segredos nos endereços** (`/entrar/…`, `/newsletter/confirmar/…`,
  `/newsletter/sair/…`) ficam fora do access log do nginx. Respondem com
  `X-Robots-Tag: noindex, nofollow` e `Referrer-Policy: no-referrer`, como o
  `CustomerLoginController::private()`.
- **Não tocar** no login da equipa (`/login`) nem nas ofertas automáticas.

## Review Focus

1. **Endereço de volta forjado.** Um `voltar=//evil.com`, `voltar=/\evil.com`,
   `voltar=https://evil.com` ou `voltar=/admin` é ignorado, e a pessoa vai
   para `/conta`. (Tarefa 2)
2. **Uma confirmação antiga depois de sair.** Quem confirmou, saiu e depois
   clica num link de confirmação antigo continua fora. Sair apaga o
   `confirmation_token_hash`. (Tarefa 1)
3. **Um Google que não é o mesmo.** Se a conta encontrada pelo email já tem
   outro `google_id`, não se entra: mensagem genérica e nada muda na conta.
   (Tarefa 3)
4. **Sair a meio de um envio.** A inscrição que passa a `unsubscribed` depois
   de a lista congelar é saltada: a linha fica `skipped` e não sai email.
   (Tarefa 5)
5. **Duas corridas ao mesmo tempo, ou um crash a meio.** O mesmo email nunca
   sai duas vezes. Uma linha em `sending` antiga passa a `unknown` e nem o
   "tentar outra vez os falhados" a reenvia. (Tarefa 5)

---

### Task 1: Inscrições — a tabela, confirmar e sair

**Files:**
- Create:
  - `database/migrations/2026_11_20_000010_create_newsletter_subscriptions_table.php`
  - `app/Models/NewsletterSubscription.php`
  - `database/factories/NewsletterSubscriptionFactory.php`
  - `app/Newsletter/Subscriptions.php`
  - `app/Mail/NewsletterConfirmationMail.php`
  - `resources/views/mail/newsletter/confirm.blade.php`
  - `app/Http/Controllers/Store/NewsletterSubscriptionController.php`
  - `resources/js/pages/store/newsletter/confirm.tsx`
  - `resources/js/pages/store/newsletter/unsubscribe.tsx`
- Modify:
  - `routes/store.php`, fora do `shop.open`, ao lado de `ofertas/sair`
  - `bootstrap/app.php`: a lista de exceções do CSRF
  - `docker/nginx-performance.conf` e `tests/Unit/NginxVhostConfigTest.php`
  - `routes/console.php`: o `model:prune` ganha `NewsletterSubscription`
  - `lang/{pt,en,es,fr}/store.php`
- Test:
  - `tests/Feature/Newsletter/SubscriptionsTest.php`
  - `tests/Feature/Newsletter/ConfirmAndUnsubscribeTest.php`

**Interfaces:**
- Produces:
  - `NewsletterSubscription`:
    - constantes `STATUS_PENDING='pending'`, `STATUS_CONFIRMED='confirmed'`,
      `STATUS_UNSUBSCRIBED='unsubscribed'`;
    - constantes `SOURCE_LOGIN_LINK='login_link'`, `SOURCE_GOOGLE='google'`,
      `SOURCE_PURCHASE='purchase'`, `SOURCE_ACCOUNT='account'`,
      `SOURCE_WAITLIST='waitlist'`;
    - `CONSENT_VERSION = 1`;
    - colunas: `email` (único), `user_id` (`nullOnDelete`), `status`,
      `source`, `consent_version`, `confirmation_token_hash`,
      `confirmation_sent_at`, `confirmed_at`, `unsubscribed_at` e os
      timestamps;
    - `Prunable`: `pending` com `created_at` há mais de 30 dias.
  - `App\Newsletter\Subscriptions`:
    - `subscribeVerified(string $email, string $source, ?User $user = null): NewsletterSubscription`
      — o email já está provado: fica `confirmed`, mesmo que estivesse
      `unsubscribed`, porque é uma ação explícita.
    - `request(string $email, string $source, ?User $user = null): void`
      — o email não está provado: fica `pending`, recebe um token novo e sai
      um email de confirmação. Já `confirmed` não faz nada. A fonte
      `waitlist` manda `NewsletterInviteMail`, que vem na Tarefa 6; até lá,
      `NewsletterConfirmationMail`.
    - `pendingFor(string $token): ?NewsletterSubscription` — o token é válido,
      tem menos de 7 dias e a inscrição está `pending`.
    - `confirm(string $token): ?NewsletterSubscription` — atómico
      (`update … where confirmation_token_hash = ? and status = pending`);
      apaga o hash.
    - `unsubscribe(NewsletterSubscription $subscription): void` — põe
      `unsubscribed_at` e apaga o hash.
    - `isSubscribed(string $email): bool`.
    - `unsubscribeUrl(NewsletterSubscription $subscription): string` — o
      `APP_URL` mais `URL::signedRoute('store.newsletter.unsubscribe', …, absolute: false)`.
  - Rotas:
    - `store.newsletter.confirm`: GET `newsletter/confirmar/{token}`;
    - `store.newsletter.confirm.store`: POST, no mesmo endereço;
    - `store.newsletter.unsubscribe`: GET `newsletter/sair/{subscription}`,
      com `signed:relative`;
    - `store.newsletter.unsubscribe.store`: POST, no mesmo endereço.

- [ ] **Step 1: Write the failing tests.**
  - `SubscriptionsTest`:
    - `test_a_verified_email_is_confirmed_at_once`: status, `confirmed_at`,
      `consent_version` = 1, `source`.
    - `test_a_request_is_pending_and_mails_a_confirmation`:
      `Mail::assertQueued(NewsletterConfirmationMail::class)`; só o sha256 do
      token na BD.
    - `test_a_request_for_a_confirmed_email_does_nothing`: nenhum mail, e o
      status mantém-se.
    - `test_emails_are_stored_in_lowercase`: `Ana@X.pt ` passa a `ana@x.pt`,
      com uma só linha.
    - `test_pending_subscriptions_are_pruned_after_30_days`, e as confirmadas
      não.
  - `ConfirmAndUnsubscribeTest`:
    - `test_opening_the_confirmation_link_changes_nothing`: o GET dá 200 e
      fica `pending`.
    - `test_the_button_confirms`: o POST passa a `confirmed`; um segundo POST
      mostra o link como inválido.
    - `test_a_link_older_than_7_days_is_invalid`.
    - `test_an_old_confirmation_after_unsubscribing_does_not_resubscribe`
      (Review Focus 2).
    - `test_unsubscribe_needs_the_signature`: sem assinatura dá 403.
    - `test_opening_the_unsubscribe_link_changes_nothing` e
      `test_one_click_post_unsubscribes_without_csrf`: um POST sem token dá 200
      e passa a `unsubscribed`.
    - `test_these_pages_work_with_the_shop_off` e
      `test_they_are_not_indexed`: os cabeçalhos.
  - Em `NginxVhostConfigTest`: a location sem log apanha
    `/newsletter/confirmar/x` e `/en/newsletter/sair/1`.
- [ ] **Step 2: Run the tests.**
  `php artisan test --filter='SubscriptionsTest|ConfirmAndUnsubscribeTest|NginxVhostConfigTest'`.
  Esperado: FAIL.
- [ ] **Step 3: Implement.**
  - Segue o padrão de `UnsubscribeController` e `CustomerLoginController`:
    - o GET mostra o botão;
    - o POST faz a ação;
    - a página responde ao POST.
  - O nginx passa a ter
    `location ~ ^/([a-z][a-z]/)?(entrar|ofertas/sair|newsletter/confirmar|newsletter/sair)/`,
    sem chavetas no regex.
  - O CSRF ganha `newsletter/sair/*` (e `*/newsletter/sair/*` se `ofertas/sair`
    precisar da variante com idioma; segue o que lá estiver).
  - Os textos em `store.newsletter.*`.
- [ ] **Step 4: Run the tests.** Esperado: PASS. Depois, o `nginx -t` do Herd
  sobre o ficheiro, como em `e90a0c7`: "syntax is ok".
- [ ] **Step 5: Commit.** "Newsletter: inscricoes com confirmacao e saida de um
  clique".

### Task 2: Aceitar no link de entrada, na conta e na página da compra; voltar de onde se veio

**Files:**
- Create:
  - `database/migrations/2026_11_20_000020_add_return_to_to_customer_login_tokens_table.php`
    (`return_to`, string anulável);
  - `app/Support/SafeReturnPath.php`.
- Modify:
  - `app/Customers/CustomerLoginLinks.php`:
    `send(string $email, ?string $returnTo = null)` e
    `pendingReturnPath(string $token): ?string`;
  - `app/Http/Controllers/Store/CustomerLoginController.php`:
    - `show` lê `?voltar=` e passa-o à página;
    - `send` guarda-o;
    - `enter` lê `newsletter` (boolean) e vai para o caminho de volta;
  - `resources/js/pages/store/account/login.tsx`: o campo escondido `voltar`;
  - `resources/js/pages/store/account/confirm.tsx`: a caixa por marcar antes
    de "Entrar";
  - `app/Http/Controllers/Store/CustomerAccountController.php`:
    `updateNewsletter`, e o prop `account.newsletter`;
  - `resources/js/pages/store/account/index.tsx`: o segundo interruptor;
  - `app/Http/Controllers/Store/PurchaseController.php`: o prop
    `canJoinNewsletter` e `joinNewsletter`;
  - `resources/js/pages/store/purchase.tsx`: o bloco;
  - `resources/js/pages/store/checkout.tsx`: "Já tens conta? Entrar" com
    `voltar`, só sem sessão;
  - `routes/store.php`, `lang/*/store.php`.
- Test:
  - `tests/Unit/SafeReturnPathTest.php`
  - `tests/Feature/Newsletter/JoinNewsletterTest.php`
  - mais testes em `tests/Feature/Customers/CustomerLoginTest.php`

**Interfaces:**
- Consumes: `Subscriptions::subscribeVerified`, `request` e `isSubscribed`
  (Tarefa 1).
- Produces:
  - `SafeReturnPath::from(?string $path): ?string`. Aceita só um caminho que:
    - começa por `/`;
    - não começa por `//` nem por `/\`;
    - não tem `\` nem `:`;
    - não começa por `/admin`, `/login`, `/entrar` nem `/conta/sair`
      (com ou sem prefixo de idioma);
    - tem até 255 caracteres.

    Para tudo o resto devolve `null`. A Tarefa 3 usa-o.
  - Rotas:
    - `store.account.newsletter`: PATCH `conta/newsletter`, dentro do grupo da
      conta;
    - `store.purchase.newsletter`: POST `compra/{token}/newsletter`, com
      `throttle:customer-login`.

- [ ] **Step 1: Write the failing tests.**
  - `SafeReturnPathTest`, com um data provider:
    - aceita `/checkout`, `/en/checkout` e `/produtos/x?cor=azul`;
    - recusa `//evil.com`, `/\evil.com`, `https://evil.com`, `/admin`,
      `/en/entrar`, `javascript:x` e `null` (Review Focus 1).
  - `CustomerLoginTest`:
    - `test_the_link_returns_where_the_person_came_from`: `send` com
      `/en/checkout`; o POST do link redireciona para `/en/checkout`.
    - `test_a_forged_return_path_goes_to_the_account`.
    - `test_entering_with_the_box_ticked_subscribes_confirmed`: fonte
      `login_link`, `user_id` preenchido.
    - `test_entering_without_the_box_subscribes_nothing`.
    - `test_the_box_typed_at_entrar_does_not_travel_with_the_link`: o POST de
      `entrar/enviar` com `newsletter=1` não cria inscrição nenhuma.
  - `JoinNewsletterTest`:
    - `test_the_account_switch_subscribes_and_unsubscribes`: entrar dá
      `confirmed`, fonte `account`; sair dá `unsubscribed`.
    - `test_the_offers_switch_does_not_touch_the_newsletter`, e o contrário.
    - `test_the_purchase_page_offers_the_newsletter_after_paying`: o prop é
      `true` com o estado `paid`; `false` se o email já está inscrito, se a
      compra está fechada ou se ainda está a confirmar.
    - `test_joining_from_the_purchase_page_mails_a_confirmation`:
      `pending`, fonte `purchase`, `NewsletterConfirmationMail`.
    - `test_joining_twice_answers_the_same`.
- [ ] **Step 2: Run the tests.** Esperado: FAIL.
- [ ] **Step 3: Implement.**
  - O `return_to` guarda-se já validado por `SafeReturnPath`.
  - O POST de entrar lê `pendingReturnPath` **antes** de `enter` (que gasta o
    token).
  - A caixa usa o componente `Checkbox`, como o das ofertas.
  - A newsletter na página da compra usa o email da encomenda.
- [ ] **Step 4: Run the tests.** Esperado: PASS. Depois corre também
  `tests/Feature/Customers` e `tests/Feature/Shop/PurchasePageTest.php`.
- [ ] **Step 5: Commit.** "Newsletter: aceitar na entrada, na conta e depois de
  comprar".

### Task 3: Entrar com o Google

**Files:**
- Create:
  - `database/migrations/2026_11_20_000030_add_google_id_to_users_table.php`
    (`google_id`, string anulável e única);
  - `app/Customers/GoogleSignIn.php`;
  - `app/Http/Controllers/Store/GoogleLoginController.php`.
- Modify:
  - `composer.json` e `composer.lock` (`laravel/socialite`);
  - `config/services.php`, com a chave `google`;
  - `.env.example`: `GOOGLE_CLIENT_ID=` e `GOOGLE_CLIENT_SECRET=`;
  - `app/Customers/CustomerDirectory.php`: recebe `loginOwner` e
    `proveEmail`;
  - `app/Customers/CustomerLoginLinks.php`: passa a usá-los;
  - `routes/store.php`;
  - `app/Providers/AppServiceProvider.php`: o rate limiter `google-login`;
  - `resources/js/pages/store/account/login.tsx`;
  - `lang/*/store.php`.
- Test:
  - `tests/Feature/Customers/GoogleLoginTest.php`
  - os testes de `CustomerLoginTest` continuam verdes

**Interfaces:**
- Consumes:
  - `SafeReturnPath::from` (Tarefa 2);
  - `Subscriptions::subscribeVerified` (Tarefa 1).
- Produces:
  - `CustomerDirectory::loginOwner(string $email): User|false|null` — é o
    `owner()` privado de `CustomerLoginLinks`, que se muda para aqui:
    - `false` = recusar (equipa, desativada, ambígua, ou existe com outra
      grafia);
    - `null` = não há conta.
  - `CustomerDirectory::proveEmail(User $user): bool` — dentro da transação de
    quem chama:
    - se `email_verified_at` está vazio, preenche-o e liga as encomendas sem
      cliente com o mesmo `lower(email)`, e devolve `true` (primeira prova);
    - senão devolve `false`.

    Quem chama dispara `Registered` depois do commit quando recebe `true`.
  - `GoogleSignIn::resolve(string $googleId, string $email, bool $emailVerified, ?string $name): ?User`
    — aplica as regras da spec, "Que conta é", e devolve `null` para recusar.
  - Rotas:
    - `store.login.google`: POST `entrar/google`, dentro de `shop.open`, com
      `throttle:google-login`;
    - `store.login.google.callback`: GET `entrar/google/retorno`, registada
      **uma só vez, sem prefixo de idioma**, também dentro de `shop.open`.
  - Na sessão: `google_login.newsletter` (bool), `google_login.locale` e
    `google_login.return_to`.
  - O prop da página de login: `googleEnabled: bool`, verdadeiro só com o
    `client_id` e o `client_secret` preenchidos.

- [ ] **Step 1: Write the failing tests** em `GoogleLoginTest`, com o
  `Socialite::fake('google', …)` do Socialite (confirma no `vendor/` que existe
  nesta versão; se não existir, faz mock do driver).
  - `test_the_button_is_hidden_without_keys`.
  - `test_the_button_posts_and_goes_to_google`: o POST redireciona para
    `accounts.google.com` e guarda as três chaves na sessão.
  - `test_a_new_email_creates_a_customer_and_signs_in`:
    - guarda `customer`;
    - `google_id` e `email_verified_at` preenchidos;
    - `Event::assertDispatched(Registered::class)`;
    - liga as encomendas antigas com o mesmo email.
  - `test_an_existing_customer_is_linked_by_email`: guarda o `google_id`; o
    email da conta não muda.
  - `test_the_google_id_wins_over_a_changed_email`.
  - `test_an_unverified_google_email_is_refused`: não há sessão nem conta.
  - `test_staff_disabled_and_ambiguous_are_refused_with_the_same_message`.
  - `test_another_google_id_on_the_same_email_is_refused` (Review Focus 3).
  - `test_the_box_subscribes_confirmed_with_source_google`.
  - `test_it_returns_to_the_page_and_language_it_came_from`, e para `/conta`
    sem caminho de volta.
  - `test_a_cancelled_or_failed_google_answer_goes_back_to_entrar`, com a
    mensagem da spec.
  - `test_the_callback_with_the_shop_off_is_404`.
- [ ] **Step 2: Run the tests.** Esperado: FAIL.
- [ ] **Step 3: Implement.**
  - Instalar: `composer require laravel/socialite`. Confirmar com
    `git diff composer.lock` que o `laravel/framework` não mudou.
  - O `redirect` do Socialite usa
    `rtrim(config('app.url'), '/').'/entrar/google/retorno'`, nunca o pedido.
  - O email verificado vem do campo que o provider Google desta versão expõe
    (`email_verified` no userinfo v3); confirma no código do provider.
  - Uma falha do Socialite (`InvalidStateException`, ou qualquer
    `Throwable`) volta a `/entrar` sem chegar ao Discord: apanha-se e faz-se
    log só com a classe da exceção.
  - O nome vem do Google; se faltar, usa-se `Str::before($email, '@')`.
  - Em `login.tsx`, por cima do botão "Continuar com o Google" e no mesmo
    formulário (POST), vai a caixa da newsletter com o texto exato das Global
    Constraints. O formulário do link por email não leva caixa.
- [ ] **Step 4: Run the tests.** Esperado: PASS, com `tests/Feature/Customers`
  inteiro verde.
- [ ] **Step 5: Commit.** "Contas: entrar com o Google".

### Task 4: O ecrã Newsletter — escrever, pré-visualizar e testar

**Files:**
- Create:
  - `database/migrations/2026_11_20_000040_create_newsletters_table.php`
  - `app/Models/Newsletter.php` e a factory
  - `app/Newsletter/NewsletterSections.php`
  - `app/Newsletter/NewsletterRenderer.php`
  - `app/Mail/NewsletterMail.php`
  - `resources/views/mail/newsletter/issue.blade.php`
  - `app/Http/Controllers/Admin/NewsletterController.php`
  - `app/Http/Requests/Newsletter/SaveNewsletterRequest.php`
  - `resources/js/pages/admin/newsletter/index.tsx` e `edit.tsx`
  - `resources/js/types/newsletter.ts`
- Modify:
  - `routes/web.php`, no grupo `admin`;
  - `resources/js/components/app-sidebar.tsx`: "Newsletter" depois de
    "Códigos".
- Test: `tests/Feature/Newsletter/NewsletterAdminTest.php`

**Interfaces:**
- Produces:
  - `Newsletter`:
    - constantes `STATUS_DRAFT`, `STATUS_SENDING`, `STATUS_SENT`;
    - colunas: `subject` (150), `preheader` (150, anulável), `sections`
      (json), `status`, `html` e `text` (longText, anuláveis, preenchidas ao
      enviar), `recipients_count`, `sent_count`, `failed_count`,
      `unknown_count` (int, 0), `created_by` (`nullOnDelete`),
      `started_at` e `finished_at`;
    - `isEditable(): bool`, verdadeiro só em `draft`.
  - `NewsletterSections::clean(array $sections): array`. Lança
    `ValidationException` com o caminho do campo. Os tipos:
    - `heading {text ≤ 150}`;
    - `text {html}`, purificado com `Purifier::clean($html, 'page')`;
    - `image {media_id existente, alt ≤ 150}`;
    - `button {label ≤ 60, url}`, onde o `url` é um caminho `/…` ou
      `https://…`;
    - `products {product_ids: 1–6 ids}`.

    No máximo 30 secções.
  - `NewsletterRenderer::render(Newsletter $newsletter): array{html: string, text: string}`:
    - os produtos são só os `Product::visibleInStore()`, na ordem escolhida;
    - o preço vem de `PriceRange::of($product->variants)->fromCents`, com o
      prefixo "desde" quando há mais de um preço;
    - os links e as imagens são absolutos, a partir do `APP_URL`;
    - o link de saída é o marcador literal `__UNSUBSCRIBE_URL__`;
    - o rodapé leva a identificação da loja (`BrandSettings::name()` e
      `StoreSettings` `contact_email` e `address`).
  - `NewsletterMail(string $subject, string $preheader, string $html, string $text, string $unsubscribeUrl)`:
    - **não** `ShouldQueue`;
    - substitui o marcador;
    - leva os cabeçalhos `List-Unsubscribe` e `List-Unsubscribe-Post`, como o
      `RepeatOfferMail`.
  - Rotas, com o nome `admin.newsletter.*`:
    - `index`, `create`, `store`, `edit`, `update` e `destroy`, estas duas só
      em rascunho;
    - `preview`: GET `newsletter/{newsletter}/previsualizar` devolve o HTML;
    - `test`: POST `newsletter/{newsletter}/teste`, com `throttle:10,1`.
  - Os props de `index`: `newsletters[]`, `confirmedCount` e `lastSentAt`.

- [ ] **Step 1: Write the failing tests** em `NewsletterAdminTest`:
  - `test_only_admins_reach_it`: a produção e os clientes dão 403 ou
    redirect, como os outros testes de admin.
  - `test_a_draft_is_saved_with_clean_sections`: o `<script>` sai e um
    `javascript:` no botão é recusado.
  - `test_more_than_6_products_or_30_sections_are_refused`.
  - `test_a_sent_newsletter_cannot_be_edited_or_deleted`.
  - `test_the_preview_renders_the_products_on_sale_only`: um produto
    arquivado não aparece e não parte.
  - `test_the_test_send_goes_to_the_admin_only`: `Mail::assertSent`, com o
    assunto a começar por "[Teste] " e o destinatário igual ao email do
    admin; o `recipients_count` continua a 0.
  - `test_the_list_shows_the_confirmed_count`: só as inscrições `confirmed`.
- [ ] **Step 2: Run the tests.** Esperado: FAIL.
- [ ] **Step 3: Implement.**
  - O editor reaproveita do construtor de páginas o editor de rich text, o
    seletor de imagens da biblioteca e a pesquisa de produtos do picker.
    Procura os componentes em `resources/js/components/admin/montra/`.
  - A pré-visualização abre num `iframe` com `srcdoc`.
- [ ] **Step 4: Run the tests.** Esperado: PASS. Depois o `npm run types` e o
  `npm run lint`.
- [ ] **Step 5: Commit.** "Newsletter: escrever, pre-visualizar e enviar um
  teste".

### Task 5: O envio

**Files:**
- Create:
  - `database/migrations/2026_11_20_000050_create_newsletter_deliveries_table.php`
  - `app/Models/NewsletterDelivery.php`
  - `app/Newsletter/NewsletterSender.php`
  - `app/Console/Commands/SendNewsletterCommand.php`
  - `config/newsletter.php` (`per_minute`, por omissão 20; `max_attempts` 5;
    `stale_minutes` 15; `warn_days` 25)
- Modify:
  - `routes/web.php`: `send` e `retry`;
  - `routes/console.php`: `newsletter:send` a cada minuto, com
    `withoutOverlapping()` e o `$alertOnFailure`;
  - `app/Alerts/SystemAlerts.php`: `newsletterFinished`;
  - `resources/js/pages/admin/newsletter/*`.
- Test: `tests/Feature/Newsletter/NewsletterSendingTest.php`

**Interfaces:**
- Consumes: `NewsletterRenderer`, `NewsletterMail`, `Newsletter` (Tarefa 4) e
  `Subscriptions::unsubscribeUrl` (Tarefa 1).
- Produces:
  - `NewsletterDelivery`:
    - os estados `queued`, `sending`, `sent`, `failed`, `unknown` e `skipped`;
    - colunas `newsletter_id` (cascade), `newsletter_subscription_id`
      (cascade), `status`, `attempts` (0), `reserved_at`, `sent_at` e os
      timestamps;
    - único por (`newsletter_id`, `newsletter_subscription_id`), com índice em
      (`newsletter_id`, `status`).
  - `NewsletterSender::start(Newsletter $newsletter): void`:
    - recusa com `ValidationException` se já houver uma newsletter em
      `sending` ou se esta não for rascunho;
    - numa transação: congela o `html` e o `text` (`NewsletterRenderer`),
      cria uma linha por inscrição `confirmed`, preenche `recipients_count` e
      `started_at`, e põe o estado `sending`.
  - `NewsletterSender::sendBatch(): void`, que é o que o comando chama:
    1. Linhas em `sending` com `reserved_at` há mais de 15 minutos passam a
       `unknown`.
    2. Até `per_minute` linhas `queued` da newsletter em envio, uma a uma:
       - reserva atómica (`update … set status=sending, reserved_at=now, attempts=attempts+1 where id=? and status=queued`);
       - se a inscrição já não está `confirmed`, a linha passa a `skipped`;
       - senão, `Mail::to($email)->send(new NewsletterMail(…))`, e a linha
         passa a `sent` com `sent_at`.
       - Numa exceção:
         - SMTP 5xx (`UnexpectedResponseException` com código ≥ 500, ou
           endereço recusado): `failed`;
         - tudo o resto, incluindo 4xx e ligação recusada: volta a `queued`
           se `attempts < 5`; senão `failed`.

         O log leva só `newsletter_id`, `delivery_id`, a classe e o código.
         A exceção nunca sobe.
    3. Sem linhas `queued` nem `sending`: a newsletter passa a `sent`, com
       `finished_at` e os contadores, e chama-se
       `SystemAlerts::newsletterFinished(string $subject, int $sent, int $failed, int $unknown)`.
  - `NewsletterSender::retryFailed(Newsletter $newsletter): int` — só as
    linhas `failed` voltam a `queued` com `attempts=0`; se a newsletter estava
    `sent`, volta a `sending`. Nunca toca nas `unknown`.
  - Rotas:
    - `admin.newsletter.send`: POST `newsletter/{newsletter}/enviar`, com o
      campo `confirm_recent`;
    - `admin.newsletter.retry`: POST `newsletter/{newsletter}/falhados`.
  - O aviso dos 25 dias: se o último `started_at` foi há menos de 25 dias e
    o pedido não traz `confirm_recent=true`, responde 422 no campo
    `confirm_recent` com a mensagem "A caixa promete 1 email por mês; a última
    saiu há X dias.".

- [ ] **Step 1: Write the failing tests** em `NewsletterSendingTest`:
  - `test_start_freezes_content_and_recipients`: muda-se o preço e o produto
    depois de `start`, e o `html` não muda; só as inscrições `confirmed`
    entram.
  - `test_a_batch_sends_at_most_per_minute`: `config(['newsletter.per_minute' => 2])`
    com 3 inscritos dá 2 enviados e 1 `queued`.
  - `test_each_email_has_its_own_unsubscribe_link_and_headers`.
  - `test_unsubscribing_mid_send_skips_the_row` (Review Focus 4).
  - `test_a_stale_sending_row_becomes_unknown_and_is_never_resent` (Review
    Focus 5).
  - `test_a_reserved_row_is_not_claimed_twice`: simular uma segunda corrida
    com a linha já em `sending`; um só email.
  - `test_a_4xx_is_retried_and_a_5xx_fails`: o transporte de teste lança
    `UnexpectedResponseException` com o código 450 e depois o 550.
  - `test_failures_never_reach_the_log_or_discord_with_the_email`:
    `Log::spy()`, e nenhuma mensagem contém o email; `Http::fake()` para o
    Discord sem o email.
  - `test_finishing_counts_and_alerts`.
  - `test_retry_failed_requeues_only_failed_rows`.
  - `test_a_second_newsletter_cannot_start_while_one_is_sending`.
  - `test_sending_within_25_days_needs_confirmation`.
  - `test_the_command_is_scheduled_every_minute_without_overlapping`, como os
    testes de agendamento que já existam.
- [ ] **Step 2: Run the tests.** Esperado: FAIL.
- [ ] **Step 3: Implement.**
  - O ecrã de edição ganha "Enviar", com uma confirmação que mostra o
    `confirmedCount` e, se vier o 422, a segunda confirmação.
  - Durante e depois do envio mostra os contadores e "Tentar outra vez os
    falhados" quando há falhados.
- [ ] **Step 4: Run the tests.** Esperado: PASS. Depois o
  `tests/Feature/QueueRoutingTest.php` e os testes de agendamento.
- [ ] **Step 5: Commit.** "Newsletter: envio ao ritmo do servidor de email,
  sem repetir".

### Task 6: O convite à lista da página "em breve"

**Files:**
- Create:
  - `database/migrations/2026_11_20_000060_add_invited_at_to_notify_subscriptions_table.php`
  - `app/Mail/NewsletterInviteMail.php`
  - `resources/views/mail/newsletter/invite.blade.php`
  - `app/Console/Commands/InviteWaitlistCommand.php`
    (`newsletter:invite-waitlist {--limit=100} {--dry-run}`)
- Modify:
  - `app/Newsletter/Subscriptions.php`: a fonte `waitlist` manda
    `NewsletterInviteMail`;
  - `app/Models/NotifySubscription.php`: o cast `invited_at`.
- Test: `tests/Feature/Newsletter/InviteWaitlistTest.php`

**Interfaces:**
- Consumes: `Subscriptions::request` (Tarefa 1).

- [ ] **Step 1: Write the failing tests:**
  - `test_each_waitlist_email_gets_one_invite`: `invited_at` preenchido e uma
    inscrição `pending`, fonte `waitlist`.
  - `test_running_again_invites_nobody_twice`, mesmo depois de as `pending`
    serem apagadas aos 30 dias.
  - `test_subscribed_or_unsubscribed_emails_are_not_invited`.
  - `test_the_limit_and_dry_run`: o `--dry-run` não grava nem envia, e só
    mostra a contagem.
  - `test_the_invite_says_the_store_opened_and_has_the_confirm_button`.
- [ ] **Step 2: Run the tests.** Esperado: FAIL.
- [ ] **Step 3: Implement.** O comando imprime só contagens, nunca emails.
- [ ] **Step 4: Run the tests.** Esperado: PASS.
- [ ] **Step 5: Commit.** "Newsletter: convite unico a lista da pagina em
  breve".

### Task 7: Portões finais e textos legais

**Files:**
- Modify:
  - `docs/paginas-legais-rascunho.md`, que está fora do git e assim continua;
    na privacidade, acrescentar:
    - o Google como forma de entrar (o que recebemos: o nome, o email e o
      identificador);
    - a newsletter (a base: consentimento; como sair; o que guardamos:
      fonte, datas e versão do texto).
- [ ] **Step 1:** `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`,
  `npm run types`, `npm run lint` e `npm run build`. Esperado: tudo limpo.
- [ ] **Step 2:** o `php artisan test --testsuite=Unit` e o
  `--testsuite=Feature` (em segundo plano). Esperado: tudo verde; o único
  ignorado é o que já estava.
- [ ] **Step 3:** repetir o Feature com um `.env.testing` temporário só com a
  `APP_KEY`, como o Jenkins, e apagá-lo no fim.
- [ ] **Step 4: Commit** do que os portões tenham pedido.
