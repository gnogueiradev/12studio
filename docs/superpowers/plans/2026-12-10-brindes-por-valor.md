# Campanhas de brinde por valor de compra — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Campanhas com datas e escalões de valor que dão um brinde (fixo ou à escolha) na loja online, configuráveis no backoffice e pelo MCP.

**Architecture:** Três tabelas novas (`gift_campaigns`, `gift_campaign_tiers`, pivot de variantes) e duas colunas no carrinho guardam a configuração e a escolha. Um `GiftResolver` em `app/Gifts` decide o escalão a partir da BD e o `CartQuoter` junta-o ao `Quote` como linha a 0 €, fora de todos os totais. O retrato do checkout leva essa linha até à encomenda (`order_items.gift_campaign_id`), e o Stripe salta-a.

**Tech Stack:** Laravel 13, Inertia + React (TSX), Laravel MCP, PHPUnit (`Tests\TestCase`, `RefreshDatabase`), SQLite.

**Spec:** `docs/superpowers/specs/2026-12-10-brindes-por-valor-design.md`

## Global Constraints

- Migrações **só aditivas**: tabelas novas, colunas novas anuláveis. Nada de `migrate:fresh`, nem de mexer no índice único de `cart_items` (a BD de produção tem dados).
- O servidor decide sempre o brinde a partir da BD. Nada do que o browser envia conta para o escalão nem para o preço.
- O brinde não muda `subtotalCents`, `discountCents`, `shippingCents`, `totalCents` nem `freeShippingLeftCents`, e não aparece nas `line_items` do Stripe.
- Base do escalão = subtotal das linhas que contam − desconto. Sem portes, sem o brinde.
- Brinde disponível = a regra do `Buyable` (`forSale` + `check($variant, 1, …)` com `ok`). Não há peças só de brinde.
- Fica em vigor a campanha com `is_active` e `starts_at <= now < ends_at`. Não pode haver duas ligadas com datas sobrepostas.
- As datas entram e saem em hora de Lisboa (`App\Support\LisbonTime`) e guardam-se no fuso da app.
- Os textos ao cliente vão em pt/es/en/fr (`lang/*/store.php`, chave `store.cart.gift.*`) e são genéricos: o nome da campanha nunca chega à montra.
- Nada se apaga: não há `destroy` nem ferramenta de apagar; uma campanha desliga-se.
- Nomes: "Brindes" no backoffice, `gift_campaign*` no MCP, `GiftCampaign` no código.
- PHP só pelo PowerShell (Herd). Correr as peças em separado: `vendor\bin\pint --parallel --test`, `vendor\bin\phpstan analyse --no-progress`, `php artisan test <ficheiros>`, `npm run lint:check ; npm run format:check ; npm run types:check` e, depois de mexer em TSX, `php artisan test --testsuite=Unit` (o `DesignTokensTest` recusa cores fixas do Tailwind). Uma coisa pesada de cada vez.
- Antes da primeira corrida na worktree: copiar o `vendor` com `robocopy /E` (nunca junction) e o `.env`, depois `composer install`, `npm ci` e `php artisan wayfinder:generate --with-form`.
- Commits pelo PowerShell com `git commit -F <ficheiro no scratchpad>`, terminando em `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **O mesmo produto pago e como brinde.** Uma pessoa com 2 porta-chaves pagos e o terceiro como brinde: o brinde tem de contar no stock (`alsoInCart`), e se o stock só der para os pagos, o brinde deixa de estar disponível. A peça paga não pode ficar com problema por causa do brinde. → Teste na Tarefa 3.
2. **Código de desconto que baixa a base para fora do escalão.** 45 € com um código de 10 € dá base 35 €: com o escalão em 40 €, não há brinde, e o carrinho mostra "faltam 5 €". → Teste na Tarefa 3.
3. **Escolha que deixou de valer.** O escolhido sai do escalão (o dono editou a campanha, ou o cliente desceu de escalão): a escolha é ignorada, não vai para o retrato e o carrinho volta a pedir escolha. → Teste na Tarefa 3.
4. **Checkout aberto antes do fim da campanha e pago depois.** O brinde do retrato honra-se: a encomenda tem a linha com `gift_campaign_id`. → Teste na Tarefa 5.
5. **Campanha sem brindes disponíveis no escalão de cima.** O cliente cai para o escalão de baixo, e o "faltam X €" não aponta para um escalão que não dá nada. → Teste na Tarefa 3.

---

### Task 1: Tabelas, modelos e "em vigor"

**Files:**
- Create: `database/migrations/2026_12_10_000090_create_gift_campaigns_tables.php`
- Create: `app/Models/GiftCampaign.php`, `app/Models/GiftCampaignTier.php`
- Create: `database/factories/GiftCampaignFactory.php`, `database/factories/GiftCampaignTierFactory.php`
- Modify: `app/Models/Cart.php` (fillable/casts/relação), `app/Models/OrderItem.php` (fillable, `@property`, relação)
- Test: `tests/Feature/Gifts/GiftCampaignTest.php`

**Interfaces:**
- Produces:
  - tabelas `gift_campaigns(id, name string 120, starts_at datetime, ends_at datetime, is_active bool default false, timestamps)`, `gift_campaign_tiers(id, gift_campaign_id FK cascade, min_cents unsigned int, sort_order unsigned smallint, timestamps, unique(gift_campaign_id, min_cents))` e `gift_campaign_tier_variants(gift_campaign_tier_id FK cascade, variant_id FK restrict, primary(gift_campaign_tier_id, variant_id))`;
  - colunas novas `carts.gift_variant_id` (nullable FK `variants` nullOnDelete), `carts.gift_personalization` (json nullable) e `order_items.gift_campaign_id` (nullable FK nullOnDelete, index);
  - `GiftCampaign::tiers(): HasMany` (ordenada por `min_cents` asc), `GiftCampaign::scopeInForce(Builder $q, ?CarbonInterface $at = null)`, `GiftCampaign::current(): ?self` (a em vigor agora) e `GiftCampaign::state(): string` (`'scheduled' | 'running' | 'ended' | 'off'`);
  - `GiftCampaignTier::variants(): BelongsToMany` e `GiftCampaignTier::campaign(): BelongsTo`;
  - `Cart` passa a ter `gift_variant_id` e `gift_personalization` (cast `array`) em `fillable`;
  - `OrderItem` ganha `gift_campaign_id` em `fillable` e `giftCampaign(): BelongsTo`;
  - `GiftCampaignFactory` com os estados `running()`, `scheduled()` e `ended()`, e o helper `withTier(int $minCents, Variant ...$variants)`.

- [ ] **Step 1: Write the failing test** em `GiftCampaignTest`:
  - `test_current_is_the_active_campaign_within_its_dates`: uma ligada com `starts_at` = agora−1h e `ends_at` = agora+1h dá `current()->is($it)`.
  - `test_current_ignores_off_future_and_ended_campaigns`: com só essas três, `current()` é `null`.
  - `test_ends_at_is_exclusive`: com `Carbon::setTestNow($campaign->ends_at)`, `current()` é `null`.
  - `test_state_labels`: `running`, `scheduled`, `ended` e `off` para os quatro casos.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Gifts/GiftCampaignTest.php`. Expected: FAIL (a classe não existe).
