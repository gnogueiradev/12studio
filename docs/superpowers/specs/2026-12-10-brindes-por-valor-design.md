# Campanhas de brinde por valor de compra — desenho

Data: 2026-12-10 · Ramo: `feat/brindes-por-valor` (worktree `.claude/worktrees/brindes-por-valor`, a partir de `staging`)

## Intenção

Para o lançamento da loja online, o dono quer premiar as compras maiores com um
brinde: acima de um valor, o cliente recebe uma peça de oferta — por exemplo um
porta-chaves personalizado — ou escolhe uma de várias. A campanha tem datas
(abre e fecha sozinha) e configura-se no backoffice **e pelo MCP**. Não é coisa
de uma vez: o mesmo tipo de campanha deve servir para as seguintes (Natal, Dia
da Mãe), com histórico.

## Nome

"Campanha" já quer dizer newsletter por email (`Newsletter`, ferramentas
`campaign_*`), e "oferta" já quer dizer o código pessoal para voltar a comprar
(`RepeatOffer`). Por isso: **campanhas de brinde**. No código `GiftCampaign`;
no MCP `gift_campaign*`; no backoffice "Brindes".

## O que o dono decidiu

- **Escalões na mesma campanha.** Ex.: 40 € → porta-chaves personalizado;
  80 € → escolhe um de três artigos. O cliente leva **o brinde do escalão mais
  alto** que atingiu, não um por escalão.
- Cada escalão oferece **um artigo fixo ou "escolhe um de" uma lista**.
- A campanha **acaba só pelas datas** — sem máximo de brindes.
- **Tabelas próprias** (várias campanhas, histórico, encomenda ligada à
  campanha), não um bloco nas Definições.
- **Os brindes são sempre peças à venda na loja.** A disponibilidade de um
  brinde é a mesma regra do `Buyable` (produto ativo, visível, variante ativa,
  preço > 0, com stock ou por encomenda). Não há peças "só de brinde"; um
  exclusivo teria de ser posto à venda.

## Propostas minhas que o dono não corrigiu

- O limite conta **depois** do código de desconto: o que o cliente paga pelas
  peças (subtotal das linhas que contam − desconto). Sem portes.
- Só na **loja online**. Nem Etsy, nem encomendas criadas no backoffice, nem
  links `/pagar`.
- Os brindes são **variantes do catálogo**. O dono escolhe que variantes cada
  escalão oferece (p. ex. só certas cores). Se o produto pede personalização
  (o nome no porta-chaves), o cliente preenche-a como numa compra normal.
- O brinde gasta stock ou entra em produção como qualquer peça.
- **Só uma campanha ativa de cada vez.**
- O carrinho mostra "faltam X € para o brinde", como já mostra para os portes
  grátis.

## Objetivos

1. O dono cria uma campanha (nome, início, fim, escalões, variantes por
   escalão) no backoffice ou pelo MCP, e liga-a ou desliga-a.
2. Entre o início e o fim, a loja calcula o escalão atingido em cada carrinho,
   deixa escolher (e personalizar) o brinde e leva-o até à encomenda a 0 €.
3. A encomenda diz que linha é brinde e de que campanha veio; a produção
   trata-a como as outras.

## Fora de âmbito

- Máximo de brindes / "os primeiros N".
- Campanhas em simultâneo, ou brindes que se acumulam entre escalões.
- Faixa automática na montra a anunciar a campanha (o dono usa a faixa de aviso
  que já existe, `faixa-aviso-montra`).
- Brindes em Etsy, encomendas manuais, links `/pagar`.
- Tirar o brinde a uma encomenda já paga quando se devolve parte dela (fica à
  mão do dono, como hoje).
- Relatórios de campanha além da contagem de brindes na lista.

## Anti-objetivos (falhar mesmo que "funcione")

- O brinde mexer no valor cobrado, aparecer no Stripe como linha a pagar, ou
  baixar/subir os portes.
- Um cliente receber o brinde sem ter atingido o escalão (o servidor decide
  sempre, a partir da BD — nunca do que o browser envia; ver `CartQuoter`).
- Partir o checkout que existe: um carrinho sem campanha ativa comporta-se
  exatamente como hoje.
- Migrações destrutivas: a BD de produção tem dados (só tabelas e colunas
  novas, anuláveis).

## Abordagens consideradas

1. **Tabelas próprias, brinde guardado no carrinho e levado como linha a 0 €**
   — escolhida. Histórico, várias campanhas, encomenda ligada à campanha;
   reutiliza personalização, prazo, retrato do checkout e linhas da encomenda.
   Mais trabalho (página no backoffice + ferramentas MCP).
2. **Uma campanha nas Definições da Montra** — metade do trabalho, mas uma só
   campanha, sem histórico nem ligação à encomenda. Puxa contra "um tipo de
   campanha para repetir". Rejeitada pelo dono.
