# Clientes num só ecrã, carrinhos abandonados e emails enviados — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Três páginas de leitura no backoffice: "Emails enviados", "Carrinhos abandonados" e uma lista "Clientes" com ficha única, que junta os Clientes e os Contactos de hoje.

**Architecture:** Não há migrações. Cada página tem uma classe de leitura própria que consulta as tabelas de hoje:
- `App\Email\SentEmails` lê `outbound_emails`;
- `App\Shop\AbandonedCarts` lê `checkouts`, `carts` e `automation_runs`;
- `App\Customers\People` faz uma união por "chave de pessoa": o email normalizado, ou `#<id>` para um cliente sem email.

`App\Marketing\Contacts` fica como está, porque o MCP e o RGPD a usam. As páginas dos Contactos passam a redirecionar para as dos Clientes.

**Tech Stack:** Laravel 13, Inertia + React (TSX), Wayfinder, PHPUnit (`Tests\TestCase`, `RefreshDatabase`), SQLite.

**Spec:** `docs/superpowers/specs/2026-12-15-clientes-carrinhos-emails-design.md`

## Global Constraints

- **Sem migrações.** Se uma consulta pedir um índice, a migração é aditiva e fica avisada no relatório final, porque a BD de produção tem dados.
- **O email nunca entra num URL.** A ficha sem conta abre pela `App\Marketing\ContactKey`, e o filtro por pessoa nos Emails enviados também.
- **Nunca a equipa:** `User::staff()` sai das três páginas, comparado pelo email normalizado.
- **Encomenda válida** = `App\Marketing\Purchases::validOrders()`: paga, nem cancelada nem reembolsada. Para "recuperado" conta também `status = 'pending_payment'`.
- **Email normalizado** = `lower(trim(email))` em SQL e `PromoCode::normalizeEmail()` em PHP. Herda o limite ASCII do SQLite.
- **Rotas:** no grupo `admin` (prefixo `admin`, nome `admin.`). Apagar continua `owner` + `password.confirm`.
- **Texto:** em português de Portugal. Usar os mapas que já existem em `resources/js/types/marketing.ts` (`EMAIL_KINDS`, `EMAIL_FAMILIES`, `EMAIL_STATUSES`, `SKIP_REASONS`, `SUBSCRIPTION_STATUSES`…) com o `label()` de `@/lib/options`. As famílias leem-se "Encomenda", "Pedido", "Cliente" e "Marketing", acertando os rótulos de `EMAIL_FAMILIES` se forem outros.
- **Origem** (uma por pessoa, por esta ordem):
  - `record`, mostrado como "Com ficha": tem linha em `users`;
  - `bought`, mostrado como "Comprou sem conta";
  - `newsletter`, mostrado como "Só newsletter".
- **Datas na interface:** em hora de Lisboa. Os filtros "de/até" leem `Y-m-d` em `Europe/Lisbon` e convertem para UTC.
- **PHP só pelo PowerShell (Herd).** As peças correm em separado:
  - `vendor\bin\pint --parallel --test`;
  - `vendor\bin\phpstan analyse --no-progress`;
  - `php artisan test <ficheiros>`;
  - `npm run lint:check ; npm run format:check ; npm run types:check`;
  - depois de mexer em TSX, `php artisan test --testsuite=Unit`, porque o `DesignTokensTest` recusa cores fixas.

  Uma coisa pesada de cada vez. `composer test` estoura o tempo.
- **Antes da primeira corrida na worktree:**
  - copiar o `vendor` com `robocopy /E` (nunca junction) e o `.env`;
  - depois correr `composer install`, `npm ci` e `php artisan wayfinder:generate --with-form`;
  - voltar a gerar o Wayfinder sempre que se mudam rotas.
