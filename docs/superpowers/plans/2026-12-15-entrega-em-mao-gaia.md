# Entrega em mão em Gaia — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** quem compra na montra com morada de Gaia escolhe entrega em mão grátis, a combinar, com o contacto preferido; se a entrega falhar, o dono propõe envio por CTT pago pelo cliente.

**Architecture:** uma regra de zona (`App\Shop\HandDelivery`) sobre um grupo novo do `StoreSettings`; a forma de entrega entra no `CartQuoter` (portes 0) e é validada no `CheckoutService`, viaja no `checkouts` e fica na encomenda (`delivery_method`, `contact_preference`). A proposta de envio por CTT é uma tabela nova com link público próprio (`/portes/{token}`) e um terceiro tipo de sessão do Stripe no `StripeEvents`.

**Tech Stack:** Laravel 13.45, Inertia + React/TypeScript, SQLite, Stripe por HTTP (`StripeClient`, sem SDK), PHPUnit com `FakesStripe`.

**Spec:** `docs/superpowers/specs/2026-12-15-entrega-em-mao-gaia-design.md` — lê-o antes de começar; este plano argumenta a partir dele.

## Global Constraints

- Migrações só aditivas: colunas `nullable`, sem `constrained()` em tabelas povoadas; conferir com `php artisan migrate --pretend`.
- Portes e totais sempre do servidor; o browser só manda `delivery`, `contact_preference` e `expected_total_cents`.
- Um GET nunca cria nada (nem sessão no Stripe).
- A opção nasce desligada: `store.hand_delivery.enabled = false` sem nada gravado.
- O código decide por `delivery_method` (`'hand'`), nunca por `shipping_method_name`.
- `shipping_method_name` de uma entrega em mão: `Entrega em mão — Gaia`; depois de pagos os portes: `CTT`.
- Valor da proposta de CTT: `config('shop.shipping.national_cents')` no momento da proposta, congelado; cobra-se sempre, mesmo acima de 25 €.
- Textos do cliente em pt, es, en, fr — nenhuma chave nova em falta. Backoffice só em português.
- PHP corre-se no PowerShell (Herd). Não correr `composer test` (excede o timeout): correr `php artisan test --filter=…`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, `npm run lint:check`, `npm run types:check`, `npm run build`. Onde as tarefas dizem `npm run lint`, correr estes três.
- Commits acabam com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Sem push, sem merge no `main` (merge é deploy).

## Review Focus

1. Código postal escrito com espaços ou sem hífen (`4400 123`, `4400123`) no `/finalizar` — a página não mostra a opção de mão (o helper TS só aceita `^\d{4}-\d{3}$`) e o "Pagar" recusa pelo formato, sem cobrar nada. Teste PHP em Task 3 (`test_a_badly_written_gaia_code_is_refused_not_charged`) e verificação no browser em Task 4, Step 5 (o projeto não tem testes de JS).
2. O dono desliga a opção (ou retira um código da lista) enquanto um cliente tem o `/finalizar` aberto com a mão escolhida — o "Pagar" recusa com o erro do campo `delivery`, não cobra o correio às escondidas. Teste em Task 3.
3. Cliente paga a proposta de CTT depois de o dono já ter marcado a encomenda como entregue — nada muda na encomenda, fica nota "reembolsa". Teste em Task 8.
4. Reembolso dos portes no Stripe (o PaymentIntent da proposta, não o da encomenda) — fica nota na encomenda, o estado de pagamento da encomenda não muda. Teste em Task 8.
5. Encomenda de entrega em mão anonimizada (`orders:anonymize-old`) ou apagada a pedido — `contact_preference` também sai. Teste em Task 2.

---

### Task 1: Zona de entrega em mão nas Definições

**Files:**
- Create: `app/Shop/HandDelivery.php`
- Modify: `app/Services/StoreSettings.php` (constante, leitura, `toForm`, `fromForm`)
- Modify: `app/Http/Requests/Setting/UpdateStoreSettingsRequest.php`
- Modify: `resources/js/pages/admin/definicoes/estado.tsx` (+ o tipo do form, onde estiver o de `offers`)
- Test: `tests/Feature/Shop/HandDeliveryTest.php`, e o teste existente das Definições → Estado (procurar por `section' => 'estado'` em `tests/Feature`)

**Interfaces:**
- Produces:
  - `StoreSettings::KEY_HAND_DELIVERY = 'store.hand_delivery'`
  - `StoreSettings::HAND_DELIVERY_DEFAULT_POSTAL_CODES` (`list<string>`)
  - `StoreSettings::handDelivery(): array{enabled: bool, postal_codes: list<string>}`; `toForm()` ganha a chave `hand_delivery` com essa forma; `fromForm()` só a grava quando o form traz `hand_delivery` (como `offers`).
  - `final class HandDelivery` (injetável): `available(): bool` (ligada **e** a montra vende para quem pede — o mesmo critério que já decide se o carrinho deixa comprar com `shopMode` `on`/`staff`; reutilizar essa verificação, não duplicar), `covers(string $postalCode): bool`, `postalCodes(): list<string>`.

