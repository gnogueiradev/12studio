# Personalização de produtos — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O dono configura campos de personalização (texto, número, escolha, nota) por produto no backoffice e pelo MCP, e o texto chega ao cliente e ao dono revisto no carrinho, no email e no alerta.

**Architecture:** Tudo vive nas colunas que já existem (`products.personalization_fields` JSON e `personalization_surcharge_cents`), sem migração. Uma classe `PersonalizationSchema` é a única fonte das regras e da normalização: usam-na o formulário, o MCP, o carrinho e as conversas. Uma classe `PersonalizationDisplay` é a única fonte da apresentação (rótulo e opção traduzidos, com recurso à chave), e usam-na o carrinho, as encomendas, o email e o alerta.

**Tech Stack:** Laravel 13, Inertia + React/TypeScript, Pest (`php artisan test`), laravel/mcp.

**Spec:** `docs/superpowers/specs/2026-12-15-personalizacao-produtos-design.md`

## Global Constraints

- Sem migrações e sem `migrate:fresh`: a BD tem dados em produção.
- Os tipos de campo são `text`, `number`, `choice` e `note`. Um tipo desconhecido trata-se como `text`.
- No máximo 5 campos por produto e 2 a 20 opções por campo `choice`. Os rótulos e os `value` das opções têm 1 a 60 caracteres.
- `maxLength`: teto em `CartService::MAX_PERSONALIZATION_LENGTH` (200). Por omissão, `text` fica com 40 e `note` com 200.
- A sobretaxa é em euros com IVA, entre 0 e 50, e grava-se em cêntimos. Só se aceita com pelo menos um campo que não seja `note`. Sem campos desses, grava-se `null`.
- A `key` é gerada do rótulo (`Str::slug($label, '_')`, única no produto com sufixo `_2`, `_3`…) e nunca muda depois de criada.
- Substituir a lista de campos mantém as `label_i18n` dos campos (por chave) e das opções (por `value`) quando o pedido não as traz.
- As linhas do carrinho não voltam a ser validadas no checkout. O "voltar a encomendar" e a recuperação do carrinho passam por `CartService::add` e revalidam pelo `personalizationFor`: uma opção removida faz a linha cair em `skipped`.
- Texto para o cliente em `lang/{pt,es,en,fr}`. O texto do backoffice e do MCP fica em português, escrito no próprio código, como no resto.
- PHP corre só no PowerShell (Herd). `composer test` estoura o tempo limite, por isso corre-se por partes: `php artisan test <ficheiro>`, `npm run types:check`, `npm run lint:check`.

## Review Focus

1. **Um produto com campos antigos sem `type` nem `options`**, gravado antes desta mudança, continua a abrir no formulário, na montra e no MCP sem erro e é tratado como `text`. Testes: Task 1 (`normalize keeps legacy fields`) e Task 5 (`legacy field renders as text`).
2. **Uma linha de encomenda com uma chave que o produto já não tem**, como as encomendas da Etsy com chaves da Etsy ou um campo apagado, mostra-se pela chave formatada e nunca rebenta o email nem o alerta. Teste: Task 6 (`unknown key falls back to formatted key`).
3. **Um produto apagado (soft delete) numa encomenda antiga** continua a mostrar a personalização no email e no backoffice. Teste: Task 6 (`trashed product still labels`).
4. **O MCP manda a lista sem `label_i18n`** depois de as traduções estarem feitas, e as traduções mantêm-se. Teste: Task 1 (`normalize carries translations`) e Task 3 (`update keeps translations`).
5. **O cliente escreve só a nota** num produto com sobretaxa e não paga a sobretaxa. Teste: Task 5 (`note alone has no surcharge`).

---

### Task 1: `PersonalizationSchema`: regras e normalização

**Files:**
- Create: `app/Shop/Personalization/PersonalizationSchema.php`
- Test: `tests/Unit/PersonalizationSchemaTest.php`