- **Commits:** pelo PowerShell com `git commit -F <ficheiro no scratchpad>`, terminando em `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **O mesmo email escrito de formas diferentes** na conta (`Ana@X.pt`), na inscrição (`ana@x.pt `) e numa encomenda: tem de dar uma só linha na lista, com a origem "Com ficha" e os números somados uma vez. O teste fica na Tarefa 4.
2. **Cliente criado à mão sem email, com encomendas manuais pagas** (`user_id` sem email):
   - aparece uma vez, com os números pelo `user_id`;
   - a ficha abre por `/admin/clientes/{id}`;
   - não tem a aba Notas.

   Os testes ficam nas Tarefas 4 e 6.
3. **"Pagar" duas vezes e pagar à segunda.** O primeiro checkout fica `expired` (substituído), e o segundo ganha `order_id`. Nada disto pode aparecer em "Abandonados". O teste fica na Tarefa 2.
4. **Membro da equipa inscrito na newsletter, ou com emails na caixa de saída:** nunca aparece em Clientes nem em Emails enviados. Os testes ficam nas Tarefas 1 e 4.
5. **Query strings estragadas:** `?status[]=x`, `?de=ontem`, `?separador=lixo`, `?dias=999`, `?origem=talvez`. Ignoram-se e dão 200, nunca 500. Os testes ficam nas Tarefas 1, 3 e 5.

---

### Task 1: Emails enviados

**Files:**
- Create: `app/Email/SentEmails.php`
- Create: `app/Http/Controllers/Admin/Marketing/SentEmailController.php`
- Create: `resources/js/pages/admin/marketing/emails.tsx`
- Modify: `app/Marketing/Contacts.php` (método público novo `known`)
- Modify: `routes/web.php` (junto das rotas `marketing/contactos`)
- Modify: `resources/js/components/app-sidebar.tsx` (grupo Marketing, a seguir a "Painel": "Emails enviados", ícone `Send`)
- Modify: `resources/js/types/marketing.ts` (tipos da página)
- Test: `tests/Feature/Marketing/SentEmailsPageTest.php`

**Interfaces:**
- Produces:
  - `App\Marketing\Contacts::known(array $emails): array`: recebe uma lista de emails normalizados e devolve os que estão na união dos contactos, sem a equipa. Faz uma consulta só.
  - `App\Email\SentEmails::list(array $filters, int $page, int $perPage = 50): LengthAwarePaginator` (de `OutboundEmail`).
    - **Filtros aceites:**
      - `q` (string): igual ao email normalizado ou começado por ele;
      - `family` (um de `EmailFamily::ALL` sem `internal`);
      - `status` (um dos `OutboundEmail::STATUS_*`);
      - `kind` (string `[a-z0-9_]+`);
      - `source`: `automation:<key>` (pelas `automation_runs.automation`) ou `newsletter:<id>`;
      - `from` e `to` (`Y-m-d`, Lisboa, sobre `coalesce(sent_at, created_at)`, com o `to` inclusive);
      - `email` (já normalizado, vindo de uma `ContactKey`).

      Um valor inválido ignora-se.
    - **O que exclui sempre:** a família `internal` e os emails da equipa.
    - **Ordem:** `coalesce(sent_at, created_at)` desc, depois `id` desc.
    - **Junta:** `withSum('links as clicks_total', 'clicks')` e o nome da origem: o assunto da newsletter (`newsletters.subject`) ou a chave da automação com o `step` (`automation_runs`). Sem N+1.
  - Rota `GET admin/marketing/emails` → `SentEmailController@index`, nome `admin.marketing.emails.index`.
    - Lê a query `q, familia, estado, tipo, origem, de, ate, pessoa, ver`. A `pessoa` é uma `ContactKey`, que se decifra com `ContactKey::decode` e dá 404 se estiver adulterada.
  - Props Inertia da página `admin/marketing/emails`:
    - `emails` (paginador de linhas `{id, email, contactKey: string|null, name: string|null, family, kind, sourceLabel: string|null, status, skipReason, problem, nextAttemptAt, sentAt, createdAt, clicks: int|null}`);
    - `filters`;
    - `sources` (as opções do filtro de origem: as automações de `Automations::all()` e as últimas 50 newsletters);
    - `clickTracking: bool` (injetar `App\Email\Tracking\ClickTracking` e chamar `enabled()`);
    - `detail`: carregado só com `?ver={id}`, com `attempts`, `providerMessageId`, `templateVersion`, `locale`, `variant`, `links: {url, clicks, firstClickedAt}[]` e `templatePreviewUrl` (`admin.marketing.templates.preview` do `kind`, quando há template com essa chave).
  - `contactKey` e `name` só vêm preenchidos para os emails que `Contacts::known` devolve.
  - Quando `clickTracking` é false, `clicks` vem `null`.

- [ ] **Step 1: Escrever os testes que falham.** Ficam em `SentEmailsPageTest`, com um admin e `OutboundEmail::factory()`:
  - `test_lists_every_family_but_internal_newest_first`: quatro linhas (`transactional`, `customer`, `marketing` e `internal`) dão `emails.data` com 3 linhas, sem a `internal`, ordenadas por `sent_at` desc.
  - `test_staff_emails_never_appear`: uma linha para o email de um `User::factory()->admin()` não aparece, nem com `q` igual a esse email.
  - `test_filters_by_family_status_kind_and_dates`: cada filtro reduz ao esperado. `de=2026-12-10&ate=2026-12-10` apanha uma linha com `sent_at` `2026-12-10 23:30` UTC, que em Lisboa é dia 10, e deixa de fora `2026-12-11 00:30` UTC.
  - `test_the_person_filter_uses_a_contact_key_and_a_tampered_key_is_404`.
  - `test_source_filter_and_label_for_automations_and_newsletters`: `origem=automation:abandoned_cart` só traz essas, e a linha leva `sourceLabel`.
  - `test_known_contacts_get_a_key_and_strangers_do_not`: o email de uma inscrição tem `contactKey` não nulo, e um email que só está na caixa de saída tem `null`.
  - `test_clicks_are_hidden_when_tracking_is_off`: `clicks` é `null`. Com a medição ligada (`ClickTracking::KEY`, gravada como os testes de `MarketingDashboardTest` a gravam), passa a ser a soma.
  - `test_detail_loads_only_with_ver`: sem `ver`, `detail` é `null`; com ele, traz os links e as tentativas.
  - `test_bad_query_strings_are_ignored`: `?estado[]=x&de=ontem&familia=internal&tipo=../x&ver=abc` dá 200 e a lista sem filtros.
  - `test_production_staff_cannot_open_it`: 403, como o `ContactAdminTest` faz.
- [ ] **Step 2: Correr e ver falhar.** `php artisan test tests/Feature/Marketing/SentEmailsPageTest.php` → FAIL: a rota não existe.
- [ ] **Step 3: Implementar.**
  - `Contacts::known()`: reaproveita o `query()` privado com `whereIn('contacts.email', $emails)` e `pluck`.
  - `SentEmails`.
  - O controlador e a rota.
- [ ] **Step 4: Fazer a página `emails.tsx`.**
  - **Tabela:** `AdminTable` com as colunas Quando, Para, O quê, Família, Estado e Cliques. A coluna Cliques só aparece com `clickTracking`.
  - **Filtros:** no topo, pelo padrão Select + sentinela da `clientes/index.tsx`.
  - **Gaveta:** clicar numa linha faz `router.reload({ only: ['detail'], data: { ver: id } })` e abre uma `Sheet` com o detalhe. O aviso diz: "A pré-visualização mostra o template de hoje, que pode não ser igual ao que saiu."
  - **Estado:** reaproveita os tons de `EMAIL_STATUS_TONES` de `contactos/show.tsx`, que passam para `resources/js/lib/email-status.ts`. O `queued` mostra "Na fila · sai HH:MM". O `skipped` mostra "Não saiu: <motivo>". O `failed` mostra "Falhou: <problema>".
  - **Para:** liga a `admin.marketing.contacts.show(contactKey)` quando há chave. A Tarefa 6 faz esse endereço redirecionar.
  - **Rodapé:** "Os registos têm mais de 24 meses saem sozinhos."
- [ ] **Step 5: Correr e ver passar.** Os testes da Tarefa e o `ContactsTest`, mais `npm run types:check ; npm run lint:check`.
- [ ] **Step 6: Commit** `feat: página dos emails enviados`.

### Task 2: Carrinhos abandonados — a regra

**Files:**
- Create: `app/Shop/AbandonedCarts.php`, `app/Shop/AbandonedRow.php`
- Test: `tests/Feature/Shop/AbandonedCartsTest.php`

**Interfaces:**
- Produces:
  - `final readonly class AbandonedRow`:
    - `source: 'checkout'|'cart'`, `id: int`;
    - `startedAt: CarbonImmutable` (o `created_at` do checkout ou o `updated_at` do carrinho; numa linha que vem de uma corrida, o `created_at` da corrida);
    - `email: ?string`, `name: ?string`, `userId: ?int`;
    - `lines: list<array{name: string, variant: ?string, qty: int, lineCents: int}>`, vazia nos carrinhos recuperados;
    - `valueCents: ?int` (null sem linhas), `valueIsToday: bool` (true nos carrinhos, cujo valor vem do `CartQuoter`);
    - `promoCode: ?string`, `multibanco: bool`, `paymentFailed: bool`;
    - `reminder: array{status: 'sent'|'queued'|'skipped'|'none'|'off', at: ?CarbonImmutable, reason: ?string}`;
    - `recovery: ?array{orderId: int, orderNumber: string, at: CarbonImmutable, totalCents: int, pending: bool, byEmail: bool}`;
    - `expiresAt: ?CarbonImmutable`.
  - `App\Shop\AbandonedCarts::rows(string $tab, int $days, CarbonImmutable $now): Collection<int, AbandonedRow>`:
    - `$tab` ∈ `AbandonedCarts::TABS = ['abandoned', 'running', 'recovered']`;
    - `$days` ∈ `AbandonedCarts::PERIODS = [7, 30, 60]`;
    - ordenadas por `startedAt` desc.
  - `AbandonedCarts::summary(int $days, CarbonImmutable $now): array{abandonedCount: int, abandonedCents: int, recoveredCount: int, recoveredCents: int, anonymousCount: int}`.
  - Constantes: `IDLE_MINUTES = 60`, `RECOVERY_DAYS = 7`, `LIMIT = 2000`.

  *Decisão do plano:* com o volume da loja, as linhas montam-se em PHP sobre no máximo `LIMIT` candidatos e paginam-se no controlador. Não há uma união SQL.

**A regra (do spec, secção 3):**
- **Checkouts candidatos:**
  - `status = 'open'`, `order_id` null, `customer` não nulo e `created_at` dentro do período;
  - do mesmo email (`customer->email` normalizado) fica só o mais recente;
  - `running` = `expires_at > now`, e abandonado = `expires_at <= now`.
- **Carrinhos candidatos:**
  - `user_id` não nulo, de um `User::customers()`, com `items`;
  - `updated_at <= now − IDLE_MINUTES` e dentro do período;
  - sem `Checkout` com `cart_id` igual e `created_at >= cart.updated_at`;
  - de cada `user_id` fica só o mais recente;
  - um carrinho cujo dono tem um checkout candidato no período sai.
- **Recuperação:** a primeira `Order` com `created_at` entre `startedAt` e `startedAt + RECOVERY_DAYS` que cumpre duas condições:
  - é do mesmo email normalizado, ou do mesmo `user_id`;
  - é válida, ou tem `status = 'pending_payment'` (e então `pending = true`).

  `byEmail` vale true quando a encomenda tem `attribution_source_type = 'automation'` e `attribution_source_id` igual ao id da corrida de recuperação desta linha.
- **Separadores:**
  - `abandoned`: os candidatos abandonados sem recuperação;
  - `recovered`: os candidatos com recuperação, e ainda as `AutomationRun` `abandoned_cart` (`subject_type = 'cart'`) do período cuja pessoa comprou. Estas entram como `source = 'cart'` sem linhas, exceto se o mesmo email já tem uma linha nesse separador.
- **Lembrete:**
  - a `AutomationRun` com `automation` = `abandoned_payment` (checkout) ou `abandoned_cart` (carrinho) e o `subject_id` da linha;
  - com `OutboundEmail` dessa corrida: `sent` dá `sent` com o `sent_at`; `queued` ou `sending` dá `queued` com o `next_attempt_at`; os outros dão `skipped` com o `skip_reason` do email ou da corrida;
  - sem corrida: `off` se `Automations::enabled($key)` for false, e `none` no caso contrário.
- **Anónimos:** os `carts` com `user_id` null, com `items`, parados há pelo menos `IDLE_MINUTES` e dentro do período.

- [ ] **Step 1: Escrever os testes que falham.** Ficam em `AbandonedCartsTest`, com `Checkout::factory()`, `Cart::factory()`, `Order::factory()` e o relógio fixo em `2026-12-15 12:00`:
  - `test_an_expired_open_checkout_is_abandoned_with_its_snapshot_lines`.
  - `test_a_checkout_still_inside_its_session_is_running_not_abandoned`.
  - `test_a_replaced_checkout_and_a_paid_one_never_show`: o Review Focus 3.
  - `test_only_the_latest_checkout_per_email_counts`: dois checkouts `open` expirados de `Ana@x.pt` e `ana@x.pt` dão uma linha, a mais recente.
  - `test_a_cart_of_a_signed_in_customer_idle_for_an_hour_is_abandoned_with_todays_value`: `valueIsToday` é true e `valueCents` é o `totalCents` do `CartQuoter`.
  - `test_a_cart_that_became_a_checkout_shows_only_as_the_checkout`.
  - `test_recovered_by_a_paid_order_within_seven_days_and_not_after`: com 6 dias conta, com 8 não.
  - `test_a_multibanco_order_waiting_for_payment_counts_as_recovered_pending`.
  - `test_recovery_by_email_is_flagged_when_the_order_is_attributed_to_the_run`.
  - `test_a_cart_reminded_and_then_bought_shows_in_recovered_without_lines`.
  - `test_reminder_states_sent_skipped_none_and_off`.
  - `test_summary_counts_and_values_and_anonymous_carts`.
- [ ] **Step 2: Correr e ver falhar.** `php artisan test tests/Feature/Shop/AbandonedCartsTest.php` → FAIL: a classe não existe.
- [ ] **Step 3: Implementar** `AbandonedRow` e `AbandonedCarts` pela regra acima. As recuperações e os lembretes carregam-se em lote (uma consulta por tipo), nunca por linha.
- [ ] **Step 4: Correr e ver passar,** mais `vendor\bin\phpstan analyse --no-progress`.
- [ ] **Step 5: Commit** `feat: regra dos carrinhos abandonados e da recuperação`.

### Task 3: Carrinhos abandonados — a página

**Files:**
- Create: `app/Http/Controllers/Admin/AbandonedCartController.php`
- Create: `resources/js/pages/admin/carrinhos/index.tsx`
- Modify: `routes/web.php`, `resources/js/components/app-sidebar.tsx` (grupo Vendas, a seguir a "Encomendas": "Carrinhos abandonados", ícone `ShoppingBasket`)
- Test: `tests/Feature/Admin/AbandonedCartPageTest.php`

**Interfaces:**
- Consumes: `AbandonedCarts::rows`, `AbandonedCarts::summary`, `AbandonedRow` (Tarefa 2).
- Produces:
  - Rota `GET admin/carrinhos` → `AbandonedCartController@index`, nome `admin.carrinhos.index`. A query é `separador` (`abandonados|a-decorrer|recuperados`, `abandonados` por omissão), `dias` (`7|30|60`, 30 por omissão) e `page`.
  - Props:
    - `rows`: paginador de 25, com cada linha em JSON camelCase;
    - `personHref: string|null`, que é `admin.clientes.show(userId)` quando há `userId`, ou `admin.marketing.contacts.show(ContactKey::encode(email))` quando o email está em `Contacts::known`;
    - `summary`, `filters`, `tabCounts: {abandoned, running, recovered}`;
    - `checkoutsPrunedNote: bool`, true com `dias=60`.

    Até a Tarefa 6 criar `admin.clientes.show`, a linha com `userId` liga a `admin.clientes.index` com `?editar={id}`. Na Tarefa 6 troca-se.

- [ ] **Step 1: Escrever os testes que falham.**
  - `test_the_page_renders_the_default_tab_and_period`.
  - `test_tabs_and_period_switch_the_rows`.
  - `test_bad_query_strings_fall_back_to_defaults`: `?separador=lixo&dias=999&page=-3` dá 200 com os valores por omissão.
  - `test_staff_and_production_cannot_see_it_but_admins_can`: um carrinho de um membro da equipa nunca aparece, e a equipa de produção leva 403.
  - `test_person_links_never_contain_the_email`: o email não aparece em nenhum `personHref`.
- [ ] **Step 2: Correr e ver falhar.**
- [ ] **Step 3: Implementar** o controlador (pagina a `Collection` com `LengthAwarePaginator`), a rota e a entrada na barra lateral.
- [ ] **Step 4: Fazer a página `carrinhos/index.tsx`.**
  - **Topo:** três `StatCard` (Abandonados, Recuperados e Sem email) e o seletor de período.
  - **Separadores** com contagens.
  - **Tabela:** as colunas Quando, Quem, Levava (duas linhas e "+N"; "valor hoje" quando `valueIsToday`), Valor, Recuperação e Resultado.
    - Na Recuperação, `off` lê-se "automação desligada" e `none` "ainda não".
    - O Resultado liga à encomenda (`admin.encomendas.show`), com "· à espera do Multibanco" quando `pending` e "· pelo email" quando `byEmail`.
  - **Expandir:** clicar na linha mostra todas as linhas, o código de desconto e "pagamento falhou" ou "Multibanco", sem pedido novo.
  - **Nota:** com 60 dias, diz "Os pagamentos por fazer só ficam guardados 30 dias."
- [ ] **Step 5: Correr os testes e os checks de TS.**
- [ ] **Step 6: Commit** `feat: página dos carrinhos abandonados`.

### Task 4: `People`, a lista única

**Files:**
- Create: `app/Customers/People.php`, `app/Customers/PersonRow.php`
- Test: `tests/Feature/Customers/PeopleTest.php`

**Interfaces:**
- Produces:
  - `final readonly class PersonRow`:
    - `key: string`, que é o email normalizado ou `#<userId>`;
    - `userId: ?int`, `email: ?string`, `name: ?string`;
    - `origin: 'record'|'bought'|'newsletter'`;
    - `subscribed: bool` (inscrição `confirmed`), `inCustomerBase: bool`, `suppression: ?string`;
    - `customerType: ?string`, `tags: list<string>`;
    - `ordersCount: int`, `totalCents: int`, `lastOrderAt: ?CarbonImmutable`.
  - `App\Customers\People::list(array $filters, int $page, int $perPage = 25): LengthAwarePaginator<int, PersonRow>`.
    - **Filtros:**
      - `search` (nome, email ou NIF, com o truque de maiúsculas dos `Contacts::search`);
      - `origin` ∈ `People::ORIGINS = ['record', 'bought', 'newsletter']`;
      - `subscribed`, `in_customer_base` e `suppressed` (bool, com a semântica dos `Contacts`);
      - `customer_type`, `sales_channel` (tem pelo menos uma encomenda nesse canal) e `tag` (slug), que só se aplicam a quem tem ficha;
      - `sort` ∈ `['recent', 'name']`, `recent` por omissão: última encomenda, nulos no fim, depois nome ou email.

      Uma chave desconhecida ou um valor inválido dá `InvalidArgumentException`. O controlador filtra antes.
  - `People::originCounts(array $filters): array<'record'|'bought'|'newsletter', int>`: respeita todos os filtros menos o `origin`.

