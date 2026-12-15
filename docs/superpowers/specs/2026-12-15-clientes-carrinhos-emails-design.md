# Clientes num só ecrã, carrinhos abandonados e emails enviados — desenho

Data: 2026-12-15.

## Porquê

O dono quer ver no backoffice o que o Shopify mostra (2026-12-15):

- os **carrinhos abandonados**;
- as **comunicações que saíram**: o quê, para quem, e o que aconteceu a cada uma;
- **uma lista só de pessoas**. Hoje a mesma pessoa aparece em Clientes e em Contactos, e a diferença entre os dois não é óbvia.

Os dados já existem todos: `checkouts`, `carts`, `outbound_emails`, `automation_runs`, `email_links`, `users`, `newsletter_subscriptions` e `orders`. O que falta são as páginas para os ver.

## Decisões do dono

- **Clientes e Contactos juntam-se só no ecrã** (escolhido a 2026-12-15, entre três caminhos; ver "Caminhos"):
  - fica uma lista e uma ficha;
  - as tabelas não mudam;
  - os inscritos na newsletter **não** passam a ter ficha em `users`.

## Objetivos

1. Uma lista "Clientes" com toda a gente que a loja conhece: com conta, só newsletter, comprou sem conta, ou criado à mão sem email. Os filtros e números dos Clientes ficam, e juntam-se os dos Contactos.
2. Uma ficha por pessoa, com Dados, Encomendas, Emails e Notas. Também traz a newsletter e as ações de RGPD que existem hoje.
3. Uma página "Carrinhos abandonados" com quem deixou uma compra a meio: o que levava, o valor, se o email de recuperação saiu e se a pessoa acabou por comprar.
4. Uma página "Emails enviados" com tudo o que a loja mandou. Pesquisa-se por email e filtra-se por tipo, estado, origem e data.

## Fora deste trabalho

- Juntar tabelas, criar fichas em `users` para inscritos ou mudar `App\Marketing\Contacts` para tabela.
- Migrações. As três peças leem o que já existe. Se aparecer um índice indispensável, é aditivo e fica avisado (a BD de produção tem dados).
- Guardar ou mostrar o **conteúdo** exato de cada email enviado. Hoje só fica o tipo, a versão do template e a língua.
- Contactar carrinhos anónimos. Não têm email e só entram como número.
- Automações novas, mudanças às janelas das existentes, ou às retenções (24 meses nos emails, 30 dias nos checkouts, 60 dias nos carrinhos).
- O MCP. `contacts_list`, `contact_get` e as ferramentas de clientes ficam iguais.

## O que não pode acontecer

- O email aparecer num URL. A ficha sem conta continua a abrir pela `ContactKey` cifrada.
- Emails da equipa nas listas. A regra dos Contactos (`nunca a equipa`) vale para as três páginas.
- Os dois "apagar" do RGPD ficarem confusos. "Apagar dados de marketing" (`ContactPrivacy::erase`) e "Apagar a conta a pedido do cliente" (`AccountErasure`) fazem coisas diferentes. Ambos ficam só do dono, com a password, e cada um explica o que apaga e o que fica.
- A lista ficar lenta: nada de N+1, e os números calculam-se só para a página devolvida, como hoje nos Contactos.
- Links antigos partidos. `/admin/marketing/contactos` e `/admin/marketing/contactos/{key}` redirecionam para o sítio novo.

## Caminhos considerados

| Caminho | O que é | Prós | Contras |
|---|---|---|---|
| **A. Juntar só o ecrã** (escolhido) | Uma lista e uma ficha por cima das tabelas de hoje | Sem migração. O RGPD fica como está. Reaproveita `Contacts` e `CustomerController` | A ficha tem de abrir por id ou por chave. Algumas colunas só existem para quem tem conta |
| B. Juntar os dados | Uma ficha em `users` para cada inscrito e comprador | Um modelo só, como o Shopify | Migração em produção. Fichas de cliente para quem só consentiu emails. Mexe no login (`loginOwner`) |
| C. Deixar as duas listas | Só as páginas novas | Menos trabalho | Não resolve a confusão que o dono levantou |

## 1. Clientes, numa lista só

### Quem entra

A união que `App\Marketing\Contacts` já faz, mais quem lá falta:

| Origem | Hoje em Clientes | Hoje em Contactos | Na lista nova |
|---|---|---|---|
| Conta de cliente com email | ✓ | ✓ | uma linha |
| Cliente criado à mão **sem email** | ✓ | ✗ | uma linha, chave pelo id |
| Inscrito na newsletter sem conta | ✗ | ✓ | uma linha |
| Pagou uma encomenda sem conta | ✗ | ✓ | uma linha |
| Só encomendas por pagar, sem conta | ✗ | ✗ | continua de fora (como hoje) |

