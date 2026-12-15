# Métricas de visitas — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Contar visitas da montra sem consentimento (agregado), gravar o percurso de quem aceitar "Estatísticas", e mostrar tudo num cartão do painel e numa página "Visitas" do backoffice.

**Architecture:** Um beacon JS no `StoreLayout` manda `POST /v` a cada página e um "ainda aqui" a cada 45 s. O servidor classifica e soma em contadores diários (`site_daily_counts`), guarda o "online agora" na cache e, com consentimento, grava o percurso em `site_visit_hits` (90 dias). Os degraus de baixo do funil (carrinho, checkout, conta, encomenda) somam-se no momento em que acontecem. Dois interruptores do dono, ambos desligados.

**Tech Stack:** Laravel 13 (PHPUnit, Pint, PHPStan), Inertia + React/TS (ESLint, Prettier, tsc), SQLite em produção, `CACHE_STORE=database`.

**Spec:** `docs/superpowers/specs/2026-12-15-metricas-visitas-design.md`

## Global Constraints

- Migrações **só aditivas** (tabelas novas), sem preenchimento; a BD tem dados em produção.
- Os dois interruptores nascem **desligados**: `stats.counting` ("Contar visitas") e `stats.journeys` ("Percurso das visitas"). `journeys` só se liga com `counting` ligado; desligar `counting` desliga os dois.
- Ligar/desligar: só o dono, `['owner', 'password.confirm', 'throttle:10,1']` (como `marketing.view-tracking`). O MCP não mexe nisto.
- Sem consentimento não se grava de forma duradoura **nenhum** identificador: nem IP, nem user-agent, nem id de visita. O `tab` só vive em memória JS e na cache 120 s.
- A medição nunca parte nem atrasa uma página: escrita em `defer`, erros reportados só com `class_basename` da exceção (padrão `ProductViews`).
- A equipa (`web` guard, `isStaff()`), a pré-visualização do editor e os robôs não contam.
- Percurso apagado aos **90 dias** (`Prunable`, juntar à lista do `model:prune` em `routes/console.php`); contadores diários ficam para sempre.
- Textos da montra em pt/es/en/fr; código e comentários em português, sem acentos nos comentários PHP (convenção do projeto).
- Portões no Windows (PowerShell): `vendor\bin\pint --parallel --test`, `vendor\bin\phpstan analyse --no-progress`, `php artisan test <ficheiros>`, `npm run lint:check ; npm run format:check ; npm run types:check`, e `php artisan test --testsuite=Unit` depois de mexer em TSX (o `DesignTokensTest` chumba cores fixas). Uma coisa pesada de cada vez.
- Nomes: página "Visitas" em `/admin/marketing/estatisticas` (`/admin/marketing/visitas` já é o POST do "Viu e não comprou").

## Review Focus

1. **Visitante que retira o consentimento a meio da visita** → o beacon deixa de mandar `visit` e apaga o `sessionStorage`; o servidor recusa gravar percurso mesmo que um `visit` chegue (o cookie manda). Teste na Task 6.
2. **Beacon com lixo** (path sem `/`, 5 KB, `kind` desconhecido, `tab` com caracteres estranhos) → 204 e nada gravado, nunca 500. Teste na Task 6.
3. **Paths com prefixo de idioma e query string** (`/en/produtos/vaso?utm_source=ig`) → contam como `/produtos/vaso`, e a `utm_source` só vale como origem na entrada. Teste na Task 3.
4. **Interruptor desligado com dados antigos** → a página mostra o histórico e diz "a contagem está desligada desde…"; os cartões do painel não mostram "0 online" como se fosse real. Teste na Task 8.
5. **Duplo clique / retry no carrinho e no checkout** → um carrinho conta uma vez (só quando nasce), um checkout conta só o primeiro do carrinho. Teste na Task 2.

---

### Task 1: Interruptores e contadores diários

**Files:**
- Create: `app/Stats/VisitStats.php`, `app/Stats/DailyCounter.php`, `app/Models/SiteDailyCount.php`, `database/migrations/2026_12_15_000010_create_site_daily_counts_table.php`
- Test: `tests/Feature/Stats/DailyCounterTest.php`

