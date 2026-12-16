# Caixa de novidades, ofertas e lembretes no finalizar — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O passo 1 do /finalizar fica só com o email e uma caixa opcional de marketing (novidades, ofertas e lembretes). A caixa autoriza o lembrete do carrinho logo e inscreve na newsletter depois do pagamento. A rota (b) e a caixa de ofertas do passo 3 saem.

**Architecture:**
- A prova continua a ser `cart_reminder_consents`, agora na versão 2 do texto e com origem.
- Ao começar o pagamento, a escolha passa do carrinho para o checkout: `checkouts.newsletter_opt_in`, e daí `marketing_opt_out`.
- Ao ficar paga, uma classe nova inscreve o email na newsletter pelo `Subscriptions` que já existe: `subscribeVerified` ou `request`.

**Tech Stack:** Laravel 13, Inertia React TSX, SQLite, PHPUnit, Vitest, Wayfinder.

**Spec:** `docs/superpowers/specs/2026-12-15-caixa-newsletter-checkout-design.md`, que estende `docs/superpowers/specs/2026-12-15-checkout-passos-lembrete-design.md`.

## Global Constraints

- **Migrações:** só a nova `2026_12_16_000020_add_consent_source_and_newsletter_opt_in.php`, aditiva (colunas nullable). A `2026_12_16_000010` já correu em produção e não se mexe. Nada de migrações destrutivas: `carts.reminder_mode` fica na BD, sem uso.
- **Texto da caixa** (`store.checkout.reminder.opt_in`), sem nota por baixo:
  - pt: `Enviem-me novidades, ofertas e lembretes de compra por e-mail.`
  - es: `Enviadme novedades, ofertas y recordatorios de compra por email.`
  - en: `Email me news, offers and purchase reminders.`
  - fr: `Envoyez-moi des nouveautés, des offres et des rappels d'achat par e-mail.`
- **Versão e origem:** `CartReminderConsent::TEXT_VERSION = 2` e `CartReminderConsent::SOURCE_CHECKOUT = 'checkout'`.
- **Fonte da newsletter:** `NewsletterSubscription::SOURCE_CHECKOUT = 'checkout'`, com todos os temas (`topics: null`).
- O email preenchido nunca vale como consentimento. A caixa nasce sempre por marcar, e avança-se com ela marcada ou não.
- Uma caixa por marcar nunca altera uma subscrição existente, os seus temas, nem o `users.marketing_opt_out_at`.
- Um email não provado nunca levanta recusas (R2). Só se levanta o `marketing_opt_out_at` quando a sessão está iniciada e o email da conta é o da encomenda.
- **`checkouts.marketing_opt_out`** em checkouts novos:
  - `false` quando `newsletter_opt_in` é true;
  - `null` quando não é;
  - `true` nunca. Os `true` antigos ficam e continuam a valer como recusa.
- R18 mantém-se: um erro do servidor no passo 1 não bloqueia a venda.
- PHP só no PowerShell (Herd). Um trabalho pesado de cada vez. Correr `php artisan view:clear` antes da suite Feature. Nunca `git stash` sem nome. Commits com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Nunca fazer push.

## Review Focus

1. **Checkouts antigos:** um checkout por Multibanco criado antes do deploy e pago depois não inscreve ninguém, porque o seu `newsletter_opt_in` é null. Teste na Task 2.
2. **Marcar e depois desmarcar** no mesmo carrinho: não há inscrição no pagamento, e o consentimento do carrinho fica retirado. Teste na Task 2.
3. **Sessão iniciada com outro email na compra:** com a caixa marcada vai para `request` (confirmação). Não se chama `subscribeVerified` e o `marketing_opt_out_at` da conta não muda. Teste na Task 2.
4. **Webhook de pagamento entregue duas vezes:** sai uma só confirmação, e a passagem para pago dispara a inscrição uma vez. Teste na Task 2.
5. **Quem já tinha recusado ofertas, ou já é subscritor, e deixa a caixa por marcar:** fica exatamente como estava. Teste na Task 2.

---

### Task 1: O passo 1 grava a caixa nova e a rota (b) sai do servidor

**Files:**
- Create: `database/migrations/2026_12_16_000020_add_consent_source_and_newsletter_opt_in.php`, com:
  - `cart_reminder_consents.source`: string(20), nullable;
  - `checkouts.newsletter_opt_in`: boolean, nullable.