- [ ] **Step 1: Confirmar a lista de Gaia.** Procurar nos dados públicos dos CTT os códigos de 4 dígitos do concelho de Vila Nova de Gaia e se `4415`/`4430` (ou outros) também servem Gondomar. Sem descarregar ficheiros: se não se conseguir confirmar, a lista por omissão fica só com os inequívocos e deixa-se nota no commit para o dono (passo 2 do pós-deploy). Resultado: a constante `HAND_DELIVERY_DEFAULT_POSTAL_CODES`. Nunca incluir `4420`, `4425`, `4435`.

- [ ] **Step 2: Testes que falham** em `HandDeliveryTest`:
  - `test_it_is_off_until_the_owner_turns_it_on` — sem nada gravado, `available()` é `false` e `postalCodes()` é a lista por omissão.
  - `test_a_four_digit_code_covers_every_address_in_it` — lista `['4400']`: `covers('4400-123')` e `covers('4400-999')` verdadeiros; `covers('4420-001')` falso.
  - `test_a_seven_digit_code_covers_only_itself` — lista `['4430-001']`: `covers('4430-001')` verdadeiro, `covers('4430-002')` falso.
  - `test_it_needs_the_shop_selling` — ligada com `KEY_SHOP = 'off'` → `available()` falso; `'on'` → verdadeiro.
  E no teste das Definições → Estado:
  - `test_the_owner_saves_hand_delivery` — POST com `hand_delivery: {enabled: true, postal_codes: ['4400', '4405', '4400']}` grava `['4400', '4405']` (repetidos juntos).
  - `test_bad_postal_codes_are_refused` — `'4400-12'` e `'abcd'` → erro em `hand_delivery.postal_codes.0`/`.1`.
  - `test_enabled_with_an_empty_list_is_refused` — `enabled: true, postal_codes: []` → erro em `hand_delivery.postal_codes`.

- [ ] **Step 3: Correr e ver falhar.** `php artisan test --filter=HandDeliveryTest` → FAIL (classe não existe).

- [ ] **Step 4: Implementar** `HandDelivery`, o grupo no `StoreSettings` e as regras no `UpdateStoreSettingsRequest`: `hand_delivery` nullable array; `hand_delivery.enabled` `required_with:hand_delivery|boolean`; `hand_delivery.postal_codes` `array` e `required_if:hand_delivery.enabled,true|min:1` quando ligada; `hand_delivery.postal_codes.*` `regex:/^\d{4}(-\d{3})?$/`. Em `estado.tsx`, um cartão "Entrega em mão" com o interruptor e um campo de texto com os códigos (um por linha ou separados por vírgulas, transformado em lista no submit) e a nota "Só aparece a quem compra com uma morada destes códigos postais."

- [ ] **Step 5: Correr e ver passar.** `php artisan test --filter=HandDeliveryTest` e o teste das Definições → PASS. `npm run lint`.

- [ ] **Step 6: Commit** — `feat: zona de entrega em mão nas Definições`.

---

### Task 2: Colunas da forma de entrega e conta com portes 0

**Files:**
- Create: `database/migrations/2026_12_15_000010_add_delivery_method_to_checkouts_and_orders.php`
- Modify: `app/Models/Order.php`, `app/Models/Checkout.php` (fillable / `@property`)
- Modify: `app/Shop/CartQuoter.php`
- Modify: `app/Console/Commands/AnonymizeOldOrdersCommand.php:72-83`, `app/Marketing/ContactPrivacy.php` (`erase`, onde apaga o telefone das encomendas)
- Test: `tests/Feature/Shop/CartQuoterTest.php`, o teste existente do `AnonymizeOldOrdersCommand` e do `ContactPrivacy::erase`

**Interfaces:**
- Produces:
  - Colunas: `checkouts.delivery_method` string(10) nullable; `orders.delivery_method` string(10) nullable; `orders.contact_preference` string(10) nullable.
  - `Order::DELIVERY_HAND = 'hand'`, `Order::DELIVERY_POST = 'post'`, `Order::CONTACT_PREFERENCES = ['phone', 'whatsapp', 'email']`, `Order::isHandDelivery(): bool` (`delivery_method === 'hand'`).
  - `CartQuoter::quote(Cart $cart, ?string $email = null, string $delivery = Order::DELIVERY_POST): Quote` — com `'hand'`, `shippingCents = 0` e `freeShippingLeftCents = 0`. Não valida a zona.