- [ ] **Step 3: Implement** a migração, os modelos, as factories e as colunas, com as interfaces acima. Seguir o estilo de `PromoCode` (atributo `#[Fillable]`, `casts()`).
- [ ] **Step 4: Run** o mesmo comando. Expected: PASS.
- [ ] **Step 5: Commit** com `feat(brindes): tabelas e modelo das campanhas de brinde`.

### Task 2: Guardar uma campanha (regras partilhadas)

**Files:**
- Create: `app/Gifts/GiftCampaignService.php`
- Create: `app/Http/Requests/GiftCampaign/SaveGiftCampaignRequest.php` (estende `AdminFormRequest`, como `SavePromoCodeRequest`)
- Test: `tests/Feature/Gifts/GiftCampaignServiceTest.php`

**Interfaces:**
- Consumes: os modelos da Tarefa 1.
- Produces:
  - `SaveGiftCampaignRequest` com a entrada `name` (obrigatório, até 120 caracteres), `starts_at` e `ends_at` (`Y-m-d H:i`, hora de Lisboa, `ends_at > starts_at`), `is_active` (bool) e `tiers` (array com 1 a 5 entradas, cada uma `{min: "40,00", variant_ids: int[1..12]}`). Os `min` são positivos, únicos e aceitam vírgula, convertidos como em `SavePromoCodeRequest::prepareForValidation`. Cada variante tem de existir e não estar arquivada.
  - Num `after()`, a regra da sobreposição: se `is_active` e outra campanha ligada tiver `[starts_at, ends_at)` sobreposto, dá o erro em `is_active`: `"As datas sobrepõem-se à campanha «{nome}», que está ligada. Desliga-a ou muda as datas."`. O request lê a campanha da rota `giftCampaign`, que pode ser `null`.
  - `GiftCampaignService::save(array $validated, ?GiftCampaign $campaign = null): GiftCampaign`. Corre numa transação, converte as datas de Lisboa para o fuso da app e substitui os escalões de uma vez, com `sort_order` pela ordem de `min`.
  - `GiftCampaignService::setActive(GiftCampaign $campaign, bool $active): GiftCampaign` lança `ValidationException` com a mesma mensagem de sobreposição.
  - `GiftCampaignService::unavailable(GiftCampaign $campaign): list<array{tier_min_cents:int, variant_id:int, label:string, reason:string}>` usa `Buyable::forSale` e `Buyable::check($v, 1, …)`, com `reason` = o `Buyable::*`.
  - `GiftCampaignService::deliveredCount(GiftCampaign $campaign): int` conta os `order_items` com `gift_campaign_id` cuja encomenda tem `payment_status` em `['paid','partially_refunded']` e `status` fora de `['cancelled','refunded']`.

