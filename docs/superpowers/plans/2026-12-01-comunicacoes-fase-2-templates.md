# Comunicações, Fase 2: templates — plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O dono muda o texto dos emails sem programador:
- o assunto, a introdução e o fecho dos emails das encomendas, das ofertas e
  da newsletter, com variáveis e negrito;
- modelos de newsletter, com os blocos novos de cupão e divisor;
- pré-visualização com dados de exemplo ou de um cliente real, teste para si
  próprio e voltar a uma versão anterior;
- tudo isto também pelo MCP.

**Architecture:**
- **Catálogo no código.** O `TemplateCatalog` diz o que é editável: para cada
  email, a chave, a família, os campos, as variáveis permitidas e o texto por
  omissão. O texto por omissão reproduz **byte a byte** o texto de hoje.
- **Gravações.** O que o dono muda fica em `email_templates`, com revisões.
- **Edição por camadas nos transacionais.**
  - O Blade continua com a estrutura e as partes obrigatórias: a tabela, a
    referência Multibanco, os botões, os links de sair e de confirmar.
  - O backoffice muda só o assunto, a introdução e o fecho, que entram em
    sítios fixos.
- **A introdução e o fecho são texto simples** com parágrafos, variáveis e
  `**negrito**`, nada mais. Escapa-se tudo primeiro. O HTML gerado começa cada
  `<p>` na coluna 0, por isso o CommonMark do email markdown nunca o lê como
  markdown. O texto simples continua legível.

**Tech Stack:** Laravel 13.34, Inertia 3 + React/TS, SQLite (WAL), PHPUnit 12,
Laravel MCP, Wayfinder.

**Spec:** `docs/superpowers/specs/2026-11-30-comunicacoes-email-crm-design.md`
(a secção "Templates e editor" e a Fase 2 em "Fases"). Parte da Fase 1, já no
`main` (097f677).

**Fora desta fase (decisões do plano):**
- Os blocos `order_summary` e `cart_items`. Só têm uso com os gatilhos das
  automações, que são da Fase 3.
- O logótipo na moldura. O `BrandSettings` não tem logótipo; a moldura
  continua a ser o layout `vendor/mail`.
- Os idiomas.
- Gravar a versão do template em cada envio. Os emails que passam pela caixa
  de saída com template chegam na Fase 3, que acrescenta a coluna.
- Os emails que não se editam:
  - o link de entrada, porque é credencial;
  - as conversas, que têm tradução própria;
  - os emails internos.

## Global Constraints

- **Migrações só aditivas. Sem `composer update`.**
- **PHP, artisan, pint e phpstan só no PowerShell**, um processo pesado de cada
  vez. A suite Feature inteira é o controlador que a corre, no fim.