O construtor alarga a união dos Contactos com os `users` clientes sem email. A forma é dele: um ramo a mais na união, chaveado pelo id e não pelo email. O que tem de garantir:

- um cliente com email nunca aparece duas vezes;
- um sem email aparece uma vez.

### O que se vê

```
Clientes                                              [ + Novo cliente ]
[ 4 cartões de números que os Clientes já têm (stats) ]

[ Pesquisar nome, email ou NIF ]  Origem ▾  Newsletter ▾  Tipo ▾  Canal ▾  Etiqueta ▾  …
  chips: Todos (812) · Com ficha (140) · Só newsletter (590) · Comprou sem conta (82)

 Nome / email            Origem             Newsletter  Encomendas  Total     Última    Etiquetas
 Ana Sousa               Com ficha          ✓           4           186,40 €  12 dez    vip
 ana@…
 rui@…                   Só newsletter      ✓           —           —         —
 Marta Lopes             Comprou sem conta  ✗           1           24,90 €   3 dez
```

- **Origem**: uma etiqueta por linha, e só uma, para as chips somarem o total. Por esta ordem:
  - **Com ficha**: há uma linha em `users`, tenha ou não palavra-passe. Inclui os criados à mão e os clientes-sombra. *Decisão minha:* chamei-lhe "Com ficha" e não "Com conta", porque um cliente criado no backoffice não entra na loja;
  - **Comprou sem conta**: sem ficha, com pelo menos uma encomenda válida;
  - **Só newsletter**: sem ficha nem compras, só a inscrição. Qualquer estado da inscrição conta, como nos Contactos de hoje.
- **Números** (encomendas, total, última). *Decisão minha:* contam só as encomendas válidas (`Purchases::validOrders`: pagas, nem canceladas nem reembolsadas). Juntam-se as do `user_id` e as do mesmo email, sem contar a mesma duas vezes. Um cliente sem email conta só pelo `user_id`. Isto muda um pouco os Clientes de hoje, que somam as pagas mesmo canceladas e contam as encomendas em qualquer estado. É a regra que os Contactos, as automações e os segmentos já usam.
- **Filtros**:
  - os dos Contactos (newsletter, base de clientes, suprimido);
  - os dos Clientes (tipo particular/empresa, canal, etiqueta, NIF na pesquisa).

  Os filtros de conta (tipo, canal, etiqueta) deixam naturalmente de fora quem não tem conta. As contagens das chips seguem a regra que os Clientes já têm: respeitam todos os filtros menos o da própria chip.
- **Ordem**: pela última encomenda (as linhas sem encomenda no fim) e depois por nome ou email, como nos Contactos. *Decisão minha:* é o que dá mais jeito para saber quem comprou há pouco. A ordem alfabética dos Clientes de hoje passa a ser uma opção do cabeçalho.
- **Clicar numa linha** abre a ficha. Hoje abre o modal de editar. O botão "Novo cliente" e o modal (`CustomerDialog`) ficam iguais.

### Barra lateral

- "Clientes" fica em **Vendas**.
- "Contactos" sai de **Marketing**.
- O comentário do item explica que a lista inclui inscritos.

## 2. A ficha

### Endereço

*Decisão minha*, os detalhes ficam para o construtor:

- com ficha: `/admin/clientes/{id}`;
- sem ficha: `/admin/clientes/contacto/{key}`, com a `ContactKey` de hoje;
- um contacto **com** ficha aberto pela chave redireciona para o endereço com id, para haver um endereço por pessoa;
- `/admin/marketing/contactos/{key}` redireciona para o endereço certo, e `/admin/marketing/contactos` para `/admin/clientes`, levando os filtros que se traduzem.

As rotas de exportar, apagar e notas podem continuar onde estão. Os botões da ficha nova apontam para elas.

### Conteúdo

```
← Clientes
Ana Sousa  ·  ana@…  ·  Com conta desde 2026-11-19      [ Editar ] [ ⋯ ]
Particular · NIF 123… · Canal habitual: montra · vip

[ Resumo ] [ Encomendas 4 ] [ Emails 23 ] [ Notas 2 ]
```

- **Cabeçalho**:
  - nome, email, origem, tipo e NIF;
  - etiquetas;
  - **Editar** abre o `CustomerDialog`, só com ficha;
  - o menu ⋯ tem: Exportar dados (todos os admins), Apagar dados de marketing (dono) e Apagar conta a pedido (dono, só com ficha).