- [ ] **Step 1: Write the failing tests:**
  - `test_save_creates_campaign_with_tiers_sorted_by_min`: com `min` "80,00" e "40,00", os escalões ficam `[4000, 8000]`.
  - `test_save_replaces_tiers`: guardar outra vez com um escalão deixa só 1 linha.
  - `test_dates_are_read_in_lisbon_time`: `starts_at` "2026-07-01 00:00" em Lisboa fica `2026-06-30 23:00 UTC` se a app estiver em UTC (comparar com `LisbonTime`).
  - `test_overlap_with_active_campaign_is_refused`: dá erro em `is_active` com o texto acima.
  - `test_overlap_allowed_when_saving_switched_off`.
  - `test_archived_variant_is_refused`.
  - `test_unavailable_lists_hidden_or_sold_out_variants`.
  - `test_delivered_count_ignores_unpaid_and_cancelled`: 1 paga, 1 `pending` e 1 `cancelled` dá `1`.
  - Os testes do request validam através de `app(FormRequestRunner::class)->validate(SaveGiftCampaignRequest::class, $input, $owner)`, o mesmo caminho do MCP.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Gifts/GiftCampaignServiceTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** as interfaces acima.
- [ ] **Step 4: Run** o mesmo comando. Expected: PASS.
- [ ] **Step 5: Commit** com `feat(brindes): regras para guardar e ligar campanhas`.

### Task 3: O brinde na conta do carrinho