- [ ] **Step 1: Testes que falham** em `CartQuoterTest`:
  - `test_hand_delivery_has_no_shipping` — carrinho de 12,00 €: `quote($cart, null, 'hand')` → `shippingCents === 0`, `totalCents === 1200`, `freeShippingLeftCents === 0`.
  - `test_post_is_unchanged` — o mesmo carrinho sem terceiro argumento → `shippingCents === 450`, `totalCents === 1650`.
  E no teste da anonimização/apagamento: uma encomenda com `contact_preference = 'whatsapp'` fica com `null`.

- [ ] **Step 2: Correr e ver falhar.** `php artisan test --filter=CartQuoterTest`.

- [ ] **Step 3: Migração** (só `Schema::table(...)->string(...)->nullable()`), modelos, `CartQuoter` (passa `0` ao `OrderTotalsCalculator::calculate` como portes explícitos quando `'hand'`), e `contact_preference => null` nos dois sítios de apagar dados.

- [ ] **Step 4: Conferir a migração.** `php artisan migrate --pretend` → só `alter table ... add column`, nenhum `create table "__temp__`.

- [ ] **Step 5: Correr e ver passar** os testes do Step 1.

- [ ] **Step 6: Commit** — `feat: forma de entrega nas compras e encomendas, portes 0 na mão`.

---

### Task 3: "Pagar" com entrega em mão e encomenda que nasce dela

**Files:**
- Modify: `app/Http/Requests/Shop/StartCheckoutRequest.php`
- Modify: `app/Http/Controllers/Store/CheckoutController.php` (`pay`)
- Modify: `app/Shop/CheckoutService.php` (`start`, `startLocked`, `reserve`)
- Modify: `app/Shop/CheckoutCompletion.php` (`create`, ~linha 120)
- Modify: `app/Services/OrderService.php` (`createFromStore` aceita as duas chaves novas)
- Test: `tests/Feature/Shop/CheckoutTest.php`, `tests/Feature/Shop/CheckoutWebhookTest.php`

**Interfaces:**
- Consumes: `HandDelivery` (Task 1), `CartQuoter::quote(..., $delivery)` e `Order::DELIVERY_*` (Task 2).
- Produces:
  - `StartCheckoutRequest::delivery(): string` (`'post'` quando ausente) e `contactPreference(): ?string`. Regras: `delivery` `nullable|in:post,hand`; `contact_preference` `required_if:delivery,hand|nullable|in:phone,whatsapp,email`.
  - `CheckoutService::start(...)` ganha, no fim, `string $delivery = Order::DELIVERY_POST, ?string $contactPreference = null`, passados até `reserve`.
  - Em `reserve`, antes de cotar: com `'hand'` e (`! available()` ou `! covers($address['postal_code'])`) → `ValidationException` no campo `delivery` com `trans('store.checkout.errors.hand_delivery')`. A cotação usa `$delivery`. O `Checkout` grava `delivery_method` e, em `customer`, `contact_preference`.
  - A encomenda (`CheckoutCompletion::create` → `createFromStore`) recebe `delivery_method`, `contact_preference`, e com `'hand'` `shipping_method_name = 'Entrega em mão — Gaia'`.
  - Chave nova `store.checkout.errors.hand_delivery` (pt/es/en/fr): "A entrega em mão só está disponível para moradas em Gaia."

- [ ] **Step 1: Testes que falham** em `CheckoutTest` (opção ligada com lista `['4400']` no `setUp` dos testes novos):
  - `test_hand_delivery_in_gaia_pays_without_shipping` — `cartWith(1000, 1)`, `postal_code '4400-123'`, `delivery 'hand'`, `contact_preference 'whatsapp'`, `expected_total_cents 1000` → redirect para o Stripe; `Checkout` com `delivery_method 'hand'`, `shipping_cents 0`, `customer['contact_preference'] 'whatsapp'`; a sessão do Stripe sem `shipping_options`.
  - `test_a_badly_written_gaia_code_is_refused_not_charged` — `postal_code '4400 123'`, `delivery 'hand'` → erro em `postal_code`, nenhum `Checkout`. (Review Focus 1)
  - `test_the_owner_switching_it_off_mid_checkout_refuses_hand` — cliente abriu com a opção ligada, o dono desliga, o "Pagar" com `'hand'` → erro em `delivery`, nenhum `Checkout`. (Review Focus 2)
  - `test_hand_delivery_outside_gaia_is_refused` — `postal_code '1000-001'`, `delivery 'hand'` → erro em `delivery`, nenhum `Checkout`, nenhuma chamada ao Stripe.
  - `test_hand_delivery_switched_off_is_refused` — opção desligada → erro em `delivery`.
  - `test_hand_delivery_needs_a_contact_preference` — sem `contact_preference` → erro nesse campo.
  - `test_a_hand_total_with_post_chosen_is_refused` — `delivery 'post'` com `expected_total_cents` sem portes → erro `cart` (`total_changed`), como hoje.
  - `test_an_old_page_without_delivery_still_pays_by_post` — sem `delivery` → `delivery_method` `null`/`'post'`, portes como hoje.
  Em `CheckoutWebhookTest`:
  - `test_a_hand_delivery_purchase_becomes_a_hand_delivery_order` — encomenda com `delivery_method 'hand'`, `contact_preference 'whatsapp'`, `shipping_cents 0`, `shipping_method_name 'Entrega em mão — Gaia'`.