- **Commits:**
  - em português;
  - a mensagem fica num ficheiro escrito com heredoc do Bash ou com a
    ferramenta Write, nunca com `Set-Content` do PowerShell 5.1;
  - terminam com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`;
  - `git add` só dos ficheiros nomeados.
- **Sem alterações, nada muda.** Sem gravações, cada email sai com o mesmo
  assunto, o mesmo HTML de prosa e o mesmo texto simples de hoje. Os testes
  que já existem dos emails ficam verdes sem lhes tocar.
- **Variáveis:**
  - escrevem-se `{{nome}}` ou `{{nome|recurso}}`;
  - o nome tem `[a-z_]+`; o recurso tem até 40 caracteres, sem `{`, `}` nem
    `|`;
  - uma variável fora da lista do template, ou chavetas por fechar, dão erro
    de validação no campo, em português;
  - os valores saem escapados no HTML e tal como estão no texto simples;
  - o valor de uma variável nunca vira negrito nem HTML.
- **Negrito:** `**texto**` vira `<strong>` no HTML e mantém os `**` no texto
  simples, que é o que o markdown já fazia. É o único formato aceite. `<b>`
  aparece como texto.
- **Parágrafos:**
  - `\r\n` e `\r` passam a `\n`;
  - uma linha só com espaços conta como linha em branco;
  - uma ou mais linhas em branco separam parágrafos.
  - O HTML fica assim: cada parágrafo é `<p>…</p>`, na coluna 0; dentro dele,
    as linhas juntam-se com `<br>\n`; os parágrafos juntam-se com `\n\n`.
- **Limites:**
  - assunto: 1 a 150 caracteres;
  - introdução e fecho: até 2000 caracteres, e podem ficar vazios;
  - nome de um modelo: 1 a 80 caracteres;
  - o pré-cabeçalho segue as regras da newsletter.
- **Vazio e original não são a mesma coisa:**
  - um campo gravado vazio (o `null` que vem do `ConvertEmptyStringsToNull`
    conta como `''`) é o valor do dono;
  - um campo ausente das gravações usa o texto do catálogo;
  - "Repor o original" retira os campos das gravações, para os erros que se
    corrijam no código voltarem a chegar.
- **Revisões:**
  - cada gravação, cada restauro e cada reposição guarda uma revisão;
  - ficam as 20 mais recentes por template;
  - restaurar confere que a revisão é desse template.
- **Concorrência:**
  - gravar, restaurar e repor levam a `version` que se leu (`0` se ainda não
    há nada gravado);
  - uma versão diferente, ou a corrida de duas primeiras gravações (`UniqueConstraintViolationException`
    na `key`), é recusada com "Alguém gravou este template entretanto.
    Recarrega a página.", e nada muda.
- **Nada de cache em memória dos templates.** O worker da fila vive muito
  tempo e tem de ler sempre a BD.
- **Pré-visualização e teste:**
  - os links de sair, confirmar e gerir são substituídos por um URL inerte da
    loja (`config('app.url')`), mesmo em "ver como" uma pessoa real; um teste
    nunca leva o link de sair de um cliente;
  - o teste sai com `sendNow()`, só para o email de quem tem sessão, com o
    prefixo `[Teste] ` no assunto (definido no Mailable, não com
    `->subject()`), com um limite de 10 por minuto, e não fica registado;
  - "Ver como" recebe a `ContactKey` da Fase 1; o email nunca vai no URL. Sem
    dados reais, usa os de exemplo e diz isso.
- **Privacidade:** nada de emails nos logs, no Discord nem nos URLs. Os títulos
  das páginas são neutros.
- **Frontend:** sem cores fixas do Tailwind. Depois de mexer em TSX, corre a
  suite Unit. Os textos do backoffice são em português.

## Review Focus

1. **Texto hostil numa introdução**, por exemplo
   `<script>x</script> **{{nome}}**` com um nome `<b>Zé</b>`: fica tudo
   escapado; só o `**` do template vira `<strong>`. (Tarefa 1)
2. **Introdução apagada**: o número, a tabela, a referência Multibanco e os
   botões continuam lá. (Tarefa 2)
3. **Duas abas na primeira gravação**: uma ganha, a outra recebe o erro de
   versão em vez de um 500. (Tarefa 1)
4. **Email já na fila quando o template muda**: sai com o texto novo; tem
   teste. (Tarefa 2)
5. **Texto simples de um email gravado com o fecho "Obrigado,\n{{marca}}"**:
   as duas linhas não se colam. (Tarefa 1)

---

### Task 1: Catálogo, armazenamento, variáveis e revisões

**Files:**
- Create: `database/migrations/2026_12_02_000010_create_email_templates_tables.php`
- Create: `app/Models/EmailTemplate.php`, `app/Models/EmailTemplateRevision.php`
- Create: `app/Email/Templates/{TemplateCatalog,TemplateDefinition,TemplateText,EmailTemplates,StaleTemplateException}.php`
- Test: `tests/Feature/Email/Templates/TemplateTextTest.php`, `tests/Feature/Email/Templates/EmailTemplatesTest.php`

**Interfaces:**
- Produces:
  - **Tabela `email_templates`:**
    - `id`;
    - `key` (string 80, nullable, unique: chave do catálogo; `null` nos
      modelos de newsletter);
    - `type` (string 20: `layered` | `blocks`);
    - `name` (string 80, nullable);
    - `subject` (string 150, nullable);
    - `preheader` (string 150, nullable);
    - `content` (json: nos `layered`, um objeto só com os campos gravados;
      nos `blocks`, `{sections}`);
    - `version` (unsigned int, default 1);
    - `updated_by` (FK users, nullable, `nullOnDelete`);
    - timestamps.

    Nos `layered`, o assunto também vive em `content`. A coluna `subject` é
    só dos modelos.
  - **Tabela `email_template_revisions`:**
    - `id`;
    - `email_template_id` (FK, `cascadeOnDelete`);
    - `version`;
    - `subject`, `preheader`, `content` (json);
    - `user_id` (nullable, `nullOnDelete`);
    - `created_at`.

    `EmailTemplateRevision::KEEP = 20`.
  - **`TemplateDefinition`** (readonly):
    - `key`, `family`, `label`;
    - `fields`: lista de `{name, label, kind: 'line'|'text'}`;
    - `variables`: `array<string, array{label, example, fallback}>`;
    - `defaults`: `array<string, string>`.
  - **`TemplateCatalog`:** `all(): array<string, TemplateDefinition>` e
    `get(string $key): TemplateDefinition`. Uma chave desconhecida lança
    `InvalidArgumentException`.
  - **`TemplateText`:**
    - `validate(string $text, array $allowed, string $field): void`;
    - `html(string $text, array $values, array $fallbacks): string`: em
      parágrafos, como nas Global Constraints;
    - `line(string $text, array $values, array $fallbacks): string`: para
      assuntos, sem HTML e sem `<p>`;
    - `plain(string $text, array $values, array $fallbacks): string`.

    A ordem do `html` é: escapar o template, converter o `**…**`, substituir
    as variáveis por valores escapados e partir em parágrafos.
  - **`EmailTemplates`:**
    - `value(string $key, string $field): string`: o gravado, ou o do
      catálogo;
    - `state(string $key): array{fields: array<string,string>, saved: array<string,bool>, version: int}`;
    - `saveLayered(string $key, array $fields, int $expectedVersion, ?User $by): EmailTemplate`;
    - `saveBlocks(?EmailTemplate $template, string $name, ?string $subject, ?string $preheader, array $sections, int $expectedVersion, ?User $by): EmailTemplate`
      (as secções passam por `NewsletterSections::clean`);
    - `restore(EmailTemplate $t, EmailTemplateRevision $r, int $expectedVersion, ?User $by): EmailTemplate`;
    - `reset(string $key, int $expectedVersion, ?User $by): void`.

    Uma versão antiga lança `StaleTemplateException`.
- **Catálogo nesta tarefa:** só a entrada `order_shipped`, com o assunto e os
  textos de hoje de `OrderShippedMail` e de `mail.orders.shipped`. A Tarefa 2
  liga-a ao Mailable e acrescenta as outras entradas das encomendas.

- [ ] **Step 1: Testes que falham**

  `TemplateTextTest`:
  - `test_unknown_variable_and_unclosed_braces_are_field_errors`
  - `test_values_are_escaped_and_never_become_bold`: com
    `"**{{nome}}**"` e `nome = '<b>**Zé**</b>'`, o HTML é
    `<p><strong>&lt;b&gt;**Zé**&lt;/b&gt;</strong></p>`.
  - `test_template_html_is_escaped`: `<script>` aparece como texto.
  - `test_paragraph_format`:
    `"A\r\nB\n  \nC"` dá `"<p>A<br>\nB</p>\n\n<p>C</p>"`.
  - `test_plain_keeps_bold_markers_and_line_breaks`
  - `test_inline_fallback_wins_over_catalog_fallback`

  `EmailTemplatesTest`:
  - `test_without_saves_the_catalog_text_is_used`
  - `test_an_empty_saved_field_stays_empty_and_reset_brings_the_original_back`
  - `test_save_writes_a_revision_and_keeps_the_last_20`
  - `test_a_stale_version_is_refused_on_save_restore_and_reset`
  - `test_two_first_saves_race_and_the_second_is_stale`: insere a linha à mão
    entre ler e gravar, ou usa um evento do modelo.
  - `test_restore_refuses_a_revision_of_another_template`
  - `test_block_templates_reuse_newsletter_section_rules`
- [ ] **Step 2: Correr e ver falhar**

  Run: `php artisan test tests/Feature/Email/Templates`
- [ ] **Step 3: Implementar.**
  - Cada operação corre numa só transação: um `update … where version = ?`
    (com 0 linhas atualizadas, a versão era antiga); ou um `insert` na
    primeira gravação, que apanha a `UniqueConstraintViolationException`;
    depois a revisão; depois o corte nas 20.
  - `reset` retira do `content` os campos desse template e grava a revisão.
- [ ] **Step 4: Correr e ver passar**, mais pint e phpstan.
- [ ] **Step 5: Commit** — "Templates: catálogo, texto com variáveis e
  negrito, revisões e gravação sem pisar"

### Task 2: Os emails das encomendas lêem o template

**Files:**
- Modify: `TemplateCatalog.php` (`order_confirmation`, `order_payment_received`,
  `order_shipped`)
- Create: `app/Mail/Concerns/UsesEmailTemplate.php`
- Modify: `app/Mail/Order{Confirmation,PaymentReceived,Shipped}Mail.php`, as
  três vistas `resources/views/mail/orders/*.blade.php`
- Test: `tests/Feature/Email/Templates/OrderMailTemplatesTest.php`

**Interfaces:**
- Consumes: `EmailTemplates::value` e `TemplateText` (Tarefa 1).
- Produces:
  - **Trait `UsesEmailTemplate`:**
    - `abstract protected function templateKey(): string`;
    - `abstract protected function templateValues(): array<string,string>`;
    - `public string $subjectPrefix = ''`;
    - `protected function templateSubject(string $field = 'subject'): string`
      (o prefixo mais `line(...)`);
    - `protected function templateHtml(string $field): string`.

    As vistas recebem `$intro` e `$outro` em HTML e mostram-nos com
    `{!! !!}`, sozinhos na sua linha.
  - **Variáveis, só as que reproduzem o texto de hoje:**
    - `order_confirmation`:
      - `encomenda`, `total`, `marca`;
      - **sem nome**: a vista omite-o de propósito (a verificação de
        2026-11-28 e o teste do `evil.example`);
      - campos `subject`, `subject_multibanco`, `intro` e `outro`;
      - os dois assuntos são os dois ramos de hoje do `envelope()`;
      - o painel Multibanco e o "Se não fizeste…" ficam fixos no Blade.
    - `order_payment_received` e `order_shipped`:
      - `nome`: o `customer_name` completo, como hoje;
      - `encomenda`, `total`, `marca`.
    - Os textos por omissão reproduzem exatamente o markdown de hoje, com o
      `**negrito**`.

- [ ] **Step 1: Testes que falham:**
  - **Antes de tocar no código:** um teste auxiliar grava o HTML e o texto
    simples de hoje dos três emails em `tests/Fixtures/mail/orders/*.html` e
    `*.txt`, nos ramos com e sem Multibanco. Usa dados fixos (números,
    nomes, datas com `setTestNow`) e torna-se a referência. Os fixtures
    entram no commit da tarefa.
  - `test_without_saves_html_prose_and_text_are_unchanged`: compara o
    `render()` e o texto de cada email com esses fixtures, byte a byte.
  - `test_an_edited_intro_and_subject_are_used_with_variables`
  - `test_an_empty_intro_still_leaves_the_fixed_parts`
  - `test_hostile_text_is_escaped`
  - `test_a_queued_mail_uses_the_template_at_send_time`
  - `test_the_text_part_keeps_line_breaks` (o fecho "Obrigado,\n{{marca}}").
- [ ] **Step 2: Correr e ver falhar**, implementar e correr:

  Run:
  `php artisan test tests/Feature/Email tests/Feature/Shop tests/Feature/Stripe tests/Feature/Admin tests/Feature/Marketing tests/Feature/Mcp/OrderWriteToolsTest.php`
  Expected: PASS **sem mudar nenhum teste antigo**.
- [ ] **Step 3: Commit** — "Templates: os emails das encomendas lêem o assunto,
  a introdução e o fecho"

### Task 3: Ofertas, boas-vindas e newsletter lêem o template

**Files:**
- Modify: `TemplateCatalog.php` (`repeat_offer`, `repeat_offer_reminder`,
  `welcome_promo_code`, `newsletter_confirmation`, `newsletter_invite`)
- Modify: os cinco Mailables e as vistas
  `mail/promo/{repeat,repeat-reminder,welcome}` e
  `mail/newsletter/{confirm,invite}`
- Test: `tests/Feature/Email/Templates/OtherMailTemplatesTest.php`

**Interfaces:**
- Consumes: o trait `UsesEmailTemplate` (Tarefa 2).
- Produces: as variáveis de cada template são exatamente as que o texto de
  hoje precisa. **Sem nome** nas ofertas, porque o `RepeatOffersTest` confere
  que o nome não aparece.
  - `repeat_offer` e `repeat_offer_reminder`:
    - `encomenda`;
    - `codigo`;
    - `valor`: a percentagem com `%`;
    - `validade`: a data, no formato de hoje;
    - `marca`, se o texto de hoje a usar.
  - `welcome_promo_code`:
    - `codigo`;
    - `valor`: o valor em euros, no formato de hoje;
    - `validade`, se existir.

    O nome "12studio" fica literal no texto por omissão, como está hoje.
  - `newsletter_confirmation` e `newsletter_invite`: `marca`, se o texto de
    hoje a usar.
  - Os links (confirmar, sair, comprar) e o `List-Unsubscribe` ficam no
    Blade e nos cabeçalhos, e nunca são variáveis.

- [ ] **Step 1: Testes que falham:**
  - `test_without_saves_the_five_mails_are_unchanged`: o mesmo método de
    fixtures da Tarefa 2, em `tests/Fixtures/mail/other/`, gravados antes de
    tocar no código.
  - `test_edited_offer_text_uses_order_code_value_and_validity`
  - `test_the_unsubscribe_and_confirm_links_survive_an_empty_intro_and_outro`
- [ ] **Step 2: Correr e ver falhar**, implementar e correr:

  Run:
  `php artisan test tests/Feature/Email tests/Feature/Customers tests/Feature/Newsletter tests/Feature/PromoCodes tests/Feature/Admin`
  (as pastas que existirem). Expected: PASS, sem mudar testes antigos.
- [ ] **Step 3: Commit** — "Templates: ofertas, boas-vindas e newsletter lêem
  o template"

### Task 4: Blocos cupão e divisor, e modelos de newsletter

**Files:**
- Modify: `app/Newsletter/NewsletterSections.php`, `app/Newsletter/NewsletterRenderer.php`
- Modify: `resources/js/components/admin/newsletter/{section-editor,newsletter-editor}.tsx`, `resources/js/types/newsletter.ts`
- Modify: `app/Http/Controllers/Admin/NewsletterController.php`:
  - `create` aceita `?modelo=<id>`;
  - ação nova `saveAsTemplate`.
- Modify: `routes/web.php`: `POST newsletter/{newsletter}/modelo`, com o nome
  `admin.newsletter.save-template`.
- Test: `tests/Feature/Newsletter/NewsletterBlocksTest.php`, `tests/Feature/Newsletter/NewsletterTemplatesTest.php`

**Interfaces:**
- Consumes: `EmailTemplates::saveBlocks` (Tarefa 1).
- Produces:
  - **`coupon`** `{code, text?}`:
    - `text` é texto simples, até 200 caracteres;
    - **"Válido"** quer dizer que o `PromoCode` existe e cumpre tudo isto:
      é público (`email` nulo e o canal dos códigos públicos), `is_active`,
      `starts_at` já passou ou é nulo, `expires_at` ainda não passou ou é
      nulo, e não esgotou o `max_uses`;
    - grava-se só se for válido;
    - o render volta a verificar quando a newsletter começa a sair
      (`NewsletterSender::start` renderiza uma vez): inválido nesse momento,
      o bloco sai vazio;
    - aparece num painel com o código e "Válido até dd/mm/aaaa" ou "Sem
      validade"; no texto simples, `Código: XXX (válido até …)`.
  - **`divider`:** um `<hr>` com estilo inline; no texto simples, `---`.

- [ ] **Step 1: Testes que falham:**
  - `test_a_coupon_needs_a_valid_public_code` (pessoal, expirado, inativo,
    ainda não começado, esgotado, inexistente);
  - `test_coupon_and_divider_render_in_html_and_text`;
  - `test_a_coupon_invalid_at_start_renders_empty`;
  - `test_save_as_template_and_start_a_newsletter_from_it`;
  - `test_production_staff_cannot_save_templates`.
- [ ] **Step 2: Correr e ver falhar**, implementar e correr os testes da
  newsletter e os portões de TSX.
- [ ] **Step 3: Commit** — "Newsletter: blocos cupão e divisor, e modelos para
  começar"

### Task 5: Backoffice dos templates, com pré-visualização, "ver como" e teste

**Files:**
- Create: `app/Http/Controllers/Admin/Marketing/EmailTemplateController.php`,
  `app/Http/Requests/Admin/SaveEmailTemplateRequest.php`,
  `app/Email/Templates/TemplatePreview.php`
- Modify: `routes/web.php`, grupo `admin`, com nomes `admin.marketing.templates.*`:
  - `GET marketing/templates`: `index`;
  - `GET marketing/templates/contactos`: `contacts`, em JSON;
  - `GET marketing/templates/{key}`: `edit`;
  - `PUT marketing/templates/{key}`: `update`;
  - `POST marketing/templates/{key}/repor`: `reset`;
  - `POST marketing/templates/{key}/revisoes/{revision}`: `restore`;
  - `GET marketing/templates/{key}/previsualizar`: `preview`;
  - `POST marketing/templates/{key}/teste`: `test`, com `throttle:10,1`.

  A rota `contacts` é declarada antes de `{key}`. Uma `key` que não está no
  catálogo dá 404.
- Create: `resources/js/pages/admin/templates/{index,edit}.tsx`, `resources/js/types/templates.ts`
- Modify: `resources/js/components/app-sidebar.tsx` ("Templates", junto de
  "Contactos")
- Test: `tests/Feature/Email/Templates/TemplateAdminTest.php`, `tests/Feature/Email/Templates/TemplatePreviewTest.php`

**Interfaces:**
- Consumes: as Tarefas 1 a 3, `ContactKey` e `Contacts::list` (Fase 1).
- Produces:
  - **`TemplatePreview::build(string $key, ?string $contactEmail, string $variant = 'default'): array{mail: Mailable, sample: bool}`**
    - Constrói o Mailable desse template.
    - **Dados reais:** a última encomenda paga do email, nos emails das
      encomendas; o último código pessoal, nas ofertas.
    - **Dados de exemplo:** feitos em memória com `make()`, sem gravar nada.
      - Os itens entram com `setRelation('items', …)`.
      - Na variante `multibanco` do `order_confirmation`: `forceFill` de
        `stripe_payment_intent_id` e de um `multibanco_reference` que expira
        daqui a 3 dias, para nunca chamar o Stripe.
    - **Links inertes:** o Mailable leva uma flag que troca os links de sair,
      confirmar e gerir, e o `List-Unsubscribe`, por `config('app.url')`.
  - **`?formato=texto`:** usa
    `app(Markdown::class)->renderText($view, $mail->buildViewData())`, como
    `text/plain`. Sem esse parâmetro, devolve o `render()` em HTML, com
    `X-Frame-Options: SAMEORIGIN`.
  - **`?variante=multibanco`:** só para o `order_confirmation`.
  - **O teste** faz
    `Mail::to($admin)->sendNow($mail)`, com `subjectPrefix = '[Teste] '`.
  - **`contacts?q=`:** devolve até 10 contactos como `[{key, label}]`, a partir
    de `Contacts::list`. O `label` é o email e o nome, porque é o backoffice.
  - **`edit`:** passa à página a definição (campos, variáveis com rótulo e
    exemplo), os valores atuais com a marca `saved` por campo, a `version`, as
    revisões (id, data, autor) e as variantes disponíveis.

- [ ] **Step 1: Testes que falham:**
  - `test_production_staff_customers_and_guests_are_refused`
  - `test_an_unknown_key_is_404`
  - `test_update_saves_and_a_stale_version_shows_the_error`
  - `test_preview_with_sample_data_and_the_multibanco_variant` (sem nenhum
    pedido HTTP ao Stripe)
  - `test_preview_as_a_contact_uses_their_latest_paid_order`
  - `test_preview_as_a_contact_without_orders_falls_back_to_sample`
  - `test_preview_and_test_never_carry_a_real_unsubscribe_link`
  - `test_plain_text_preview`
  - `test_test_send_is_sent_now_to_the_admin_with_the_prefix_and_not_recorded`
  - `test_reset_and_restore_with_versions`
  - `test_contacts_search_returns_keys_not_emails_in_urls`
- [ ] **Step 2: Correr e ver falhar.**
- [ ] **Step 3: Implementar as páginas.**
  - **`index`:** os templates do catálogo, com o rótulo, a família, "Alterado
    em … por …" ou "Original", e um link para editar. Por baixo, os modelos de
    newsletter.
  - **`edit`:**
    - os campos, com fichas das variáveis que se inserem no cursor, e uma
      linha de ajuda sobre `**negrito**`;
    - os botões "Gravar", "Repor o original" (com confirmação) e "Enviar
      teste";
    - um iframe com o preview, com "Computador" (600 px) e "Telemóvel"
      (375 px), mais o separador "Texto simples" e a escolha de variante,
      quando existe;
    - "Ver como", num combobox que usa a rota `contacts`;
    - as revisões, com o botão "Restaurar".

    Reutilizar `PageHeader`, `Panel` e `ConfirmDialog`.
- [ ] **Step 4: Correr** os testes, os portões de TSX e a suite Unit.
- [ ] **Step 5: Commit** — "Templates: backoffice com pré-visualização, ver
  como e teste"

### Task 6: MCP dos templates

**Files:**
- Create: `app/Mcp/Tools/Read/{TemplatesListTool,TemplateGetTool,TemplatePreviewTool}.php`, `app/Mcp/Tools/Write/TemplateSaveTool.php`
- Modify: `app/Mcp/Servers/StudioServer.php` (regista as quatro ferramentas e
  junta uma frase às `INSTRUCTIONS`: `template_save` muda o texto dos emails
  que os clientes recebem a partir da próxima vez; mostrar o preview ao dono
  antes)
- Modify: `tests/Feature/Mcp/McpSecurityTest.php`
  - as listas exatas;
  - o `assertCount(88)` passa a 92.
- Test: `tests/Feature/Mcp/TemplateToolsTest.php`

**Interfaces:**
- Consumes: `TemplateCatalog`, `EmailTemplates`, `TemplatePreview` (Tarefas 1 a
  5).
- Produces:
  - **`templates_list`:**
    - do catálogo: chave, rótulo, família, `saved` (algum campo gravado) e
      `version`;
    - os modelos de newsletter: id e nome.
  - **`template_get`** `{key}`: os campos (valor atual, valor por omissão e
    `saved`) e as variáveis (nome, rótulo e exemplo).
  - **`template_preview`** `{key, variante?}`:
    - usa sempre os dados de exemplo, nunca uma pessoa real;
    - devolve o assunto e o texto simples, sem HTML.
  - **`template_save`** `{key, fields, version}`:
    - valida como o backoffice;
    - devolve a `version` nova;
    - os erros de validação e a versão antiga voltam como erro da
      ferramenta.

- [ ] **Step 1: Testes que falham:**
  - `test_list_and_get_show_fields_and_variables`
  - `test_preview_returns_subject_and_plain_text_from_sample_data`
  - `test_save_validates_and_bumps_the_version`
  - `test_save_with_a_stale_version_is_a_tool_error`
  - `test_read_only_tokens_see_three_tools_and_not_template_save`
- [ ] **Step 2: Correr e ver falhar**, implementar, e correr
  `tests/Feature/Mcp`, pint e phpstan.
- [ ] **Step 3: Commit** — "MCP: templates de email, ler, pré-visualizar e
  gravar"

### Task 7: Portões finais (o controlador)

- [ ] Pint, PHPStan, lint, format, types e build.
- [ ] A suite Unit e a suite Feature completa, com um `.env.testing` só com a
  `APP_KEY`.
- [ ] Revisão do ramo inteiro e uma onda de correções.
- [ ] Ver no browser, numa cópia descartável da BD: a lista, a edição, o
  preview em computador e em telemóvel, a variante Multibanco e "ver como".
- [ ] **Notas de deploy:** só uma migração aditiva, sem variáveis de ambiente
  novas.
