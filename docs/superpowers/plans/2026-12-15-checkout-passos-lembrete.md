# Checkout em passos e lembrete do carrinho — Plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O `/finalizar` passa a três passos (Contacto → Entrega → Pagamento). O email fica gravado no carrinho no 1.º passo, e o lembrete do carrinho abandonado chega a quem tem base, a quem marcou a caixa, e (com um interruptor do dono) a quem não recusou.

**Architecture:** Um serviço `CartEmail` grava o email e a prova do consentimento no carrinho. Uma família de email nova (`reminder`) leva o lembrete de quem não tem base, com o aval verificado por `ReminderPermission` no `OutboxGate`. As automações `abandoned_cart` e `abandoned_payment` escolhem a família pela extensão do `FamilyByLegalBase`. Os passos são estado do lado do cliente, numa só página Inertia.

**Tech Stack:** Laravel 13, Inertia + React (TSX), SQLite, PHPUnit, Wayfinder.

**Spec:** `docs/superpowers/specs/2026-12-15-checkout-passos-lembrete-design.md`

## Global Constraints

- **Ramo:** `feat/checkout-passos`, numa worktree nova `.claude/worktrees/checkout-passos`. Nasce da **ponta** de `feat/entrega-em-mao-gaia` no momento em que começa, com o merge do `main` logo no início. O `git merge-tree` de 2026-12-15 não deu conflitos.
- **Outras sessões a trabalhar:**
  - A pasta principal está no ramo `feat/carrinho-segue-a-conta`, com alterações por gravar (`CartCookie`, `CustomerSession`, entrada do cliente). Não mexer nessa pasta.
  - O ramo de Gaia ainda recebe commits. O merge de Gaia no `main` só se faz quando o dono pedir.
- **Migrações:** só aditivas, com o prefixo `2026_12_16_*`. Os dois ramos já têm `2026_12_15_000010/20`. A BD tem dados em produção.
- **Tudo o que manda emails nasce desligado:**
  - a caixa só aparece com a automação `abandoned_cart` ligada;
  - o interruptor `marketing.cart_reminder_without_consent` nasce `false`.
- **Prazos:**
  - o email do carrinho dura **30 dias** depois do `email_at`;
  - a prova do consentimento dura **1095 dias** (3 anos);
  - o carrinho continua com `shop.cart.days` = 60.
- **Limites:**
  - um teto de **5** emails diferentes por carrinho em 24 h;
  - um limitador `checkout-email` de **20/min e 100/dia por IP**, e de **80/min e 400/dia por rede larga**;
  - o `PromoEmailProbes` (3 por carrinho, 5 por IP) só conta quando o carrinho tem código.
  - Passado qualquer teto, o passo **continua sem gravar e sem erro**.
- **Línguas:** pt/es/en/fr em tudo o que o cliente lê. O `StoreTranslationKeysTest` e o `StoreTranslationsTest` têm de passar.
- **Equipa:** a equipa (`isStaff()`) não grava email no carrinho e não conta no funil.
- **Portões, sempre pelo PowerShell (Herd), uma coisa pesada de cada vez:**
  - `vendor\bin\pint --parallel --test`
  - `vendor\bin\phpstan analyse --no-progress`
  - `php artisan test --testsuite=Unit`
  - `php artisan test <ficheiros>`
  - `npm run lint:check ; npm run format:check ; npm run types:check ; npm run build`
  - A suite Feature completa vai em background para um ficheiro.
- **Commits:** a mensagem vai num ficheiro do scratchpad, com `git commit -F <ficheiro>`, e termina com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Sem push.
- **Textos fixos do pt:**
  - caixa (rota a, `text_version` 1), **provisório até o dono escolher**: "Se eu não terminar, enviem-me este carrinho por email."
  - nota por baixo da caixa: "Um único email, só sobre esta compra. Não entras em nenhuma lista."
  - caixa (rota b): "Não quero um lembrete desta compra por email."
  - ajuda do email (rota a): "Enviamos para aqui a confirmação da compra e, se marcares a caixa, um lembrete desta compra."
  - ajuda do email (rota b): "Enviamos para aqui a confirmação da compra e um lembrete se não a terminares."
- **A ajuda do email continua visível por baixo do campo** (o `help` do `TextField`), não numa tooltip: informa melhor. É uma correção ao desenho, que falava de "?".

## Review Focus

1. **Email com maiúsculas ou espaços** ("Ana@Exemplo.pt "): é a mesma pessoa. Grava-se normalizado e nunca leva dois lembretes. Teste na Task 2.
2. **Browser partilhado:** noutra sessão, o `/finalizar` não devolve o email que ficou no carrinho. Teste na Task 3.
3. **Marca a caixa e depois muda para outro email sem a marcar:** o consentimento do primeiro fica `withdrawn`, o segundo não tem nenhum, e nenhum dos dois recebe. Teste na Task 2.
4. **Marca a caixa e paga, ou fica a pagar no Multibanco:** sem lembrete. Teste na Task 6.
5. **Cliente com sessão manda outro email no pedido:** grava-se o da conta, nunca o do pedido. Teste na Task 3.

---

### Task 0: Ramo e worktree

**Files:** nenhum de código. O desenho entra no ramo.