3. **Novo tipo de código de desconto "brinde"** — descartada: o carrinho só
   aceita um código, logo chocava com os 5 € de boas-vindas, e o
   `PromoCodeValidator` está feito para descontos, não para linhas.

## Como funciona

### Dados (migrações aditivas)

- `gift_campaigns`: `id`, `name` (interno, o cliente não o vê), `starts_at`,
  `ends_at` (ambos obrigatórios, guardados no fuso da app, mostrados e
  introduzidos em hora de Lisboa — `LisbonTime`), `is_active` (bool),
  timestamps.
- `gift_campaign_tiers`: `id`, `gift_campaign_id`, `min_cents` (int, > 0),
  `sort_order`. Únicos por campanha em `min_cents`.
- `gift_campaign_tier_variants`: `gift_campaign_tier_id`, `variant_id`
  (pivot). Um escalão com uma variante é "fixo"; com várias é "escolhe um".
  Não há campo de modo — o número de variantes basta.
- `carts`: + `gift_variant_id` (nullable), `gift_personalization` (json
  nullable). A escolha do cliente vive no carrinho, não numa `cart_items`
  (evita mexer no índice único `cart_id, variant_id, personalization_hash`,
  que colidia quando o brinde é a mesma variante que uma peça paga).
- `order_items`: + `gift_campaign_id` (nullable). Marca a linha como brinde.

Nada se apaga de vez: uma campanha desliga-se (`is_active = false`); não há
apagar. Uma campanha com brindes já entregues não perde os escalões: editar
escalões depois de haver encomendas é permitido, as encomendas guardam o seu
`gift_campaign_id` e a fotografia da linha.

### "Ativa"

Uma campanha está em vigor quando `is_active` e `starts_at <= agora < ends_at`.
Ao guardar, recusa-se ligar uma campanha cujas datas se sobreponham às de
outra ligada — assim nunca há duas em vigor. A loja procura a campanha em vigor
por consulta (sem cron): abre e fecha sozinha.

### Conta do carrinho (`CartQuoter`)

Depois de calcular `subtotal` e `discount` como hoje:

1. Base = `subtotal − discount` (só linhas que contam; o brinde não entra).
2. Campanha em vigor? Se não, nada muda (o `Quote` leva `gift = null`).
3. Escalões por ordem decrescente de `min_cents`: o primeiro com base ≥ mínimo
   **e com pelo menos uma variante disponível** (`Buyable`: à venda, com stock
   ou por encomenda) é o escalão atingido. Um escalão sem nada disponível
   cai para o de baixo.
4. Próximo escalão (o mais baixo acima da base) → `missingCents` para a linha
   "faltam X €".
5. A escolha guardada no carrinho (`gift_variant_id`) só vale se a variante
   estiver nas opções disponíveis do escalão atingido; senão é ignorada (e
   limpa ao guardar o carrinho). Com uma única opção sem personalização, a
   escolha é automática.
6. O brinde escolhido vira uma `QuoteLine` a 0 € (preço, sobretaxa de
   personalização e total a 0), marcada como brinde, **fora** do subtotal, do
   desconto, dos portes e do total.

O `Quote` ganha um bloco `gift`: escalão atingido (mínimo, opções com nome,
variante, imagem e campos de personalização), escolha atual, próximo escalão e
quanto falta. `canCheckout()` passa a exigir que, havendo escalão atingido que
precise de escolha ou personalização, ela esteja feita — **minha decisão**: é
mais simples de garantir do que um brinde esquecido; o cliente que não quer
brinde escolhe-o na mesma (não há "recusar").

### Carrinho (montra)

- Linha de progresso: "Faltam 12,00 € para o teu brinde" / "para o brinde
  seguinte", ao lado da dos portes grátis.
- Com escalão atingido: um bloco "O teu brinde" com as opções (cartões com
  foto) e, para o escolhido, os campos de personalização do produto,
  validados como no `CartService` faz ao adicionar.
- Endpoint novo no `CartService`/controlador do carrinho para guardar
  `gift_variant_id` + personalização. O servidor confirma que a variante está
  nas opções do escalão atingido nesse momento.
- Textos ao cliente traduzidos (pt/es/en/fr, `lang/*/store.php`), genéricos
  ("O teu brinde") — o nome da campanha não aparece; o nome do produto vem
  traduzido como no resto.

### Checkout, Stripe e encomenda

- `CheckoutService::startLocked` volta a fazer a conta, como hoje; o brinde vai
  no `items_snapshot` como mais uma linha com `unit_price_cents = 0`,
  `line_total_cents = 0`, `personalization_surcharge_cents = 0` e
  `gift_campaign_id`.
- `Charge::fromCheckout` **salta as linhas a 0 €** ao montar as linhas do
  Stripe; a soma continua a bater com o total (`StripeCheckout` confere-o).
  O resumo por baixo do botão pode mencionar o brinde.