**Interfaces:**
- Produces:
  - `PersonalizationSchema::TYPES = ['text', 'number', 'choice', 'note']`, `MAX_FIELDS = 5`, `MAX_OPTIONS = 20`, `DEFAULT_TEXT_LENGTH = 40`.
  - `static rules(string $prefix = 'personalization_fields'): array<string, array>`. São as regras Laravel da lista: tipo, `label` 1..60, `required` bool, `maxLength` 1..200 int, `options` (`required_if:type,choice`, 2..20 itens, `value` 1..60, sem repetidos), mais `personalization_surcharge` (`nullable|numeric|min:0|max:50`).
  - `static after(Validator $v, array $input): void`. Recusa a sobretaxa > 0 quando todos os campos são `note`, e recusa chaves enviadas repetidas.
  - `static normalize(array $incoming, array $existing): list<array>`. Devolve a lista pronta a gravar: gera ou mantém as chaves, mantém as traduções, aplica o `maxLength` por omissão, retira as `options` de quem não é `choice` e retira as propriedades desconhecidas.
  - `static fields(Product $product): list<array{key:string,label:string,label_i18n:array,type:string,required:bool,maxLength:int|null,options:list<array{value:string,label_i18n:array}>}>`. É a leitura tolerante do JSON gravado: tipo desconhecido passa a `text` e itens estragados saem.
  - `static chargesSurcharge(Product $product, array $values): bool`. Devolve true quando algum valor preenchido pertence a um campo atual que não seja `note`.

- [ ] **Step 1: Escrever os testes que falham**

```php
it('normalize generates keys from labels and keeps them unique', function () {
    $out = PersonalizationSchema::normalize([
        ['label' => 'Nome a gravar', 'type' => 'text'],
        ['label' => 'Nome a gravar', 'type' => 'text'],
    ], []);
    expect(array_column($out, 'key'))->toBe(['nome_a_gravar', 'nome_a_gravar_2']);
});

it('normalize keeps an existing key when the label matches and no key is sent', function () {
    $existing = [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']];
    $out = PersonalizationSchema::normalize([['label' => 'Nome', 'type' => 'text', 'maxLength' => 12]], $existing);
    expect($out[0]['key'])->toBe('nome')->and($out[0]['maxLength'])->toBe(12);
});

it('normalize carries translations by key and by option value', function () {
    $existing = [['key' => 'letra', 'label' => 'Letra', 'label_i18n' => ['en' => 'Font'], 'type' => 'choice',
        'options' => [['value' => 'Redonda', 'label_i18n' => ['en' => 'Rounded']], ['value' => 'Reta', 'label_i18n' => []]]]];
    $out = PersonalizationSchema::normalize([['key' => 'letra', 'label' => 'Letra', 'type' => 'choice',
        'options' => [['value' => 'Redonda'], ['value' => 'Manuscrita']]]], $existing);
    expect($out[0]['label_i18n'])->toBe(['en' => 'Font'])
        ->and($out[0]['options'][0]['label_i18n'])->toBe(['en' => 'Rounded'])
        ->and($out[0]['options'][1]['label_i18n'])->toBe([]);
});

it('normalize applies default lengths and drops options from non-choice', function () {
    $out = PersonalizationSchema::normalize([
        ['label' => 'Nome', 'type' => 'text', 'options' => [['value' => 'x']]],
        ['label' => 'Nota', 'type' => 'note'],
    ], []);
    expect($out[0]['maxLength'])->toBe(40)->and($out[0])->not->toHaveKey('options')
        ->and($out[1]['maxLength'])->toBe(200);
});

it('normalize keeps legacy fields', function () {
    $product = Product::factory()->make(['personalization_fields' => [['key' => 'nome', 'label' => 'Nome']]]);
    expect(PersonalizationSchema::fields($product)[0]['type'])->toBe('text');
});

it('rejects a surcharge when every field is a note', function () {
    $v = Validator::make(['personalization_fields' => [['label' => 'Nota', 'type' => 'note']], 'personalization_surcharge' => '3'],
        PersonalizationSchema::rules());
    $v->after(fn ($v) => PersonalizationSchema::after($v, $v->getData()));
    expect($v->fails())->toBeTrue()->and($v->errors()->has('personalization_surcharge'))->toBeTrue();
});

it('rejects a choice with one option', function () {
    $v = Validator::make(['personalization_fields' => [['label' => 'Letra', 'type' => 'choice', 'options' => [['value' => 'A']]]]],
        PersonalizationSchema::rules());
    expect($v->errors()->has('personalization_fields.0.options'))->toBeTrue();
});

it('rejects more than five fields', function () {
    $six = array_fill(0, 6, ['label' => 'Campo', 'type' => 'text']);
    $v = Validator::make(['personalization_fields' => $six], PersonalizationSchema::rules());
    expect($v->errors()->has('personalization_fields'))->toBeTrue();
});

it('chargesSurcharge ignores notes and unknown keys', function () {
    $product = Product::factory()->make(['personalization_fields' => [
        ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'], ['key' => 'nota', 'label' => 'Nota', 'type' => 'note']]]);
    expect(PersonalizationSchema::chargesSurcharge($product, ['nota' => 'oferta']))->toBeFalse()
        ->and(PersonalizationSchema::chargesSurcharge($product, ['apagado' => 'x']))->toBeFalse()
        ->and(PersonalizationSchema::chargesSurcharge($product, ['nome' => 'Ana']))->toBeTrue();
});
```