**A união (decisão do plano):**
- **Pessoas:**
  - clientes (`User::customers()`) com a chave `coalesce(lower(trim(email)), '#' || id)`;
  - inscrições, com `lower(trim(email))`;
  - encomendas válidas com chave de pessoa.

  Fica de fora a chave vazia ou de um email da equipa.
- **Chave de pessoa de uma encomenda:** se o `user_id` é de um cliente, a chave desse cliente; senão, `lower(trim(orders.email))`. Usa as encomendas pagas, nem canceladas nem reembolsadas, **sem** exigir o email: é uma variante do `Purchases::validOrders` que aceita `user_id` sem email.
- **Totais:** agrupados por chave de pessoa, para cada encomenda contar uma vez.
- **Ficha da pessoa:** para chaves de email, a conta é o `min(id)` dos clientes com esse email, como nos `Contacts`; para `#id`, é esse id.
- **Nome:** o da conta (com a regra `NAME` dos `Contacts`, que ignora a parte antes do @), senão o da encomenda válida mais recente.
- **`tags` e `customerType`:** carregam-se só para a página devolvida.

- [ ] **Step 1: Escrever os testes que falham.**
  - `test_one_row_per_person_across_case_and_spaces`: o Review Focus 1, com `ordersCount` 2 quando há uma encomenda com o `user_id` e outra só com o email.
  - `test_a_customer_without_email_appears_once_with_user_id_totals`: o Review Focus 2, com `key` `#<id>`.
  - `test_origin_is_record_then_bought_then_newsletter_and_counts_sum_to_total`.
  - `test_staff_never_appear_even_subscribed_or_with_orders`: o Review Focus 4.
  - `test_totals_only_count_valid_orders`: uma encomenda paga e depois cancelada não conta.
  - `test_customer_only_filters_drop_people_without_a_record`: `customer_type`, `sales_channel` e `tag`.
  - `test_origin_counts_ignore_their_own_filter_but_respect_the_others`.
  - `test_search_matches_name_email_and_nif`.
  - `test_sort_recent_puts_people_without_orders_last_and_name_sorts_alphabetically`.
  - `test_unknown_filter_throws`.