- [ ] **Step 2: Correr e ver falhar.** `php artisan test --filter="CheckoutTest|CheckoutWebhookTest"`.

- [ ] **Step 3: Implementar** o pedido, a passagem pelo controlador e pelo serviço, e a cópia para a encomenda.

- [ ] **Step 4: Correr e ver passar** — os novos e todos os existentes de `tests/Feature/Shop` e `tests/Feature/Stripe`.

- [ ] **Step 5: Commit** — `feat: pagar com entrega em mão em Gaia`.

---

### Task 4: A escolha no `/finalizar` e o aviso no carrinho

**Files:**
- Modify: `app/Http/Controllers/Store/CheckoutController.php` (`show`: prop `handDelivery`)
- Modify: `app/Http/Controllers/Store/CartController.php` (prop `handDeliveryOn`)
- Modify: `resources/js/pages/store/checkout.tsx`, `resources/js/pages/store/cart.tsx`, `resources/js/types/shop.ts`
- Create: `resources/js/lib/hand-delivery.ts`
- Modify: `lang/{pt,es,en,fr}/store.php` (`checkout.delivery.*`, `cart.hand_delivery_hint`)
- Test: `tests/Feature/Shop/CheckoutTest.php`, `tests/Feature/Shop/CartTest.php`

**Interfaces:**
- Consumes: `HandDelivery` (Task 1); os campos do pedido (Task 3).
- Produces:
  - Prop `handDelivery: null | { postalCodes: string[], shippingCents: number }` no `/finalizar` (`null` quando `! available()`); `shippingCents` é o valor do correio para o texto "Se não conseguirmos combinar… :amount".
  - Prop `handDeliveryOn: boolean` no `/carrinho`.
  - `coversPostalCode(postalCode: string, list: string[]): boolean` em `hand-delivery.ts` — só aceita `^\d{4}-\d{3}$`; mesma regra de 4/7 dígitos do PHP.
- Textos (pt; traduzir para es/en/fr): `checkout.delivery.title` "Entrega"; `hand` "Entrega em mão em Gaia — grátis"; `hand_when` "O dia e a hora combinamos contigo depois da compra."; `hand_fallback` "Se não conseguirmos combinar, podes recebê-la pelos CTT pagando :amount de portes."; `contact_question` "Como preferes que te contactemos?"; `contact.phone` "Telefone"; `contact.whatsapp` "WhatsApp"; `contact.email` "Email"; `post` "Envio por correio"; `summary_hand` "Entrega em mão — grátis"; `cart.hand_delivery_hint` "Em Gaia? A entrega em mão é grátis — escolhes no passo seguinte."

- [ ] **Step 1: Testes que falham:**
  - `CheckoutTest::test_the_page_offers_hand_delivery_only_when_on` — desligada → `handDelivery` `null`; ligada com `['4400']` → `handDelivery.postalCodes == ['4400']`, `handDelivery.shippingCents == 450`.
  - `CartTest::test_the_cart_mentions_hand_delivery_when_on` — `handDeliveryOn` segue o `available()`.

- [ ] **Step 2: Correr e ver falhar.**

- [ ] **Step 3: Implementar** as props e a UI: a escolha só aparece quando `coversPostalCode(data.postal_code, handDelivery.postalCodes)`; aparece com `'hand'` marcado; o contacto não vem marcado e é obrigatório para submeter; se o código deixa de cobrir, volta a `'post'` e limpa o contacto; o resumo e o `expected_total_cents` usam `cart.totalCents - cart.shippingCents` com `'hand'`. No carrinho, a linha discreta quando `handDeliveryOn && cart.shippingCents > 0`.

- [ ] **Step 4: Correr e ver passar.** `php artisan test --filter="CheckoutTest|CartTest"`, `npm run lint`, `npm run build`. Conferir que `lang/{es,en,fr}/store.php` têm as mesmas chaves novas que `pt` (o teste de traduções do projeto, se existir; senão `php artisan` + diff de chaves).

- [ ] **Step 5: Verificar no browser** (ver `ver-a-montra-localmente`: cópia descartável da BD + `artisan serve --no-reload`): com a opção ligada, `4400-123` mostra a escolha; `1000-001` não; o total muda ao escolher. Capturar ecrã.