- [ ] **Step 2: Correr e ver falhar**

Run: `php artisan test tests/Unit/PersonalizationSchemaTest.php`
Expected: FAIL, "Class App\Shop\Personalization\PersonalizationSchema not found"

- [ ] **Step 3: Implementar `PersonalizationSchema`** com as assinaturas acima. Se o teste unitário precisar da BD por causa da factory, passa para `tests/Feature/Shop/PersonalizationSchemaTest.php`.

- [ ] **Step 4: Correr e ver passar**

Run: `php artisan test tests/Unit/PersonalizationSchemaTest.php`
Expected: PASS

- [ ] **Step 5: Commit** — `feat: regras e normalizacao dos campos de personalizacao`

---

### Task 2: Gravar a personalização pelo backoffice

**Files:**
- Modify: `app/Http/Requests/Product/StoreProductRequest.php` (`rules`, `prepareForValidation` para a vírgula da sobretaxa e `""` para null, `after`, `attributes`)
- Modify: `app/Services/ProductService.php` (`store`, `update`: novo `private personalizationToColumns(array $data, ?Product $product): array`)
- Modify: `app/Http/Controllers/Admin/ProductController.php` (`editingProduct`: acrescentar `personalizationFields` completos e `personalizationSurcharge` em euros)
- Test: `tests/Feature/Admin/ProductCrudTest.php`

**Interfaces:**
- Consumes: `PersonalizationSchema::rules()`, `::after()`, `::normalize()`.
- Produces: o pedido do produto aceita `personalization_fields` (lista) e `personalization_surcharge` (euros em texto). Só mexe nas colunas quando a chave `personalization_fields` vem no pedido. O MCP depende disto.
  - Props do `edit`: `editing.product.personalizationFields: PersonalizationFieldInput[]` e `editing.product.personalizationSurcharge: string` (`''` quando é null).

- [ ] **Step 1: Escrever os testes que falham** em `ProductCrudTest.php`:
  - `it('saves personalization fields and surcharge')`: o PUT com dois campos e `'personalization_surcharge' => '3,00'` grava `personalization_surcharge_cents === 300` e chaves `['nome', 'letra']`.
  - `it('keeps personalization when the request omits it')`: o PUT sem `personalization_fields` deixa o JSON igual.
  - `it('clears personalization with an empty list')`: com `[]`, os campos ficam `[]` e a sobretaxa fica `null`.
  - `it('rejects a choice field without options')`: a sessão traz o erro `personalization_fields.0.options`.
- [ ] **Step 2: Correr e ver falhar** — `php artisan test tests/Feature/Admin/ProductCrudTest.php --filter=personalization` dá FAIL.
- [ ] **Step 3: Implementar.** O `normalize` recebe `$product?->personalization_fields ?? []` como `$existing`. A sobretaxa passa a cêntimos com `Money::fromDecimal`, e fica `null` quando a lista normalizada não tem campos que não sejam `note`.
- [ ] **Step 4: Correr e ver passar** — o mesmo comando dá PASS. Correr também `php artisan test tests/Feature/Admin/ProductFormPageTest.php` para confirmar as props.
- [ ] **Step 5: Commit** — `feat: o produto grava os campos de personalizacao`

