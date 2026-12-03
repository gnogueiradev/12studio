# Logotipo no backoffice e nos emails — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O logotipo carregado no tema passa a aparecer no cabeçalho dos emails, na barra lateral do backoffice e nas páginas de entrada, e pode ser escolhido também em Definições.

**Architecture:** Uma só fonte — o `logo` (id de `Media`) dentro do setting `theme` do `ThemeSettings`. O `ThemeSettings` ganha dois leitores (URL para emails, absoluto e só PNG/JPG; e o URL relativo que já existe). O URL vai no prop partilhado `brand.logo`; um componente `BrandMark` decide entre imagem e "12". Em Definições, uma rota só do dono grava o `logo` sem tocar no resto do tema.

**Tech Stack:** Laravel 13 (PHPUnit, Pint, PHPStan/Larastan), Inertia + React + TypeScript (Wayfinder, ESLint, tsc).

**Spec:** `docs/superpowers/specs/2026-12-03-logo-backoffice-emails-design.md`

## Global Constraints

- Sem migrações: tudo vive na tabela `settings` (chave `theme`), que já existe. A BD tem dados em produção.
- Sem logotipo carregado, tudo fica exatamente como hoje — as fixtures de email em `tests/Feature/Email/LocalizedMailChromeTest.php` têm de continuar verdes sem as tocar.
- O logotipo é do dono: gravar a partir das Definições exige `isOwner()`, como o Tema (`UpdateThemeRequest::authorize`).
- Emails só levam o logotipo se o `Media.mime` for `image/png` ou `image/jpeg`; caso contrário (webp, ou sem logotipo) fica o nome da loja em texto.
- O disco `public` dá URLs **relativos** (`config/filesystems.php`); nos emails o URL tem de ser absoluto, prefixado com `config('app.url')`.
- Na imagem do email **não usar `class="logo"`**: o CSS do tema de mail do Laravel força `.logo` a 75×75. Estilo inline: `height:48px;max-height:48px;width:auto;border:0`.
- Textos visíveis em português de Portugal.
- PHP só corre no PowerShell (Herd). `composer test` estoura o timeout: correr as peças à mão.
- Trabalho no ramo `feat/logo-marca`. A árvore tem alterações do painel "Para tratar hoje" por commitar (`DashboardController`, `dashboard.tsx`, `dashboard.ts`, `DashboardTest.php`, `today-tasks.tsx`): **nunca** as incluir nos commits deste plano — `git add` só dos ficheiros de cada tarefa.

## Review Focus

- Logotipo webp carregado no Tema → o email mostra o nome em texto, nunca uma imagem partida (teste na Tarefa 1).
- `Media` do logotipo apagado da biblioteca depois de escolhido → nem email nem backoffice partem; voltam ao nome/"12" (teste na Tarefa 1 e na Tarefa 2).
- "Repor tema original" no Tema → hoje apaga o setting todo, logotipo incluído; com o campo em Definições isso surpreende. Passa a manter `logo` e `favicon` (teste na Tarefa 3).
- Admin que não é dono abre as Definições → não vê o campo e o PATCH devolve 403 (teste na Tarefa 3).
- Gravar o logotipo em Definições com o tema ainda de origem → não pode passar a emitir CSS de tema (`isCustom()` continua false) (teste na Tarefa 3).

---

### Task 1: Logotipo no cabeçalho dos emails

**Files:**
- Modify: `app/Services/ThemeSettings.php` (junto a `logoUrl()`, ~linha 177)
- Modify: `resources/views/vendor/mail/html/message.blade.php:10-14`
- Test: `tests/Feature/Email/MailLogoTest.php` (novo)

**Interfaces:**
- Produces: `ThemeSettings::emailLogoUrl(): ?string` — URL absoluto (`rtrim(config('app.url'), '/')` + URL relativo do disco `public`) quando o `Media` do logotipo existe e tem `mime` `image/png` ou `image/jpeg`; senão `null`.

- [ ] **Step 1: Write the failing tests** em `MailLogoTest` (PHPUnit, `RefreshDatabase`), a renderizar um mailable que use o layout (ex.: `OrderShippedMail`, como em `BrandSettingsTest`) com `->render()`:
  - `test_without_logo_the_header_is_the_shop_name`: sem setting → HTML contém o nome da loja dentro de `class="header"` e não contém `<img`.
  - `test_png_logo_goes_in_the_header_with_an_absolute_url`: `Media::factory()` com `mime = image/png`, `path = media/x.png`; `settings theme.logo = id`; `config(['app.url' => 'https://loja.test'])` → HTML contém `src="https://loja.test/storage/media/x.png"`, `alt="<nome da loja>"`, e não contém `class="logo"`.
  - `test_webp_logo_falls_back_to_the_name`: mime `image/webp` → sem `<img` no header.
  - `test_deleted_logo_media_falls_back_to_the_name`: `theme.logo` aponta para um id que não existe → sem `<img`.