**Interfaces:**
- Produces:
  - `VisitStats::countingEnabled(): bool`, `journeysEnabled(): bool` (falso se `counting` desligado), `enableCounting()`, `disableCounting()` (desliga também `journeys`), `enableJourneys()` (lança `LogicException` com `counting` desligado), `disableJourneys()`. Chaves `stats.counting`, `stats.journeys` no `SettingService` (padrão `ViewTracking`).
  - `DailyCounter::bump(string $metric, string $dimension = '', string $value = '', ?CarbonInterface $at = null): void` — no-op com `counting` desligado; escreve por `DB::afterCommit` (dentro de uma transação só conta se ela fizer commit); upsert que soma 1; erros → `report(new RuntimeException('Contador por somar: '.class_basename($e)))`.
  - Métricas (constantes em `DailyCounter`): `ENTRY`, `PAGE_VIEW`, `PRODUCT_VIEW`, `CART`, `CHECKOUT`, `ACCOUNT`, `ORDER`. Dimensões: `''` (total), `path`, `source`, `device`, `country`, `hour`.
  - Tabela `site_daily_counts`: `id`, `day` (date), `metric` (string 20), `dimension` (string 20, default ''), `value` (string 120, default ''), `count` (unsigned int), timestamps; `unique(day, metric, dimension, value)`; índice `(metric, day)`.

- [ ] **Step 1: Testes que falham** — `test_nada_se_conta_com_o_interruptor_desligado` (bump → 0 linhas), `test_soma_na_mesma_linha_do_dia` (3 bumps de `entry` → uma linha `count=3`), `test_dias_diferentes_sao_linhas_diferentes` (travelTo), `test_transacao_desfeita_nao_conta` (bump dentro de `DB::transaction` que lança → 0 linhas), `test_desligar_a_contagem_desliga_o_percurso`, `test_percurso_nao_liga_sem_contagem` (expectException `LogicException`).
- [ ] **Step 2:** `php artisan test tests/Feature/Stats/DailyCounterTest.php` → FAIL (classes em falta).
- [ ] **Step 3:** Migração, modelo, `VisitStats`, `DailyCounter`.
- [ ] **Step 4:** O mesmo comando → PASS.
- [ ] **Step 5:** Commit `feat: contadores diarios de visitas e os dois interruptores`.

### Task 2: Degraus do funil no momento em que acontecem

**Files:**
- Modify: `app/Shop/CartService.php` (`add()`, no ramo `$cart === null`), `app/Shop/CheckoutService.php` (onde faz `Checkout::query()->create`, ~l.317), `app/Customers/CustomerRegistrations.php` (`confirm()`, quando devolve a conta), `app/Customers/GoogleSignIn.php` (`resolve()`, só quando `User::query()->create` corre), `app/Shop/CheckoutCompletion.php` (`orderFor()`, só quando cria a encomenda)
- Test: `tests/Feature/Stats/FunnelCountsTest.php`

**Interfaces:**
- Consumes: `DailyCounter::bump(DailyCounter::CART|CHECKOUT|ACCOUNT|ORDER)`.
- Decisão do plano: contas e encomendas também se contam no momento (o design dizia "consulta à BD"), para os cinco degraus cobrirem o mesmo período — desde que a contagem foi ligada. Atualizar a tabela do funil no design no mesmo commit.

- [ ] **Step 1: Testes que falham** — com `counting` ligado: `test_carrinho_conta_quando_nasce_e_nao_a_cada_linha` (dois `add()` no mesmo carrinho → `cart=1`), `test_so_o_primeiro_checkout_do_carrinho_conta` (dois `start()` do mesmo carrinho → `checkout=1`), `test_conta_confirmada_conta` e `test_entrar_com_google_numa_conta_existente_nao_conta`, `test_encomenda_criada_pelo_checkout_conta_uma_vez` (`orderFor` chamado duas vezes → `order=1`); com `counting` desligado nada disto escreve.
- [ ] **Step 2:** `php artisan test tests/Feature/Stats/FunnelCountsTest.php` → FAIL.
- [ ] **Step 3:** Uma linha `app(DailyCounter::class)->bump(...)` em cada sítio (checkout: só se não houver outro `Checkout` com o mesmo `cart_id`).
- [ ] **Step 4:** O teste novo → PASS; correr também `tests/Feature/Shop` e `tests/Feature/Customers` (nada partido).
- [ ] **Step 5:** Commit `feat: degraus do funil contados no momento`.

