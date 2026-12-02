# Comunicações por email e mini CRM de marketing — plano

Data: 2026-11-30. Parte da newsletter do ramo `worktree-google-newsletter`
(`2026-11-19-google-e-newsletter-design.md`), que ainda não está no `main`. Parte
também das contas de cliente e das ofertas automáticas
(`2026-11-19-contas-de-cliente-design.md`).

## Para quê

O dono quer um sistema de comunicações por email dentro do backoffice. Pediu:

- templates editáveis;
- emails automáticos, como o do carrinho abandonado;
- inscrição na newsletter;
- campanhas agendadas;
- um mini CRM de marketing.

Tudo isto tem de se poder fazer também pelo MCP. Nas palavras dele, "tudo num
par de botas". O objetivo de fundo é o de sempre: vender mais e fazer voltar
quem já comprou (ver `loja-carrinho-checkout` e `contas-de-cliente`).

O dono pediu o plano diretamente, sem a ronda de perguntas. As escolhas
marcadas com **(proposta)** são minhas e estão à espera de correção. As
decisões que só ele pode tomar estão no fim, em "Decisões em aberto".

Um crítico independente leu a primeira versão contra o código. Este texto já
tem as correções dele.

## De onde partimos

| Peça | Onde está | O que vale para este plano |
|---|---|---|
| 12 Mailables transacionais (`app/Mail`) | `main` | Em Blade fixo, só em português e com o assunto no código. Saem diretamente do código que trata a compra (`CheckoutCompletion`, `StripeEvents`). Não há eventos do domínio (`app/Events` não existe). |
| Ofertas para voltar a comprar (`offers:send`, `repeat_offers`, `app/Customers/RepeatOffers.php`) | `main`, desligadas | Já é uma automação: 21 dias depois do envio, com lembrete. A janela 9–20 h está em UTC (`config/app.php`). |
| Base "cliente" (`RepeatOffers::acceptsOffers` + `checkouts.marketing_opt_out = false`) | `main` | Só qualificam as compras pagas da montra onde a recusa foi oferecida. As encomendas do backoffice, dos links de pagamento e as anteriores à caixa **não** qualificam. |
| Etiquetas de cliente (`Tag::SCOPE_CUSTOMER`) e a página Clientes | `main` | A primeira semente do CRM. Só se aplicam a `users`. |
| `notify_subscriptions` (lista "em breve") | `main` | Emails sem consentimento de marketing. |
| `checkouts` | `main` | O email está dentro do JSON `customer`, não numa coluna. Um pagamento abandonado fica `open` com `expires_at` no passado até ser apagado aos 30 dias (`Checkout::PRUNE_DAYS`). Só passa a `expired` quando outro o substitui ou o Stripe dá erro. Não há webhook `checkout.session.expired`. |
| `carts` | `main` | Só tem o token do cookie. Não sabe de quem é. |
| Compradores da Etsy | `main` | O importador não guarda os emails (`EtsyReceiptMapper`), por isso nunca são contactos. |
| MCP: `WriteTool`, rasto mascarado, "pergunta antes" (`AsksBeforeEtsy`, `PriceGuard`) | `main` | As ferramentas novas partem destes padrões, com uma confirmação mais forte (ver MCP). |
| Newsletter (ramo por integrar, 12 commits revistos) | só no ramo | Inscrições com confirmação dupla, editor por secções, envio ao ritmo do SMTP, `unknown` depois do DATA, saída num clique, `List-Unsubscribe`, `warn_days`, `newsletter:invite-waitlist`. **Nada disto está em produção.** |

Daqui saem três consequências:

1. **A Fase 0 é integrar a newsletter.** Sem ela não há consentimento
   registado, nem motor de envio, nem saída num clique.
2. **"Carrinho abandonado" quer dizer, na prática, "pagamento abandonado".**
   Para um visitante, o email só existe depois de carregar em "Pagar". Para
   um cliente com sessão, o carrinho pode passar a ligar-se à conta
   (`carts.user_id`, Fase 3). Aí sim, há carrinho abandonado.