- [ ] **Step 6: Commit** — `feat: escolha da entrega em mão no finalizar e aviso no carrinho`.

---

### Task 5: O que o cliente vê depois de pagar, e os estados

**Files:**
- Modify: `app/Http/Controllers/Store/PurchaseController.php`, `resources/js/pages/store/purchase.tsx`
- Modify: `resources/views/mail/orders/confirmation.blade.php` (linha dos portes e `ship_to`)
- Modify: `app/Http/Controllers/Store/CustomerAccountController.php`, `resources/js/pages/store/account/index.tsx`, `resources/js/pages/store/account/order.tsx`
- Modify: `resources/views/mail/orders/payment-received.blade.php`, `in-production.blade.php` — só se mencionarem envio/seguimento
- Modify: `app/Listeners/SendOrderShippedMail.php`, `app/Services/OrderService.php` (`transition`, ~linha 555)
- Modify: `lang/{pt,es,en,fr}/store.php`, `lang/{pt,es,en,fr}/emails.php`
- Test: `tests/Feature/Shop/PurchasePageTest.php`, `tests/Feature/Email/Templates/OrderMailTemplatesTest.php`, `tests/Feature/Admin/OrderTransitionTest.php`, o teste da conta (`tests/Feature/Store/*Account*`)

**Interfaces:**
- Consumes: `Order::isHandDelivery()`, `contact_preference` (Task 2).
- Produces:
  - Props `delivery: 'hand' | 'post'` e `contactPreference: ?string` na `/compra` e na encomenda da conta.
  - `emails.orders.confirmation.hand_delivery` "Entrega em mão em Gaia — combinamos contigo o dia e a hora por :method." e `emails.orders.confirmation.hand_to` "Entrega em mão em: :postal_code :city"; `store.account.address_hand` "Morada de entrega"; `store.account.status_hand.ready_to_ship` "Pronta a entregar — vamos combinar contigo"; `store.account.status_hand.shipped` "A caminho"; `store.contact_method.{phone,whatsapp,email}` (reaproveitar as da Task 4 se ficarem num grupo comum).
  - Em `OrderService::transition`: com `$to === 'delivered'`, `isHandDelivery()` e `shipped_at === null` → `shipped_at = delivered_at`.
  - `SendOrderShippedMail::handle` devolve sem enviar quando `isHandDelivery()`.

- [ ] **Step 1: Testes que falham:**
  - `PurchasePageTest::test_a_hand_delivery_purchase_says_it_is_arranged` — `delivery 'hand'`, `contactPreference 'whatsapp'` nas props.
  - `OrderMailTemplatesTest::test_the_confirmation_of_a_hand_delivery_says_it_is_arranged` — corpo contém "combinamos contigo o dia e a hora por WhatsApp" e não contém "Portes".
  - `OrderTransitionTest::test_delivering_by_hand_stamps_shipped_at` — `ready_to_ship → delivered` numa entrega em mão: `shipped_at` igual a `delivered_at`.
  - `OrderTransitionTest::test_delivering_a_posted_order_does_not_stamp_shipped_at` — o mesmo salto numa encomenda normal deixa `shipped_at` `null` (comportamento de hoje).
  - `OrderTransitionTest::test_a_hand_delivery_marked_shipped_sends_no_shipped_mail` — `Mail::fake()`, `→ shipped` → `OrderShippedMail` não enviado.
  - Na conta: uma entrega em mão `ready_to_ship` mostra o estado "Pronta a entregar — vamos combinar contigo".

- [ ] **Step 2: Correr e ver falhar.**

- [ ] **Step 3: Implementar.**

- [ ] **Step 4: Correr e ver passar** os novos e `tests/Feature/Email`, `tests/Feature/Automations` (cuidados com a peça / ofertas contam pelo `shipped_at`).

- [ ] **Step 5: Commit** — `feat: entrega em mão na compra, nos emails e na conta do cliente`.

---

### Task 6: Backoffice, painel, Discord e MCP

**Files:**
- Modify: `app/Support/OrderPresenter.php` (`deliveryMethod`, `contactPreference`, `contactLink`)
- Modify: `resources/js/types/order.ts`, `resources/js/pages/admin/encomendas/show.tsx`, `resources/js/pages/admin/encomendas/index.tsx`
- Modify: `app/Http/Controllers/Admin/DashboardController.php` (`todo`), `resources/js/pages/admin/dashboard.tsx`
- Modify: `app/Alerts/OrderAlerts.php` (~linha 126)
- Modify: `app/Mcp/Presenters/OrderPresenter.php` (~linha 93)
- Test: `tests/Feature/Admin/DashboardTest.php` (ou o existente do painel), `tests/Feature/Alerts/OrderAlertsTest.php`, `tests/Feature/Mcp/*Order*Test.php`, `tests/Feature/Admin/OrderShowTest.php` (ou o existente da ficha)