- [ ] **Step 1:** `git worktree add .claude/worktrees/checkout-passos -b feat/checkout-passos feat/entrega-em-mao-gaia` (a ponta do ramo, a essa hora).
- [ ] **Step 2:** Na worktree: `git merge main --no-edit`. Esperado: sem conflitos. Se houver, resolver mantendo os dois lados e descrever no commit.
- [ ] **Step 3:** Preparar a worktree como diz a memória dos portões:
  - `vendor` copiado com `robocopy /E` (nunca uma junction);
  - `.env` copiado;
  - `composer install`, `npm ci`, `php artisan wayfinder:generate --with-form`.
- [ ] **Step 4:** Copiar o desenho `docs/superpowers/specs/2026-12-15-checkout-passos-lembrete-design.md` e este plano da pasta principal (lá estão por versionar) para a worktree, e fazer commit `docs: desenho e plano do checkout em passos`.
- [ ] **Step 5:** Portões de base: Unit, phpstan, pint, `types:check`. Esperado: verdes. A suite Feature completa corre em background para `storage\logs\base.txt` e serve de referência.

---

### Task 1: Degrau "Deram o email" no funil

**Files:**
- Modify: `app/Stats/DailyCounter.php` (constantes L20–32)
- Modify: `app/Stats/VisitReport.php:72-111`
- Modify: `resources/js/types/visits.ts:5-12`, `resources/js/pages/admin/marketing/estatisticas.tsx:248-285`
- Test: `tests/Feature/Stats/VisitReportTest.php:275`, `tests/Feature/Admin/VisitsPageTest.php`

**Interfaces:**
- Produces: `DailyCounter::EMAIL = 'email'`; a chave `emails` no `funnel` do `VisitReport::range()`.

- [ ] **Step 1: Atualizar `test_o_funil_soma_cada_degrau_no_periodo`.** Acrescentar 2 bumps de `DailyCounter::EMAIL` e esperar `'emails' => 2` no `assertSame`, entre `carts` e `accounts`.
- [ ] **Step 2:** Correr o teste: FAIL (falta a chave `emails`).
- [ ] **Step 3:** Acrescentar a constante e `'emails' => $this->total(DailyCounter::EMAIL, $from, $to)` no array do funil, a seguir a `carts`. No TS, `emails: number` em `VisitFunnel` e o degrau `{ key: 'emails', label: 'Deram o email' }` a seguir a `carts` em `FUNNEL_STEPS`.
- [ ] **Step 4:** Correr `VisitReportTest` e `VisitsPageTest`: PASS. `npm run types:check`: limpo.
- [ ] **Step 5:** Commit `feat: degrau "Deram o email" no funil das visitas`.

---

### Task 2: Email e consentimento no carrinho

**Files:**
- Create: `database/migrations/2026_12_16_000010_add_email_to_carts_and_create_reminder_tables.php`
- Create: `app/Models/CartReminderConsent.php`, `app/Models/ReminderOptOut.php`
- Create: `app/Shop/CartEmail.php`
- Create: `app/Console/Commands/ForgetCartEmailsCommand.php`
- Modify: `app/Models/Cart.php` (casts e relação), `routes/console.php:76-79` (lista do `model:prune` e o agendamento novo)
- Test: `tests/Feature/Shop/CartEmailTest.php`

**Interfaces:**
- Consumes: `DailyCounter::EMAIL` (Task 1), `PromoCode::normalizeEmail`, `Suppressions::hash`.
- Produces:
  - Colunas `carts.email` (string 255, nula, índice), `carts.email_at` (timestamp, nulo) e `carts.reminder_consent_id` (unsignedBigInteger, nulo, sem FK, como o `user_id`).
  - Tabela `cart_reminder_consents`: `id`, `cart_id` (índice), `email` (índice), `text_version` (unsignedSmallInteger), `locale` (string 5), `action` (string 10), `verified` (boolean, falso por omissão), `created_at` (índice).
  - Tabela `reminder_opt_outs`: `id`, `email_hash` (string 64, único), `created_at`.
  - `CartReminderConsent`, com `MassPrunable`, `RETENTION_DAYS = 1095`, `ACTION_GRANTED = 'granted'`, `ACTION_WITHDRAWN = 'withdrawn'`, `TEXT_VERSION = 1` e `UPDATED_AT = null`.
  - `ReminderOptOut::blocks(string $email): bool`, `ReminderOptOut::add(string $email): void`, `ReminderOptOut::lift(string $email): void` e `ReminderOptOut::addedAt(string $email): ?CarbonImmutable`. Guarda só o `Suppressions::hash` do email.
  - `Cart::reminderConsent(): BelongsTo` (para `CartReminderConsent`, pela `reminder_consent_id`), com `email_at` em `datetime`.
  - `CartEmail::EMAIL_DAYS = 30`, `CartEmail::PER_CART = 5`.
  - `CartEmail::remember(Cart $cart, string $email, bool $wantsReminder, string $locale, bool $verified = false): bool`. Devolve `false` quando não gravou (passou o teto). `$verified` é verdadeiro só quando quem chama é um cliente com sessão e o email é o da conta; fica gravado na linha `granted`.
  - `CartEmail::consentFor(Cart $cart, string $email): ?CartReminderConsent`. Devolve o consentimento em vigor se o email bater certo com o do carrinho.
  - `CartEmail::refuse(Cart $cart, string $email, string $locale): void`. Grava uma linha `withdrawn` (a recusa do modo `opt_out`), uma vez por carrinho e email.
  - `CartEmail::refused(Cart $cart, string $email): bool`. Diz se há uma linha `withdrawn` deste carrinho e deste email sem um `granted` posterior.
  - `CartEmail::expire(CarbonImmutable $now): int`.
  - O comando `carts:forget-emails` corre todos os dias às 04:40.