3. **Este plano reabre o que a newsletter deixou de fora de propósito:**
   agendar, segmentar, métricas, devoluções e o formulário no rodapé. O dono
   pediu-os agora, por isso cada um entra com as salvaguardas que tinham
   justificado a exclusão.

## Princípios

- **Antes um email perdido do que um repetido**, para o marketing. Cada envio
  é uma linha com estado. Um timeout depois do DATA fica `unknown` e nunca se
  repete sozinho.
- **Os transacionais não esperam por ninguém.** Uma referência Multibanco ou
  um link de entrada nunca ficam na fila atrás de uma campanha, nem são
  bloqueados por regras de marketing (ver "Motor").
- **SMTP como transporte**, decisão da newsletter por causa do 354. O
  fornecedor tem de dar SMTP e, à parte, webhooks de devoluções e queixas.
- **Uma só verdade para cada coisa.** Os consentimentos ficam onde estão hoje.
  O CRM lê-os e não os copia.
- **Nada no Discord com dados de clientes** (regra desde fa15b66).
- **A BD de produção tem dados.** Só migrações aditivas. Os preenchimentos
  correm à mão, com `--dry-run`, e são avisados.
- **Nenhum template é código.** O texto editável não passa pelo Blade. Só
  aceita variáveis de uma lista branca, escapadas, e blocos validados (como
  as `NewsletterSections` com o HTMLPurifier).
- **A loja está fechada e a lista começa quase vazia.** Primeiro vem o que
  rende com pouca gente (as automações). Só depois vem o que precisa de
  volume (segmentos finos, métricas). Nada de construir para mil contactos
  antes de haver cem.

## Anti-objetivos

O sistema falha, mesmo que funcione, se:

- alguém recebe marketing sem base legal, ou depois de ter dito que não;
- a mesma pessoa recebe o mesmo email duas vezes;
- a mesma pessoa recebe três emails de marketing no mesmo dia;
- um email útil desaparece em silêncio porque calhou fora de horas ou acima
  de um limite (deve esperar, não morrer);
- um template editado no backoffice parte um email transacional obrigatório;
- uma campanha atrasa uma referência Multibanco ou um link de entrada;
- o MCP consegue mandar uma campanha a centenas de pessoas sem o dono ter
  visto o número, a data e o conteúdo, e dito que sim;
- o CRM guarda dados que a política de privacidade não declara, ou guarda-os
  mais tempo do que ela promete.

## Base legal: quatro famílias de email

Cada template, automação e campanha pertence a uma família. O motor recusa-se
a mandar fora dela.

| Família | Quem pode receber | O que pode levar | Exemplos |
|---|---|---|---|
| **Transacional** | Quem fez a ação | Sem desconto nem promoção no corpo | Confirmação, pagamento recebido, enviado, link de entrada, referência MB a expirar |
| **Pedido** | Quem pediu esse email em concreto | Um envio, e o pedido apaga-se | "Voltou ao stock", convite da lista "em breve" |
| **Cliente** (Lei 41/2004, art. 13.º-A, n.º 3) | Quem passa a **`CustomerBase`** (abaixo) | Produtos análogos ao que comprou, com recusa em cada email | Oferta para voltar, pedido de avaliação, cuidados com a peça, saudades |
| **Marketing** (consentimento, RGPD art. 7.º) | Quem confirmou a inscrição (`newsletter_subscriptions.status = confirmed`), só nos temas escolhidos | Qualquer promoção | Newsletter, lançamentos, campanhas sazonais, boas-vindas da newsletter |

**`CustomerBase`** é uma consulta única, extraída de `RepeatOffers`. A
mesma consulta é usada pelo motor, pelos segmentos e pela D1(a). Exige três
coisas:

- uma compra paga na montra cujo checkout tem `marketing_opt_out = false`;
- um utilizador cliente, que não seja da equipa;
- `users.marketing_opt_out_at` nulo.

