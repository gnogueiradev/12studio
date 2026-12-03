# Prazo de entrega por quantidade — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O prazo das peças por encomenda passa a crescer com o número de pratos que a quantidade ocupa, igual na página do produto, no carrinho e na página da compra.

**Architecture:** Um serviço novo, `App\Shop\LeadTime`, faz a conta toda (pratos → dias de capacidade fixa → prazo). As três chamadas que hoje usam `ProductDetail::leadDays` passam a usá-lo. A página do produto recebe uma tabela de prazos por quantidade calculada no servidor — o TypeScript só escolhe da tabela.

**Tech Stack:** Laravel 13 (PHPUnit, Pint, PHPStan/Larastan), Inertia + React + TypeScript, Laravel MCP.

**Spec:** `docs/superpowers/specs/2026-12-03-prazo-por-quantidade-design.md`

## Global Constraints

- Migração **só aditiva**: `variants.pieces_per_plate` unsigned smallint nullable. A BD tem dados em produção — nada de `migrate:fresh` na BD real.
- Capacidade: chave `pricing.print_hours_per_day`, por omissão **10**, inteiro de **1 a 24**.
- Margem: prazo = `[base + d − 1, base + d + 1]`, `base = production_time_days` (> 0), `d` = dias que os pratos ocupam (≥ 1).
- Pronto a enviar continua `[1, 2]` (`ProductDetail::READY_DAYS`).
- Sem peças por prato ou sem minutos por peça numa linha → essa linha não acrescenta dias. Sem nenhuma linha com dados → o prazo é exatamente o de hoje (`[base, base + 2]`). Sem `production_time_days` → `null`, como hoje.
- Contas em minutos inteiros (capacidade × 60), nunca em horas com vírgula.
- Nada da conta em TypeScript.
- Textos em português de Portugal; as strings da montra vão para `lang/{pt,en,es,fr}/store.php`.
- PHP só corre no PowerShell (Herd). `composer test` estoura o timeout: correr as peças à mão. Laravel preso na 13.34 — nunca `composer update`.
- Ramo `feat/prazo-quantidade`. Não incluir nos commits as alterações do painel "Para tratar hoje" que estão na checkout principal.

## Review Focus

- Prato mais longo do que um dia (escultura grande, 14 h com capacidade 10) → ocupa 2 dias, e o prato seguinte começa num dia novo (teste na Tarefa 1).
- Última fornada parcial (7 peças com 5 por prato → um prato de 5 e outro de 2, mais curto) → o segundo prato conta só 2 peças de tempo (teste na Tarefa 1).
- Carrinho com uma linha com dados e outra sem → a sem dados não estraga nem soma (teste na Tarefa 1).
- Variante pronta a enviar com quantidade acima do stock e encomenda permitida → a linha passa toda a por encomenda e o aviso do seletor mostra o prazo dessa quantidade, não o de 1 peça (teste na Tarefa 3).
- Capacidade gravada fora dos limites (0, texto, 99 na BD) → usa-se 10 / limita-se a 1–24 (teste na Tarefa 1).

---

### Task 1: O serviço `LeadTime`, a coluna e a capacidade

**Files:**
- Create: `database/migrations/2026_12_10_000010_add_pieces_per_plate_to_variants_table.php`
- Modify: `app/Models/Variant.php` (`@property int|null $pieces_per_plate`, fillable, cast `integer`)
- Modify: `app/Services/PricingSettings.php` (constante, `KEYS`, getter, `toForm`/`fromForm`)
- Create: `app/Shop/LeadTime.php`
- Test: `tests/Feature/Shop/LeadTimeTest.php`