- **Resumo**:
  - os números (encomendas, total pago, última encomenda);
  - a newsletter: estado, temas, consentimento, datas e língua guardada, que hoje está na ficha do contacto;
  - a supressão, se houver;
  - a morada e a nota interna (`admin_note`), só com ficha.
- **Encomendas**:
  - todas, em qualquer estado e canal, com o estado e a atribuição (`Attribution::label`);
  - com ficha: as do `user_id` e as do mesmo email, sem repetir;
  - sem ficha: as do email, como hoje nos Contactos (`Contacts::find`).
- **Emails**: o mesmo que a ficha do contacto mostra hoje (os últimos 100), com uma ligação "ver todos" para a página **Emails enviados** já filtrada por esta pessoa.
- **Notas**: as `contact_notes`, que estão presas ao email. Um cliente sem email não tem esta aba, e a nota interna dele fica no Resumo.

## 3. Carrinhos abandonados

Em **Vendas**, a seguir a Encomendas: `/admin/carrinhos`. Todos os admins veem.

### Quem entra

Duas fontes, sem repetir a mesma compra:

| Fonte | Conta como abandonado quando | O que se sabe |
|---|---|---|
| `checkouts` com `status = 'open'`, sem `order_id` e com `customer` | a sessão do Stripe expirou (`expires_at` passado). **O estado `expired` não conta:** no código quer dizer que o checkout foi substituído por outro "Pagar", que a sessão nunca abriu, ou que o anterior já estava pago (`CheckoutService`). A expiração natural do Stripe deixa o estado em `open` | nome, email, linhas com os preços desse momento (`items_snapshot`), portes, desconto, total, Multibanco, falha de pagamento (`payment_failed_at`) |
| `carts` com `user_id` e linhas, sem checkout depois da última mudança | parado há pelo menos 1 h. Só o carrinho mais recente de cada cliente, como na automação (`hasNewerCart`) | o cliente, as linhas. **Os preços não estão guardados**: calculam-se agora com o `CartQuoter` e a coluna diz "valor hoje" |

- **Uma linha por pessoa e tentativa**, com a regra da automação do pagamento abandonado: de cada email fica só o checkout mais recente. Quem carregou em "Pagar" duas vezes conta uma vez.
- Um carrinho que deu origem a um checkout conta só como checkout.
- Pagar esvazia o carrinho (`CheckoutCompletion` chama `clear`), por isso um carrinho recuperado já não tem linhas. No separador "Recuperados", o lado dos carrinhos vem das `automation_runs` do `abandoned_cart` cuja pessoa comprou depois. Aparece sem linhas e sem valor do carrinho, só com a encomenda. *Decisão minha:* é o único rasto que fica.
- Checkouts ainda dentro da sessão do Stripe aparecem num separador "A decorrer" e não contam como abandono.
- Os carrinhos anónimos só entram como número no topo: "N carrinhos sem email nos últimos 30 dias".

### O que se vê

```
Carrinhos abandonados                         últimos 30 dias ▾
[ Abandonados 18 · 742,10 € ]  [ Recuperados 5 · 201,30 € ]  [ Sem email 41 ]

Separadores: Abandonados · A decorrer · Recuperados

 Quando      Quem              Levava                          Valor     Recuperação           Resultado
 14 dez 18h  Marta L. · m@…    Vaso Onda (M) ×2, +1            54,80 €   email a 15 dez 19h    —
 13 dez 11h  Ana Sousa         Candeeiro Lua                   39,90 €   não saiu: sem base    Comprou a 14 dez · #1042
 12 dez 22h  rui@… (conta)     Porta-chaves ×3  (valor hoje)   18,00 €   ainda não             —
```

- **Quem**: liga à ficha da secção 2, quando a pessoa existe.
- **Levava**: as duas primeiras linhas e "+N". O resto abre ao clicar na linha, numa gaveta com as linhas todas, o código de desconto e o brinde.
- **Recuperação**: vem das `automation_runs` da automação certa:
  - `abandoned_payment` para checkouts;
  - `abandoned_cart` para carrinhos.

  Mostra quando o email saiu (pela `outbound_emails` da corrida), o motivo de não ter saído (`skip_reason`, em português) ou "ainda não". Se a automação está desligada, diz "automação desligada".
- **Resultado — "Recuperado"**: há uma encomenda do mesmo email ou `user_id`, feita entre o início da tentativa e **7 dias** depois. O início é o `created_at` do checkout ou o `updated_at` do carrinho. A encomenda conta se estiver:
  - paga, e nem cancelada nem reembolsada;
  - ou à espera do Multibanco (`pending_payment`). Mostra-se como "Comprou · à espera do Multibanco", e as automações também a contam como compra.
  - Liga à encomenda.
  - Diz "pelo email" quando a atribuição da encomenda aponta para essa automação.
  - *Decisão minha:* os 7 dias seguem a janela de atribuição dos cliques (Fase 5).
