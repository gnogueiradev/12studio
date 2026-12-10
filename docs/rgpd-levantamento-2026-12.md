# Levantamento: encriptação na BD e cumprimento do RGPD

Data: 2026-12-09 · Base: `main` em 7773baf · Âmbito: código, migrações, agendamentos e o texto
da política de privacidade em `docs/paginas-legais/legal-pt.json`.

Isto não é parecer jurídico. É o que o código faz comparado com o que o RGPD e a política
prometem. Os pontos marcados **[dono]** só o dono consegue confirmar (servidor, contratos).

---

## 1. Resumo

| | Estado |
|---|---|
| Segredos (passwords, 2FA, tokens Etsy, webhooks, links de entrada) | ✅ Já protegidos (hash ou encriptação) |
| Dados pessoais de clientes (NIF, telefone, moradas, mensagens) | ⚠️ Em texto simples na BD **e nas cópias de segurança** |
| Prazos de retenção | ✅ Muito bem: apagamento automático com prazos alinhados com a política |
| Consentimento (cookies, newsletter, automações) | ✅ Bem feito: categorias, prova do consentimento, dupla confirmação, base legal por família de email |
| Direito de acesso (art. 15.º) | ✅ A exportação traz conta, moradas, NIF, encomendas com linhas, conversas e avaliações (2026-12-10) |
| Direito ao apagamento (art. 17.º) | ✅ A conta apaga-se a pedido, mesmo com encomendas (as encomendas ficam pelo prazo fiscal); desde 2026-12-10 leva também as conversas sem encomenda, os rascunhos e os pedidos de nova password |
| Política de privacidade | ❌ Desatualizada face ao que foi feito depois de 2026-11-25, e ainda não está publicada |
| Subcontratantes | ⚠️ Faltam alojamento, Anthropic (MCP), Google e Etsy na política |

O que mais pesa: **a política de privacidade não descreve o que a loja já faz**, **apagar uma
conta de cliente não é possível**, e **as cópias de segurança levam todos os dados em claro**.

---

## 2. O que tem de ser encriptado

### 2.1 Primeiro: o RGPD não obriga a encriptar colunas

O art. 32.º pede "medidas adequadas ao risco" e dá a cifragem como exemplo. Não é obrigatória
coluna a coluna. A pergunta certa é: **contra que fuga protege?**

Com SQLite, a BD e a `APP_KEY` estão na mesma máquina. Quem entra no servidor lê as duas, e
encriptar colunas não ajuda contra isso. Ajuda contra o cenário mais provável aqui: **uma
cópia do ficheiro da BD sair sem a chave**. É o caso das cópias de segurança: ficam em
`storage/backups` e **o dono copia-as à mão para fora da máquina**
(`routes/console.php:31`). A `APP_KEY` está no `.env` e não vai nessas cópias.

Por isso a ordem é esta:

1. **Disco e cópias de segurança encriptados** (cobre tudo, não mexe no código).
2. **Colunas sensíveis encriptadas** (cobre a cópia que escapa).
3. **Tokens e identificadores em hash** (já está quase tudo).

### 2.2 O que já está protegido ✅

| Dado | Como | Onde |
|---|---|---|
| Password | bcrypt (12 rondas) | `User` cast `hashed` |
| Segredo 2FA e códigos de recuperação | Encriptados pelo Fortify, escondidos (`#[Hidden]`) | `users.two_factor_*` |
| Tokens OAuth da Etsy | Cast `encrypted` | `EtsyConnection.php:47` |
| URLs dos webhooks de alerta | `Crypt::encryptString` | `AlertWebhooks.php:57` |
| Links de entrada do cliente | Só o hash (`token_hash`) | `customer_login_tokens` |
| Links das conversas | Só o hash | `conversation_tokens.token_hash` |
| IP no checkout | HMAC com a `APP_KEY` | `CheckoutService.php:85` |
| Emails suprimidos (apagamento) | Hash; email nulo | `email_suppressions` |
| Sessões | `SESSION_ENCRYPT=true` forçado em produção | `docker/bootstrap-env.sh:87` |
| Chaves do Stripe, SMTP, Google | No `.env`, nunca na BD | `config/stripe.php` |
| Cópias de segurança | `chmod 0600`, pasta `0700` | `BackupDatabaseCommand.php:64` |