- Modify: `app/Models/CartReminderConsent.php` (TEXT_VERSION 2, SOURCE_CHECKOUT, fillable `source`)
- Modify: `app/Shop/CartEmail.php`:
  - `remember` deixa de receber `$mode` e grava `source`;
  - `abandon` deixa de receber `$refuse`;
  - `refuse` e `unrefuse` saem se nada mais os usar;
  - `refused()` fica, porque lê recusas antigas.
- Modify: `app/Shop/ReminderOffer.php`: só `OPT_IN`, ou nenhum modo.
- Modify: `app/Http/Requests/Shop/SaveCheckoutEmailRequest.php`: sai a regra `reminder_mode`. Um campo a mais de uma página antiga é ignorado.
- Modify: `app/Http/Controllers/Store/CheckoutController.php`: o `email()` sem o modo, e sai a prop `marketing_opt_out`.
- Modify: `app/Email/ReminderPermission.php`: sai a regra (b) e qualquer leitura de `reminder_mode`.
- Delete: `app/Marketing/CartReminderSwitch.php` e `tests/Feature/Marketing/CartReminderSwitchTest.php`.
- Modify: `routes/web.php` (sai `marketing.cart-reminder`), `app/Http/Controllers/Admin/Marketing/DashboardController.php` (sai a prop do interruptor) e `app/Mcp/Tools/Read/AutomationsListTool.php`:
  - sai `cart_reminder_without_consent`;
  - a descrição diz que um visitante só recebe com a caixa marcada.
- Modify: `app/Automations/AbandonedCartAutomation.php`: `description()` passa a dizer «a um cliente com sessão iniciada, ou a um visitante que marcou a caixa no finalizar».
- Test: `tests/Feature/Shop/CartEmailTest.php`, `tests/Feature/Shop/CheckoutEmailStepTest.php`, `tests/Feature/Email/OutboxGateTest.php`, `tests/Feature/Automations/AbandonedCartTest.php`, `tests/Feature/Mcp/AutomationToolsTest.php`, `tests/Feature/Email/Templates/AutomationLayoutTest.php`. Nestes testes, apagar os casos da rota (b) e do modo `opt_out`, e não os comentar.

**Interfaces:**
- Produces:
  - `CartEmail::remember(Cart $cart, string $email, ?bool $wantsReminder, string $locale, bool $verified = false): bool`
  - `CartEmail::abandon(Cart $cart, string $email, string $locale): void`
  - `CartEmail::consentFor(Cart $cart, string $email): ?CartReminderConsent`, sem mudanças.
  - `ReminderOffer::for(?Cart $cart, ?User $account, ?string $emailGiven = null): array{offered: bool, checked: bool}`. `offered` é true sempre que há carrinho, a visitantes e a contas, mesmo a quem já está inscrito.
  - A prop Inertia `reminder: {offered: boolean, checked: boolean}`. Saem `mode` e a prop `marketing_opt_out`.

- [ ] **Step 1: testes que falham**, em `CheckoutEmailStepTest`:
  - `test_a_caixa_marcada_grava_a_prova_com_a_versao_2_e_a_origem_checkout`: a prova é `granted`, `text_version` 2, `source` `checkout`, com a língua do pedido.
  - `test_o_email_sem_a_caixa_nao_grava_consentimento`: zero linhas `granted`.
  - `test_a_caixa_e_oferecida_a_um_cliente_ja_inscrito`, que vem por marcar: `offered` true e `checked` false.
  - `test_um_pedido_com_reminder_mode_opt_out_de_uma_pagina_antiga_conta_como_caixa_marcada_normal`: só `reminder` conta.

  Em `OutboxGateTest`:
  - `test_um_carrinho_de_visitante_sem_consentimento_nao_recebe_lembrete_mesmo_com_o_antigo_interruptor_ligado`: grava `Setting` `marketing.cart_reminder_without_consent=1` à mão e espera recusa.
- [ ] **Step 2:** correr os testes e ver o RED. Comando: `php artisan test tests/Feature/Shop/CheckoutEmailStepTest.php tests/Feature/Email/OutboxGateTest.php`.
- [ ] **Step 3:** implementar a migração, o modelo, o CartEmail, o ReminderOffer, o pedido, o controlador e o ReminderPermission. Apagar o interruptor, a rota, a prop e o campo do MCP. Correr `php artisan wayfinder:generate --with-form`.
- [ ] **Step 4:** GREEN nos ficheiros de teste da lista acima, mais pint e phpstan.
- [ ] **Step 5:** commit `feat: a caixa do passo 1 passa a ser de novidades, ofertas e lembretes; sai a rota (b)`.

### Task 2: A escolha segue para o checkout e inscreve na newsletter depois de pagar