- [ ] **Step 1: Escrever os testes que falham** em `CartEmailTest` (`RefreshDatabase`, `travelTo('2026-12-16 10:00')`, `app(VisitStats::class)` com a contagem ligada):
  - `test_grava_o_email_normalizado_e_a_hora`: `remember($cart, ' Ana@Exemplo.PT ', false, 'pt')` dá `true`, `$cart->email === 'ana@exemplo.pt'` e `email_at` = agora.
  - `test_a_caixa_grava_a_prova_e_liga_o_carrinho`: com `true`, há uma linha `granted`, `text_version` 1 e `locale` 'pt'; `reminder_consent_id` aponta para ela.
  - `test_desmarcar_grava_withdrawn_e_desliga`: `true` e depois `false` com o mesmo email dão duas linhas (granted, withdrawn) e `reminder_consent_id` nulo.
  - `test_mudar_de_email_retira_o_consentimento_do_anterior` (Review Focus 3): `true` com a@x.pt e depois `false` com b@x.pt. A a@x.pt fica com `withdrawn`, `consentFor($cart,'a@x.pt')` e `consentFor($cart,'b@x.pt')` dão os dois null, e `carts.email` = b@x.pt.
  - `test_repetir_o_mesmo_estado_nao_duplica_linhas`: `true` duas vezes dá uma só linha.
  - `test_refuse_grava_a_recusa_uma_vez`: duas chamadas a `refuse` dão uma linha `withdrawn` e `refused()` verdadeiro; um `remember(..., true, ...)` depois dá `refused()` falso.
  - `test_o_sexto_email_diferente_nao_grava`: 5 emails diferentes dão `true`; o 6.º dá `false` e `carts.email` fica com o 5.º.
  - `test_marcar_sem_email_provado_nao_levanta_o_bloqueio`: com `ReminderOptOut::add('a@x.pt')`, `remember(..., true, 'pt')` deixa `ReminderOptOut::blocks('a@x.pt') === true`.
  - `test_marcar_com_email_provado_levanta_o_bloqueio`: o mesmo com `$verified = true` deixa `blocks` falso e a linha `granted` com `verified = true`.
  - `test_o_funil_conta_uma_vez_por_carrinho`: duas chamadas dão `site_daily_counts` metric `email` = 1.
  - `test_a_equipa_nao_grava`: com `actingAs($staff, 'web')`, devolve `false` e `carts.email` fica nulo.
  - `test_expire_limpa_email_aos_30_dias`: com `email_at` de há 31 dias, `expire()` devolve 1; `email`, `email_at` e `reminder_consent_id` ficam nulos e as linhas de prova ficam.
  - `test_a_prova_sai_aos_tres_anos` e `test_o_prune_noturno_inclui_as_provas`: o mesmo padrão do `ViewTrackingTest::test_the_nightly_prune_includes_product_views`.
- [ ] **Step 2:** Correr: FAIL (as classes não existem).
- [ ] **Step 3: Implementar.**
  - A migração, os modelos, o `CartEmail` e o comando.
  - O teto por carrinho guarda-se na Cache com a chave `cart-emails:{id}`: uma lista de HMACs com TTL de 24 h e um lock, como o `PromoEmailProbes`. Um email já visto não conta.
  - `remember` corre numa transação:
    - grava só se `email_at` estava nulo, ou se o email mudou;
    - chama `DailyCounter::bumpFunnel(DailyCounter::EMAIL)` só quando `email_at` era nulo;
    - grava `withdrawn` no consentimento anterior quando o email muda ou a caixa é desmarcada;
    - grava `granted` quando a caixa é marcada e o consentimento em vigor não é deste email, e chama `ReminderOptOut::lift` **só** com `$verified`.
- [ ] **Step 4:** Correr `CartEmailTest`: PASS. Depois `phpstan`.
- [ ] **Step 5:** Commit `feat: email e consentimento do lembrete no carrinho`.

---

### Task 3: `POST /finalizar/email` e as props do 1.º passo

**Files:**
- Create: `app/Http/Requests/Shop/SaveCheckoutEmailRequest.php`
- Modify: `app/Http/Controllers/Store/CheckoutController.php` (método novo `email`, e `show()` nas L46–98)
- Modify: `routes/store.php:98-114`, `app/Providers/AppServiceProvider.php` (limitador `checkout-email`, junto do `checkout` L334)
- Create: `app/Shop/ReminderOffer.php`
- Test: `tests/Feature/Shop/CheckoutEmailStepTest.php`