As encomendas do backoffice e dos links de pagamento não dão base, porque
ninguém ofereceu a recusa no momento da recolha (n.º 3, alínea a). Para as
pessoas coletivas (`customer_type = empresa`), a regra é a do n.º 2:
podem receber marketing sem consentimento prévio, desde que não constem da
lista de oposição da DGC. Fica para a D5.

O motor calcula a família de cada pessoa **na hora do envio**, não quando o
segmento foi feito. Quem saiu às 9h59 não recebe a campanha das 10h00.

O pagamento abandonado é a zona cinzenta: ver a decisão D1.

## Catálogo de emails

Estado: ✅ existe no `main` · 🌿 existe no ramo da newsletter · 🔧 existe e passa a editável · 🆕 novo.

### Transacionais

| Email | Gatilho | Estado | Notas |
|---|---|---|---|
| Confirmação da encomenda (com MB) | pagamento / MB pendente | 🔧 | As partes obrigatórias ficam fixas. Só a introdução e o fecho são editáveis. |
| Pagamento recebido | webhook Stripe | 🔧 | |
| Encomenda enviada | estado `shipped` | 🔧 | Leva o link de seguimento, se existir. |
| Link de entrada | `/entrar` | ✅ | Não é editável: é credencial. |
| Conversas | backoffice | ✅ | |
| **Referência Multibanco a expirar** | MB por pagar, 48 h antes do fim | 🆕 | Ajuda a fechar a venda. Sem desconto. |
| **Encomenda em produção** | 1.º item em produção | 🆕 | Opcional. Uma loja de peças feitas por encomenda vive destas notícias. |
| **Encomenda cancelada / reembolsada** | estado | 🆕 | |
| Equipa e chaves API | interno | ✅ | Fora do CRM. |

### Automações

| Automação | Família | Gatilho e tempo **(proposta)** | Desconto |
|---|---|---|---|
| **Pagamento abandonado** | D1 | Ver "Pagamento abandonado", abaixo. 1 email, ~1 h depois de `expires_at`. | Nenhum (D4) |
| **Carrinho abandonado (com sessão)** | Cliente ou Marketing | Carrinho com `user_id`, parado 24 h, sem checkout | Não |
| **Boas-vindas da newsletter** (2 emails) | Marketing | Na confirmação: a história da 12studio. +4 dias: os mais vendidos. **Só depois da D3.** | Os 5 € de boas-vindas, se a regra atual o permitir |
| **Cuidados com a peça** | Cliente | 3 dias depois do envio | Não |
| **Pedido de avaliação** | Cliente | 10 dias depois do envio | Não. Nunca se paga por uma avaliação. |
| **Voltar a comprar** | Cliente | ✅ `offers:send`, migra para o motor | 10 % |
| **Saudades** (win-back) | Cliente | 120 dias sem comprar, 1 por pessoa e por ano | Opcional (D4) |
| **Voltou ao stock** | Pedido | Botão "Avisa-me" por variante | Não |
| **Convite da lista "em breve"** | Pedido | 🌿 `newsletter:invite-waitlist`, uma vez | Não |

**Pagamento abandonado, em concreto.** Um checkout está abandonado quando
cumpre todas estas condições:

- `status = 'open'`;
- `order_id` nulo;
- `expires_at` passou há mais de 1 h;
- não há, desde a sua criação, nenhuma encomenda paga com o mesmo email.

O email lê-se de `lower(json_extract(customer, '$.email'))`. Quem o deteta é
um comando no agendador (`automations:scan`), não um webhook.
`checkout.session.expired` não chega a todas as sessões e não faz falta.
O email leva um link que volta a encher o carrinho com o `items_snapshot`.

Fica fora de âmbito o "viu e não comprou": exige seguir a navegação de cada
pessoa. Também fica fora o aniversário de nascimento, porque não se pede essa
data a ninguém. O "aniversário da 1.ª compra" fica para depois, por ser pouco
valor para já.

### Campanhas (manuais, agendadas)