### 2.3 O que deve ser encriptado

**Prioridade alta**: dados que identificam ou expõem a pessoa e que **nunca se pesquisam por
igualdade**. Dá para usar o cast `encrypted` do Laravel sem perder funções.

| Coluna | Porquê | Notas |
|---|---|---|
| `orders.nif`, `addresses.nif`, `users.nif` | Identificador fiscal | O backoffice pesquisa por NIF com `LIKE` (`CustomerController.php:53`). Encriptar e acrescentar uma coluna `nif_hash` (HMAC) para pesquisa exata |
| `orders.shipping_address`, `orders.billing_address` (JSON) | Morada completa | Cast `encrypted:array` |
| `checkouts.customer`, `checkouts.shipping_address` (JSON) | Dados de quem não chegou a comprar | Cast `encrypted:array`. ⚠️ O `ContactPrivacy::erase` usa `json_extract(customer, '$.email')` (`ContactPrivacy.php:268`), e isso deixa de funcionar. É preciso uma coluna `email` à parte |
| `addresses.line1`, `line2`, `postal_code`, `city` | Morada | Cast `encrypted` |
| `orders.phone`, `users.phone`, `addresses.phone`, `conversations.phone` | Contacto direto | Cast `encrypted` |
| `conversation_messages.body` | Texto livre do cliente, pode trazer de tudo | Cast `encrypted` |
| `contact_notes.body`, `orders.admin_note`, `users.admin_note` | Notas internas sobre pessoas | Cast `encrypted` |
| `etsy_receipts.buyer_message`, `gift_message` | Texto livre de terceiros | Cast `encrypted` |
| `order_items.personalization` | Pode levar nomes e datas (ex.: peça com nome de bebé) | Cast `encrypted` |
| Anexos das conversas (ficheiros no disco `local`) | Fotos e ficheiros dos clientes, fora da BD | Encriptar o disco (ver 2.4); encriptar ficheiro a ficheiro é opcional |

**Prioridade média**: estes tokens dão acesso e estão em claro.

| Coluna | Risco | Sugestão |
|---|---|---|
| `orders.guest_access_token` | Quem o tem abre a página `/pagar` da encomenda | O backoffice volta a mostrar o link, por isso um hash não basta. Encriptar e guardar um `guest_access_token_hash` para a pesquisa |
| `carts.token`, `checkouts.token` | Sequestro do carrinho ou do checkout, se a BD sair | Guardar só o hash (o valor fica no cookie do cliente) |
| `email_links.token` | Só redireciona e conta o clique | Baixo. Pode ficar |

**Não encriptar** (o custo é maior que o ganho):

- **`email`** em qualquer tabela. Há dezenas de consultas `lower(trim(email)) = ?`, índices
  únicos, deduplicação e o CRM. Encriptar obrigaria a um "blind index" em todas as tabelas. A
  proteção do disco e das cópias chega.
- **`name` / `customer_name`**: pesquisa com `LIKE` no backoffice e nas conversas.
- **`sessions.ip_address` / `user_agent`**: a sessão vive 2 horas e a linha sai com ela.
- **`mcp_activity.ip`**: é a equipa e sai aos 12 meses.

### 2.4 Fora do código [dono]

1. **Cópias de segurança encriptadas antes de saírem da máquina.** É o ponto mais importante
   desta secção. Por exemplo, `age` ou `gpg` no comando de cópia, com a chave guardada noutro
   sítio que não o servidor nem o destino das cópias.
2. **Disco do servidor encriptado** (LUKS, ou a opção do fornecedor). Confirmar se o
   fornecedor já o faz.
3. **Quem tem a `APP_KEY`.** Com colunas encriptadas, perder a chave é perder os dados. Guardá-la
   num gestor de passwords, à parte das cópias. Para a rodar, usar `APP_PREVIOUS_KEYS`.

### 2.5 Como migrar sem estragar produção

A BD tem dados reais, por isso a migração tem de ser aditiva e reversível:

1. Fazer uma cópia de segurança e verificá-la (`db:verify-backup`).
2. Uma migração por grupo de colunas (alargar para `text`, porque o texto cifrado é maior que
   `string(20)`), mais um comando `privacy:encrypt-columns` que reescreve as linhas em lotes,
   idempotente (salta o que já está cifrado).
3. Só depois ligar o cast no modelo.
4. Rever as consultas que leem estas colunas em SQL cru: `json_extract`, `LIKE` sobre NIF ou
   telefone, exportações CSV e as ferramentas MCP (`orders_list`, `contact_get`).

---

## 3. Cumprimento do RGPD

### 3.1 O que está bem ✅

- **Retenção automática** (art. 5.º/1/e). O `model:prune` diário cobre conversas (24 meses),
  anexos (6 meses), checkouts sem compra (30 dias), carrinhos, links de entrada, emails
  enviados (24 meses), visitas a produtos (90 dias) e registos de consentimento (3 anos). O
  `conversations:forget-ips` tira o IP aos 30 dias. O `orders:anonymize` tira os dados
  pessoais das encomendas ao fim de 10 anos civis, que é o prazo do CIVA. Tudo com alerta se
  falhar. Desde a revisão de 2026-12-10 entram também no `model:prune`: rascunhos de encomenda
  manual parados há 12 meses (`OrderDraft`), ofertas de voltar a comprar 24 meses depois do envio
  (`RepeatOffer`; a oferta só sai nos 30 dias a seguir ao envio da encomenda, por isso não se
  repete) e a lista da página "em breve" 30 dias depois do convite, ou 12 meses sem convite
  (`NotifySubscription`).
- **Minimização.** O IP do checkout guarda-se só em HMAC. As visitas a produtos não guardam IP,
  browser nem sessão. O registo de consentimento de cookies não guarda IP.
- **Cookies** (Lei 41/2004 e ePrivacy). Há categorias, os vídeos e o "Viu e não comprou" só
  funcionam com consentimento (`ProductViews.php:34`), e há prova de cada escolha
  (`cookie_consents`).
- **Newsletter.** Dupla confirmação, `consent_version` e as datas de confirmação e de saída.
- **Automações de marketing.** Cada família de email tem a sua base legal (D1(a): cliente da
  base, inscrição confirmada, ou nada). O apagamento deixa uma supressão só com o hash, para a
  pessoa não voltar a receber emails. A oferta para voltar a comprar segue o art. 13.º-A da
  Lei 41/2004 (clientes, produtos semelhantes, recusa num clique).
- **Apagamento de marketing.** `ContactPrivacy::erase` apaga newsletter, lista de espera,
  notas, alertas, visitas, emails, cliques e atribuição, e regista o pedido só com o hash.
- **Segurança.** 2FA, passkeys, limites de pedidos e cabeçalhos de segurança. As revisões de
  segurança de 2026-11 e 2026-12 já foram feitas.

### 3.2 O que falta

#### ❌ A. A política de privacidade está desatualizada e ainda não está publicada

O texto em `docs/paginas-legais/` é de 2026-11-25 e ainda não foi gravado no site. Depois disso
entrou código que a política não descreve. Faltam:

| Funcionalidade | O que dizer na política |
|---|---|
| Newsletter | Que dados guarda, base legal (consentimento), como sair, prazo |
| Entrar com o Google | O Google como fonte de dados (nome, email, `google_id`) |
| "Viu e não comprou" (cookies de **personalização**) | Uma segunda categoria opcional. A política hoje só fala dos vídeos |
| Avisos "voltou ao stock" | Dados guardados e prazo (30 dias depois do envio, ou 12 meses) |
| Avaliações verificadas | O comentário e a ligação à encomenda |
| Automações (carrinho e pagamento abandonados, saudades, aniversário, pedido de avaliação, dicas de cuidados) | Que emails existem e a base legal de cada um |
| Contagem de cliques nos emails e atribuição de vendas | A política diz "não usamos ferramentas de estatística". A contagem de cliques por pessoa contradiz isto. Mudar o texto ou deixar de contar por pessoa |
| Encomendas da Etsy | A Etsy é responsável pelo tratamento e passa-nos nome, morada e mensagens |
| Retenção | Avisos de stock, visitas (90 dias), registo de emails (24 meses), newsletter, rascunhos de encomenda (12 meses sem mexer), ofertas de voltar a comprar (24 meses), lista "em breve" (30 dias depois do convite, 12 meses sem ele) |