- `OrderService::createFromStore` grava `gift_campaign_id` na linha e não a
  marca como preço alterado à mão (`price_override_reason`): a razão é
  "Brinde da campanha <nome>". Stock e produção seguem o caminho normal.
- Campanha que termina entre o início do checkout e o pagamento: o brinde que
  estava no retrato honra-se.
- Email de confirmação, página `/compra`, conta do cliente e ficha da
  encomenda no backoffice mostram a linha com "Brinde" em vez de 0,00 €.

### Backoffice

- Página "Brindes" (lista + criar/editar), perto de "Códigos" no grupo de
  marketing da barra lateral. Lista: nome, datas, estado (agendada / em vigor
  / terminada / desligada), número de brindes entregues: `order_items` com o
  `gift_campaign_id` em encomendas **pagas e não canceladas** (minha decisão;
  referências Multibanco por pagar não contam).
- Formulário: nome, início, fim (hora de Lisboa), ligada; escalões com mínimo
  em euros e um seletor de variantes (produto → variantes).
- Mesmas permissões da página de códigos de desconto.

### MCP

Seguindo os padrões de `app/Mcp/Tools` (leitura em `Read/`, escrita em
`Write/`, `FormRequestRunner` para validar como o backoffice, `McpAuditor`,
preços em texto em euros com cêntimos na resposta, horas em Lisboa):

- `gift_campaigns_list` — campanhas com estado e brindes entregues.
- `gift_campaign_get` — uma campanha com escalões e variantes (nome do
  produto, variante, se está disponível).
- `gift_campaign_save` — cria ou edita (com `id`): nome, datas, escalões
  `[{min: "40,00", variant_ids: [..]}]`. Substitui os escalões de uma vez.
- `gift_campaign_set_active` — liga/desliga; recusa sobreposição de datas com
  a mensagem que o backoffice mostra.

**Confirmação em dois passos (minha decisão):** uma campanha dá stock de
graça, por isso segue o padrão `ConfirmationTokens` que o MCP já usa para o
que chega ao público (`automation_enable`, `campaign_schedule`,
`template_save`). Pedem confirmação: **ligar** uma campanha, e **guardar** uma
campanha ligada cujas datas ainda não terminaram. O token liga-se ao conteúdo
confirmado (datas, mínimos e variantes de cada escalão): mudar algo invalida-o.
Desligar e editar um rascunho desligado fazem-se numa só chamada.

**Variantes indisponíveis ao guardar (minha decisão):** guardar não recusa —
a disponibilidade muda com o tempo —, mas a resposta do MCP e o formulário do
backoffice avisam que variantes não seriam oferecidas hoje e porquê.

A validação das regras (datas, mínimos, variantes existentes e não
arquivadas, sobreposição) vive num só sítio — um FormRequest/serviço
partilhado pelo backoffice e pelo MCP.

## Testes

Feature tests para: escalão atingido com/sem código de desconto; cair de
escalão ao tirar peças; escolha inválida ignorada; escalão sem opções
disponíveis; campanha fora das datas e desligada; brinde no retrato e fora do
Stripe (total e linhas); encomenda com `gift_campaign_id`; sobreposição
recusada; ferramentas MCP (criar, editar, ligar, listar). Os portões de
qualidade do projeto como de costume.

## Deixado ao construtor

- Nomes exatos de rotas, controladores e componentes React, seguindo os
  vizinhos (`admin/codigos`, `CartPresenter`).
- O desenho visual do bloco do brinde no carrinho, dentro do sistema da montra.
- Se o "faltam X €" aparece também no mini-carrinho.

## Ao juntar com `fix/seguranca-2026-12-10`

Esse ramo traz o `PromoEmailProbes` (5 emails por visitante e 3 por carrinho, em 24 h, no `/finalizar/codigo` e no Pagar). O `POST /carrinho/brinde` também aceita o email do checkout e, com um código pessoal ou de uma vez por email, responde se esse email já o usou. Por isso, neste ramo, a rota leva `throttle:promo`. Ao juntar os dois ramos, o `CartController::gift` tem de passar pelo mesmo teto, antes do `setGift`:

```php
// construtor: private PromoEmailProbes $probes,
if ($email !== null && $cart->promo_code !== null && Auth::guard('customer')->guest()
    && ! $this->probes->allow($request, $cart->id, $email)) {
    throw ValidationException::withMessages(['email' => trans('store.checkout.errors.promo_emails')]);
}
```

Teste para acompanhar, em `CartGiftTest`: o carrinho tem o código `UMPOREMAIL` (`single_use_per_email`); três emails diferentes passam e o quarto dá o erro `store.checkout.errors.promo_emails`. Foi verificado no laboratório: sem a guarda o teste falha; com ela, os testes passam todos.