**Files:**
- Create: `app/Gifts/GiftResolver.php`, `app/Gifts/GiftOffer.php`
- Modify: `app/Shop/QuoteLine.php` (dois parâmetros novos, com valor por omissão, no fim), `app/Shop/Quote.php` (`?GiftOffer $gift = null` no fim e `canCheckout()`), `app/Shop/CartQuoter.php`
- Test: `tests/Feature/Gifts/GiftResolverTest.php` e mais casos em `tests/Feature/Shop/CartQuoterTest.php`

**Interfaces:**
- Consumes: `GiftCampaign::current()` e as relações da Tarefa 1.
- Produces:
  - `QuoteLine` ganha `public bool $isGift = false, public ?int $giftCampaignId = null`.
  - `final readonly class GiftOffer` com:
    - `int $campaignId`;
    - `?int $tierMinCents` (null quando nenhum escalão foi atingido);
    - `list<Variant> $options` (as disponíveis do escalão atingido, já com `product`);
    - `?QuoteLine $line` (o brinde escolhido e válido, a 0 €);
    - `?int $nextTierMinCents`;
    - `int $missingCents` (0 sem próximo escalão);
    - `bool $needsChoice`: há escalão atingido e não há `line` válida.
  - `GiftResolver::resolve(Cart $cart, int $baseCents, array $takenByVariant): ?GiftOffer` devolve `null` sem campanha em vigor. `$takenByVariant` é `variant_id => qty` já pedidos pelas linhas pagas, para o `alsoInCart`.
  - `Quote::canCheckout()` passa a exigir também `$this->gift === null || ! $this->gift->needsChoice`.

Algoritmo do `resolve`, que nem a assinatura nem os testes fixam sozinhos:
```
tiers = campanha->tiers (asc), com variants.product carregados
forSale = Buyable::forSale(todas as variantes de todos os escalões)
disponivel(v) = Buyable::check(v, 1, forSale[v.id], takenByVariant[v.id] ?? 0)->ok
reached = o escalão de min_cents MAIS ALTO com min_cents <= base e com >= 1 disponível
next    = o escalão de min_cents MAIS BAIXO com min_cents > base e com >= 1 disponível
options = disponíveis de reached (ordem: sort_order do produto, depois id)
escolha = cart.gift_variant_id em options ? essa : (count(options)==1 && sem campos de personalização ? options[0] : null)
se a escolha tem campos de personalização obrigatórios e cart.gift_personalization não os tem → escolha = null
line = escolha ? QuoteLine(isGift: true, giftCampaignId, qty 1, unit/surcharge/line = 0, personalization = gift_personalization ?: null,
                           mode/leadDays como uma linha normal, problem null, itemId 0) : null
```

- Em `CartQuoter::quote`:
  - calcular `$taken` a partir das linhas que contam;
  - chamar `resolve($cart, $totals->subtotalCents - $totals->discountCents, $taken)`;
  - acrescentar `$gift->line` ao fim de `lines` (depois das contas, para não entrar nos totais);
  - passar `gift:` ao `Quote`;
  - não mexer em `belowMinimum`.