Até a política estar publicada, a loja não deve abrir. Hoje está fechada.

#### ✅ B. Não se conseguia apagar uma conta com encomendas (resolvido)

> Resolvido em `feat/apagar-conta-cliente`: botão **Apagar a pedido do cliente** na ficha do
> cliente (só para o dono, com a password confirmada), `App\Customers\AccountErasure`, rota
> `admin.clientes.erase`. O texto abaixo fica como registo do problema.

> Completado na revisão de segurança de 2026-12-10: o `AccountErasure` apaga também as
> conversas com o email da conta que não deram encomenda (`order_id` nulo), com as mensagens,
> os anexos e os ficheiros no disco `local`; os rascunhos de encomenda manual com esse email
> no `payload` (nome, NIF, morada); e os `password_reset_tokens`. As conversas ligadas a uma
> encomenda ficam com ela, até ao prazo delas (24 meses). O `ContactPrivacy::erase` (o
> "apagar dados de marketing" do CRM, sem conta) continua só com o marketing: para uma pessoa
> sem conta que peça o apagamento, as conversas apagam-se à mão.

A política promete: *"Conta de cliente: enquanto a quiseres. Para a apagares, escreve-nos"*.
Mas `CustomerController::destroy` recusa apagar um cliente com encomendas
(`CustomerController.php:227`), e `ContactPrivacy::erase` não toca na conta
(`ContactPrivacy.php:30`).

O que falta é uma ação "apagar conta" que:

- apague `users`, `addresses`, `carts`, `product_views`, `tag_user`, os tokens e as sessões;
- ponha `orders.user_id = null` (a encomenda tem a sua própria cópia de nome, email e morada,
  que fica até ao `orders:anonymize` por obrigação fiscal);
- corra o `ContactPrivacy::erase` para a parte de marketing;
- não deixe apagar a equipa (o `erase` já tem esta guarda).

#### ✅ C. A exportação (direito de acesso, art. 15.º e 20.º) estava incompleta (resolvido)

> Resolvido na revisão de segurança de 2026-12-10: `ContactPrivacy::export` passou a trazer
> `account.nif` e `account.customer_type`, `addresses` (com telefone e NIF), e em cada encomenda
> o nome, email, telefone, NIF, moradas, as linhas (produto, variante, quantidade, total,
> personalização) e as mensagens do comprador da Etsy; `conversations` (as mensagens do
> cliente e da loja, sem as notas internas, e os nomes dos anexos) e `reviews` (produto, nota,
> comentário, estado). Ficam de fora, de propósito, as notas internas da equipa sobre a
> encomenda e a conversa. O texto abaixo fica como registo do problema.

`ContactPrivacy::export` trazia a conta, a newsletter, as encomendas (só número, estado e total),
as ofertas, os códigos, os emails, as automações, os alertas, as visitas e as notas. Faltam:

- `users.nif`, `customer_type`;
- **moradas** (`addresses`);
- nome, telefone, NIF, moradas e linhas das encomendas (o que comprou, personalização);
- **conversas e mensagens**, e os nomes dos anexos;
- **avaliações** (`product_reviews`);
- os recibos da Etsy (mensagens do comprador).

Os registos de consentimento de cookies não se ligam a uma pessoa (o código é aleatório), por
isso não entram. Está certo.

#### ⚠️ D. Subcontratantes e transferências internacionais [dono]

A política lista Stripe, CTT, Amen, o contabilista e a AT. Faltam:

- **O fornecedor de alojamento** do servidor, que é subcontratante (art. 28.º). Precisa de
  contrato (DPA) e de aparecer na política.
- **Anthropic (Claude), através do MCP.** Quando o dono pede ao Claude para ver encomendas ou
  contactos (`orders_list`, `contact_get`), os dados pessoais vão para a Anthropic, nos EUA.
  Tem de entrar na lista e falar da transferência (Data Privacy Framework ou cláusulas-tipo). A
  alternativa é o MCP deixar de devolver dados pessoais.