- [ ] **Step 2: Run** `php artisan test --filter=MailLogoTest` → FAIL (`emailLogoUrl` não existe / sem `<img>`).
- [ ] **Step 3: Implement** `emailLogoUrl()` (uma query a `Media` por `path`+`mime`) e, no `message.blade.php`, `@inject('theme', 'App\Services\ThemeSettings')`; no slot do `<x-mail::header>`, `@if ($logo = $theme->emailLogoUrl())` → `<img src="{{ $logo }}" alt="{{ $brand->name() }}" style="height:48px;max-height:48px;width:auto;border:0">`, `@else` → o nome como hoje.
- [ ] **Step 4: Run** `php artisan test --filter="MailLogoTest|LocalizedMailChromeTest"` → PASS (fixtures intactas).
- [ ] **Step 5: Commit** `git add app/Services/ThemeSettings.php resources/views/vendor/mail/html/message.blade.php tests/Feature/Email/MailLogoTest.php` · `git commit -m "Logotipo no cabecalho dos emails"`

### Task 2: Logotipo na barra lateral e nas páginas de entrada

**Files:**
- Modify: `app/Http/Middleware/HandleInertiaRequests.php:50` (prop `brand`)
- Modify: `resources/js/types/global.d.ts:16`
- Create: `resources/js/components/brand-mark.tsx`
- Modify: `resources/js/components/app-logo.tsx`
- Modify: `resources/js/layouts/auth/auth-card-layout.tsx:30`, `auth-simple-layout.tsx:21`, `auth-split-layout.tsx:21,31`
- Test: `tests/Feature/Admin/BrandSettingsTest.php` (acrescentar)

**Interfaces:**
- Consumes: `ThemeSettings::logoUrl(): ?string` (já existe; relativo).
- Produces: prop partilhado `brand: { name: string; tagline: string; logo: string | null }`. Componente `BrandMark({ className?: string; iconClassName?: string })`: com `brand.logo` → `<img src alt={brand.name} className="h-full w-auto object-contain">`; sem ele → `<AppLogoIcon className={iconClassName} />`.

- [ ] **Step 1: Write the failing tests** em `BrandSettingsTest`:
  - `test_shared_brand_has_no_logo_by_default`: `get(route('home'))` → `where('brand.logo', null)`.
  - `test_shared_brand_carries_the_theme_logo_url`: `Media` com `path = media/x.png` e `theme.logo = id` → `where('brand.logo', '/storage/media/x.png')`.
- [ ] **Step 2: Run** `php artisan test --filter=BrandSettingsTest` → FAIL.
- [ ] **Step 3: Implement** — em `HandleInertiaRequests`, injetar `ThemeSettings` e partilhar `'brand' => [...$this->brand->toArray(), 'logo' => $this->theme->logoUrl()]` (não mexer no `BrandSettings::toArray()`, que alimenta o formulário da marca). Atualizar o tipo em `global.d.ts`. Criar `BrandMark`.
  - `AppLogo`: com `brand.logo`, mostrar só a imagem (altura 32px, `max-w-full`) no lugar do quadrado "12" + nome, e escondê-la com a barra recolhida (`group-data-[collapsible=icon]:hidden`), mostrando aí o quadrado "12" de hoje. Sem logotipo, exatamente o JSX atual.
  - Layouts de entrada: trocar cada `<AppLogoIcon …/>` por `<BrandMark iconClassName="…as classes atuais…" className="h-9" />` (no split, `h-8` e `h-10 sm:h-12` como hoje).
- [ ] **Step 4: Run** `php artisan test --filter=BrandSettingsTest`; `npm run types:check`; `npm run lint:check` → PASS / sem erros.
- [ ] **Step 5: Commit** dos ficheiros desta tarefa · `git commit -m "Logotipo na barra lateral e nas paginas de entrada"`

### Task 3: Escolher o logotipo nas Definições (só o dono) e o "Repor" que o mantém