**Interfaces:**
- Produces:
  - `PricingSettings::KEY_PRINT_HOURS_PER_DAY = 'pricing.print_hours_per_day'`; `PricingSettings::printHoursPerDay(): int` (omissão 10; valor gravado fora de 1–24 ou não inteiro → 10). Em `toForm()` como `print_hours_per_day`.
  - `final class LeadTime` (injetável, construtor com `PricingSettings`):
    - `forLines(iterable<array{variant: Variant, qty: int}> $lines): ?array{int, int}` — todas as linhas tratadas como por encomenda; usa `$line['variant']->product` (carregado).
    - `forVariant(Variant $variant, int $qty): ?array{int, int}` — atalho para uma linha.
    - `byQuantity(Variant $variant, int $max): list<array{int, int}|null>` — índice `q − 1` para `q = 1..$max`.
  - A arrumação (o que os testes fixam; escrever assim):

```php
// $plates: minutos de cada prato, pela ordem das linhas (pratos cheios primeiro, o parcial no fim).
$cap = $hoursPerDay * 60; $days = 1; $used = 0;
foreach ($plates as $m) {
    if ($m > $cap) { $days += ($used > 0 ? 1 : 0) + intdiv($m - 1, $cap); $used = $cap; continue; }
    if ($used + $m > $cap) { $days++; $used = 0; }
    $used += $m;
}
```

- [ ] **Step 1: Write the failing tests** em `LeadTimeTest` (`RefreshDatabase`; produto com `production_time_days = 1`, `fulfillment_mode = made_to_order`):
  - `test_keyrings_ten_pieces_stay_at_one_to_three`: 20 min/peça, 5/prato, qtd 10 → `[1, 3]`.
  - `test_sculptures_ten_pieces_take_five_to_seven`: 240 min/peça, 2/prato, qtd 10 → `[5, 7]`.
  - `test_one_to_five_pieces_have_the_same_lead`: 110 min, 5/prato → qtd 1 e qtd 5 dão `[1, 3]` (prato de 550 min); qtd 6 dá `[2, 4]` (550 + 110 > 600).
  - `test_plate_longer_than_a_day_takes_two_days`: 840 min, 1/prato, qtd 2 → `d = 4` → `[4, 6]`.
  - `test_partial_last_plate_counts_only_its_pieces`: 120 min, 5/prato, qtd 7 → pratos de 600 e 240 min → `d = 2` → `[2, 4]`.
  - `test_without_plate_data_it_is_todays_lead`: `pieces_per_plate = null` → `[1, 3]` para qtd 1 e 20; e `printing_time_minutes = null` igual.
  - `test_without_production_days_there_is_no_lead`: `production_time_days = null` → `null`.
  - `test_lines_without_data_do_not_add_days`: duas linhas (escultura qtd 10 + produto sem dados com `production_time_days = 3`) → base 3, `d = 5` → `[7, 9]`.
  - `test_capacity_comes_from_settings`: `pricing.print_hours_per_day = 20` → escultura qtd 10 → `[3, 5]`; gravado `0` ou `'x'` ou `99` → comporta-se como 10.
  - `test_by_quantity_lists_one_entry_per_quantity`: `byQuantity($v, 20)` tem 20 entradas e `[0] === forVariant($v, 1)`.
- [ ] **Step 2: Run** `php artisan test --filter=LeadTimeTest` → FAIL (classe não existe).
- [ ] **Step 3: Implement** a migração (`unsignedSmallInteger('pieces_per_plate')->nullable()->after('printing_time_minutes')`, `down()` faz `dropColumn`), o modelo, o `PricingSettings` e o `LeadTime`.
- [ ] **Step 4: Run** `php artisan test --filter="LeadTimeTest|PricingSettingsTest"` → PASS.
- [ ] **Step 5: Commit** · `git commit -m "Prazo por quantidade: servico LeadTime, pecas por prato e capacidade diaria"`

### Task 2: Página do produto, carrinho e compra usam o `LeadTime`