---

### Task 3: MCP: `product_create`, `product_update` e `product_get`

**Files:**
- Modify: `app/Mcp/Tools/Write/ProductUpdateTool.php` (`FIELDS`, `schema`, `$current`, a coluna da sobretaxa no registo de alterações, descrição)
- Modify: `app/Mcp/Tools/Write/ProductCreateTool.php` (`schema`, campos aceites)
- Modify: `app/Mcp/Presenters/CatalogPresenter.php:66` (devolver `PersonalizationSchema::fields($product)` em vez do JSON cru)
- Test: Create `tests/Feature/Mcp/ProductPersonalizationToolTest.php` (seguir o arranque de `tests/Feature/Mcp/ProductDeleteToolTest.php`)

**Interfaces:**
- Consumes: o pedido do produto da Task 2 (`UpdateProductRequest` através do `FormRequestRunner`).
- Produces: `personalization_fields` no schema da ferramenta é um array de objetos `{key?, label, type, required?, maxLength?, options?: [{value}]}`, e `personalization_surcharge` é uma string em euros.
  - A descrição do `product_update` diz que mandar a lista substitui-a toda, que `[]` tira a personalização, que um campo sem `key` com o mesmo rótulo mantém a chave, e que as traduções se mantêm.

- [ ] **Step 1: Escrever os testes que falham:**
  - `it('creates a product with personalization')`: o `product_create` com um `text` e uma `choice` devolve `product.personalization_fields[1].options` com 2 itens.
  - `it('update replaces the list and keeps translations')`: há um produto com `label_i18n.en`, o `product_update` manda a lista sem `label_i18n`, e o JSON gravado mantém o `en`.
  - `it('update without personalization keeps it')`: o `product_update` só com `name` deixa os campos iguais.
  - `it('update rejects an invalid list')`: um `choice` com 1 opção dá `isError` e uma mensagem que fala em opções.
  - `it('logs before and after of the personalization')`: `$this->changes` tem `personalization_fields`.
- [ ] **Step 2: Correr e ver falhar** — `php artisan test tests/Feature/Mcp/ProductPersonalizationToolTest.php` dá FAIL.
- [ ] **Step 3: Implementar.** No `$current` do update, `personalization_fields` vai como está gravado e a sobretaxa vai em euros (`Money::toDecimal`), como o `market_price`.
- [ ] **Step 4: Correr e ver passar** — o mesmo comando dá PASS. Correr também `php artisan test tests/Feature/Mcp` para apanhar regressões nos outros testes do catálogo.
- [ ] **Step 5: Commit** — `feat: MCP configura a personalizacao dos produtos`

---

### Task 4: Backoffice: secção "Personalização" no formulário

**Files:**
- Create: `resources/js/components/admin/personalization-editor.tsx`
- Modify: `resources/js/pages/admin/produtos/form.tsx` (tipo `ProductFormData`, valores iniciais do `useForm`, nova `<section>` com `SectionTitle`)
- Modify: `resources/js/types/` (onde vive o tipo do produto em edição; acrescentar `PersonalizationFieldInput`)

**Interfaces:**
- Consumes: props da Task 2.
- Produces:
  - `type PersonalizationFieldInput = { key?: string; label: string; type: 'text' | 'number' | 'choice' | 'note'; required: boolean; maxLength: number | null; options: { value: string; locked: boolean }[] }`. O `locked` é só do ecrã: as opções que vieram do servidor ficam com o `value` só de leitura.
  - `<PersonalizationEditor fields={...} surcharge={...} onChange={(fields, surcharge) => void} errors={errors} />`.