**Files:**
- Modify: `app/Shop/CheckoutService.php`:
  - sai o `?bool $marketingOptOut` de `start`/`startLocked`;
  - grava `newsletter_opt_in = true` quando `CartEmail::consentFor($cart, email da compra)` é um `granted` com `text_version >= 2`, e `null` nos outros casos;
  - `marketing_opt_out` fica `false` quando `newsletter_opt_in`, e `null` nos outros casos.
- Modify: `app/Http/Requests/Shop/StartCheckoutRequest.php` (sai `marketing_opt_out`) e quem o lê (`CheckoutController`).
- Modify: `app/Models/Checkout.php` (fillable e cast de `newsletter_opt_in`) e `app/Models/NewsletterSubscription.php` (`SOURCE_CHECKOUT = 'checkout'`, e a lista de fontes, se existir).
- Create: `app/Newsletter/CheckoutSignup.php`.
- Modify: `app/Services/OrderService.php::setPaymentStatus`: depois da transação, quando `$previous !== 'paid'` e `$paymentStatus === 'paid'`, chama `CheckoutSignup::afterPayment($order)`.
- Modify: `app/Http/Controllers/Store/PurchaseController.php::canJoinNewsletter`: false quando o checkout tem `newsletter_opt_in === true`.
- Modify: `lang/{pt,es,en,fr}/emails.php`, chave `opt_out.reminder`. pt: `Recebes este email porque, ao finalizar uma compra na loja, pediste novidades, ofertas e lembretes de compra, e essa compra ficou por terminar. É o único lembrete desta compra. [Não quero mais lembretes](:opt_out).` Traduzir fielmente para es/en/fr, mantendo o `:opt_out`.
- Test: `tests/Feature/Newsletter/CheckoutSignupTest.php` (novo) e `tests/Feature/Shop/CheckoutTest.php`.

**Interfaces:**
- Consumes: da Task 1, `CartEmail::consentFor` e `CartReminderConsent::TEXT_VERSION`.
- Produces: `App\Newsletter\CheckoutSignup::afterPayment(Order $order): void`. Lê o checkout da encomenda:
  - sem checkout ou sem `newsletter_opt_in === true`, não faz nada;
  - com `checkout.user_id` e email da conta igual ao da encomenda (normalizados): `Subscriptions::subscribeVerified($email, SOURCE_CHECKOUT, $user, null, $checkout->locale)` e `marketing_opt_out_at = null` na conta (só clientes, nunca a equipa);
  - senão: `Subscriptions::request($email, SOURCE_CHECKOUT, null, null, $checkout->locale)`.

- [ ] **Step 1: testes que falham**, em `CheckoutSignupTest`:
  - `test_visitante_com_a_caixa_recebe_o_email_de_confirmacao_depois_de_pagar`: `Mail::assertQueued(NewsletterConfirmationMail)` e a subscrição `pending` com fonte `checkout`.
  - `test_cliente_com_sessao_e_o_email_da_conta_fica_inscrito_sem_confirmacao_e_volta_a_aceitar_ofertas`: subscrição `confirmed` e `marketing_opt_out_at` null.
  - `test_cliente_com_sessao_mas_outro_email_na_compra_recebe_confirmacao_e_a_conta_nao_muda` (Review Focus 3).
  - `test_sem_a_caixa_nada_muda_a_quem_ja_era_subscritor_ou_tinha_recusado` (Review Focus 5): o estado e os temas da subscrição ficam iguais, e o `marketing_opt_out_at` também.
  - `test_marcar_e_desmarcar_no_mesmo_carrinho_nao_inscreve` (Review Focus 2).
  - `test_um_checkout_antigo_pago_depois_nao_inscreve` (Review Focus 1): `newsletter_opt_in` null e `marketing_opt_out` false.
  - `test_o_pagamento_entregue_duas_vezes_manda_uma_so_confirmacao` (Review Focus 4).
  - `test_o_checkout_novo_grava_marketing_opt_out_false_com_a_caixa_e_null_sem_ela`.
  - `test_a_pagina_da_compra_nao_oferece_a_newsletter_a_quem_marcou_a_caixa`.
- [ ] **Step 2:** correr e ver o RED.
- [ ] **Step 3:** implementar.
- [ ] **Step 4:** GREEN em `CheckoutSignupTest`, `CheckoutTest`, `tests/Feature/Stripe/*`, `tests/Feature/Customers/*`, `tests/Feature/Newsletter/*` e `PurchasePageTest`, mais pint e phpstan.
- [ ] **Step 5:** commit `feat: a caixa do finalizar inscreve na newsletter depois de pagar`.

### Task 3: A página do finalizar e o painel