- [ ] **Step 2: Correr e ver falhar.**
- [ ] **Step 3: Implementar** `PersonRow` e `People`. A `suppression` e o `inCustomerBase` calculam-se só para a página devolvida, como em `Contacts::rows`.
- [ ] **Step 4: Correr e ver passar,** mais o phpstan.
- [ ] **Step 5: Commit** `feat: lista única de pessoas (People)`.

### Task 5: A lista "Clientes" nova

**Files:**
- Modify: `app/Http/Controllers/Admin/CustomerController.php` (`index`)
- Modify: `resources/js/pages/admin/clientes/index.tsx`, `resources/js/types/customer.ts`
- Modify: `app/Http/Controllers/Admin/Marketing/ContactController.php` (`index` passa a redirecionar)
- Delete: `resources/js/pages/admin/contactos/index.tsx`
- Modify: `resources/js/components/app-sidebar.tsx` (tirar "Contactos"; o comentário de "Clientes" passa a "Toda a gente que a loja conhece: com ficha, que só compraram ou só newsletter.")
- Modify: `tests/Feature/Admin/CustomerIndexTest.php`, `tests/Feature/Marketing/ContactAdminTest.php`

**Interfaces:**
- Consumes: `People::list`, `People::originCounts`, `PersonRow` (Tarefa 4).
- Produces:
  - `GET admin/clientes`. A query passa a `search, origem (com-ficha|comprou|newsletter), newsletter (1|0), base (1|0), suprimido (1|0), customer_type, sales_channel, tag, ordem (recente|nome), page, editar`. Um valor inválido ignora-se.
  - Props:
    - `customers`: paginador de `{key, userId, email, name, origin, subscribed, inCustomerBase, suppression, customerType, tags, ordersCount, totalCents, lastOrderAt, lastOrderAtShort, href}`. O `href` aponta para `admin.clientes.show(userId)` quando há ficha e para `admin.marketing.contacts.show(ContactKey::encode(email))` quando não há;
    - `originCounts`;
    - `stats`, `tagSuggestions`, `tagOptions` e `editing`, como hoje;
    - `filters`.
  - `GET admin/marketing/contactos` responde com 301 para `admin.clientes.index`. Traduz `q→search`, `subscribed→newsletter`, `in_customer_base→base` e `suppressed→suprimido`.