- [ ] **Step 1: Write the failing tests** em `GiftResolverTest`. A campanha em vigor tem os escalões 4000 (variante A) e 8000 (variantes B e C).
  - `test_no_campaign_no_gift`: `quote()->gift` é `null`, e os totais e o `canCheckout` ficam como hoje.
  - `test_below_first_tier_shows_missing`: com base 3000, `tierMinCents` null, `nextTierMinCents` 4000 e `missingCents` 1000.
  - `test_single_option_without_personalization_is_automatic`: com base 4500, `line->variant->is(A)`, `lineCents` 0, `isGift` true e `needsChoice` false.
  - `test_highest_tier_wins_and_requires_choice`: com base 9000, as `options` são [B, C], `needsChoice` true e `canCheckout()` false.
  - `test_choice_outside_tier_is_ignored` (Review Focus 3): com `gift_variant_id` = A e base 9000, `line` é `null` e `needsChoice` é true.
  - `test_discount_counts_against_threshold` (Review Focus 2): com subtotal 4500 e um código fixo de 1000, não há escalão e `missingCents` é 500.
  - `test_gift_never_changes_totals`: subtotal, desconto, portes, total e `freeShippingLeftCents` iguais aos do mesmo carrinho sem campanha.
  - `test_tier_without_available_options_falls_back` (Review Focus 5): com B e C escondidas e base 9000, o escalão atingido é o de 4000 e `nextTierMinCents` é null.
  - `test_gift_counts_against_stock_after_paid_lines` (Review Focus 1): A está em stock com 2, e o carrinho tem 2 A pagas. A não fica disponível, a linha paga não tem `problem` e, sendo A a única opção, não há escalão atingido.
  - `test_required_personalization_missing_needs_choice`: a variante escolhida pede um nome obrigatório e `gift_personalization` está vazio, por isso `needsChoice` é true.
  - `test_campaign_outside_dates_gives_nothing`.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Gifts/GiftResolverTest.php tests/Feature/Shop/CartQuoterTest.php`. Expected: FAIL nos novos e PASS nos antigos.
- [ ] **Step 3: Implement** o `GiftOffer`, o `GiftResolver` e as alterações a `QuoteLine`, `Quote` e `CartQuoter`.
- [ ] **Step 4: Run** o mesmo comando e também `tests/Feature/Shop/CheckoutTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** com `feat(brindes): escalão e brinde na conta do carrinho`.

### Task 4: Escolher o brinde no carrinho (montra)

**Files:**
- Modify: `app/Shop/CartService.php` (`setGift`), `app/Http/Controllers/Store/CartController.php` (`gift`), `routes/store.php` (dentro do grupo do carrinho)
- Create: `app/Http/Requests/Store/ChooseGiftRequest.php`, ao lado de `ApplyPromoCodeRequest`
- Modify: `app/Shop/CartPresenter.php` (bloco `gift` em `make()` e `empty()`; as linhas de brinde com `isGift: true`)
- Modify: `resources/js/components/store/cart-totals.tsx` e `resources/js/pages/store/cart.tsx`, o tipo do carrinho que declara `freeShippingLeftCents` e `resources/js/pages/store/checkout.tsx` (a linha de brinde no resumo)
- Create: `resources/js/components/store/cart-gift.tsx`
- Modify: `lang/{pt,es,en,fr}/store.php` (`cart.gift.*`)
- Test: `tests/Feature/Gifts/CartGiftTest.php`

**Interfaces:**
- Consumes: `GiftOffer` e `Quote::$gift` da Tarefa 3.
- Produces:
  - `CartService::setGift(Cart $cart, Variant $variant, array $personalizationInput): void`. Volta a fazer a conta do carrinho (`CartQuoter`) e, se a variante não estiver em `quote->gift->options`, lança `ValidationException` em `gift` com `trans('store.cart.gift.unavailable')`. A personalização passa por `personalizationFor($variant->product, $input)`. Grava `gift_variant_id` e `gift_personalization` e faz `touch`.
  - A rota `POST carrinho/brinde` → `CartController@gift`, com o nome `store.cart.gift` e `throttle:cart`. O request recebe `variant_id` (int obrigatório) e `personalization` (array opcional).
  - No `CartPresenter`, `'gift' => null | ['tierMinCents' => ?int, 'nextTierMinCents' => ?int, 'missingCents' => int, 'needsChoice' => bool, 'chosenVariantId' => ?int, 'options' => list<['variantId','name','label','image','personalizationFields']>]`. Cada linha do presenter ganha `'isGift' => bool`.
  - As chaves de tradução `store.cart.gift.title`, `.missing` (":amount para o teu brinde"), `.missing_next` (":amount para o brinde seguinte"), `.choose`, `.chosen`, `.free` ("Oferta"), `.needs_choice` e `.unavailable`, em pt, es, en e fr.