### Task 3: Classificar a visita

**Files:**
- Create: `app/Stats/VisitClassifier.php`
- Modify: `app/Http/Middleware/CloudflareClientIp.php` (marcar `$request->attributes->set(CloudflareClientIp::TRUSTED, true)` quando confirma as duas pontas)
- Test: `tests/Unit/Stats/VisitClassifierTest.php`, acrescento em `tests/Feature/Security/*Cloudflare*` (ou o teste existente do middleware)

**Interfaces:**
- Produces (`final class VisitClassifier`, sem estado):
  - `isBot(?string $userAgent): bool` — vazio, ou contém (sem maiúsculas) `bot|crawl|spider|slurp|headless|lighthouse|preview|facebookexternalhit|curl|wget|python|monitor`.
  - `device(?string $userAgent): string` → `mobile|tablet|desktop`.
  - `source(?string $referrer, ?string $utmSource, string $ownHost): string` → `utm:<slug ≤40>` se houver `utm_source`; senão pelo domínio: `google|bing|duckduckgo|instagram|facebook|etsy|pinterest|tiktok|email` (webmail conhecidos), `direct` (vazio ou o próprio domínio), `other`.
  - `country(Request $request): string` → `CF-IPCountry` (2 letras, maiúsculas) só com o atributo `TRUSTED`; senão `XX`.
  - `page(string $path): array{path: string, kind: string}` — tira query/fragmento, prefixo de idioma (`/en|/es|/fr`, os de `config/locales.php`) e a barra final; `kind`: `home|catalog|category|product|cart|checkout|account|other`; `path` ≤ 120 caracteres.

- [ ] **Step 1: Testes que falham** — tabelas de casos (data providers) para cada método, incluindo `('/en/produtos/vaso?utm_source=ig#x')` → `['path' => '/produtos/vaso', 'kind' => 'product']`, `source('https://l.instagram.com/…', null, 'twelvestudio.pt')` → `instagram`, `source(null, 'Newsletter Dez', …)` → `utm:newsletter-dez`, `country` sem atributo → `XX` mesmo com o cabeçalho.
- [ ] **Step 2:** `php artisan test tests/Unit/Stats/VisitClassifierTest.php` → FAIL.
- [ ] **Step 3:** Implementar; constante `CloudflareClientIp::TRUSTED = 'cloudflare.trusted'`.
- [ ] **Step 4:** Unit + teste do middleware → PASS.
- [ ] **Step 5:** Commit `feat: classificar origem, aparelho, pais e pagina da visita`.

### Task 4: Online agora

**Files:**
- Create: `app/Stats/OnlineNow.php`
- Test: `tests/Feature/Stats/OnlineNowTest.php`

**Interfaces:**
- Produces: `OnlineNow::touch(string $tab, bool $onProduct, ?CarbonInterface $at = null): void`, `OnlineNow::count(?CarbonInterface $at = null): array{total: int, product: int}`. Uma chave de cache `stats:online` com `[tab => [expiresAt, onProduct]]`, escrita sob `Cache::lock('stats:online:lock', 5)->block(2, …)`; entradas expiram aos 120 s; podar as expiradas a cada `touch`; no máximo 2 000 entradas (acima disso descarta a mais antiga).

- [ ] **Step 1: Testes que falham** — dois tabs → `total=2`; o mesmo tab duas vezes → 1; passados 121 s → 0; `product` conta só os que estão em produto e muda quando o mesmo tab sai do produto.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementar. **Step 4:** → PASS.
- [ ] **Step 5:** Commit `feat: contagem de quem esta online agora`.

### Task 5: Percurso com consentimento (categoria "Estatísticas")

