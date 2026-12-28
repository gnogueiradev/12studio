# Cores do conjunto: plano

**Objetivo:** escolher as cores de um conjunto com três lugares e uma paleta, só no tamanho a que pertencem.

**Desenho:** `docs/superpowers/specs/2026-12-28-cores-do-conjunto-design.md`

**Arquitetura:** cada campo de personalização ganha `sizes`. `PersonalizationSchema::fields($product, $variant)` passa a devolver só os campos da variante, e quem valida, cobra ou mostra usa-a. Na montra, `PersonalizationInputs` junta campos de cores iguais num `ColorPaletteInputs`.

## Restrições

- Sem migrações. Produtos sem `sizes` ficam exatamente como estão.
- Um tamanho que já não existe nunca pode travar a gravação do produto no backoffice.
- Textos nos quatro idiomas. Só tokens da marca (o `DesignTokensTest` chumba cores do Tailwind).
- Uma coisa pesada de cada vez na máquina. PHP pelo PowerShell.

## Tarefa 1: a regra no servidor

**Ficheiros:** `PersonalizationSchema.php`, `CartService.php`, `CartQuoter.php`, `GiftResolver.php`, `ConversationService.php`, `ProductDetail.php`, `CartPresenter.php`; teste novo `tests/Feature/Shop/PersonalizationSizesTest.php`.

**Produz:**
- `PersonalizationSchema::fields(Product $product, ?Variant $variant = null): list` (cada campo com `sizes: list<string>`)
- `PersonalizationSchema::valuesFor(Variant $variant, array $values): array` (tira os valores dos campos de outro tamanho; as chaves desconhecidas ficam)
- `PersonalizationSchema::chargesSurcharge(Product, array $values, ?Variant = null): bool`
- `ProductDetail::personalization(Product, string $locale, ?Variant = null)`; na página, cada campo leva `variantIds: list<int>|null`

**Testes:**
- [ ] a "1 rena" não grava, não exige e não cobra os campos do conjunto; o conjunto sim
- [ ] tamanho com outra caixa ou espaços conta como o mesmo
- [ ] nenhum tamanho do campo existe: vale para todas as variantes
- [ ] um carrinho já gravado com cores a mais fica limpo na cotação
- [ ] brinde e conversa seguem a mesma regra
- [ ] a página leva `variantIds`, e o "Corrigir" só os campos da linha

## Tarefa 2: configurar

**Ficheiros:** `PersonalizationSchema.php` (rules, after, normalize), `ProductCreateTool.php`, `ProductUpdateTool.php`, `personalization-editor.tsx`, `form.tsx`, `types/catalog.ts`; testes em `ProductCrudTest.php` e `ProductPersonalizationToolTest.php`.

**Testes:**
- [ ] `sizes` grava-se sem repetidos; sem `sizes` no pedido, o gravado mantém-se; `[]` limpa
- [ ] um tamanho que o produto não tem é recusado, exceto se já estava gravado
- [ ] o editor mostra "Só nestes tamanhos" quando o produto tem dois ou mais tamanhos

## Tarefa 3: a montra

**Ficheiros:** criar `components/store/color-palette-inputs.tsx`; alterar `personalization-inputs.tsx`, `lib/personalization.ts`, `buy-box.tsx`, `product-main.tsx`, `types/shop.ts`, `lang/*/store.php`; teste novo `resources/js/test/color-palette.test.tsx`.

**Produz:** `fieldsForVariant(fields, variantId)`, `groupFields(fields): PersonalizationField[][]`, `isPalette(group): boolean`.

**Testes:**
- [ ] três toques enchem os três lugares, por ordem; a mesma cor pode repetir-se
- [ ] tocar num lugar e numa cor corrige só esse
- [ ] tirar a cor num campo opcional; num obrigatório não se oferece
- [ ] obrigatório em falta: erro à vista e foco no lugar
- [ ] trocar para "1 rena" esconde os campos e não os envia
- [ ] opções sem cor continuam em lista

## Tarefa 4: provas

- [ ] Pint, PHPStan, suites Unit e Feature, ESLint, Prettier, tsc, Vitest
- [ ] Browser numa cópia descartável da base de dados: telemóvel e computador, claro e escuro
- [ ] Revisão independente

## A vigiar

- Duplo toque na última cor não a pode apagar: tirar a cor é um botão próprio.
- Mudar o nome do tamanho depois de ligar os campos: o produto continua a gravar-se, e os campos voltam a aparecer em todos.
- Variante do conjunto arquivada: os campos não passam para a "1 rena".
- Depois de adicionar ao carrinho, a paleta recomeça no primeiro lugar.
- Produto em que o seletor de tamanho não aparece (um só tamanho): as bolinhas de cor nunca desaparecem.