- [ ] **Step 1: Implementar o editor.** Tem acrescentar (no máximo 5), remover, subir e descer. Por campo: rótulo, tipo, obrigatório e máximo de caracteres (escondido em `number` e `choice`). As opções só aparecem em `choice`, com acrescentar e remover. As que já vinham gravadas aparecem só de leitura, com a dica "Para mudar o nome, remove e acrescenta outra". Uma chave existente nunca se edita nem se mostra. Os erros vêm por `personalization_fields.N.campo`. Ao enviar, tira o `locked`.
- [ ] **Step 2: Verificar tipos e lint** — `npm run types:check` e `npm run lint:check` saem sem erros.
- [ ] **Step 3: Verificar no browser.** Seguir a memória "Ver a montra localmente" (cópia descartável da BD + `php artisan serve --no-reload`). Criar um produto com Nome (texto, 12) + Letra (escolha, 3 opções) + Nota, com sobretaxa de 3,00. Gravar, reabrir e confirmar que os campos e a sobretaxa voltam e que as opções gravadas estão só de leitura. Tirar uma captura de ecrã.
- [ ] **Step 4: Commit** — `feat: editor de personalizacao no formulario do produto`

---

### Task 5: Montra e carrinho: escolha, nota e sobretaxa

**Files:**
- Modify: `app/Store/ProductDetail.php:205` (`personalization()`: usar `PersonalizationSchema::fields`, devolver `type` real e `options: list<{value,label}>` traduzidas)
- Modify: `app/Shop/CartService.php:185` (`personalizationFor`: `choice` tem de ser um `value` das opções, e `note` respeita o `maxLength`)
- Modify: `app/Shop/CartQuoter.php:117-118` (sobretaxa via `PersonalizationSchema::chargesSurcharge`)
- Modify: `app/Gifts/GiftResolver.php` (só se ler `type` diretamente; o brinde passa pelo `personalizationFor`)
- Create: `resources/js/components/store/personalization-inputs.tsx`
- Modify: `resources/js/components/store/buy-box.tsx:135-208`, `resources/js/components/store/cart-gift.tsx:166-205`, `resources/js/types/shop.ts:23` (`PersonalizationField` ganha `type: 'text'|'number'|'choice'|'note'` e `options?: {value: string; label: string}[]`)
- Modify: `lang/{pt,es,en,fr}/store.php` (`cart.errors.choice`, `cart.choose`, `cart.chars_left`)
- Test: `tests/Feature/Shop/CartServiceTest.php`, `tests/Feature/Shop/CartQuoterTest.php`, `tests/Feature/Store/ProductPageTest.php`

**Interfaces:**
- Consumes: `PersonalizationSchema::fields()`, `::chargesSurcharge()`.
- Produces: `<PersonalizationInputs fields values onChange errors idPrefix />`. Mostra `text` e `number` como `Input`, `choice` como `select` nativo com a primeira opção vazia "Escolhe…" e `note` como `textarea` com contador. É usado nas Tasks 5 e 7.

- [ ] **Step 1: Escrever os testes que falham:**
  - `CartServiceTest`: `it('accepts a choice that is one of the options')` grava `['letra' => 'Redonda']`. `it('rejects a choice outside the options')` lança `ValidationException` com a chave `personalization.letra`. `it('limits a note to its maxLength')`.
  - `CartQuoterTest`: `it('note alone has no surcharge')` dá `surchargeCents === 0` com uma linha `['nota' => 'oferta']`. `it('charges surcharge for a text value')` dá 300.
  - `ProductPageTest`: `it('sends choice options translated')` dá `personalization.fields.1.options.0.label === 'Rounded'` em `/en/...`. `it('legacy field renders as text')`.
- [ ] **Step 2: Correr e ver falhar** — `php artisan test tests/Feature/Shop/CartServiceTest.php tests/Feature/Shop/CartQuoterTest.php tests/Feature/Store/ProductPageTest.php` dá FAIL nos testes novos.
- [ ] **Step 3: Implementar o servidor** (ProductDetail, CartService, CartQuoter) e as frases nos quatro idiomas.
- [ ] **Step 4: Correr e ver passar** — o mesmo comando dá PASS. Correr também `php artisan test tests/Unit/StoreTranslationKeysTest.php tests/Unit/StoreTranslationsTest.php`.
- [ ] **Step 5: Implementar `PersonalizationInputs`** e trocar o bloco de campos do `buy-box` e do `cart-gift` por ele, sem mudar o resto do comportamento.
- [ ] **Step 6: Verificar** — `npm run types:check` e `npm run lint:check` saem limpos. No browser, com o produto da Task 4: escolher a letra, escrever a nota, adicionar ao carrinho, e confirmar a linha e a sobretaxa. Experimentar também só a nota e ver que a sobretaxa é 0.
- [ ] **Step 7: Commit** — `feat: escolha e nota na montra; a nota nao cobra sobretaxa`