| Tipo | Família | Exemplos |
|---|---|---|
| Newsletter | Marketing | 🌿 a mensal |
| Lançamento ou promoção | Marketing | "Chegou a coleção de Natal", Black Friday |
| Clientes | Cliente | "Para quem comprou candeeiros: chegou a versão grande". O produto tem de ser análogo ao que compraram. |
| Aviso de serviço | Transacional | Férias e prazos de produção, sem promoção. Só para quem tem encomendas em aberto. |

## Arquitetura

```
  Gatilhos                                       Backoffice / MCP
  · eventos do domínio (Fase 1): OrderPaid,      campanhas · templates
    OrderShipped, OrderCancelled,                segmentos · contactos
    SubscriptionConfirmed, VariantRestocked
  · varrimentos no agendador: pagamento e carrinho abandonados, MB a expirar
              │                                          │
              ▼                                          ▼
       automation_runs  ─────────────┐        campanhas (newsletters)
       (único por automação,         │                   │
        sujeito, passo)              ▼                   ▼
                            ┌───────────────────────────────┐
  transacionais ──registo──▶│      outbound_emails          │
  (caminho próprio,         │  base · supressão · limite ·  │
   imediato)                │  silêncio · next_attempt_at   │
                            └───────────────┬───────────────┘
                                            ▼
                       envio pelo agendador (SMTP, ao ritmo do fornecedor)
                                            │
                       webhook do fornecedor: devoluções e queixas
```

### Dados (todas as migrações são aditivas)

**Contactos: uma vista, não uma tabela (proposta, depois da revisão).** Um
contacto é um email normalizado (minúsculas, sem espaços). A ficha e a lista
juntam, na hora:

- `users`;
- `newsletter_subscriptions`;
- `orders` (número, total e última compra, calculados ao ler, por isso nunca
  ficam desatualizados com reembolsos e acertos);
- `outbound_emails` e os cliques (a cronologia).

Não há preenchimento de dados antigos, nem agregados gravados, nem cópias.
Se um dia a lista ficar lenta, faz-se então uma tabela de leitura,
reconstruível a partir destas.

Sobre as alterações de email: se `users.email` mudar, a vista acompanha,
porque lê de `users`. A inscrição na newsletter guarda o seu próprio email e
não muda sozinha.

**Notas do CRM** — `contact_notes`: email normalizado, autor, texto e data. As
etiquetas continuam a ser as de `users` (`Tag::SCOPE_CUSTOMER`). Quem só é
inscrito na newsletter não tem etiquetas, e não faz falta.

**Retenção.** A política de privacidade passa a dizer estes prazos
**(proposta)**:

- quem nunca comprou e só deixou o email num checkout sai com o checkout, aos
  30 dias;
- os `outbound_emails` e os cliques apagam-se aos 24 meses;
- as notas apagam-se com o contacto.

**Supressão** — `email_suppressions`: email (ou o seu hash, depois de um
apagamento), motivo (`hard_bounce`, `complaint`, `manual`, `erasure`) e data.

- Bloqueia o marketing, o cliente e o pedido.
- Nos **transacionais**, bloqueia só o `hard_bounce`: não vale a pena insistir
  num endereço que não existe.

**Templates** — `email_templates`:

- chave e família;
- assunto, pré-cabeçalho e `sections` (json);
- versão, com o histórico como nas `PageRevision`.

Cada envio regista a versão usada. O HTML de cada pessoa gera-se no envio,
porque leva variáveis e tokens próprios.

**Campanhas.** A tabela `newsletters` do ramo **não muda de nome**. Ganha
colunas, e o código pode chamar-lhe `Campaign`:

- `type` e `family`;
- `segment` (as regras copiadas quando se agenda);
- `scheduled_at`;
- `status`: draft → scheduled → sending → sent | cancelled.

**Automações** — `automations` e `automation_runs`.

- `automations` (começam desligadas): chave, estado, atraso, condições,
  template e desconto.
- `automation_runs`: automação, sujeito (checkout, encomenda ou variante),
  passo, `run_at`, estado e motivo. Tem um índice **único** sobre
  (automação, sujeito, passo).