**Files:**
- Modify: `app/Store/ProductDetail.php` (`leadDays`, `orderLeadDays`, `variant()`)
- Modify: `app/Shop/CartQuoter.php:94`
- Modify: `app/Http/Controllers/Store/PurchaseController.php:202-229`
- Test: `tests/Feature/Store/ProductPageTest.php`, `tests/Feature/Shop/CartQuoterTest.php`, `tests/Feature/Shop/PurchasePageTest.php`

**Interfaces:**
- Consumes: `LeadTime::forVariant`, `forLines`, `byQuantity` (Tarefa 1).
- Produces:
  - Prop de cada variante na página do produto: `leadByQty: list<[int, int] | null> | null` — `byQuantity($variant, config('shop.cart.max_qty'))` quando quem vê pode comprar e a variante é por encomenda ou o produto aceita encomenda (`allow_backorder`); senão `null`.
  - `product.leadDays` e `product.orderLeadDays` mantêm a forma; o de encomenda passa a ser o da variante predefinida com qtd 1 (igual a hoje quando não há dados).
  - `CartQuoter`: linha `made_to_order` → `LeadTime::forVariant($variant, $item->qty)`; `in_stock` → `READY_DAYS`.
  - `PurchaseController::leadDays`: as linhas `made_to_order` do `items_snapshot` (com `variant_id` e `qty`) vão juntas a `forLines`; o resultado compara-se com `READY_DAYS` das linhas em stock e fica o de `[1]` maior, como hoje.

- [ ] **Step 1: Write the failing tests**:
  - `ProductPageTest::test_each_variant_carries_its_lead_per_quantity`: escultura (240 min, 2/prato, base 1), loja aberta → `variants.0.leadByQty.0 = [1, 3]`, `variants.0.leadByQty.9 = [5, 7]`, 20 entradas.
  - `ProductPageTest::test_lead_per_quantity_is_hidden_when_the_shop_is_closed`: compras desligadas → `variants.0.leadByQty = null`.
  - `CartQuoterTest::test_made_to_order_line_lead_follows_quantity`: linha de 10 esculturas → `leadDays = [5, 7]`.
  - `PurchasePageTest::test_lead_packs_plates_of_all_lines_together`: snapshot com 2 linhas por encomenda (2 esculturas + 2 esculturas, 2/prato) → `d = 2` → `[2, 4]`.
  - Os testes existentes de prazo destes três ficheiros continuam verdes sem alterações (sem dados = igual a hoje).
- [ ] **Step 2: Run** `php artisan test --filter="ProductPageTest|CartQuoterTest|PurchasePageTest"` → FAIL nos novos.
- [ ] **Step 3: Implement** as três chamadas. Carregar a relação `product` das variantes antes de chamar o `LeadTime` (sem N+1 no carrinho). `ProductDetail::leadDays` fica só para `ready` (ou sai, se nada mais o usar — `grep` antes).
- [ ] **Step 4: Run** a mesma filtragem + `php artisan test --filter="Shop|Store"` → PASS.
- [ ] **Step 5: Commit** · `git commit -m "Pagina, carrinho e compra usam o prazo por quantidade"`

### Task 3: O seletor de quantidade mostra o prazo

**Files:**
- Modify: `resources/js/types/store.ts` (`ProductVariantData.leadByQty`)
- Modify: `resources/js/components/store/buy-box.tsx:205-225`
- Modify: `lang/{pt,en,es,fr}/store.php` (`detail.lead.for_quantity`)
- Test: `tests/Feature/Store/ProductPageTest.php` (já cobre o prop); verificação visual na Tarefa 5

**Interfaces:**
- Consumes: `leadByQty` (Tarefa 2).
- Produces: string `detail.lead.for_quantity` = `'Para :qty peças: produzido em :min–:max dias úteis'` (pt; traduzir nas outras três).