---

### Task 6: Apresentação única: carrinho, encomenda, email, alerta e aviso no checkout

**Files:**
- Create: `app/Shop/Personalization/PersonalizationDisplay.php`
- Modify: `app/Shop/CartPresenter.php:161` (delegar)
- Modify: `app/Support/OrderPresenter.php:341` (delegar com `$item->variant?->product`, incluindo apagados)
- Modify: `resources/views/mail/orders/confirmation.blade.php:19-21` (linha com `↳ Rótulo: valor` por cada par, passado por `e()`)
- Modify: `app/Alerts/OrderAlerts.php:264` (`itemLines`: acrescentar `  ↳ Rótulo: valor` por par, em português)
- Modify: `resources/js/pages/store/checkout.tsx:265` (aviso debaixo das linhas com personalização) e `lang/{pt,es,en,fr}/store.php` (`checkout.check_personalization` = "Confere o texto: a peça é feita tal como escreveste.")
- Test: Create `tests/Feature/Shop/PersonalizationDisplayTest.php`. Modify `tests/Feature/Alerts/OrderAlertsTest.php`. Para o email, seguir o padrão do teste de email de confirmação que já existe (procurar `OrderConfirmationMail` em `tests/`).

**Interfaces:**
- Consumes: `PersonalizationSchema::fields()`.
- Produces: `PersonalizationDisplay::pairs(?Product $product, array $values, string $locale): list<array{label: string, value: string}>`. O rótulo vem traduzido; se não houver tradução, vem o `label`; se o campo já não existir, vem a chave formatada (`Str::of($key)->replace('_',' ')->ucfirst()`). Num `choice`, o valor vem traduzido pela `label_i18n` da opção; se a opção já não existir, vem o valor guardado. Valores não escalares passam a JSON, como hoje.

- [ ] **Step 1: Escrever os testes que falham** em `PersonalizationDisplayTest`:
  - `it('translates label and choice option')`: em `en` dá `[['label' => 'Font', 'value' => 'Rounded']]`.
  - `it('unknown key falls back to formatted key')`: `['gift_message' => 'Olá']` com o produto `null` dá `label === 'Gift message'`.
  - `it('removed option shows the stored value')`.
  - `it('trashed product still labels')`: com o produto soft-deleted e um `OrderItem`, `OrderPresenter::personalization($item)` usa o rótulo do campo e não a chave.
  - `OrderAlertsTest`: `it('lists personalization under each item')`: a descrição tem `↳ Nome a gravar: Mariana`.
  - Teste do email: o HTML renderizado de `OrderConfirmationMail` contém `Mariana` e o rótulo no idioma do email.
- [ ] **Step 2: Correr e ver falhar** — `php artisan test tests/Feature/Shop/PersonalizationDisplayTest.php tests/Feature/Alerts/OrderAlertsTest.php` dá FAIL.
- [ ] **Step 3: Implementar** o `PersonalizationDisplay` e ligá-lo nos quatro sítios, mais o aviso no checkout.
- [ ] **Step 4: Correr e ver passar** — o mesmo comando dá PASS. Correr também `php artisan test tests/Feature/Shop tests/Feature/Admin/ProductionBoardTest.php tests/Unit/EmailTranslationsTest.php tests/Unit/StoreTranslationKeysTest.php`.
- [ ] **Step 5: Commit** — `feat: a personalizacao aparece revista no checkout, no email e no alerta`

---

### Task 7: Formulário "Tenho interesse" com os mesmos tipos