**Interfaces:**
- Consumes: `CartEmail::remember`, `CartService::fromRequest`, `PromoEmailProbes::allow`, `CartPresenter::make`, `Automations` (saber se `abandoned_cart` está ligada), `CartReminderSwitch::enabled()` (Task 7). Até a Task 7 existir, a Task 3 cria a classe `App\Marketing\CartReminderSwitch` só com `KEY` e `enabled()`; a Task 7 acrescenta o resto.
- Produces:
  - A rota `POST finalizar/email`, com o nome `store.checkout.email` e os middlewares `throttle:checkout-email` e `throttle:cart`.
  - `SaveCheckoutEmailRequest` com `email: required|string|email:rfc|max:255|regex:/@[^@\s]+\.[A-Za-z]{2,}$/` (a mesma regra do `StartCheckoutRequest`) e `reminder: boolean`.
  - A chave de sessão `checkout.email_cart`, com o id do carrinho cujo email foi dado nesta sessão.
  - Props novas no `show()`:
    - `email_given: string|null`. É o email da conta; senão o `carts.email`, se a sessão tem `checkout.email_cart` igual ao id do carrinho; senão null.
    - `reminder: {offered: bool, mode: 'opt_in'|'opt_out', checked: bool}`.
  - `ReminderOffer::for(?Cart $cart, ?User $account): array{offered: bool, mode: string, checked: bool}`:
    - `offered` é falso se a automação `abandoned_cart` está desligada, se a conta tem `marketing_opt_out_at`, ou se a conta já recebe lembretes (`CustomerBase::includes`, ou inscrição confirmada que aceita `reminders`);
    - `mode` é `opt_out` com o interruptor ligado e `opt_in` com ele desligado;
    - `checked` diz se há consentimento em vigor para o email da sessão, ou recusa em `opt_out`.
  - Em `opt_out`, `reminder: true` no pedido quer dizer **recusa**: o controlador chama `remember($cart, $email, false, $locale)` e depois `CartEmail::refuse($cart, $email, $locale)` (Task 2). Uma linha `withdrawn` deste carrinho e deste email conta como recusa na Task 5 e na Task 6.

- [ ] **Step 1: Escrever os testes que falham** (com os helpers `cartWith` / `holding` copiados do `CheckoutTest`):
  - `test_grava_o_email_e_volta_atras` vê o 303 e `carts.email`.
  - `test_resposta_igual_seja_quem_for`: um cliente da base e um email desconhecido dão o mesmo status, os mesmos erros de sessão e as mesmas chaves no flash `cart`.
  - `test_com_sessao_grava_sempre_o_email_da_conta` (Review Focus 5).
  - `test_sem_carrinho_da_404`.
  - `test_passado_o_teto_continua_sem_erro`: o 6.º email dá 303, sem erro na sessão, e o `carts.email` não muda.
  - `test_com_codigo_conta_para_o_teto_dos_codigos`: com `promo_code` e o probe esgotado, dá 303 sem erro e sem gravar.
  - `test_outra_sessao_nao_ve_o_email` (Review Focus 2): grava e depois `flushSession()`; `GET /finalizar` dá `email_given` null.
  - `test_mesma_sessao_ve_o_email`.
  - `test_caixa_so_aparece_com_a_automacao_ligada`: desligada dá `reminder.offered` false; ligada dá true e `mode` `opt_in`.
  - `test_conta_que_recusou_ofertas_nao_ve_a_caixa`.
  - `test_cliente_da_base_nao_ve_a_caixa`.
  - `test_com_o_interruptor_ligado_o_modo_e_opt_out`.
  - `test_o_limitador_de_email_existe`: 21 pedidos num minuto, e o 21.º dá 429.
- [ ] **Step 2:** Correr: FAIL.
- [ ] **Step 3: Implementar.** No `email()`:
  - ignorar o pedido se o utilizador `web` for da equipa (303 sem gravar);
  - com sessão de cliente, chamar `remember(..., verified: true)` com o email da conta; sem sessão, `verified` fica falso;
  - com código, chamar `probes->allow` antes e, se recusar, não gravar;
  - gravar `checkout.email_cart` na sessão só se gravou;
  - fazer `Inertia::flash('cart', CartPresenter::make($cart, $saved ? $email : null))` e `back()`.
- [ ] **Step 4:** Correr este ficheiro e o `CheckoutTest`: PASS. O `CheckoutTest` continua verde sem mudanças.
- [ ] **Step 5:** Commit `feat: o primeiro passo do finalizar grava o email`.

---

### Task 4: Os três passos no `checkout.tsx`

**Files:**
- Modify: `resources/js/pages/store/checkout.tsx` (toda a parte do JSX entre L653 e L1091, e o estado entre L308 e L405)
- Create: `resources/js/components/store/checkout-steps.tsx`
- Modify: `resources/js/types/shop.ts` (props `email_given` e `reminder`)
- Modify: `lang/{pt,es,en,fr}/store.php`, secção `checkout` (pt a partir da L468, os outros a partir da L460)

**Interfaces:**
- Consumes: as props da Task 3 e a rota `store.checkout.email` (Wayfinder, ou `url('/finalizar/email')` como as outras deste ficheiro).
- Produces:
  - `CheckoutSteps({ step, onStep }: { step: 1|2|3; onStep: (s: 1|2|3) => void })`, a barra 1-2-3 com `aria-current="step"`;
  - as chaves `checkout.steps.contact|delivery|payment`, `checkout.continue`, `checkout.reminder.opt_in`, `checkout.reminder.opt_in_note`, `checkout.reminder.opt_out`, `checkout.email_help_opt_in` e `checkout.email_help_opt_out`. A `checkout.email_help` mantém-se para quando a caixa não é oferecida.