- **Google**, se o "Entrar com o Google" estiver ligado.
- **Etsy**, como fonte de dados e responsável independente.
- Para cada um: guardar os DPA assinados (Stripe e Amen têm DPA standard).

#### ⚠️ E. Registo das atividades de tratamento (art. 30.º) [dono]

A isenção para menos de 250 pessoas não se aplica quando o tratamento não é ocasional, como as
encomendas de todos os dias. Falta um documento simples (pode ser uma tabela) com: finalidade,
categorias de dados, titulares, destinatários, prazos e medidas de segurança. Este levantamento
serve de base.

#### ⚠️ F. Violações de dados (art. 33.º e 34.º) [dono]

Falta um procedimento escrito: quem decide, como avisar a CNPD em 72 horas e quando avisar os
clientes. Os `SystemAlerts` já existem e ajudam a detetar.

#### ⚠️ G. Detalhes menores

- **`LOG_STACK=single`**: o `laravel.log` não roda e cresce para sempre. Em produção o nível é
  `warning`, por isso entra pouco, mas os avisos dos webhooks guardam o IP
  (`StripeWebhookController.php:44`). Usar `daily` com `LOG_DAILY_DAYS`.
- **Avaliações**: o comentário é texto livre e público. Convém dizer na política que aparece com
  o primeiro nome, ou só com as iniciais.
- **Pedidos de direitos**: o backoffice exporta e apaga, mas não regista que pedidos houve nem
  quando se respondeu (o prazo é de 1 mês). Basta uma folha à parte.

### 3.3 Revisão de segurança de 2026-12-10 (o que mudou para o RGPD)

- **Apagamento e exportação**: ver 3.2.B e 3.2.C.
- **Prazos novos**: rascunhos de encomenda, ofertas de voltar a comprar e lista "em breve" (ver
  3.1). Falta pô-los no texto da política (3.2.A).
- **MCP (Anthropic)**: o `order_get` mandava a nota interna, as notas do histórico e o motivo do
  ajuste tal como estavam. Agora passam pelo `McpFormat::redact` (sem emails, telefones/NIF nem
  códigos postais), e a nota interna de uma encomenda da Etsy não sai.
- **Metadados**: as fotos que os clientes juntam às conversas perdem o EXIF/GPS ao chegar (como
  as dos produtos desde 2026-12-09). O vídeo do anúncio da Etsy perde-os com o `ffmpeg`, se
  existir; a imagem Docker não o traz (são centenas de MB), por isso em produção fica um aviso
  no registo e o dono deve tirar a localização ao vídeo antes de o enviar **[dono]**.
- **Histórico do browser**: as páginas com dados pessoais (conta, `/finalizar`, `/compra`,
  `/conversa`, `/orcamento`, `/avaliar-compra`, `/pagar` e o backoffice) encriptam o histórico
  do Inertia, e as da conta, do checkout, da compra e da conversa saem com
  `Cache-Control: no-store, private`.

---

## 4. Plano sugerido

| # | Tarefa | Esforço | Bloqueia a abertura? |
|---|---|---|---|
| 1 | Atualizar a política de privacidade (secção 3.2.A + D) e publicá-la | Texto | **Sim** |
| 2 | Encriptar as cópias de segurança que saem da máquina + confirmar a encriptação do disco | Servidor | **Sim** |
| 3 | ~~Ação "apagar conta de cliente" (3.2.B)~~ ✅ feito | Pequeno | Já não |
| 4 | ~~Completar a exportação (3.2.C)~~ ✅ feito em 2026-12-10 | Pequeno | Já não |
| 5 | Encriptar colunas, prioridade alta (2.3) | Médio, com migração de dados | Não |
| 6 | Hash dos tokens de carrinho e checkout, cifra do `guest_access_token` | Pequeno | Não |
| 7 | Registo de atividades, procedimento de violação, DPA | Documentos | Não, mas fazer antes de ter volume |
| 8 | Rodar os logs | Configuração | Não |