**Files:**
- Create: `app/Models/SiteVisitHit.php`, `database/migrations/2026_12_15_000020_create_site_visit_hits_table.php`
- Modify: `app/Store/CookieConsent.php` (`STATISTICS = 'statistics'`, em `clean()`, em `offered()` só com `VisitStats::journeysEnabled()`, docblock), `routes/console.php` (juntar `SiteVisitHit::class` ao `model:prune`), `resources/js/types/store.ts` (`CookieCategory` ganha `'statistics'`), `resources/js/components/store/cookie-consent.tsx` (`COOKIES.statistics = [{ name: '12studio_visita', purpose: 'visit', lasts: 'tab' }]`), `lang/{pt,es,en,fr}/store.php` (`cookies.category.statistics.title/text`, `cookies.cookie.visit`, `cookies.lasts.tab`)
- Test: `tests/Feature/Store/CookieConsentTest.php` (acrescentos), `tests/Feature/Stats/SiteVisitHitTest.php`

**Interfaces:**
- Produces: tabela `site_visit_hits`: `id`, `visit_id` (string 36, índice), `path` (string 120), `kind` (string 20), `seen_at` (timestamp, índice), `last_seen_at` (timestamp); sem timestamps Laravel. `SiteVisitHit::prunable()` → `seen_at < now()->subDays(90)`.
- Copy (pt): título "Estatísticas"; texto "Seguimos o percurso desta visita no site (as páginas por onde passas e onde sais), para percebermos o que funciona. Fica só connosco e é apagado ao fim de 90 dias."; `visit` → "Identifica esta visita enquanto o separador estiver aberto."; `lasts.tab` → "até fechares o separador". es/en/fr traduzidos com o mesmo sentido.

- [ ] **Step 1: Testes que falham** — `test_estatisticas_so_se_oferece_com_o_percurso_ligado`, `test_categoria_nova_volta_a_mostrar_o_aviso` (escolha guardada antes → `decided=false` depois de ligar), `test_aceitar_estatisticas_fica_no_registo`, `test_percurso_sai_aos_90_dias` (`model:prune --model=…`).
- [ ] **Step 2:** → FAIL. **Step 3:** Implementar. **Step 4:** → PASS; `php artisan test --testsuite=Unit` (lang/tokens).
- [ ] **Step 5:** Commit `feat: categoria Estatisticas no aviso de cookies e tabela do percurso`.

### Task 6: O beacon no servidor

**Files:**
- Create: `app/Http/Controllers/Store/VisitBeaconController.php`, `app/Stats/VisitRecorder.php`
- Modify: `routes/store.php` (rota ao lado de `store.cookies`), `app/Providers/AppServiceProvider.php` (`RateLimiter::for('visit-beacon')`: 120/min e 3 000/dia por `ClientIp::key`, mais o `wide()` como os outros)
- Test: `tests/Feature/Stats/VisitBeaconTest.php`

**Interfaces:**
- Consumes: `VisitStats`, `DailyCounter`, `VisitClassifier`, `OnlineNow`, `CookieConsent::allows(..., STATISTICS)`, `SiteVisitHit`.
- Produces: `POST /v`, nome `store.visit`, sem idioma, fora do `store.open`, **sem sessão nem CSRF** (o mesmo `withoutMiddleware` do `e/{token}`; o `EncryptCookies` fica para ler o cookie do consentimento). Corpo JSON validado: `k` ∈ `view|ping`; `path` string 1–300 a começar por `/`; `entry` bool; `ref` string ≤ 500 nullable; `utm` string ≤ 80 nullable; `tab` `/^[A-Za-z0-9_-]{8,40}$/`; `visit` mesmo formato, nullable. Responde sempre **204**, também quando recusa ou a validação falha.
- `VisitRecorder::record(Request $request, array $beacon): void` — em `defer`. Recusa: contagem desligada, HEAD, robô. `view`: `PAGE_VIEW` por `path`, `PRODUCT_VIEW` se `kind=product`, `OnlineNow::touch`; com `entry`: `ENTRY` total, por `source`, `device`, `country` e `hour` (`H` de 00 a 23). `ping`: `OnlineNow::touch`; com percurso permitido atualiza `last_seen_at` da última linha desse `visit`. Percurso (só com `journeysEnabled()` **e** o cookie a aceitar `statistics` **e** `visit`): insere `SiteVisitHit` no `view`.