- [ ] **Step 1: Textos.** Acrescentar as chaves nas 4 línguas, com o pt exato das Global Constraints. Correr a suite Unit: o `StoreTranslationsTest` passa (as chaves ainda não são usadas).
- [ ] **Step 2: O passo no URL.** Estado `step`, iniciado a partir de `?passo`:
  - começa em `2` se `email_given` não é null e (`account === null` ou `reminder.offered === false`), senão em `1`. Assim, um cliente com sessão que ainda pode marcar a caixa vê o passo 1;
  - um `?passo=3` à entrada desce para `2`;
  - mudar de passo faz `history.pushState` com `?passo=N`, e o `popstate` volta ao passo.
- [ ] **Step 3: Passo 1.**
  - `TextField` do email, com o `help` conforme `reminder.offered` e `reminder.mode`, e `readOnly` com sessão iniciada;
  - "não és tu" e "sair", como hoje;
  - a caixa `checkout-reminder`, com o rótulo `reminder.opt_in` ou `reminder.opt_out` e, em `opt_in`, a nota `opt_in_note` em `text-xs text-muted-foreground`;
  - "Já tens conta? Entrar", como hoje;
  - o botão "Continuar" faz `router.post('/finalizar/email', { email, reminder }, { preserveScroll: true, onSuccess: () => go(2) })`.
  - O `confirmCode` que hoje corre no `onBlur` do email passa para o `onSuccess` do "Continuar", quando há código.
- [ ] **Step 4: Passo 2.**
  - Nome, telefone e NIF (saem do fieldset `details`) e o fieldset `address` com o `DeliveryChoice`, como hoje;
  - o "Continuar" valida no browser os campos obrigatórios, com as mesmas regex do `StartCheckoutRequest`. Com erro, mostra-o com `setError` e foca o campo; sem erro, `go(3)`.
- [ ] **Step 5: Passo 3.** O `<aside>` do resumo continua visível em todos os passos, como no ecrã de hoje. A caixa "não quero ofertas", os termos, o erro do pagamento e o botão "Pagar" (também na barra do telemóvel) só aparecem no passo 3. No passo 1 e no passo 2, a barra do telemóvel mostra o total e "Continuar".
- [ ] **Step 6: Erros do servidor.** No `showFirstError`, um erro em `name`, `phone`, `nif`, `line1`, `line2`, `postal_code`, `city`, `delivery` ou `contact_preference` faz `go(2)` antes de focar. Um erro em `email` faz `go(1)`.
- [ ] **Step 7: Portões do frontend e a suite Unit** (`StoreTranslationKeysTest`, `DesignTokensTest`): `npm run lint:check ; npm run format:check ; npm run types:check ; npm run build` e `php artisan test --testsuite=Unit`. Esperado: tudo verde.
- [ ] **Step 8: Ver no browser.** Numa cópia descartável da BD, como diz a memória "Ver a montra localmente", com a loja aberta, a automação ligada e um produto no carrinho, confirmar:
  - o passo 1 grava;
  - recarregar abre no passo 2;
  - "Voltar" no browser recua um passo;
  - o passo 2 recusa um código postal mal escrito;
  - o passo 3 paga com o Stripe de teste;
  - um erro do servidor no telefone leva de volta ao passo 2.
  - Tirar uma captura de cada passo.
- [ ] **Step 9:** Commit `feat: finalizar em três passos`.

---

### Task 5: Família `reminder`, aval no gate e "não quero mais lembretes"

**Files:**
- Modify: `app/Email/EmailFamily.php` (`REMINDER = 'reminder'`, em `ALL`)
- Modify: `app/Email/OutboxGate.php:38-64`, `app/Email/Suppressions.php` (`blocking()` L124 e o `erasedAt` novo)
- Create: `app/Email/ReminderPermission.php`
- Modify: `app/Automations/OptOutLink.php:33-85`, `app/Email/Tracking/TrackedLinks.php:33` (o `FAMILIES` passa a incluir `REMINDER`)
- Create: `app/Http/Controllers/Store/ReminderOptOutController.php` e a sua página `resources/js/pages/store/reminders-unsubscribe.tsx`
- Modify: `routes/store.php` (junto das rotas de sair, L260–304), `lang/*/store.php`
- Modify: `resources/js/types/marketing.ts:143` (`EMAIL_FAMILIES`, com o rótulo "Lembrete"), `resources/js/pages/admin/automacoes/index.tsx:62-65`
- Test: `tests/Feature/Email/OutboxGateTest.php`, `tests/Feature/Email/SuppressionsTest.php`, `tests/Feature/Email/ReminderOptOutTest.php`