Ao migrar o `offers:send`, os `repeat_offers` existentes semeiam
`automation_runs`, para nada se reenviar.

**Caixa de saída** — `outbound_emails`:

- origem (campanha, automação ou transacional) e email;
- template e versão;
- estado: `queued`, `sending`, `sent`, `failed`, `unknown`, `skipped`;
- motivo, tentativas, `next_attempt_at`;
- id da mensagem do fornecedor, para casar com os webhooks.

Há um índice único sobre (campanha, email) e sobre (automation_run). Substitui
as `newsletter_deliveries` do ramo. Como essas nunca terão dados em produção
antes da Fase 1, generalizam-se na própria Fase 1. O `NewsletterSender` passa
a ser o remetente da caixa de saída, com os mesmos estados, reservas e
`unknown`.

### O motor de envio

Para cada linha de marketing, cliente ou pedido:

1. **Suprimido?** → `skipped` (definitivo).
2. **A família tem base para esta pessoa, agora?** Se não, → `skipped`
   (definitivo).
3. **Horas de silêncio** (9–20 h em `Europe/Lisbon`). Fora delas, a linha
   **espera**: `next_attempt_at` passa para as 9 h seguintes. Isto corrige
   também a janela UTC das ofertas.
4. **Limite de frequência (proposta)**: 1 email de marketing ou de cliente
   por pessoa e por dia. Acima disso, a linha **espera** pelo dia seguinte,
   e as automações passam à frente das campanhas no mesmo dia. Uma campanha
   agendada não ocupa o lugar de uma automação já marcada para essa pessoa
   nesse dia: deixa-a sair primeiro. Os pedidos ("voltou ao stock") não
   contam para o limite.
5. Envio ao ritmo `per_minute`, com os estados e o `unknown` que já existem.
   As chamadas SMTP ficam fora de transações da BD.

**Os transacionais** continuam a sair pelo caminho de hoje, imediato. Só
passam pela regra do `hard_bounce` e ficam registados em `outbound_emails`,
para a cronologia. Nunca entram na fila do marketing, por isso uma campanha
de 300 pessoas a 20 por minuto não atrasa uma referência Multibanco.

O limite e o silêncio são valores fixos no `config/` **(proposta)**, não
ecrãs de Definições. Passam a ecrã quando o dono os quiser mudar.

### Templates e editor

- **Moldura da marca** (`BrandSettings`), comum a todos:
  - cabeçalho com o logótipo;
  - rodapé legal fixo: morada, porque recebes, preferências, sair.
- **Blocos**: os cinco do ramo (`heading`, `text`, `image`, `button`,
  `products`), mais estes:
  - `coupon`;
  - `divider`;
  - `order_summary` e `cart_items`, só nos templates cujo gatilho tem esses
    dados.
- **Variáveis**: `{{primeiro_nome}}`, `{{codigo}}`, `{{validade}}`,
  `{{link_carrinho}}`, `{{encomenda}}`…
  - Há uma lista branca por gatilho, e o editor só mostra essas.
  - Uma variável desconhecida dá erro no campo.
  - Cada variável tem um texto de recurso.
- **Transacionais por camadas (proposta)**: o Blade fica com a estrutura e as
  partes obrigatórias. O backoffice edita o assunto, a introdução e o fecho.
- Pré-visualização em computador e telemóvel, "ver como" uma pessoa real,
  envio de teste e versão em texto simples automática.
- **Idiomas**: até à Fase 5, os emails da loja saem em português. A Fase 6
  (pedida pelo dono a 2026-12-02) manda-os na língua em que a pessoa usou a
  montra. O desenho está em
  `docs/superpowers/plans/2026-12-02-comunicacoes-fase-6-linguas.md`.

### Métricas e privacidade (decisão D3)

- **Cliques sim, aberturas não (proposta).** Os links passam por `/e/{token}`,
  que regista o clique e redireciona. Não há píxel de abertura: o Apple Mail
  abre tudo sozinho, por isso o número não valeria nada, e é mais um dado
  pessoal.