**Files:**
- Modify: `resources/js/pages/store/checkout.tsx`:
  - **passo 1:** sem `emailHelp` (não se mostra nenhum texto por baixo do email) e sem a nota da caixa. A caixa é sempre a mesma, com `t('checkout.reminder.opt_in')`. O POST leva `{email, reminder}`, sem `reminder_mode`. O rascunho deixa de guardar `reminderMode`. Saem o ramo `opt_out` e o código que só lhe servia.
  - **passo 3:** sai a caixa `marketing_opt_out` do formulário e do envio.
- Modify: `resources/js/types/shop.ts`: `CheckoutReminder = {offered: boolean; checked: boolean}`, e saem `ReminderMode`, `reminder_mode` e `marketing_opt_out` dos tipos do checkout.
- Modify: `resources/js/pages/admin/marketing/painel.tsx`: sai o painel do interruptor.
- Modify: `resources/js/pages/admin/carrinhos/index.tsx`: o texto do "Sem email" diz que só recebem um lembrete os visitantes que marcaram a caixa.
- Modify: `lang/{pt,es,en,fr}/store.php`:
  - `checkout.reminder.opt_in` com os textos das Global Constraints;
  - saem `opt_in_note`, `opt_out`, `email_help_opt_in`, `email_help_opt_out`, `email_help` (se nada mais usar) e `checkout.marketing_opt_out`.
- Test: `resources/js/test/checkout-reminder.test.tsx` (novo) e `resources/js/test/checkout-hand-delivery.test.tsx` (ajustar a prop `reminder`).

**Interfaces:**
- Consumes: a prop `reminder: {offered, checked}` da Task 1 e o POST `/finalizar/email` `{email, reminder}`.

- [ ] **Step 1: testes Vitest que falham**, em `checkout-reminder.test.tsx`, com o `router.post` espiado como no teste da entrega em mão:
  - `shows only the email field and the unticked box on step 1`: há exatamente uma checkbox, por marcar, com o nome `checkout.reminder.opt_in`, e não há texto de ajuda por baixo do email (`queryByText(/checkout.email_help/)` é null).
  - `continues with the box unticked`: o POST leva `reminder: false`.
  - `sends reminder true without a mode when ticked`: o POST leva `{email, reminder: true}` e não tem a chave `reminder_mode`.
  - `has no offers box on the payment step`: no passo 3, `queryByText('checkout.marketing_opt_out')` é null.
- [ ] **Step 2:** correr `npx vitest run` e ver o RED.
- [ ] **Step 3:** implementar.
- [ ] **Step 4:** `npx vitest run`, `npx tsc --noEmit`, `npm run lint:check`, `npm run format:check` e `npm run build`, tudo verde.
- [ ] **Step 5:** commit `feat: o passo 1 do finalizar fica so com o email e a caixa`.

### Task 4: Política, notas de deploy e portões finais

**Files:**
- Modify: `docs/paginas-legais-rascunho.md`, em «Quando compras», «Para que os usamos» e «Durante quanto tempo»:
  - a caixa inscreve na newsletter (com confirmação por email para quem não tem sessão iniciada, enviada depois da compra) e autoriza o lembrete desse carrinho;
  - sai «Não te inscreve em nenhuma lista nem em newsletters»;
  - sai o comentário HTML da rota (b);
  - os prazos ficam iguais.

  Regenerar com `docs/paginas-legais/legal-to-html.mjs` e acompanhar es/en/fr nos JSON, como na Task 9 do plano anterior.
- Modify: `docs/superpowers/plans/2026-12-15-checkout-passos-lembrete-deploy.md`:
  - sai a secção «Antes de ligar o interruptor (rota b)»;
  - entra uma secção nova com a migração `2026_12_16_000020`, a ordem (deploy e depois atualizar a página de Privacidade na montra) e a nota de que o `reminder_mode` fica sem uso.
- Modify: `docs/superpowers/specs/2026-12-15-checkout-passos-lembrete-design.md`: uma linha em «Decisões durante a execução» que aponta para o desenho novo.
- [ ] **Step 1:** editar os documentos e regenerar. Confirmar com `git diff --stat`.
- [ ] **Step 2:** portões, um de cada vez:
  - pint, phpstan e Unit;
  - `php artisan view:clear` e depois a suite Feature para `storage\logs\final.txt`;
  - vitest, lint, format, types e build.

  Tudo verde, e a contagem da Feature a bater com a anterior (4003 testes) mais os testes novos, menos os da rota (b) que saíram.
- [ ] **Step 3:** commit `docs: politica e notas de deploy da caixa de novidades`.