- [ ] **Step 1: Write the failing tests** em `CartGiftTest`, com HTTP, como os de `tests/Feature/Shop/CartTest.php`:
  - `test_choosing_an_option_saves_it`: `POST /carrinho/brinde` com B e base 9000 grava `gift_variant_id` = B e mostra a linha `isGift` na página `/carrinho` (`assertInertia`).
  - `test_choosing_outside_tier_is_refused`: dá erro de validação em `gift` e não grava nada.
  - `test_required_personalization_is_validated`: dá erro em `personalization.nome`.
  - `test_cart_props_show_missing_amount`: com base 3000, `gift.missingCents` é 1000.
  - `test_checkout_button_blocked_until_chosen`: `canCheckout` é false com `needsChoice`.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Gifts/CartGiftTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** o servidor (serviço, request, rota, controlador e presenter).
- [ ] **Step 4: Implement** a interface:
  - `cart-gift.tsx` com as opções em cartões com foto, os campos de personalização da escolhida e o botão "Escolher";
  - em `cart-totals.tsx`, a linha "faltam" a seguir à dos portes grátis;
  - na linha de brinde, mostrar `gift.free` em vez do preço, no carrinho e no `checkout.tsx`;
  - só tokens da marca, sem cores fixas;
  - correr `php artisan wayfinder:generate --with-form` para a rota nova.
- [ ] **Step 5: Run** `php artisan test tests/Feature/Gifts/CartGiftTest.php`, `npm run lint:check ; npm run format:check ; npm run types:check` e `php artisan test --testsuite=Unit`. Expected: PASS.
- [ ] **Step 6: Commit** com `feat(brindes): escolher o brinde no carrinho`.

### Task 5: Do checkout à encomenda (e fora do Stripe)

**Files:**
- Modify: `app/Shop/CheckoutService.php` (`items_snapshot` ganha `gift_campaign_id`)
- Modify: `app/Stripe/Charge.php` (`fromCheckout` salta as linhas com `line_total_cents === 0`, nas linhas e no resumo)
- Modify: `app/Services/OrderService.php` (`createFromStore`)
- Modify: `app/Http/Controllers/Store/PurchaseController.php`, `app/Http/Controllers/Store/CustomerAccountController.php`, `resources/views/mail/orders/confirmation.blade.php`, `resources/js/pages/store/purchase.tsx` e `resources/js/pages/store/account/order.tsx`
- Modify: `lang/{pt,es,en,fr}/emails.php` (`orders.confirmation.gift`)
- Test: `tests/Feature/Gifts/GiftCheckoutTest.php`

**Interfaces:**
- Consumes: `QuoteLine::$isGift` e `QuoteLine::$giftCampaignId`.
- Produces:
  - Cada linha do retrato ganha `'gift_campaign_id' => ?int`, lido com `?? null` nos sítios que o leem, porque os retratos antigos não o têm.
  - Em `createFromStore`, uma linha com `gift_campaign_id`:
    - grava `gift_campaign_id`;
    - fica com `price_override_reason = "Brinde da campanha «{nome}»"` (o nome vem da BD; se a campanha já não existir, só `"Brinde"`).
    - Sem `gift_campaign_id` fica tudo como hoje.
  - Os presenters de `/compra` e da conta passam `'isGift' => bool`. O email mostra `trans('emails.orders.confirmation.gift')` em vez do valor.

- [ ] **Step 1: Write the failing tests**, seguindo `tests/Feature/Shop/CheckoutTest.php` e `CheckoutWebhookTest.php`:
  - `test_snapshot_carries_gift_line_and_total_is_unchanged`.
  - `test_stripe_payload_has_no_zero_line`: o `StripeCheckout::sessionPayload(Charge::fromCheckout(...))` não tem nenhuma `line_items` com `unit_amount` 0, e a soma bate com o total.
  - `test_paid_checkout_creates_gift_order_item`: o item tem `gift_campaign_id`, `line_total_cents` 0 e a razão "Brinde da campanha «…»".
  - `test_gift_honoured_after_campaign_ended` (Review Focus 4): fecha a campanha (`is_active` false) entre o `start` e o webhook, e o item continua lá.
  - `test_old_snapshot_without_gift_key_still_creates_order`.
  - `test_confirmation_mail_shows_gift_label`.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Gifts/GiftCheckoutTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** as alterações acima.