- **Receita atribuída, sem cookie novo.** Ao clicar, o token fica guardado na
  linha do carrinho que já existe (`carts.attribution`). Ao pagar, passa para
  o checkout. Uma compra até 7 dias depois de um clique conta para essa
  campanha ou automação. Não há cookie de rastreio, por isso não é precisa
  uma faixa de consentimento.
- **Devoluções e queixas** chegam pelo webhook do fornecedor e põem o email
  na supressão.

### Inscrição e preferências

- **Formulário no rodapé da montra**: um email e uma caixa por marcar.
  - Faz sempre a confirmação dupla.
  - Tem `honeypot` e um limite por IP.
- **"Avisa-me quando voltar"** nas variantes sem stock. É um pedido, não uma
  inscrição de marketing.
- **Centro de preferências** `/email/preferencias/{token}`, assinado e sem
  sessão. Deixa escolher os temas (novidades, promoções), "só o resumo
  mensal" ou "tudo", e sair de tudo. Depende da D2.
- `List-Unsubscribe` 🌿 em todos os emails de marketing, de cliente e de
  pedido.

### Direitos do titular

- **Exportar** os dados de uma pessoa: um JSON com consentimentos, emails,
  cliques, notas e encomendas.
- **Apagar** a pessoa:
  - saem os dados de marketing e do CRM (inscrição, notas, cliques,
    `outbound_emails`, pedidos de stock);
  - o email fica na supressão só como hash;
  - as **encomendas mantêm os dados fiscais** até ao `orders:anonymize`
    (10 anos, art. 17.º(3)(b) do RGPD).
- As duas ações ficam só no backoffice, com sessão de equipa.

## O backoffice: "Marketing"

Uma entrada nova no menu, entre "Clientes" e "Produtos":

```
Marketing
├─ Painel       números do mês, próximas campanhas, automações ligadas
├─ Contactos    lista + ficha com cronologia
├─ Campanhas    lista; agendar; cancelar até ao início
├─ Automações   interruptor e números de cada uma
└─ Templates
```

A ficha de um contacto:

```
ana@…  · Ana Silva                      [Etiquetas: natal-2026]  [⋯]
Marketing: confirmado 2026-12-02 (rodapé, texto v2) · temas: novidades
Cliente: sim (compra na montra, sem recusa) · Supressão: —
3 encomendas · 142,50 € · última 2026-11-28
─────────────────────────────────────────────────────────────────
  28 nov  Comprou #1042 — atribuído a "Natal 2026"
  27 nov  Clicou em "Natal 2026"
  25 nov  Recebeu "Natal 2026"
  02 dez  Confirmou a newsletter                         [+ nota]
```

O envio de uma campanha passa por quatro passos:

1. **Tipo.** Fixa a família.
2. **Conteúdo.**
3. **Segmento.** Começa com segmentos prontos **(proposta)**:
   - todos os inscritos;
   - inscritos que nunca compraram;
   - clientes da categoria X;
   - clientes sem compras há 90 dias.

   O construtor de regras livre fica para quando a lista passar das
   centenas.
4. **Agendar.**

O ecrã final diz, por extenso: "Vai para 312 pessoas, sábado às 10h00; 14
saltam (8 sem base, 6 suprimidas)". Uma campanha agendada volta a rascunho
se o conteúdo ou o segmento mudarem.

O aviso do `warn_days` 🌿 mantém-se.

## MCP

As ferramentas seguem os padrões que já existem:

- as de leitura ficam em `Tools/Read`;
- as de escrita herdam de `WriteTool`: scope `mcp:write`, rasto mascarado e
  limite de escritas.

**Confirmação ligada ao que se viu (corrige a primeira versão).** Um
`confirm: true` sozinho não chega: o próprio modelo pode pô-lo. Por isso, a
primeira chamada de `campaign_schedule` e de `automation_enable` não faz
nada. Devolve o que está em jogo e um token de confirmação com 10 minutos de
vida. O token está ligado a quatro coisas:

- o id;
- o número de destinatários;
- a data;
- o hash do conteúdo.

A segunda chamada só passa com esse token e se nada tiver mudado. Editar uma
campanha agendada ou uma automação ligada volta a pô-la em rascunho ou
desligada.

As ferramentas **(proposta, o mínimo)**:

| Ferramenta | Tipo |
|---|---|
| `marketing_overview` | ler |
| `contacts_list`, `contact_get` | ler (paginado, emails mascarados no rasto) |
| `contact_note` | escrever |
| `templates_list`, `template_get`, `template_preview` | ler |
| `template_save` | escrever (valida como o backoffice) |
| `campaigns_list`, `campaign_get` | ler (inclui os números) |
| `campaign_save_draft`, `campaign_send_test` | escrever (teste só para o email de quem tem o token) |
| `campaign_schedule` | escrever, **com token de confirmação** |
| `campaign_cancel` | escrever |
| `automations_list` | ler |
| `automation_enable`, `automation_disable` | escrever (ligar **com token de confirmação**) |

Ficam fora do MCP:

- "enviar agora";
- exportar listas de emails;
- apagar pessoas;
- editar a supressão.

Não há LLM dentro da app. O Claude, pelo MCP, escreve a campanha, escolhe os
produtos e propõe a data, e o dono confirma.

## Fases

Cada fase vai para o `main` sozinha, com os 5 portões verdes, e nasce
desligada. As ferramentas MCP de cada fase entram com ela. Cada fase tem o
seu plano de tarefas em `docs/superpowers/plans/…`, escrito quando começar.

| Fase | Conteúdo | Valor |
|---|---|---|
| **0. Preparar** | Integrar o `worktree-google-newsletter`. Escolher o fornecedor (D6). DNS: SPF, DKIM, DMARC. A política de privacidade passa a cobrir a newsletter, o Google, os cliques, o CRM e os prazos. **Decidir D1, D2 e D3.** | A newsletter existe em produção |
| **1. Motor e contactos** | `outbound_emails` a generalizar `newsletter_deliveries`. Supressão e webhook de devoluções e queixas. `CustomerBase`. As regras do motor, com espera em vez de salto. Transacionais registados. Vista de contactos, ficha e notas. Exportar e apagar. MCP de leitura. | Tudo sai pelo mesmo caminho seguro e vê-se quem é quem |
| **2. Templates** | `email_templates`, moldura, blocos, variáveis, revisões, transacionais por camadas, pré-visualização e teste. MCP dos templates. | O dono muda o texto de qualquer email sem programador |
| **3. Automações** | Eventos do domínio (`OrderPaid`, `OrderShipped`, …) no lugar dos envios em linha: passaram da Fase 1 para aqui, onde têm o primeiro consumidor. `automations`, `automation_runs` e `automations:scan`. Pagamento abandonado (D1), MB a expirar, cuidados, avaliação, saudades, "voltou ao stock". `carts.user_id` e carrinho abandonado com sessão. `offers:send` migra para o motor. Boas-vindas da newsletter (com a D2 decidida). MCP das automações. | Vende sozinho com a lista pequena: é a fase que mais rende cedo |
| **4. Campanhas** | Tipos e famílias, segmentos prontos, agendamento, centro de preferências e texto de consentimento v2, formulário no rodapé. MCP das campanhas. | Campanhas sazonais planeadas com tempo |
| **5. Métricas** | Links com token, cliques, `carts.attribution`, receita atribuída, painel. | Sabe-se o que vendeu |
| **6. Línguas** | A língua de cada pessoa, templates por língua, moldura e links na língua, campanhas por língua. Pedida pelo dono a 2026-12-02. | Quem compra em espanhol, inglês ou francês lê os emails na sua língua |

As automações vêm antes das campanhas porque rendem com 20 contactos, e as
campanhas segmentadas precisam de centenas. Até à Fase 4, a newsletter da
Fase 0 cobre as campanhas simples.

### Para depois (não neste plano)