- [ ] **Step 1: Implement** — no `buy-box`, `const lead = variant.leadByQty?.[quantity - 1] ?? null`.
  - Variante por encomenda e `quantity > 1` com `lead` → mostrar `detail.lead.for_quantity` na mesma linha `aria-live` que já existe.
  - Caso `beyondReady` (acima do stock): usar `lead` em vez de `product.orderLeadDays` (o `orderLeadDays` fica só como recurso se `lead` for null).
  - Com `quantity === 1` não se mostra nada novo (o bloco da página já diz o prazo).
- [ ] **Step 2: Run** `npm run types:check`; `npm run lint:check`; `php artisan test --filter=EmailTranslationsTest` (se as traduções da montra forem verificadas aí; senão, o teste de traduções que cobrir `store.php`) → verde.
- [ ] **Step 3: Commit** · `git commit -m "Seletor de quantidade mostra o prazo dessa quantidade"`

### Task 4: Pôr os dados — aba Produção, ficha da variante, MCP e Definições

**Files:**
- Modify: `app/Http/Requests/Variant/UpdateVariantProductionRequest.php` (`sizes.*.pieces_per_plate`, `nullable|integer|min:1|max:500`)
- Modify: `app/Http/Controllers/Admin/VariantProductionController.php` (escreve e devolve por tamanho)
- Modify: `resources/js/components/admin/variant-production-table.tsx` (coluna "Peças por prato")
- Modify: `app/Http/Requests/Variant/StoreVariantRequest.php` (mesma regra) e `resources/js/components/admin/variant-form.tsx` (campo junto ao tempo de impressão)
- Modify: `app/Mcp/Tools/Write/Concerns/DescribesVariants.php` (schema: `pieces_per_plate`, `integer().min(1).max(500)`, descrição "Quantas peças desta variante cabem num prato da impressora. Faz o prazo crescer com a quantidade."; e nas listas de campos), `app/Mcp/Presenters/CatalogPresenter.php:127`
- Modify: `app/Http/Requests/Setting/UpdatePricingSettingsRequest.php` (`print_hours_per_day`, `required|integer|min:1|max:24`) e `resources/js/pages/admin/definicoes/producao.tsx` (campo "Horas de impressão por dia", ajuda: "Quantas horas as impressoras imprimem num dia útil. Faz o prazo das encomendas grandes.")
- Test: `tests/Feature/Admin/VariantProductionTest.php` (ou o que já cobre a aba), `tests/Feature/Admin/PricingSettingsTest.php`, `tests/Feature/Mcp/` (o teste das ferramentas de variante)

**Interfaces:**
- Consumes: coluna e `PricingSettings::printHoursPerDay()` (Tarefa 1).

- [ ] **Step 1: Write the failing tests**:
  - aba Produção: gravar `pieces_per_plate = 4` num tamanho escreve-o em todas as variantes desse tamanho; vazio limpa (`null`); `0` recusa.
  - `PricingSettingsTest`: gravar `print_hours_per_day = 16` → `printHoursPerDay() === 16`; `25` recusa.
  - MCP: `variant_update` com `pieces_per_plate = 6` grava; `product_get` / presenter devolve-o.
- [ ] **Step 2: Run** os testes → FAIL.
- [ ] **Step 3: Implement** os pedidos, o controller, os ecrãs e o MCP.
- [ ] **Step 4: Run** os testes; `npm run types:check`; `npm run lint:check`; `vendor/bin/pint --test`; `vendor/bin/phpstan analyse` → verde.
- [ ] **Step 5: Commit** · `git commit -m "Pecas por prato na aba Producao, na variante e no MCP; horas por dia nas Definicoes"`

### Task 5: Verificação no browser

- [ ] Com a cópia descartável da BD e `php artisan serve --no-reload`: pôr peças por prato numa escultura, abrir a página do produto e subir a quantidade de 1 a 10 — o prazo salta nos pratos certos.
- [ ] Juntar duas linhas no carrinho e ver o prazo de cada uma; mudar as horas por dia nas Definições e ver o prazo mudar.
- [ ] Capturas de ecrã para o dono.