- [ ] **Step 1: Atualizar e escrever os testes que falham.**
  - Em `CustomerIndexTest`, os testes de filtros mantêm o que afirmam (quem aparece, com que tipo e canal). Só se ajustam os caminhos das props à forma nova das linhas.
  - Testes novos:
    - `test_subscribers_and_guest_buyers_are_listed_with_their_origin`;
    - `test_origin_chips_and_filters`;
    - `test_bad_query_strings_are_ignored` (o Review Focus 5);
    - `test_hrefs_never_contain_the_email`.
  - Em `ContactAdminTest`:
    - `test_the_list_and_the_profile_render` passa a afirmar o 301 da lista;
    - novo `test_old_contacts_list_redirects_with_its_filters`;
    - os testes da ficha ficam para a Tarefa 6.
- [ ] **Step 2: Correr e ver falhar.**
- [ ] **Step 3: Implementar** o `index` sobre `People`, o redirecionamento e o fim de `contactos/index.tsx`.
- [ ] **Step 4: Fazer a página `clientes/index.tsx`.**
  - Chips de origem com contagens, e filtros Newsletter, Base e Suprimido ao lado dos de hoje.
  - Colunas Nome/email, Origem, Newsletter, Encomendas, Total, Última e Etiquetas.
  - Ordenar por "Mais recentes" ou "Nome".
  - **Clicar na linha** navega para `href`. "Novo cliente" e o `CustomerDialog` por `?editar` ficam iguais.