**Files:**
- Modify: `app/Http/Requests/Conversation/OpenConversationRequest.php:81-82` (`personalization.*` passa a `max:200`)
- Modify: `app/Services/ConversationService.php:511` (`personalization()`: para cada campo de `PersonalizationSchema::fields`, um `choice` fora das opções sai, e o texto é cortado ao `maxLength` do campo, com teto de 200, em vez de 100)
- Modify: `resources/js/components/store/conversation-form.tsx:182-205` (usar `PersonalizationInputs`; a prop `personalization` passa a `PersonalizationField[]`) e `resources/js/blocks/product-main.tsx:391`
- Test: `tests/Feature/Conversations/PublicConversationTest.php`

**Interfaces:**
- Consumes: `PersonalizationSchema::fields()`, `<PersonalizationInputs>` da Task 5.

- [ ] **Step 1: Escrever os testes que falham:** `it('keeps a 150 character note')`, `it('drops a choice outside the options')` e `it('cuts text to the field maxLength')`.
- [ ] **Step 2: Correr e ver falhar** — `php artisan test tests/Feature/Conversations/PublicConversationTest.php` dá FAIL.
- [ ] **Step 3: Implementar** o servidor e trocar os inputs do formulário de conversa.
- [ ] **Step 4: Correr e ver passar** — o mesmo comando dá PASS. `npm run types:check` sai limpo.
- [ ] **Step 5: Commit** — `feat: o Tenho interesse usa os mesmos campos de personalizacao`

---

### Task 8: Traduções das opções (backoffice e MCP)

**Files:**
- Modify: `app/Services/TranslationService.php` (`productForm` em ~134: incluir as opções por campo `choice`; `setPersonalizationLabels` em ~307 passa a aceitar também opções; o `store` de ~58 lê `personalization_options`)
- Modify: `app/Http/Requests/Translation/ProductTranslationRequest.php:27` (`personalization_options` array: `chave => [value => rótulo]`, rótulo `max:60`)
- Modify: `app/Mcp/Tools/Write/Translations/ProductTranslationSetTool.php:42-59` (parâmetro `personalization_option_labels`)
- Modify: `resources/js/components/admin/content-translations.tsx:231` (uma linha por opção, debaixo do rótulo do campo)
- Test: `tests/Feature/Mcp/TranslationToolsTest.php`, `tests/Feature/Store/ContentTranslationsTest.php`

**Interfaces:**
- Consumes: a forma `options[].label_i18n` da Task 1.
- Produces: `TranslationService::store(..., ['personalization_options' => ['letra' => ['Redonda' => 'Rounded']]])` grava em `options[i].label_i18n[locale]`. Um rótulo vazio remove a tradução, como acontece nos rótulos dos campos. Grava com `saveQuietly`.

- [ ] **Step 1: Escrever os testes que falham:** `it('translates choice options via MCP')` (o `product_translation_set` com `personalization_option_labels` grava o `en`) e `it('shows choice options in the translations block')`.
- [ ] **Step 2: Correr e ver falhar** — `php artisan test tests/Feature/Mcp/TranslationToolsTest.php tests/Feature/Store/ContentTranslationsTest.php` dá FAIL.
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Correr e ver passar** — o mesmo comando dá PASS. `npm run types:check` sai limpo.
- [ ] **Step 5: Commit** — `feat: traducao das opcoes de personalizacao`

---

### Task 9: Verificação final

- [ ] `php artisan test tests/Feature/Shop tests/Feature/Admin tests/Feature/Mcp tests/Feature/Conversations tests/Feature/Store tests/Feature/Alerts tests/Unit`: tudo PASS. Correr por partes, se o tempo limite apertar.
- [ ] `npm run types:check`, `npm run lint:check` e `npm run format:check` saem limpos.
- [ ] No browser, de ponta a ponta: configurar pelo backoffice, comprar com nome + letra + nota em `/en`, ver a linha com o rótulo traduzido, ver no checkout o aviso "Confere o texto", e ver a encomenda no backoffice com os rótulos.
- [ ] Pelo MCP, contra a BD descartável: `product_update` com a lista e `product_get`, e confirmar que as traduções se mantêm.