**Interfaces:**
- Consumes: `Order::isHandDelivery()`, `contact_preference` (Task 2).
- Produces:
  - `OrderPresenter` (Support) ganha `deliveryMethod: 'hand'|'post'`, `contactPreference: ?string`, `contactLink: ?string` — `tel:+351…`, `https://wa.me/351…` (só dígitos; prefixar `351` a 9 dígitos), `mailto:…`.
  - `DashboardController::todo()` ganha `handToArrange: int` — encomendas `delivery_method = 'hand'`, `payment_status = 'paid'`, `status` fora de `delivered|cancelled|refunded`, **sem proposta de CTT em aberto** (a condição da proposta entra na Task 7; aqui ainda não existe). Os `toShip`/contador da barra lateral não mudam.
  - Discord: campo "Contacto" com o nome do método quando há `contact_preference`.
  - MCP: `shipping.delivery_method` e `shipping.contact_preference`.

- [ ] **Step 1: Testes que falham:**
  - `test_hand_deliveries_to_arrange_are_counted` — uma paga em mão por entregar, uma entregue, uma de correio → `todo.handToArrange === 1`; `todo.toShip` igual ao de antes.
  - `test_the_order_page_shows_how_to_reach_the_customer` — `contactPreference 'whatsapp'`, telefone `912 345 678` → `contactLink === 'https://wa.me/351912345678'`.
  - `OrderAlertsTest::test_a_hand_delivery_alert_says_how_to_contact` — campo "Contacto: WhatsApp".
  - MCP `order_get` devolve `delivery_method 'hand'`.

- [ ] **Step 2: Correr e ver falhar.**

- [ ] **Step 3: Implementar.** Em `show.tsx`: destaque no topo "Entrega em mão — a combinar" com "Prefere {método}: {contacto}" como link; esconder os campos de seguimento quando `deliveryMethod === 'hand'`. Em `index.tsx`: marca "Em mão". No painel: cartão "Entregas em mão por combinar" que desaparece com 0.

- [ ] **Step 4: Correr e ver passar.** `npm run lint`, `npm run build`. Ver no browser a ficha e o painel; capturar ecrã.

- [ ] **Step 5: Commit** — `feat: entrega em mão no backoffice, no painel e nos avisos`.

---

### Task 7: Propor envio por CTT (backoffice e email)

**Files:**
- Create: `database/migrations/2026_12_15_000020_create_shipping_switch_offers_table.php`
- Create: `app/Models/ShippingSwitchOffer.php`, `database/factories/ShippingSwitchOfferFactory.php`
- Create: `app/Shop/ShippingSwitchOffers.php`
- Create: `app/Mail/ShippingSwitchOfferMail.php`, `resources/views/mail/orders/shipping-switch-offer.blade.php`
- Create: `app/Http/Controllers/Admin/ShippingSwitchOfferController.php`; rotas em `routes/web.php` junto das de encomendas do admin
- Modify: `app/Services/OrderService.php` (`transition`: `delivered`/`cancelled`/`refunded` retiram a proposta aberta)
- Modify: `app/Http/Controllers/Admin/DashboardController.php` (`handToArrange` exclui as com proposta aberta; novo `handWaiting: int`)
- Modify: `app/Support/OrderPresenter.php` (`shippingOffer: null | {status, amountCents, url, offeredAt}`), `resources/js/pages/admin/encomendas/show.tsx`, `resources/js/pages/admin/dashboard.tsx`
- Modify: `lang/{pt,es,en,fr}/emails.php` (`emails.orders.shipping_switch.*`)
- Test: `tests/Feature/Shop/ShippingSwitchOfferTest.php`