- [ ] **Step 4: Run** o mesmo comando e também `tests/Feature/Shop tests/Feature/Stripe`. Expected: PASS.
- [ ] **Step 5: Commit** com `feat(brindes): brinde do checkout à encomenda, fora do Stripe`.

### Task 6: Página "Brindes" no backoffice

**Files:**
- Create: `app/Http/Controllers/Admin/GiftCampaignController.php` (`index`, `create`, `store`, `edit`, `update`, como `PromoCodeController`)
- Modify: `routes/web.php`, ao lado de `codigos`: `Route::resource('brindes', Admin\GiftCampaignController::class)->parameters(['brindes' => 'giftCampaign'])->except(['show', 'destroy']);`
- Create: `resources/js/pages/admin/brindes/{index,create,edit}.tsx` e um formulário partilhado em `resources/js/components/admin/gift-campaign-form.tsx`
- Modify: `resources/js/components/app-sidebar.tsx` (item "Brindes" a seguir a "Códigos", ícone `Gift` do lucide)
- Test: `tests/Feature/Admin/GiftCampaignControllerTest.php`

**Interfaces:**
- Consumes: `SaveGiftCampaignRequest` e `GiftCampaignService` (`save`, `unavailable`, `deliveredCount`).
- Produces:
  - Props do `index`: `campaigns: list<{id, name, startsAt, endsAt (Lisboa, "Y-m-d H:i"), state, isActive, tiers: int, delivered: int}>`.
  - Props do `edit`: `campaign` com os `tiers: list<{min: "40,00", variantIds: int[]}>`, mais `unavailable` e `variantOptions: list<{id, label: "Produto — variante", archived: bool}>`.
  - As mesmas permissões e middleware do grupo das rotas de `codigos`.

- [ ] **Step 1: Write the failing tests:**
  - `test_owner_creates_campaign`: redireciona para o `edit` e grava 2 escalões.
  - `test_overlap_error_is_shown`: o erro fica em `is_active`.
  - `test_index_lists_state_and_delivered`.
  - `test_edit_warns_about_unavailable_variants`.
  - `test_access_matches_promo_codes`: um utilizador sem acesso a `codigos` também não entra em `brindes`.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Admin/GiftCampaignControllerTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** o controlador, as rotas e as páginas, usando os componentes de `admin/codigos`. No formulário:
  - escalões dinâmicos, até 5;
  - um seletor de variantes com pesquisa sobre `variantOptions`;
  - um aviso em âmbar com a lista `unavailable`.
- [ ] **Step 4: Run** os testes, `npm run lint:check ; npm run format:check ; npm run types:check` e `php artisan test --testsuite=Unit`. Expected: PASS.
- [ ] **Step 5: Commit** com `feat(brindes): página Brindes no backoffice`.

### Task 7: Ferramentas MCP

**Files:**
- Create: `app/Mcp/Tools/Read/GiftCampaignsListTool.php` e `app/Mcp/Tools/Read/GiftCampaignGetTool.php`
- Create: `app/Mcp/Tools/Write/GiftCampaignSaveTool.php` e `app/Mcp/Tools/Write/GiftCampaignSetActiveTool.php`
- Create: `app/Mcp/Presenters/GiftCampaignPresenter.php`
- Modify: `app/Mcp/Servers/StudioServer.php` (registar as 4; as de leitura junto de `CampaignsListTool`, as de escrita junto de `CampaignScheduleTool`)
- Test: `tests/Feature/Mcp/GiftCampaignToolsTest.php`