- [ ] **Step 1: Testes que falham** — contagem desligada → 204 e 0 linhas; `view` com `entry` → as cinco linhas de `entry`; robô → nada; `ping` não soma páginas; sem cookie de consentimento com `visit` → 0 `site_visit_hits` (Review Focus 1); com consentimento → linha e `ping` atualiza `last_seen_at`; payloads inválidos de Review Focus 2 → 204 e nada; a resposta não traz `Set-Cookie` de sessão.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementar. **Step 4:** → PASS.
- [ ] **Step 5:** Commit `feat: beacon das visitas no servidor`.

### Task 7: O beacon na montra

**Files:**
- Create: `resources/js/lib/visit-beacon.ts`
- Modify: `app/Http/Middleware/ShareStorefront.php` (prop `visitStats: { track: bool }` → `countingEnabled() && ! staff && ! preview`), `resources/js/types/store.ts`, `resources/js/layouts/store-layout.tsx` (um `useEffect` que arranca o beacon com `track` e o desliga no unmount), `routes` gerados do Wayfinder (`php artisan wayfinder:generate --with-form`)
- Test: `tests/Feature/Store/StorefrontVisitStatsPropTest.php`

**Interfaces:**
- Produces: `startVisitBeacon(options: { url: string; journeys: () => boolean }): () => void`.
  - `tab`: `crypto.randomUUID()` sem hífenes, numa variável do módulo (nunca storage).
  - `visit`: só quando `journeys()`; lê/escreve `sessionStorage['12studio_visita']`; quando `journeys()` passa a falso, apaga a chave e deixa de o mandar.
  - `view` no arranque (`entry` = `document.referrer` vazio ou de outro domínio) e em cada `router.on('navigate')` (`entry=false`); `utm` = `utm_source` da URL só na entrada.
  - `ping` a cada 45 s com `document.visibilityState === 'visible'`.
  - Envio: `navigator.sendBeacon(url, new Blob([json], { type: 'application/json' }))`, com recurso a `fetch(url, { method: 'POST', keepalive: true, … })`; erros engolidos.
- `journeys` vem do `useCookieConsent().allows('statistics')`.

- [ ] **Step 1: Teste que falha** — a prop `visitStats.track` é `false` com contagem desligada, `false` para staff com sessão `web`, `false` na pré-visualização, `true` para um visitante com a contagem ligada.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementar prop + `visit-beacon.ts` + layout. **Step 4:** teste → PASS; `npm run lint:check ; npm run format:check ; npm run types:check`; `php artisan test --testsuite=Unit`.
- [ ] **Step 5:** Verificar no browser (cópia descartável da BD, `artisan serve --no-reload`, ver memória "Ver a montra localmente"): ligar a contagem, navegar 3 páginas, confirmar 3 `POST /v` 204 e as linhas em `site_daily_counts`; aceitar "Estatísticas" e ver `site_visit_hits`; retirar e ver a chave `sessionStorage` apagada.
- [ ] **Step 6:** Commit `feat: beacon das visitas na montra`.

### Task 8: Relatório, página "Visitas" e cartões do painel

**Files:**
- Create: `app/Stats/VisitReport.php`, `app/Http/Controllers/Admin/Marketing/VisitsController.php`, `resources/js/pages/admin/marketing/estatisticas.tsx`, `resources/js/components/admin/visits-chart.tsx` (no estilo do `weekly-sales-chart.tsx`)
- Modify: `routes/web.php` (grupo `admin`: `GET marketing/estatisticas` → `marketing.stats`; `POST marketing/estatisticas/contagem` → `marketing.stats.counting`, `POST marketing/estatisticas/percurso` → `marketing.stats.journeys`, os dois POST com o middleware do dono), `app/Http/Controllers/Admin/DashboardController.php` (prop `visits`), `resources/js/pages/admin/dashboard.tsx` (dois cartões), `resources/js/components/app-sidebar.tsx` (item "Visitas" no grupo Marketing, `match: '/admin/marketing/estatisticas'`)
- Test: `tests/Feature/Stats/VisitReportTest.php`, `tests/Feature/Admin/VisitsPageTest.php`