- **Período**: 7, 30 ou 60 dias.
  - Os checkouts sem encomenda saem aos 30 dias (prune), por isso nos 60 dias a nota diz que antes dos 30 só ficam os carrinhos.
  - Os números do topo calculam-se ao ler, no período escolhido.

## 4. Emails enviados

Em **Marketing**, a seguir ao Painel: `/admin/marketing/emails`. Todos os admins veem.

```
Emails enviados                                    [ Pesquisar email ]
Família ▾  Estado ▾  O quê ▾  Origem ▾  De … a …

 Quando        Para               O quê                        Família     Estado                 Cliques
 15 dez 10:02  Ana Sousa · ana@…  Encomenda enviada #1042      Encomenda   Enviado                1
 15 dez 09:00  rui@…              Campanha "Natal"             Marketing   Na fila · sai 10:00    —
 14 dez 19:12  m@…                Carrinho abandonado (1.º)    Marketing   Não saiu: limite diário —
 14 dez 18:40  joana@…            Confirmação da newsletter    Pedido      Falhou: mailbox full   —
```

- **Fonte**: a `outbound_emails` inteira, de todas as famílias exceto `internal`. **Os emails da equipa filtram-se na consulta.** Só os envios diretos é que já os deixam de fora (`DirectRecipients`). As linhas da caixa de saída, como a newsletter e as automações, podem tê-los.
- **Quando**: o `sent_at`, ou o `created_at` se não saiu.
- **Para**: o email e o nome, quando há ficha, com ligação para ela. Calcula-se uma vez para a página toda, não por linha.
- **O quê**: um nome em português para cada `kind`. Para as campanhas e as automações junta-se a origem (`source_type` e `source_id`), que dá o nome da campanha ou da automação e o passo. Esse mapa de nomes é trabalho a fazer: hoje o `kind` é o nome da classe em snake_case. Um `kind` sem nome mostra-se tal como está.
- **Família**: Encomenda (`transactional`), Pedido (`request`), Cliente (`customer`) e Marketing (`marketing`).
- **Estado**, em português:
  - `queued` → "Na fila", com a hora de `next_attempt_at`;
  - `sent` → "Enviado";
  - `failed` → "Falhou", com o `problem`;
  - `unknown` → "Incerto";
  - `skipped` → "Não saiu", com o `skip_reason`.
- **Cliques**: o total dos `email_links` do email. Só aparece com a medição ligada (`marketing.click_tracking`). Desligada, a coluna não aparece.
- **Filtros**:
  - a pesquisa por email é exata ou por prefixo, no email normalizado;
  - família, estado, o quê (`kind`) e origem (uma campanha ou automação), com intervalo de datas;
  - a ficha usa um filtro por pessoa que leva a `ContactKey`, nunca o email.
- **Paginação**: 50 por página, do mais recente para o mais antigo.
- **Clicar numa linha** abre uma gaveta com:
  - tudo o que a linha guarda: tentativas, Message-ID, versão do template, língua, variante A/B;
  - os links e os cliques;
  - uma ligação para pré-visualizar **o template de hoje** desse tipo, com o aviso de que pode não ser igual ao que saiu.

Retenção: o que tem mais de 24 meses já não existe. A página diz isso no rodapé.

## Restrições

- Laravel, Inertia e React, como o resto do backoffice. Tabelas com `AdminTable`. Português de Portugal em tudo o que se vê.
- SQLite em produção. O `lower()` só trata ASCII, uma limitação já conhecida dos Contactos que se herda.
- Grupo `admin` nas rotas, com `inertia.encrypt` como o resto do backoffice. Os apagamentos ficam `owner` + `password.confirm`.
- Testes Feature para cada página: quem vê, filtros, ausência da equipa, redirecionamentos dos endereços antigos e regra de "recuperado". Os portões de qualidade do costume.
- Ver as três páginas num browser, numa cópia descartável da BD.

## O que fica para o construtor

- Como alargar a união dos Contactos aos clientes sem email, e se a lista nova chama `Contacts::list` ou uma classe nova que o envolve.
- Os nomes das rotas, dos controladores e dos componentes. Pode partir `contactos/show.tsx` em peças reaproveitáveis.
- O mapa `kind` → nome em português.
- Índices: só se uma consulta o pedir, aditivos e avisados.
- A ordem de construção. A sugerida é: emails enviados (independente), carrinhos abandonados (independente), e por fim a lista e a ficha únicas (mexem nas páginas existentes).