**Interfaces:**
- Consumes: `GiftCampaignService`, `SaveGiftCampaignRequest` via `FormRequestRunner::validate`, `ConfirmationTokens` (`issue`, `consume`, `expiresAt`) e `McpFormat::money`.
- Produces:
  - `gift_campaigns_list` (sem argumentos) devolve `{campaigns: [{id, name, starts_at, ends_at, state, is_active, tiers, delivered}]}`, com as horas por `LisbonTime::format`.
  - `gift_campaign_get` (`id`) devolve a campanha, com `tiers: [{min: {eur, cents}, variants: [{id, product, variant, available, reason}]}]` e `delivered`.
  - `gift_campaign_save`, com os argumentos `id?`, `name`, `starts_at`, `ends_at` e `tiers` com a mesma forma do request (o `is_active` não entra; mantém o valor que já tem). Precisa de confirmação quando a campanha existe, está ligada e `ends_at > now`:
    - o 1.º passo devolve `{would_save, unavailable, confirmacao, expires_at}` e não grava;
    - o 2.º passo (`confirmacao`) só grava se a impressão digital bater certo;
    - a impressão digital é o sha256 de id + name + datas + tiers normalizados (min em cêntimos, ids ordenados) + id do utilizador.
    - Sem confirmação, grava logo e a resposta traz `unavailable`.
  - `gift_campaign_set_active` (`id`, `active` bool, `confirmacao?`):
    - `active: true` pede sempre dois passos; a impressão digital é id + datas + tiers + utilizador;
    - `active: false` faz-se numa só chamada;
    - uma sobreposição devolve `Response::error` com a mensagem da Tarefa 2.
  - As descrições (`#[Description]`) seguem o estilo de `automation_enable`: explicam os dois passos e dizem para mostrar ao dono o que está em jogo e só repetir com um "sim" claro.
  - O `propósito` do `ConfirmationTokens` é `'gift-campaign-save'` ou `'gift-campaign-activate'`. O `$this->changes` fica preenchido para o `McpAuditor`, como no `AutomationEnableTool`.

- [ ] **Step 1: Write the failing tests**, seguindo `tests/Feature/Mcp/AutomationToolsTest.php`:
  - `test_list_and_get`.
  - `test_save_creates_draft_in_one_call`.
  - `test_activate_needs_two_steps`: o 1.º passo não liga e o 2.º liga.
  - `test_confirmation_invalid_after_tiers_change`.
  - `test_saving_running_campaign_needs_confirmation`.
  - `test_deactivate_is_one_call`.
  - `test_overlap_returns_error`.
  - `test_read_only_token_cannot_write`: as de escrita não aparecem num token de leitura (`shouldRegister`).
  - `test_audited`: fica um `McpActivity` com `changes`.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Mcp/GiftCampaignToolsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** as 4 ferramentas, o presenter e o registo.
- [ ] **Step 4: Run** o mesmo comando e também `tests/Feature/Mcp/McpSecurityTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** com `feat(brindes): ferramentas MCP das campanhas de brinde`.

### Task 8: Portões de qualidade

- [ ] **Step 1:** `vendor\bin\pint --parallel --test`. Expected: sem ficheiros por formatar.
- [ ] **Step 2:** `vendor\bin\phpstan analyse --no-progress`. Expected: `[OK] No errors`.
- [ ] **Step 3:** `npm run lint:check ; npm run format:check ; npm run types:check`. Expected: sem erros.
- [ ] **Step 4:** a suite completa em background, `php artisan test *> storage\logs\brindes-suite.txt`. Ler o ficheiro quando acabar. Expected: só falhas que já existiam em `staging`, se houver alguma.
- [ ] **Step 5:** se algum passo tiver mexido em ficheiros, commit com `chore(brindes): portões de qualidade`.