**Interfaces:**
- `VisitReport::now(CarbonInterface $now): array{enabled: bool, since: ?string, online: array{total:int, product:int}, entriesToday: int, entriesYesterdaySameHour: int}`.
- `VisitReport::range(int $days, CarbonInterface $now): array{enabled: bool, journeys: bool, since: ?string, days: list<array{day: string, entries: int}>, pages: list<array{path: string, views: int}>, sources: list<array{source: string, entries: int}>, devices: …, countries: …, funnel: array{entries:int, productViews:int, carts:int, accounts:int, checkouts:int, orders:int}, sample: array{visits:int, exits: list<array{path:string, visits:int}>, paths: list<array{steps: list<string>, visits:int}>, avgSeconds: int}}`. `$days` ∈ `7|30|90` (outro valor → 30). Top 10 em cada lista. `since` = o dia mais antigo com contadores. `sample.visits` = `visit_id` distintos no período.
- Copy fixa na página: no funil, "Compara totais do mesmo período, não segue as mesmas pessoas."; no bloco do percurso, "Com base em {sample} de {entries} visitas (quem aceitou estatísticas)."; com contagem desligada, "A contagem está desligada" + data `since` se houver histórico; ao lado de cada interruptor, o lembrete do texto legal a gravar antes (pontos 1–3 / ponto 4 do design).

- [ ] **Step 1: Testes que falham** — `VisitReportTest`: ontem à mesma hora soma só as horas ≤ hora atual; amostra conta `visit_id` distintos; saída = último `path` de cada visita; percursos = as 3 primeiras páginas por ordem de `seen_at`; `avgSeconds` = média de `max(last_seen_at) − min(seen_at)` por visita; `range(45)` usa 30. `VisitsPageTest`: admin vê a página; produção não (403/redirect como as outras de Marketing); só o dono liga os interruptores e com `password.confirm`; ligar o percurso sem a contagem dá erro de validação; com contagem desligada e histórico a página traz `enabled=false` e `since` (Review Focus 4); o painel traz `visits`.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementar. **Step 4:** → PASS; portões de frontend e Unit.
- [ ] **Step 5:** Verificar no browser: painel com os dois cartões, a página com 7/30/90, interruptores com o lembrete. Screenshot.
- [ ] **Step 6:** Commit `feat: pagina Visitas e cartoes do painel`.

### Task 9: Texto legal

**Files:**
- Modify: `docs/paginas-legais-rascunho.md`, `docs/paginas-legais/legal-{es,en,fr}.json`; regenerar `legal-pt.json` e `docs/paginas-legais-para-colar.html` com `node docs/paginas-legais/legal-to-html.mjs docs/paginas-legais-rascunho.md docs/paginas-legais/legal-pt.json docs/paginas-legais-para-colar.html`

- [ ] **Step 1:** Na privacidade, aplicar os quatro pontos do design ("Quando visitas o site"; tirar as duas frases "Não usamos … estatística"; "Para que os usamos" com interesse legítimo/consentimento; item "Estatísticas" nos opcionais com `12studio_visita` e os 90 dias), e a data "Atualizado a" para o dia do commit.
- [ ] **Step 2:** As mesmas alterações nos JSON es/en/fr (JSON com 2 espaços; no francês, espaço inseparável antes de `:`/`;`).
- [ ] **Step 3:** Verificar que as quatro línguas têm a mesma sequência de etiquetas HTML (script Python que compara `re.findall(r'<[^>]+>', body)` página a página) → todas `True`.
- [ ] **Step 4:** Commit `docs: politica de privacidade fala das estatisticas de visitas`.

### Task 10: Fecho

- [ ] **Step 1:** Suite completa em background (`php artisan test *> storage\logs\stats-suite.txt`), Pint, PHPStan — uma de cada vez.
- [ ] **Step 2:** Procurar `TODO`, `markTestSkipped`, `->only(` nos ficheiros novos → nenhum.
- [ ] **Step 3:** Atualizar a memória do projeto com o estado (ramo, migrações aditivas a avisar no deploy, interruptores desligados, ordem: gravar política → ligar contagem → ligar percurso).