**Interfaces:**
- Consumes: `CartEmail::consentFor`, `ReminderOptOut`, `CartReminderSwitch::enabled()`, `AutomationRun` (pelo `outbound_emails.automation_run_id`).
- Produces:
  - `EmailFamily::REMINDER`.
  - `ReminderPermission::allows(string $email, ?AutomationRun $run): bool`. É verdadeiro quando:
    - não há `ReminderOptOut::blocks($email)`;
    - e há uma de duas coisas: (a) o sujeito da corrida (um carrinho, ou o carrinho de um checkout) tem `consentFor($cart, $email)` e, se o email foi apagado (`Suppressions::erasedAt`), o consentimento é `verified` e posterior a isso; ou (b) o interruptor está ligado, não há `erasure`, e `CartEmail::refused($cart, $email)` é falso.
  - `Suppressions::erasedAt(string $email): ?CarbonImmutable`.
  - Na `blocking(REMINDER)` entram `hard_bounce`, `complaint` e `manual`, mas não `erasure`, que fica com a `ReminderPermission`.
  - `GateDecision::REASON_NO_CONSENT`, já existente, quando a `ReminderPermission` recusa.
  - O `PACED` do gate passa a `[MARKETING, CUSTOMER, REMINDER]`.
  - `OptOutLink::forReminder(AutomationRun $run, ?string $locale = null): string`, com `SignedMailUrl::make('store.reminders.unsubscribe', ['run' => $run->id], $locale)`. O `for()` devolve null para `REMINDER`, e o `requiredFor()` usa o `forReminder` quando `$run->family === REMINDER`.
  - As rotas `GET/POST lembretes/sair/{run}`, com os nomes `store.reminders.unsubscribe` e `store.reminders.unsubscribe.store`, o mesmo middleware das outras rotas de sair (`signed:relative`, sem `PreventRequestForgery` no POST, `SetStoreLocale::FALLS_BACK`). O `store` chama `ReminderOptOut::add($run->email)`.

- [ ] **Step 1: Escrever os testes que falham.**
  - **OutboxGateTest:**
    - `test_reminder_sem_aval_salta_sem_consentimento`;
    - `test_reminder_com_consentimento_do_carrinho_sai`;
    - `test_reminder_respeita_as_horas_de_silencio_e_o_limite` (partilha o limite com `customer`);
    - `test_reminder_bloqueado_por_nao_quero_mais_lembretes`;
    - `test_reminder_com_interruptor_e_sem_recusa_sai`;
    - `test_reminder_com_interruptor_e_recusa_salta`;
    - `test_reminder_apagado_volta_so_com_consentimento_provado_posterior` (um posterior sem `verified` continua a saltar).
  - **SuppressionsTest:** acrescentar `EmailFamily::REMINDER => $reason !== EmailSuppression::REASON_ERASURE` ao `match` do teste que percorre as famílias.
  - **ReminderOptOutTest:**
    - `test_o_link_assinado_mostra_a_pagina`;
    - `test_confirmar_bloqueia_so_lembretes` (um email `customer` ao mesmo endereço continua a passar no gate);
    - `test_sem_assinatura_da_403`;
    - `test_requiredFor_de_um_reminder_da_o_link_de_lembretes`.
- [ ] **Step 2:** Correr: FAIL.
- [ ] **Step 3:** Implementar. Correr `grep -rn "EmailFamily::ALL\|EMAIL_FAMILIES" app resources/js` e confirmar que cada uso aceita a família nova: `MarketingStats`, `MarketingOverviewTool`, `SentEmails` e as páginas de admin. As famílias que a página de automações mostra passam a ser três.
- [ ] **Step 4:** Correr os três ficheiros, mais `tests/Feature/Admin/AutomationAdminTest.php` e `tests/Feature/Mcp/AutomationToolsTest.php`: PASS. Os dois últimos esperam a lista das famílias, que se atualiza.
- [ ] **Step 5:** Commit `feat: familia de email dos lembretes com aval proprio`.

---

### Task 6: As automações escolhem a família nova

**Files:**
- Modify: `app/Automations/Concerns/FamilyByLegalBase.php`
- Modify: `app/Automations/AbandonedCartAutomation.php` (`due` L80–120, `stillApplies`, `mail`, e o novo `hasNewerCartForEmail`)
- Modify: `app/Automations/AbandonedPaymentAutomation.php` (`due` L81–110 e `stillApplies`)
- Modify: `app/Mail/AbandonedCartMail.php` (`User $user` passa a `?User $user`, com saudação sem nome), `app/Automations/Automations.php` (no `localeOf` de um `'cart'` sem utilizador, o `reminderConsent?->locale`)
- Test: `tests/Feature/Automations/AbandonedCartTest.php`, `tests/Feature/Automations/AbandonedPaymentTest.php`

**Interfaces:**
- Consumes: `CartEmail::consentFor`, `ReminderPermission`, `CartReminderSwitch::enabled()` e `EmailFamily::REMINDER`.
- Produces:
  - `FamilyByLegalBase::families()` devolve `[CUSTOMER, MARKETING, REMINDER]`, e o `topicFor(REMINDER)` é null.
  - `familyFor(string $email, ?Cart $cart = null): ?string`, por esta ordem:
    1. inscrição sem "lembretes" → null;
    2. recusou ofertas (`users.marketing_opt_out_at` de uma conta com esse email, ou o `checkouts.marketing_opt_out = true` mais recente desse email) → null;
    3. `ReminderOptOut::blocks` → null;
    4. `CustomerBase::includes` → `CUSTOMER`;
    5. inscrito com "lembretes" → `MARKETING`;
    6. `$cart` e `ReminderPermission::allows($email, null)` avaliada pelo carrinho → `REMINDER`;
    7. senão null.
  - O passo 6 recebe o carrinho diretamente: o `ReminderPermission` ganha `allowsForCart(string $email, Cart $cart): bool`, que o `allows()` usa por dentro.