**Interfaces:**
- Consumes: `Order::isHandDelivery()` (Task 2).
- Produces:
  - Tabela `shipping_switch_offers`: `id`, `order_id` (unsignedBigInteger + index, sem `constrained()` — segue o padrão das tabelas novas do projeto), `token` string(64) unique, `amount_cents` unsignedInteger, `status` string(10) (`offered|paid|withdrawn`), `stripe_session_id` nullable, `stripe_payment_intent_id` nullable index, `offered_at`, `paid_at` nullable, `withdrawn_at` nullable, timestamps.
  - `ShippingSwitchOffer`: `isOpen(): bool` (`status === 'offered'`), `order(): BelongsTo`; `Order::shippingSwitchOffers(): HasMany`, `Order::openShippingSwitchOffer(): ?ShippingSwitchOffer`.
  - `ShippingSwitchOffers` (serviço): `offer(Order $order, User $by): ShippingSwitchOffer` — lança `RuntimeException` se `! isHandDelivery()`, não paga, já `delivered|cancelled|refunded`, ou já há uma aberta; grava `amount_cents = config('shop.shipping.national_cents')`, nota no histórico, envia `ShippingSwitchOfferMail` (queued, `MailLocale::forOrder`) se houver email. `withdraw(ShippingSwitchOffer $offer, ?User $by): void` — `withdrawn` + nota. `url(ShippingSwitchOffer $offer): string` — `/portes/{token}` no idioma da encomenda (`LocalizedUrl`).
  - Rotas admin: `POST admin/encomendas/{order}/proposta-ctt` (`offer`), `DELETE admin/encomendas/{order}/proposta-ctt` (`withdraw`).
  - Email (pt; traduzir): assunto "Encomenda :number: recebê-la pelos CTT"; corpo "A entrega em mão da tua encomenda :number não se conseguiu combinar. Podes recebê-la pelos CTT pagando os portes: :amount." botão "Pagar :amount e receber pelos CTT", fecho "Se preferires esperar, não precisas de fazer nada."

- [ ] **Step 1: Testes que falham** em `ShippingSwitchOfferTest`:
  - `test_the_owner_offers_ctt_on_a_paid_hand_delivery` — cria proposta `offered` com `amount_cents 450`, envia o email (`Mail::fake`), nota no histórico.
  - `test_it_is_450_even_above_free_shipping` — encomenda de 30 € → `amount_cents 450`.
  - `test_only_one_open_offer_per_order` — segunda `offer()` → `RuntimeException`.
  - `test_no_offer_for_post_orders_unpaid_or_closed` — correio, por pagar, entregue → `RuntimeException`.
  - `test_delivering_by_hand_withdraws_the_offer` — `→ delivered` → proposta `withdrawn`.
  - `test_the_dashboard_moves_it_to_waiting` — com proposta aberta: `handToArrange 0`, `handWaiting 1`.
  - `test_the_admin_routes_need_an_admin` — visitante → redirect para login.

- [ ] **Step 2: Correr e ver falhar.**

- [ ] **Step 3: Migração, modelo, serviço, email, controlador, rotas e UI.** Na ficha: botão "Propor envio por CTT" (só quando `offer()` seria aceite); com proposta aberta: "Parada — à espera do cliente", o link com botão "Copiar" e "Retirar proposta". No painel: cartão "Paradas à espera do cliente".

- [ ] **Step 4: `php artisan migrate --pretend`** → `create table "shipping_switch_offers"` e índices, nada mais.

- [ ] **Step 5: Correr e ver passar.** `npm run lint`, `npm run build`.

- [ ] **Step 6: Commit** — `feat: propor envio por CTT quando a entrega em mão falha`.

---

### Task 8: Pagar os portes pelo link (Stripe)

**Files:**
- Create: `app/Http/Controllers/ShippingSwitchPaymentController.php`, `resources/js/pages/portes.tsx`
- Modify: `routes/web.php` (junto de `pagar/{token}`: `GET portes/{token}`, `POST portes/{token}`, com o mesmo throttle e as variantes de idioma que o `/pagar` tiver)
- Modify: `app/Stripe/Charge.php` (`fromShippingSwitchOffer`), `app/Stripe/StripeCheckout.php` (`startForShippingSwitch`)
- Modify: `app/Stripe/StripeEvents.php` (`sessionCompleted`/`sessionPaid`, `refunded`, novo `shippingSwitchOfferId`)
- Modify: `app/Alerts/OrderAlerts.php` (aviso "💶 Portes pagos — :number, segue por CTT")
- Modify: `app/Http/Controllers/Store/CustomerAccountController.php`, `resources/js/pages/store/account/order.tsx` (estado "À espera da tua escolha" + botão para `/portes/{token}`)
- Modify: `lang/{pt,es,en,fr}/store.php` (`store.shipping_switch.*`)
- Test: `tests/Feature/Stripe/ShippingSwitchPaymentTest.php`