- [ ] **Step 5: Correr** `CustomerIndexTest`, `CustomerCrudTest`, `CustomerTagTest` e `ContactAdminTest`, mais os checks de TS e os testes Unit.
- [ ] **Step 6: Commit** `feat: Clientes e Contactos numa lista só`.

### Task 6: A ficha única

**Files:**
- Create: `app/Customers/PersonProfile.php`
- Create: `app/Http/Controllers/Admin/PersonController.php`
- Create: `resources/js/pages/admin/clientes/show.tsx`
- Create: `resources/js/components/admin/person/` (`person-emails.tsx`, `person-orders.tsx`, `person-notes.tsx`, `person-newsletter.tsx`, `person-actions.tsx`), com as peças que hoje vivem em `contactos/show.tsx`
- Delete: `resources/js/pages/admin/contactos/show.tsx`
- Modify: `app/Http/Controllers/Admin/CustomerController.php` (passar `editingCustomer` para um método público reaproveitável, `App\Customers\CustomerEditing::payload(User $customer, ?User $viewer): array`; o `update` e o `store` passam a `return back()` quando o pedido traz `from=ficha`)
- Modify: `app/Http/Controllers/Admin/Marketing/ContactController.php` (o `show` redireciona; o `destroy` volta a `admin.clientes.index`)
- Modify: `app/Http/Controllers/Admin/Marketing/ContactNoteController.php` (voltar à ficha nova com `PersonController::urlForEmail`)
- Modify: `app/Http/Controllers/Admin/AbandonedCartController.php` (o `personHref` com `userId` passa a `admin.clientes.show`)
- Modify: `routes/web.php`
- Test: `tests/Feature/Admin/PersonProfilePageTest.php`, `tests/Feature/Marketing/ContactAdminTest.php`

