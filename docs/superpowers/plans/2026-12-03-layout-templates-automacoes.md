# Layout dos emails das automações pelo MCP — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Os templates das 10 automações passam a poder ter um layout próprio, feito de secções das campanhas e de blocos que a loja preenche, que o MCP lê, propõe (com pré-visualização HTML no backoffice) e grava com o "sim" do dono.

**Architecture:** Extrai-se do `NewsletterRenderer` um `SectionRenderer` público (sem mudar um byte das campanhas). Um registo `TemplateLayouts` diz, por template, que secções e blocos aceita, quais são obrigatórios e qual é o layout de origem. O layout grava-se em `content.layout` da linha do template (por língua, com versão e revisões). As mails das automações, com layout, saem por uma vista genérica que junta secções e blocos; sem layout, saem pelo Blade de hoje.

**Tech Stack:** Laravel 13 (PHPUnit, Pint, PHPStan/Larastan, Laravel MCP, mail markdown), Inertia + React + TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-03-layout-templates-automacoes-design.md`

## Global Constraints

- Sem migrações. O layout vive em `email_templates.content['layout']` (JSON que já existe).
- Templates com layout: `abandoned_cart`, `abandoned_payment`, `browse_abandonment`, `care_tips`, `review_request`, `win_back`, `first_order_anniversary`, `back_in_stock`, `newsletter_welcome_1`, `newsletter_welcome_2`. Os outros recusam `layout`.
- As campanhas e newsletters produzem **exatamente o mesmo HTML e texto** que hoje.
- Sem layout gravado na língua do envio → o Blade de hoje; as fixtures de `tests/Feature/Email/Templates/*` e `LocalizedMailChromeTest` não mudam.
- O rodapé, a saída da família (`partials.opt-out`) e o `back_in_stock.why` ficam sempre fora do layout.
- Máximo 30 entradas por layout (blocos dinâmicos contam); cada bloco dinâmico no máximo uma vez.
- `review_request` nunca aceita `coupon` nem `products`; `back_in_stock` só aceita `heading`, `text`, `image`, `divider`. Os restantes aceitam as 8 secções das campanhas.
- `template_save` mantém os dois passos e a confirmação de uso único de 10 minutos (`ConfirmationTokens::MINUTES`); a impressão digital passa a incluir o layout.
- Mensagens e descrições em português de Portugal; nenhuma mensagem de erro de layout fala em "campanha" ou "newsletter".
- PHP só no PowerShell (Herd); `composer test` estoura o timeout — correr as peças à mão. Laravel preso na 13.34. Nunca testar contra o servidor MCP ligado a esta conversa (é o de produção): o MCP testa-se só pelos testes.
- Ramo `feat/layout-templates`. Não incluir as alterações por commitar do painel "Para tratar hoje".

## Review Focus

- Layout gravado só em `pt` e cliente em `en` → recebe o Blade de hoje em inglês, não o layout português (teste na Tarefa 4).
- `{{nome}}` num título do layout com cliente sem nome → usa o fallback do template, nunca `{{nome}}` cru (teste na Tarefa 4).
- Cupão do layout desativado depois de gravado → o bloco sai vazio e o email sai na mesma (teste na Tarefa 4).
- `preview_url` aberto depois de a confirmação ser usada ou expirar → página "Esta proposta já não está disponível" (404), nunca 500 nem a proposta (teste na Tarefa 5).
- Restaurar uma revisão anterior ao layout → o layout desaparece também (volta ao Blade) (teste na Tarefa 3).

---

### Task 1: Extrair o `SectionRenderer` sem mudar as campanhas

**Files:**
- Create: `app/Email/Sections/SectionRenderer.php`
- Modify: `app/Newsletter/NewsletterRenderer.php` (os privados `heading`…`absolute`, linhas ~212–490, passam para lá; `renderIn` delega)
- Test: `tests/Feature/Newsletter/NewsletterRendererGoldenTest.php` (novo)

**Interfaces:**
- Produces: `final class SectionRenderer` (injetável) com:
  - `render(array $section, string $locale, Collection $products, ?\Closure $prose = null): ?array{html: string, text: string}` — uma secção; `$prose` (opcional) transforma os textos do dono (título, texto, rótulo do botão, títulos/textos das colunas, texto do cupão) antes de renderizar — é por aí que entram as variáveis dos templates. Null = como hoje.
  - `products(iterable<array> $sections): Collection` — os produtos à venda referidos pelas secções `products` (o atual `products(Newsletter)` passa a receber as secções).
  - `public const COLUMNS_CSS` (move-se do `NewsletterRenderer`, que o referencia).

- [ ] **Step 1: Write the golden test first, against the current code**: `test_every_section_type_renders_byte_identical` — uma `Newsletter` com as 8 secções (produtos e cupão reais da factory), `render()` em `pt` e `en`; grava `html` e `text` em `tests/Feature/Newsletter/fixtures/golden-{pt,en}.{html,txt}` na primeira execução (helper `ComparesMailFixtures` se servir) e compara nas seguintes.
- [ ] **Step 2: Run** `php artisan test --filter=NewsletterRendererGoldenTest` → PASS (fixtures criadas). Commit das fixtures em separado: `git commit -m "Fixtures das newsletters antes de extrair o renderizador"`.
- [ ] **Step 3: Implement** a extração. Nenhuma alteração de marcação.
- [ ] **Step 4: Run** `php artisan test --filter="Newsletter"` → PASS, golden incluído.
- [ ] **Step 5: Commit** · `git commit -m "Renderizador de seccoes extraido do NewsletterRenderer"`

### Task 2: O registo `TemplateLayouts` e a validação

**Files:**
- Create: `app/Email/Templates/TemplateLayouts.php`
- Modify: `app/Newsletter/NewsletterSections.php` (nova `cleanAllowed`; `clean` passa a chamá-la)
- Test: `tests/Feature/Email/Templates/TemplateLayoutsTest.php`

**Interfaces:**
- Produces:
  - `NewsletterSections::cleanAllowed(array $sections, list<string> $allowed, string $path = 'layout', string $tooMany = …): array` — a validação de hoje com a lista de tipos dada; `clean()` mantém a assinatura e as mensagens.
  - `final class TemplateLayouts`:
    - `const KEYS` (os 10), `const MAX = 30`.
    - `supports(string $key): bool`.
    - `blocks(string $key): array<string, array{required: bool, label: string}>` — tabela do spec (`title`, `intro`, `outro` em todos; `cart_items` + `recover_button` obrigatórios em `abandoned_cart`/`abandoned_payment`; `viewed_items` em `browse_abandonment`; `product_button` obrigatório em `back_in_stock`; `review_button` obrigatório em `review_request`; `shop_button` em `browse_abandonment`, `first_order_anniversary`, `newsletter_welcome_1`, `newsletter_welcome_2`, `win_back`; `best_sellers` só em `newsletter_welcome_2`).
    - `sections(string $key): list<string>` — os tipos de secção aceites (regras das restrições globais).
    - `default(string $key): list<array{type: string}>` — o layout de origem, pela ordem do Blade de hoje (ex. `abandoned_cart`: `title`, `intro`, `cart_items`, `recover_button`, `outro`).
    - `clean(string $key, mixed $layout): list<array<string, mixed>>` — lança `ValidationException` (chave `layout`) com: "Este template não aceita layout.", "Falta o bloco obrigatório «:label».", "O bloco «:type» não existe neste template.", "O bloco «:type» só pode aparecer uma vez.", "Um layout tem no máximo 30 secções.", e as mensagens de secção do `cleanAllowed` com o caminho `layout.N`. Blocos dinâmicos guardam-se como `['type' => '<nome>']`.

- [ ] **Step 1: Write the failing tests**: `test_default_layout_of_every_template_is_valid` (os 10); `test_missing_required_block_is_rejected` (carrinho sem `recover_button`); `test_block_from_another_template_is_rejected` (`cart_items` no `win_back`); `test_duplicate_block_is_rejected`; `test_review_request_refuses_coupon_and_products`; `test_back_in_stock_refuses_button`; `test_win_back_accepts_coupon` (código público válido); `test_unsupported_template_refuses_layout` (`order_confirmation`); `test_thirty_one_entries_are_rejected`; `test_text_section_is_purified` (`<script>` sai).
- [ ] **Step 2: Run** `php artisan test --filter="TemplateLayoutsTest|NewsletterBlocksTest"` → FAIL nos novos, verde nos de hoje.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** o mesmo → PASS.
- [ ] **Step 5: Commit** · `git commit -m "Registo dos layouts das automacoes e validacao"`

### Task 3: Gravar, ler, repor e restaurar o layout

**Files:**
- Modify: `app/Email/Templates/EmailTemplates.php` (`state`, `saveLayered`, `restore`, novo `resetLayout`)
- Test: `tests/Feature/Email/Templates/EmailTemplatesTest.php`

**Interfaces:**
- Consumes: `TemplateLayouts::clean` (Tarefa 2).
- Produces:
  - `state()` devolve também `'layout' => list<array>|null`.
  - `saveLayered(string $key, array $fields, int $expectedVersion, ?User $by, string $locale = 'pt', ?array $layout = null, bool $replaceLayout = false): EmailTemplate` — com `$replaceLayout`, `$layout` (já limpo pelo `TemplateLayouts::clean`, ou null para tirar) entra na mesma versão que os campos. Sem mudanças reais, não cria versão (como hoje).
  - `resetLayout(string $key, int $expectedVersion, ?User $by, string $locale = 'pt'): void` — tira o `layout` numa versão nova, mantendo os textos.
  - `restore()` passa a levar `layout` da revisão (presente ou ausente).

- [ ] **Step 1: Write the failing tests**: grava campos + layout numa só versão (versão +1, revisão com os dois); `state()['layout']` devolve-o; outra língua continua `null`; gravar o mesmo layout outra vez não cria versão; `resetLayout` tira o layout e mantém `intro`; restaurar uma revisão sem layout tira o layout atual; versão errada → `StaleTemplateException`.
- [ ] **Step 2: Run** `php artisan test --filter=EmailTemplatesTest` → FAIL nos novos.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** · `git commit -m "Layout gravado no template, com versao, revisoes e repor"`

### Task 4: As mails das automações saem pelo layout

**Files:**
- Create: `app/Mail/Concerns/RendersTemplateLayout.php`
- Create: `resources/views/mail/automations/layout.blade.php` e `resources/views/mail/automations/blocks/{title,cart-items,recover-button,viewed-items,product-button,review-button,shop-button,best-sellers}.blade.php` (extraídos dos Blades de hoje, mesma marcação)
- Modify: as 9 mails (`AbandonedCartMail`, `AbandonedPaymentMail`, `BrowseAbandonmentMail`, `CareTipsMail`, `ReviewRequestMail`, `WinBackMail`, `FirstOrderAnniversaryMail`, `BackInStockMail`, `NewsletterWelcomeMail`) — `content()`
- Modify: `app/Mail/Concerns/UsesEmailTemplate.php` (`$layoutOverride`, como o `$templateOverrides`), `app/Email/Templates/TemplatePreview.php` (`build(..., ?array $layout = null)`)
- Test: `tests/Feature/Email/Templates/AutomationLayoutTest.php`

**Interfaces:**
- Consumes: `SectionRenderer` (Tarefa 1), `TemplateLayouts` (Tarefa 2), `state()['layout']` (Tarefa 3).
- Produces:
  - No concern: `protected function layoutBlocks(): array<string, array<string, mixed>>` (abstrata — cada mail devolve, por bloco dinâmico, os dados para a sua vista) e `protected function layoutContent(string $fallbackView, array $with): Content` — se há layout (override ou gravado na língua do envio) devolve `markdown: 'mail.automations.layout'` com `entries` (cada uma `{html, text}` já renderizada pelo `SectionRenderer`, com `$prose` = `TemplateText::html/plain` com as variáveis e fallbacks do template, ou `{block, data}`), `head` (`COLUMNS_CSS` se houver colunas) e o resto do `$with`; senão devolve a `Content` de hoje com `$fallbackView`.
  - A vista `layout` termina com o `partials.opt-out` quando a mail tem `optOutLink`, e com o `back_in_stock.why` no `back_in_stock` — como os Blades de hoje.
  - Parte de texto: o `textViewData` usa o `text` de cada entrada.
  - `TemplatePreview::build(string $key, ?string $contactEmail, string $variant = …, array $overrides = [], string $locale = 'pt', ?array $layout = null)` — `$layout` não nulo pré-visualiza esse layout.

- [ ] **Step 1: Write the failing tests** (`AutomationLayoutTest`):
  - `test_without_layout_every_automation_is_unchanged`: as fixtures de hoje (`ComparesMailFixtures`) continuam iguais para os 10.
  - `test_default_layout_renders_every_automation`: com o layout de origem gravado, cada um dos 10 renderiza sem erro e mantém o seu link principal (`recoverLink`, `productLink`, `reviewLink` ou `shopLink`) e a saída.
  - `test_cart_layout_with_image_and_coupon`: `abandoned_cart` com `image` + `coupon` + blocos → HTML com a imagem absoluta, o código do cupão, os artigos e o link de retomar; texto simples com o código e o link.
  - `test_variables_in_sections_use_fallbacks`: título `Olá {{nome}}` com utilizador sem nome → o fallback do template.
  - `test_layout_in_pt_does_not_reach_en`: layout em `pt`, envio em `en` → igual à fixture inglesa de hoje.
  - `test_disabled_coupon_renders_empty_block`: cupão desativado depois de gravar → sem bloco de cupão, email renderiza.
  - `test_review_request_without_link_shows_reply_text`: `reviewLink` null → texto de responder, como hoje.
  - `test_preview_uses_the_given_layout`: `TemplatePreview::build(..., layout: [...])` reflete o layout sem gravar nada.
- [ ] **Step 2: Run** `php artisan test --filter=AutomationLayoutTest` → FAIL.
- [ ] **Step 3: Implement** — primeiro extrair os blocos para `mail/automations/blocks/*` e fazer os Blades de hoje incluí-los (fixtures têm de continuar verdes); depois o concern, a vista `layout` e as 9 mails.
- [ ] **Step 4: Run** `php artisan test --filter="AutomationLayoutTest|Templates|LocalizedMailChromeTest|Automation"` → PASS.
- [ ] **Step 5: Commit** · `git commit -m "Mails das automacoes saem pelo layout quando ha um gravado"`

### Task 5: MCP — ler, propor com `preview_url` e gravar

**Files:**
- Modify: `app/Mcp/Tools/Read/TemplateGetTool.php`, `app/Mcp/Tools/Read/TemplatesListTool.php`, `app/Mcp/Tools/Write/TemplateSaveTool.php`
- Create: `app/Email/Templates/TemplateProposals.php`
- Modify: `routes/web.php` (junto às rotas `marketing/templates`, ~linha 217) e `app/Http/Controllers/Admin/Marketing/EmailTemplateController.php` (novo `proposal`)
- Test: `tests/Feature/Mcp/TemplateLayoutToolsTest.php`, `tests/Feature/Email/Templates/TemplateAdminTest.php`

**Interfaces:**
- Consumes: Tarefas 2–4.
- Produces:
  - `template_get`: + `layout` (o gravado ou `null`), `default_layout`, `blocks` (`TemplateLayouts::blocks`), `sections` (tipos aceites); nos templates sem suporte, `layout_supported: false` e sem os outros.
  - `templates_list`: + `has_layout: bool` por template e língua.
  - `template_save`: schema + `layout` (array ou null; descrição em pt com o exemplo do carrinho: imagem de topo, `title`, `intro`, `cart_items`, `coupon`, `recover_button`, `outro`). `fields` deixa de ser obrigatório se vier `layout`; pelo menos um dos dois. Impressão digital com o layout limpo. Primeiro passo devolve também `preview_url`.
  - `TemplateProposals::put(string $token, array{key: string, locale: string, fields: array, layout: array|null, replace_layout: bool} $proposal): void` / `get(string $token): ?array` / `forget(string $token): void` — cache `mcp:template-proposal:{sha256(token)}`, 10 minutos; o segundo passo do `template_save` faz `forget`.
  - Rota `GET admin/marketing/templates/proposta/{token}` → `admin.marketing.templates.proposal`, mesmo middleware das outras rotas de templates; responde o HTML de `TemplatePreview::build` com os campos e o layout da proposta (cabeçalhos `no-store`, `noindex` como o `preview`); sem proposta → 404 com "Esta proposta já não está disponível. Pede ao Claude uma nova pré-visualização."

- [ ] **Step 1: Write the failing tests**: `template_get` de `abandoned_cart` sem nada gravado traz `default_layout` e `blocks` com `recover_button.required = true`; `template_get` de `order_confirmation` traz `layout_supported: false`; `template_save` com `layout` sem `confirmacao` não grava e devolve `preview_url`; abrir o `preview_url` como admin mostra o HTML proposto; como não-admin → 403; segundo passo com a mesma `confirmacao` grava o layout e o link passa a 404; mudar o layout entre os dois passos → `EXPIRED_MESSAGE`; layout inválido → erro com a mensagem do `TemplateLayouts`; `layout: null` no segundo passo volta ao Blade; `templates_list` marca `has_layout`.
- [ ] **Step 2: Run** `php artisan test --filter="TemplateLayoutToolsTest|TemplateToolsTest|TemplateAdminTest"` → FAIL nos novos.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** · `git commit -m "MCP le, propoe com pre-visualizacao e grava o layout dos templates"`

### Task 6: Backoffice — ver o layout e repor o original

**Files:**
- Modify: `app/Http/Controllers/Admin/Marketing/EmailTemplateController.php` (`edit` passa `hasLayout`; novo `resetLayout`)
- Modify: `routes/web.php` (`POST marketing/templates/{key}/layout/repor` → `admin.marketing.templates.layout.reset`)
- Modify: `resources/js/pages/admin/templates/edit.tsx`
- Test: `tests/Feature/Email/Templates/TemplateAdminTest.php`

**Interfaces:**
- Consumes: `EmailTemplates::resetLayout`, `state()['layout']`.
- Produces: com layout, um aviso no topo do editor: "Este email tem um layout próprio, feito pelo Claude. Os textos abaixo continuam a valer dentro dele." com o botão **Repor layout original** (`ConfirmDialog`: "O email volta ao aspeto de origem. Os textos ficam como estão."). Toast: "Layout reposto." A pré-visualização que já existe mostra o email com o layout (não precisa de mudar). Revisões: a lista existente; uma revisão que mudou o layout leva a etiqueta "layout".

- [ ] **Step 1: Write the failing tests**: `edit` com layout → `hasLayout = true`; `POST` de repor com a versão certa tira o layout e redireciona com o toast; versão errada → erro de versão como no `reset` de hoje; utilizador sem acesso ao marketing → 403.
- [ ] **Step 2: Run** `php artisan test --filter=TemplateAdminTest` → FAIL nos novos.
- [ ] **Step 3: Implement** o controller, a rota e o ecrã.
- [ ] **Step 4: Run** `php artisan test --filter=TemplateAdminTest`; `npm run types:check`; `npm run lint:check`; `vendor/bin/pint --test`; `vendor/bin/phpstan analyse` → verde.
- [ ] **Step 5: Commit** · `git commit -m "Backoffice mostra o layout proprio e repoe o original"`

### Task 7: Verificação

- [ ] `php artisan test --filter="Email|Newsletter|Mcp|Automation"` → verde.
- [ ] Na cópia descartável da BD com `php artisan serve --no-reload`: gravar (por tinker, com `EmailTemplates::saveLayered`) um layout do carrinho com imagem e cupão; ver a pré-visualização em Marketing → Templates, o aviso e o "Repor layout original"; abrir um `preview_url` gerado por tinker com o `TemplateSaveTool` e confirmar que expira.
- [ ] Capturas de ecrã para o dono.