- [ ] **Step 1: Escrever os testes que falham** (com os helpers que já existem, `cart()`, `customer()` e `deliver()`; um carrinho de visitante leva `email`/`email_at` e, quando é preciso, um `CartEmail::remember` real):
  - **AbandonedCartTest:**
    - `test_visitante_que_marcou_a_caixa_recebe_um_lembrete`: a família é `reminder`, e o `Mail::assertSent` dá `AbandonedCartMail` com o link `lembretes/sair/`.
    - `test_visitante_sem_caixa_fica_no_base`.
    - `test_visitante_sem_caixa_com_interruptor_recebe`.
    - `test_visitante_que_recusou_com_interruptor_nao_recebe`.
    - `test_cliente_da_base_que_saiu_no_passo_dois_recebe_como_customer`: um carrinho sem `user_id` com o email de um cliente da base.
    - `test_um_so_lembrete_por_compra` (Review Focus 1): o mesmo email em dois carrinhos, um deles em maiúsculas, dá uma corrida.
    - `test_pagou_depois_nao_recebe` e `test_ficou_a_pagar_no_multibanco_nao_recebe` (Review Focus 4).
    - `test_houve_checkout_fica_para_o_pagamento_abandonado`.
    - `test_desmarcou_depois_de_agendar_salta_ao_sair`: com `withdrawn`, o `stillApplies` ou o gate deixam a linha em `skipped`.
    - `test_email_expirado_ao_fim_de_30_dias_nao_sai`.
  - **AbandonedPaymentTest:**
    - `test_checkout_de_visitante_com_caixa_sai_como_reminder`: o checkout tem `cart_id` com consentimento do mesmo email.
    - `test_checkout_com_outro_email_que_o_da_caixa_fica_no_base`.
  - Os testes atuais destes dois ficheiros continuam verdes sem mudanças.
- [ ] **Step 2:** Correr: FAIL.
- [ ] **Step 3: Implementar.**
  - O `due()` do carrinho junta aos carrinhos com `user_id` os de visitante: `whereNull('user_id')->whereNotNull('email')`, na mesma janela de 24 a 72 h. Ordena tudo junto do mais recente para o mais antigo, para que o "um por email" valha entre os dois tipos.
  - Para um visitante, o `boughtSince` faz-se só pelo email.
  - O `stillApplies` de um visitante exige que `carts.email` seja igual a `run->email`.
- [ ] **Step 4:** Correr os dois ficheiros, mais `AutomationsTest` e `AutomationSenderTest`: PASS.
- [ ] **Step 5:** Commit `feat: lembrete do carrinho tambem para quem deu o email no finalizar`.

---

### Task 7: Interruptor "Lembrete a quem não recusou"

**Files:**
- Modify: `app/Marketing/CartReminderSwitch.php` (criado na Task 3: acrescentar `enable()` e `disable()`, com o padrão do `ViewTracking`)
- Modify: `app/Http/Controllers/Admin/Marketing/DashboardController.php` (método `cartReminder` e a prop `cartReminderWithoutConsent` no `index`), `routes/web.php:201-207`
- Modify: `resources/js/pages/admin/marketing/painel.tsx` (o `CartReminderSwitch` a seguir ao `ViewTrackingSwitch`, L104)
- Modify: `app/Mcp/Tools/Read/AutomationsListTool.php` (`'cart_reminder_without_consent' => bool`)
- Test: `tests/Feature/Marketing/CartReminderSwitchTest.php`, `tests/Feature/Mcp/AutomationToolsTest.php`

**Interfaces:**
- Produces:
  - `CartReminderSwitch::KEY = 'marketing.cart_reminder_without_consent'`, com `enabled(): bool` (falso por omissão), `enable(): void` e `disable(): void`.
  - A rota `POST admin/marketing/lembretes` (`marketing.cart-reminder`), com os middlewares `['owner', 'password.confirm', 'throttle:10,1']`, que valida `enabled: required|boolean`.
  - O painel tem o título "Lembrete a quem não recusou" e a descrição "Ligar só com parecer jurídico. Trata o lembrete como mensagem de serviço."
    - Texto com o interruptor ligado: "O lembrete vai a quem deu o email e não recusou. A caixa do finalizar passa a ser de recusa."
    - Texto com ele desligado: "O lembrete só vai a quem marcou a caixa, a clientes e a inscritos."
- [ ] **Step 1: Escrever os testes que falham:**
  - `test_so_o_dono_muda_e_pede_a_palavra_passe`: o mesmo padrão do `ViewTrackingTest` L68;
  - `test_nasce_desligado`;
  - `test_o_mcp_mostra_o_estado`.
- [ ] **Step 2:** Correr: FAIL.
- [ ] **Step 3:** Implementar. As toasts são "Lembrete a quem não recusou ligado." e "… desligado."
- [ ] **Step 4:** Correr os testes, `MarketingDashboardTest` e `npm run types:check`: PASS.
- [ ] **Step 5:** Commit `feat: interruptor do lembrete a quem nao recusou`.

---

### Task 8: Backoffice — carrinhos com email e pedidos RGPD por email