**Interfaces:**
- Consumes:
  - `Contacts::find` (inscrição, emails e notas por email);
  - `CustomerEditing::payload`;
  - `Attribution::label`.
- Produces:
  - Rotas:
    - `GET admin/clientes/{customer}`, com `where('customer', '[0-9]{1,18}')` → `PersonController@show`, nome `admin.clientes.show`;
    - `GET admin/clientes/contacto/{key}` → `PersonController@showContact`, nome `admin.clientes.contact`;

    As duas ficam antes do `Route::resource('clientes', …)`, que mantém o `except(['show', 'create', 'edit'])`.
  - `PersonController::urlForEmail(string $email): string`:
    - se o email for de um cliente com ficha (`min(id)`), devolve `admin.clientes.show`;
    - senão, devolve `admin.clientes.contact(ContactKey::encode($email))`.
  - Comportamento das rotas:
    - `showContact` com um email de quem tem ficha responde com 302 para `admin.clientes.show`;
    - `show` de um membro da equipa dá 404;
    - `admin.marketing.contacts.show` responde com 301 para `urlForEmail(decode(key))`.
  - `App\Customers\PersonProfile::forUser(User $user): self` e `PersonProfile::forEmail(string $email): ?self`.
    - **Campos:** `row: PersonRow`, `user: ?User`, `subscription: ?NewsletterSubscription`, `orders: Collection<Order>`, `emails: Collection<OutboundEmail>`, `notes: Collection<ContactNote>` e `canHaveNotes: bool` (true só com email).
    - **Encomendas:** todas, em qualquer estado. Com ficha, as do `user_id` e as do email, sem repetir. Sem ficha, as do email.
    - **Emails e notas:** pelo email, pelos limites de `Contacts::PROFILE_EMAILS`.
  - Props da página `admin/clientes/show`:
    - `person` (o `PersonRow`, mais `contactKey: string|null`, `locale`, `createdAt`);
    - `account`;
    - `subscription`;
    - `orders` (como as de `ContactController::show`, mais `salesChannel`);
    - `emails`, `emailsLimit`, `notes`;
    - `emailsHref`, que é `admin.marketing.emails.index` com `pessoa=contactKey`, ou null sem email;
    - `editing`: o `CustomerEditing::payload`, só com ficha;
    - `canErase`.