**Interfaces:**
- Consumes: `ShippingSwitchOffer`, `ShippingSwitchOffers::url()` (Task 7); `StripeCheckout::sessionPayload(Charge $charge, ...)` (existente).
- Produces:
  - `Charge::fromShippingSwitchOffer(ShippingSwitchOffer $offer, string $returnUrl): self` — `reference 'portes-{id}'`, `metadata ['shipping_switch_offer_id' => '{id}']`, `lines []`, `shippingCents 0`, `extraCents = amount_cents`, `extraName 'Portes CTT — encomenda {number}'`, `totalCents = amount_cents`, `multibanco false`, `email` da encomenda.
  - `StripeCheckout::startForShippingSwitch(ShippingSwitchOffer $offer, string $returnUrl): string` — cria a sessão (chave de idempotência `portes-{id}-session-{n}` ou o padrão do `start()` para reaproveitar uma sessão ainda válida), grava `stripe_session_id`, devolve o URL.
  - `StripeEvents::shippingSwitchOfferId(array $session): ?int` — como `checkoutId`, com `client_reference_id === 'portes-'.$id`. Em `sessionCompleted`/`sessionPaid`, antes de `orderOf`: se há id, trata e sai. Pago e proposta `offered` e encomenda não `delivered|cancelled|refunded` → proposta `paid` (+ `paid_at`, `stripe_payment_intent_id`); encomenda `delivery_method 'post'`, `shipping_cents += amount`, `total_cents += amount`, `shipping_method_name 'CTT'`, `notePayment` "Portes CTT pagos pelo cliente (4,50 €)."; aviso no Discord. Caso contrário → `notePayment` "Atenção: chegou o pagamento dos portes (…) a uma proposta que já não estava em aberto. Confirma no Dashboard e reembolsa." e nada mais muda. Repetido (mesma sessão já `paid`) → nada.
  - Em `refunded`: se nenhuma encomenda tem esse `payment_intent`, procurar `ShippingSwitchOffer` por `stripe_payment_intent_id` → `notePayment` "Portes reembolsados no Stripe: …" na encomenda dela; o `payment_status` da encomenda não muda.
  - Página `/portes/{token}`: GET mostra número da encomenda, valor e botão (`state`: `payable | paid | unavailable`), cabeçalhos `X-Robots-Tag: noindex, nofollow` e `Cache-Control: no-store, private`, sem morada/email/telefone; 404 com o Stripe desligado (como `PaymentLinkController::order`). POST cria a sessão só quando `payable`.

- [ ] **Step 1: Testes que falham** em `ShippingSwitchPaymentTest` (`FakesStripe`):
  - `test_opening_the_link_creates_nothing_in_stripe` — GET → 200, `stripeCalls === []`, cabeçalhos `no-store`.
  - `test_paying_creates_a_session_for_the_postage_only` — POST → sessão com uma linha de 450, `excluded_payment_method_types ['multibanco']`, `client_reference_id 'portes-{id}'`.
  - `test_a_paid_offer_switches_the_order_to_ctt` — webhook `checkout.session.completed` pago → encomenda `delivery_method 'post'`, `shipping_cents 450`, `total_cents` +450, `shipping_method_name 'CTT'`, proposta `paid`.
  - `test_the_same_payment_twice_changes_the_order_once` — o mesmo evento duas vezes → total +450 uma vez.
  - `test_paying_after_the_order_was_delivered_changes_nothing` — encomenda `delivered` → total igual, nota "reembolsa". (Review Focus 3)
  - `test_a_withdrawn_offer_link_is_unavailable` — GET → `state 'unavailable'`; POST → sem sessão.
  - `test_refunding_the_postage_leaves_a_note_only` — `charge.refunded` com o intent da proposta → nota na encomenda, `payment_status` continua `paid`. (Review Focus 4)
  - `test_a_paid_order_still_refunds_as_before` — o reembolso do intent da encomenda segue o caminho de hoje.
  - `test_the_account_shows_the_open_offer` — encomenda da conta com proposta aberta → prop com o URL da proposta.

- [ ] **Step 2: Correr e ver falhar.**

- [ ] **Step 3: Implementar.**

- [ ] **Step 4: Correr e ver passar** os novos e todos os de `tests/Feature/Stripe` e `tests/Feature/Shop`.

- [ ] **Step 5: Commit** — `feat: pagar os portes por CTT pelo link da proposta`.

---

### Task 9: Portões de qualidade e verificação no browser

**Files:** nenhum novo; corrigir o que os portões apontarem.

- [ ] **Step 1:** `vendor/bin/pint --test` → sem ficheiros a corrigir (senão `vendor/bin/pint` e commit).
- [ ] **Step 2:** `vendor/bin/phpstan analyse` → `[OK] No errors`.
- [ ] **Step 3:** `php artisan test --filter="Shop|Stripe|Email|Admin|Automations|Mcp|Alerts"` em blocos (cada um abaixo do timeout) → todos PASS.
- [ ] **Step 4:** `npm run lint:check`, `npm run types:check` e `npm run build` → sem erros.
- [ ] **Step 5:** Diff de chaves de tradução: as chaves novas de `lang/pt/{store,emails}.php` existem em `es`, `en` e `fr`.
- [ ] **Step 6:** No browser, com cópia descartável da BD: compra com `4400-123` → entrega em mão → página `/compra` diz "a combinar"; no backoffice a ficha mostra o contacto, "Propor envio por CTT" cria o link, `/portes/{token}` abre sem criar sessão. Capturas de ecrã.
- [ ] **Step 7:** Commit das correções, se houver — `chore: portões de qualidade da entrega em mão`.