**Files:**
- Modify: `app/Shop/AbandonedRow.php` (campo novo `public ?string $consent`: `'granted'|'none'|'refused'|null`), `app/Shop/AbandonedCarts.php` (o `anonymousCarts` L402, o email da linha, o `anonymousCount` L127)
- Modify: `app/Http/Controllers/Admin/AbandonedCartController.php` (`present()`), `resources/js/pages/admin/carrinhos/index.tsx` (a coluna "Quem" e o cartão "Sem email")
- Modify: `app/Marketing/ContactPrivacy.php` (`export` L79 e `erase` L322)
- Create: `app/Http/Controllers/Admin/PrivacyRequestController.php`
- Modify: `routes/web.php:248-258`, a página de Clientes (`resources/js/pages/admin/clientes/index.tsx`) com o cartão "Pedido RGPD por email"
- Test: `tests/Feature/Shop/AbandonedCartsTest.php`, `tests/Feature/Admin/AbandonedCartPageTest.php`, `tests/Feature/Marketing/ContactPrivacyTest.php`, `tests/Feature/Admin/PrivacyRequestTest.php`

**Interfaces:**
- Produces:
  - O `AbandonedRow::$consent`. Uma linha `cart` sem utilizador usa o `carts.email`.
  - O `anonymousCount` conta só as linhas sem email.
  - No `export`, as chaves novas `carts` (uma lista de `{email_at, lines, consent}`) e `reminder_consents` (uma lista de `{action, text_version, locale, created_at}`).
  - O `erase` também:
    - anula `carts.email`, `email_at` e `reminder_consent_id` desse email;
    - apaga as `cart_reminder_consents`;
    - apaga o `reminder_opt_outs` desse hash, porque a `erasure` já bloqueia.
  - As rotas `POST admin/clientes/rgpd/exportar` (`admin.clientes.privacy.export`) e `POST admin/clientes/rgpd/apagar` (`admin.clientes.privacy.erase`):
    - ambas dentro de `['owner', 'password.confirm']`;
    - o email vai no corpo, nunca no URL;
    - o exportar devolve o mesmo ficheiro JSON do `ContactController::export`;
    - o apagar chama `ContactPrivacy::erase`;
    - nenhuma das duas exige que o email seja um Contacto.
- [ ] **Step 1: Escrever os testes que falham:**
  - `test_carrinho_com_email_aparece_com_o_estado_do_consentimento` (granted, none, refused);
  - `test_sem_email_conta_no_cartao_sem_email`;
  - `test_export_inclui_carrinhos_e_provas`;
  - `test_erase_limpa_o_email_do_carrinho_e_as_provas`;
  - `test_pedido_rgpd_por_email_que_nao_e_contacto` (exporta e apaga);
  - `test_pedido_rgpd_so_o_dono_com_palavra_passe`;
  - `test_o_email_nunca_vai_no_url`: as rotas são POST.
- [ ] **Step 2:** Correr: FAIL.
- [ ] **Step 3:** Implementar. Na coluna "Quem", quando há email: "Visitante · com caixa", "Visitante · sem caixa" ou "Visitante · recusou". O `reminderText` não muda.
- [ ] **Step 4:** Correr os quatro ficheiros e `npm run types:check`: PASS.
- [ ] **Step 5:** Commit `feat: carrinhos com email no backoffice e pedidos rgpd por email`.

---

### Task 9: Política de privacidade, notas de deploy e portões finais

**Files:**
- Modify: `docs/paginas-legais-rascunho.md`:
  - "Quando compras" (L132–134): o email pedido no 1.º passo;
  - "Para que os usamos" (L160–180): o lembrete com a caixa;
  - "Durante quanto tempo" (L194–197): "Email dado no finalizar: 30 dias se não houver compra" e "Prova do pedido de lembrete: 3 anos";
  - um comentário HTML a seguir ao de L255–258, com o parágrafo da rota (b).
- Regenerar: `docs/paginas-legais/legal-{pt,es,en,fr}.json` e `docs/paginas-legais-para-colar.html` com `node docs/paginas-legais/legal-to-html.mjs …`, para cada língua, como o script descreve. O texto es/en/fr acompanha o pt.
- Modify: `docs/superpowers/specs/2026-12-15-checkout-passos-lembrete-design.md`: a ajuda do email é texto visível, não tooltip.
- Create: `docs/superpowers/plans/2026-12-15-checkout-passos-lembrete-deploy.md`, com:
  - o `migrate` (colunas e 2 tabelas, só aditivo);
  - publicar a política antes de ligar a automação;
  - o interruptor desligado até haver parecer;
  - o texto da caixa ainda por escolher pelo dono;
  - se o texto mudar, subir o `CartReminderConsent::TEXT_VERSION`.

- [ ] **Step 1:** Editar o rascunho e regenerar. Confirmar com `git diff --stat` que os 4 JSON e o HTML mudaram.
- [ ] **Step 2:** Escrever as notas de deploy e corrigir o desenho.
- [ ] **Step 3:** Correr os portões completos, um de cada vez:
  - pint, phpstan, Unit;
  - a suite Feature em background para `storage\logs\final.txt`;
  - lint, format, types e build.
  - Esperado: tudo verde. A contagem da Feature tem de ser igual à da Task 0 mais os testes novos.
- [ ] **Step 4:** Commit `docs: privacidade e notas de deploy do checkout em passos`.