- [ ] **Step 1: Escrever os testes que falham.** Em `PersonProfilePageTest`:
  - `test_a_customer_with_email_opens_by_id_with_orders_from_user_and_email_once`.
  - `test_a_customer_without_email_opens_by_id_without_notes_tab`: o Review Focus 2, com `person.contactKey` null e `emailsHref` null.
  - `test_a_subscriber_opens_by_key_and_a_key_of_someone_with_a_record_redirects_to_the_id`.
  - `test_staff_are_404_by_id_and_by_key`.
  - `test_old_contact_profile_url_redirects_to_the_new_one`.
  - `test_notes_added_from_the_profile_come_back_to_it`.
  - `test_editing_from_the_profile_returns_to_the_profile`: um PUT a `admin.clientes.update` com `from=ficha` redireciona de volta.
  - `test_erase_actions_are_owner_only_and_explain_what_stays`: `canErase` é false para um admin que não é o dono, e o DELETE das duas rotas dá 403 a esse admin.

  Em `ContactAdminTest`, trocar as asserções de componente `admin/contactos/show` pelo 301, ou pela página nova depois de seguir o redirecionamento. Os testes de notas, chave adulterada e língua passam a correr na ficha nova.
- [ ] **Step 2: Correr e ver falhar.**
- [ ] **Step 3: Implementar** `CustomerEditing`, `PersonProfile`, o `PersonController`, as rotas e os redirecionamentos, mais o `personHref` da Tarefa 3.
- [ ] **Step 4: Fazer a página `clientes/show.tsx` e as peças em `components/admin/person/`.**
  - **Cabeçalho:**
    - nome, email, origem, tipo, NIF e etiquetas;
    - "Editar" abre o `CustomerDialog` com `editing` e envia `from=ficha`;
    - um menu ⋯ com Exportar (`admin.marketing.contacts.export`, só com email), "Apagar dados de marketing" (dono, só com email) e "Apagar a conta a pedido do cliente" (dono, só com ficha).

    Cada apagar tem um `ConfirmDialog` que diz o que sai e o que fica. O texto dos dados de marketing é o que `contactos/show.tsx` já tem. Para a conta: "Apaga a conta e anonimiza as encomendas. As encomendas ficam, sem os dados pessoais."
  - **Separadores:** Resumo, Encomendas, Emails (com "ver todos" → `emailsHref`) e Notas (só quando `canHaveNotes`).
- [ ] **Step 5: Correr** `PersonProfilePageTest`, `ContactAdminTest`, `ContactPrivacyTest`, `CustomerCrudTest`, `CustomerErasureTest`, `AbandonedCartPageTest` e `SentEmailsPageTest`, mais o phpstan, os checks de TS e os testes Unit.
- [ ] **Step 6: Commit** `feat: ficha única de cliente`.

### Task 7: Portões e ver no browser

- [ ] **Step 1: Correr os portões.** Um de cada vez, pelo PowerShell: `vendor\bin\pint --parallel --test`, `vendor\bin\phpstan analyse --no-progress`, `php artisan test --testsuite=Unit`, `php artisan test tests/Feature/Admin tests/Feature/Marketing tests/Feature/Customers tests/Feature/Shop tests/Feature/Mcp` e `npm run lint:check ; npm run format:check ; npm run types:check ; npm run build`.

  Esperado: tudo verde. Os MCP `contacts_list` e `contact_get` não mudaram.
- [ ] **Step 2: Ver no browser** as três páginas, numa cópia descartável da BD (`artisan serve --no-reload`):
  - a lista com as quatro origens;
  - uma ficha com conta, uma sem conta e uma sem email;
  - os carrinhos nos três separadores;
  - os emails com um filtro e a gaveta aberta;
  - modo claro e escuro.
- [ ] **Step 3: Commit** das correções que o browser mostrar, se houver.