- construtor de segmentos livre;
- calendário com datas sazonais;
- bloco de colunas;
- limites e horas editáveis no backoffice;
- aniversário da 1.ª compra;
- testes A/B do assunto;
- SMS e WhatsApp;
- "viu e não comprou";
- píxel de aberturas;
- integrações (Mailchimp, Klaviyo).

## Riscos

- **Entregabilidade com volume baixo.** Um domínio novo a mandar campanhas
  cai no spam. Mitigação: DMARC desde o início, ritmo baixo nas primeiras
  semanas, e um subdomínio de marketing se o fornecedor o recomendar.
- **Tirar os envios em linha para eventos** (Fase 3) mexe no caminho da
  compra. Mitigação: os testes atuais dos emails de compra têm de continuar
  verdes sem alterações, e um teste por evento.
- **`json_extract` sem índice** sobre `checkouts.customer`, no varrimento dos
  abandonos. Chega para este volume. Se pesar, acrescenta-se uma coluna
  gerada e indexada.
- **Tamanho.** As fases 0–3 sozinhas já dão as automações, os templates e o
  CRM essencial.

## Decisões do dono

**2026-11-30: o dono aceitou todas as propostas abaixo (D1 a D6).** Ficam
assim:

- D1(a): o pagamento abandonado vai só a quem já tem base.
- D2: centro de preferências, com texto de consentimento v2.
- D3: medem-se cliques e receita atribuída, sem cookie e sem aberturas.
- D4: nenhum desconto novo nas automações.
- D5: nada de marketing a empresas que não o pediram.
- D6: fornecedor SMTP na UE com webhooks. A escolha entre os três candidatos
  fica para a Fase 0. **Proposta:** Brevo, que tem servidores na UE, SMTP
  relay, webhooks de devolução e de queixa, e um plano gratuito que chega
  para o arranque. Confirmar os preços e os limites atuais antes de criar a
  conta.

Fica abaixo o texto original de cada decisão, com as alternativas que foram
pesadas.

- **D1. Pagamento abandonado: a quem vai?** Quem chega a "Pagar" deu o email
  para comprar, não para marketing.
  - **(a) Só a quem já tem base:** inscritos na newsletter ou `CustomerBase`.
    É seguro, mas apanha menos gente. **É a minha escolha.**
  - **(b) A todos, menos a quem marcou a recusa no checkout.** É um lembrete
    único, sem desconto. Apanha mais gente, mas é a leitura agressiva da lei.
    Só com um jurista a confirmar.
  - **(c) Uma caixa nova no checkout**, por marcar: "Lembrem-me por email se
    eu não terminar". É limpo, mas pouca gente a marca.
- **D2. Frequência.**
  - **Proposta:** trocar o "1 por mês" por um centro de preferências, com
    texto de consentimento v2. Os inscritos antigos ficam em "só o resumo
    mensal".
  - **Alternativa:** manter a promessa. Nesse caso, a série de boas-vindas e
    as campanhas extra ficam de fora.
- **D3. Medir cliques e receita atribuída.**
  - **Proposta:** sim, sem cookie e declarado na privacidade.
  - **Alternativa:** manter a regra da newsletter de não medir nada.
- **D4. Descontos nas automações.**
  - **Proposta:** nenhum desconto novo. Ficam só os 5 € de boas-vindas e os
    10 % para voltar, que já existem. Um desconto no abandono ensina a
    abandonar.
- **D5. Empresas.** Queres mandar campanhas a empresas que nunca as pediram
  (Lei 41/2004, n.º 2, com consulta à lista da DGC)?
  - **Proposta:** não, por agora. As empresas entram como qualquer cliente,
    pela `CustomerBase` ou pela newsletter.
- **D6. Fornecedor de email.** Tem de cumprir quatro requisitos:
  - SMTP;
  - webhooks de devoluções e queixas;
  - servidores na UE;
  - preço para volume pequeno.

  Candidatos: Brevo, Mailjet, Amazon SES (região UE) por SMTP. A escolha
  muda o webhook da Fase 1 e o `per_minute`.