**Files:**
- Create: `app/Http/Requests/Setting/UpdateLogoRequest.php`
- Modify: `app/Http/Controllers/Admin/SettingController.php` (`index` e novo `updateLogo`)
- Modify: `routes/web.php` (junto a `definicoes/marca`, ~linha 327, dentro de `Route::middleware('owner')`)
- Modify: `app/Services/ThemeSettings.php` (novo `withLogo`)
- Modify: `app/Http/Controllers/Admin/Store/ThemeController.php:80-89` (`reset`)
- Modify: `resources/js/components/admin/brand-settings-panel.tsx`, `resources/js/pages/admin/definicoes/index.tsx`
- Test: `tests/Feature/Admin/BrandSettingsTest.php`, `tests/Feature/Store/ThemeSettingsTest.php`

**Interfaces:**
- Consumes: `brand.logo` (Tarefa 2); `ImageField` de `@/components/admin/montra/media-picker` (props `id`, `value: number|null`, `preview: string|null`, `onChange(id, src)`).
- Produces:
  - Rota `PATCH admin/definicoes/logotipo` → `admin.definicoes.logotipo`, middleware `owner`.
  - `UpdateLogoRequest`: `authorize()` = `isOwner()`; regra `'logo' => ['nullable', 'integer', Rule::exists(Media::class, 'id')]`; atributo `logo` → "logotipo".
  - `ThemeSettings::withLogo(?int $mediaId): array` — devolve o setting `theme` **guardado** (bruto, `[]` se nada) com só `logo` trocado; o controller grava-o com `SettingService::set(ThemeSettings::KEY, …)`. Nunca grava `values()` (isso fixava cores de origem).
  - `SettingController::index` passa também `logo: { id: int|null, url: string|null }` e `canEditLogo: bool` (= `isOwner()`).
  - Toast: "Logotipo atualizado." · redirect `admin.definicoes.index`.

- [ ] **Step 1: Write the failing tests**:
  - `test_owner_sets_the_logo_from_settings` (BrandSettingsTest): dono faz PATCH com `logo = media id` → redirect; `ThemeSettings::values()['logo'] === id`; cores continuam as de origem e `isCustom()` é false.
  - `test_logo_from_settings_keeps_the_saved_theme`: tema gravado com `light.primary = #112233` → depois do PATCH, `values()['light']['primary'] === '#112233'`.
  - `test_admin_who_is_not_owner_cannot_set_the_logo`: `User::factory()->admin()` não dono → 403; e `get(route('admin.definicoes.index'))` → `where('canEditLogo', false)`.
  - `test_logo_can_be_removed`: PATCH com `logo = null` → `values()['logo'] === null`.
  - `test_reset_keeps_logo_and_favicon` (ThemeSettingsTest): tema com cores, `logo` e `favicon` → `DELETE route('admin.montra.tema.reset')` → cores de origem, `logo` e `favicon` mantidos.
- [ ] **Step 2: Run** `php artisan test --filter="BrandSettingsTest|ThemeSettingsTest"` → FAIL.
- [ ] **Step 3: Implement** request, rota, `updateLogo`, `withLogo`, props do `index`; no `reset`, em vez de `forget`, gravar só `['logo' => …, 'favicon' => …]` do guardado (ou `forget` se ambos null).
- [ ] **Step 4: Implement o ecrã** — em Definições, no painel da marca, um campo "Logotipo" com `ImageField`, só se `canEditLogo`, com a nota "Aparece na montra, no backoffice e nos emails. Para os emails, usa PNG ou JPG." Entra na barra de guardar que já existe como terceira fonte de "por guardar" (`logoDirty` = id diferente do das props), com o seu próprio `useForm` e `patch(logotipo().url)`, como o `brandForm`. Correr `php artisan wayfinder:generate` se as rotas TS não se gerarem no build.
- [ ] **Step 5: Run** `php artisan test --filter="BrandSettingsTest|ThemeSettingsTest|MailLogoTest"`; `npm run types:check`; `npm run lint:check`; `vendor/bin/pint --test`; `vendor/bin/phpstan analyse` → tudo verde.
- [ ] **Step 6: Commit** dos ficheiros desta tarefa · `git commit -m "Logotipo nas Definicoes; repor o tema mantem logotipo e favicon"`

### Task 4: Verificação no browser

- [ ] Com a cópia descartável da BD (ver memória "Ver a montra localmente"), carregar um PNG em Definições → ver a barra lateral (aberta e recolhida, claro e escuro), o login, e o Tema a mostrar o mesmo logotipo.
- [ ] Pré-visualizar um email (Marketing → Templates → pré-visualização) e confirmar o `<img>` no cabeçalho; trocar para um webp e confirmar o nome em texto.
- [ ] Capturas de ecrã para o dono.
