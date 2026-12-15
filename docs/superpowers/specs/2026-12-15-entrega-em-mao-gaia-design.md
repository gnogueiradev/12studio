# Entrega em mão em Gaia

**Data:** 2026-12-15
**Estado:** por aprovar pelo dono
**Ramo de trabalho:** `feat/entrega-em-mao-gaia` (worktree `.claude/worktrees/entrega-em-mao-gaia`), a partir do `main` local em `60de908`

## Porquê

Nas palavras do dono: quem é de Gaia não deve ter de pagar portes, e ele consegue
vender na mesma.

Hoje, a compra na montra cobra sempre 4,50 € de correio, que só passa a grátis a
partir de 25 € (`config/shop.php`, `OrderTotalsCalculator::suggestedShipping`).
Numa peça de 12 € isso é quase mais 40 %, e é aí que se perde a venda. O dono
vive em Gaia e pode entregar em mão. Basta que quem compra com morada de Gaia
possa escolher isso na compra e não pague portes.

Acima de 25 € os portes já são grátis, por isso a entrega em mão só poupa
dinheiro abaixo desse valor. Nas compras maiores continua a servir, para quem
prefere receber em mão e combinar.

## Objetivos

- Quem compra na montra com morada de entrega em Gaia pode escolher **entrega em
  mão, grátis**, em vez do correio.
- A compra diz claramente que **o dia e a hora se combinam depois**.
- Quem escolhe a entrega em mão diz **como prefere ser contactado**: Telefone,
  WhatsApp ou Email.
- No backoffice, a encomenda mostra que é para entregar em mão, que está por
  combinar e o contacto preferido, pronto a usar.
- Se a entrega em mão não se conseguir fazer, o dono propõe ao cliente o envio
  pelos CTT **pagando ele os portes**. Se o cliente não pagar, a encomenda fica
  parada. Nas palavras do dono: "eu nunca vou pagar".
- A opção liga e desliga nas Definições, sem deploy. Nasce desligada.

## Fora de âmbito

- Escolher o dia ou a faixa horária na compra (agenda). O dono combina depois.
- Outras zonas (Porto, Matosinhos…) e o levantamento no atelier. Ficam para uma
  futura passagem a formas de entrega em tabela (abordagem 2, abaixo).
- Cobrar um valor pela entrega em mão. É sempre 0 €.
- Guardar o contacto preferido na conta do cliente para a próxima compra.
- Um email de "encomenda entregue". Hoje não existe para nenhuma encomenda.
- Encomendas da Etsy, do Vinted e as registadas à mão no backoffice. Isto é só
  para a compra na montra.
- O mesmo problema do `shipped_at` nas vendas em mão do canal `manual` (ver
  "Estados da encomenda"). Já existe hoje e não se corrige aqui.

## O que seria um falhanço, mesmo a funcionar

- Uma morada fora de Gaia ficar sem portes, por manipular o pedido ou por um
  código postal mal escrito passar como sendo de Gaia.
- Cobrar um valor diferente do que o cliente viu no resumo antes de pagar.
- O cliente achar que a peça chega pelo correio, ou não perceber que vai ser
  contactado para combinar.
- O dono abrir a encomenda e não ver logo como contactar o cliente.
- Sair para uma entrega em mão o email de "encomenda enviada" com número de
  seguimento.
- As encomendas entregues em mão nunca receberem o pedido de avaliação nem a
  oferta para voltar a comprar, por não terem `shipped_at`.
- Os clientes verem a opção antes de o dono a ligar.
- A conta dos portes das compras fora de Gaia mudar.
- O dono acabar a pagar portes de uma entrega em mão que falhou.
- O cliente pagar os portes duas vezes, ou pagá-los depois de a encomenda já
  ter sido entregue em mão ou cancelada.

## Restrições

- **A base de dados tem dados em produção** (SQLite). Só migrações aditivas
  (colunas que podem ficar vazias, sem `constrained()` em tabelas já povoadas),
  conferidas com `migrate --pretend`.
- **Merge no `main` é deploy.** Só quando o dono pedir. Por isso o interruptor
  nasce desligado.
- **Os preços e os portes vêm sempre do servidor.** O browser só diz a forma de
  entrega escolhida e o total que viu (`expected_total_cents`). O servidor
  recalcula e recusa se não bater.
- **Um GET nunca cria nada.**
- **Quatro idiomas na montra** (pt, es, en, fr). Hoje não falta nenhuma tradução,
  e tem de continuar assim.
- **Portões de qualidade no Windows:** PHP só no PowerShell (Herd). O
  `composer test` excede o próprio timeout, por isso as peças correm-se à mão.

## Abordagens

1. **Uma opção "Entrega em mão" própria, ao lado do correio.** *(Escolhida pelo
   dono.)* Um interruptor e uma lista de códigos postais nas Definições, uma
   forma de entrega que dá portes 0 € no `CartQuoter`, validada no servidor
   contra a lista. Pouco código e só no caminho da compra. A conta dos portes de
   quem não é de Gaia fica igual. Se um dia houver uma segunda zona, isto não
   chega e tem de ser alargado.
2. **Formas de entrega genéricas, em tabela.** Usar a tabela `shipping_rates`
   (existe, mas nada a usa) com zonas de códigos postais, mais um ecrã de gestão.
   Novas zonas sem código, mas muito mais trabalho, e os portes de todas as
   compras passavam a sair da base de dados. Isso mexe na conta que não pode
   falhar, para zonas que ninguém pediu.
3. **Portes grátis automáticos para códigos postais de Gaia, sem opção.**
   Descartada: não diz que a entrega é a combinar, não pergunta o contacto e não
   marca a encomenda como entrega em mão.

## Desenho

### Definições

Em **Definições → Estado da loja**, ao lado das compras, um grupo novo **Entrega
em mão** no `StoreSettings`, guardado na tabela `settings`:

```
store.hand_delivery = {
  enabled: bool,              // desligada a nascença
  postal_codes: string[]      // "4400" (o código de 4 dígitos inteiro) ou "4400-123" (só esse)
}
```

- Sem nada gravado: `enabled = false` e a lista por omissão de Gaia.
- Cada entrada tem de ser `^\d{4}(-\d{3})?$`, e as repetidas juntam-se numa só.
  Uma lista vazia com a opção ligada é recusada ao gravar.
- A opção só aparece aos clientes quando `enabled` está ligado **e** as compras
  estão ligadas para quem está a ver (o mesmo `shopMode` que já decide se a
  montra vende: `on` para todos, `staff` só para os admins). Assim o dono pode
  experimentá-la em modo `staff` antes de a ligar para todos.
- **A lista por omissão** são os códigos postais do concelho de Vila Nova de
  Gaia. Candidatos de 4 dígitos: `4400`, `4405`, `4410`, `4415`, `4430`, `4434`.
  Atenção: `4420` e `4435` são de Gondomar e `4425` é da Maia. Ficam de fora,
  apesar de estarem no meio. *(Decisão minha:)* a primeira tarefa do plano é
  confirmar a lista com os dados dos CTT. Um código de 4 dígitos que também
  sirva outro concelho (há suspeitas sobre `4415` e `4430`, que fazem fronteira
  com Gondomar) entra pelos códigos de 7 dígitos que são de Gaia, e não pelos 4
  dígitos. Se os dados dos CTT não se conseguirem obter sem descarregar ficheiros,
  a lista segue com os de 4 dígitos que não levantam dúvidas, e o dono acrescenta
  o resto no passo 2 depois do deploy. A lista é editável, por isso um erro
  corrige-se sem deploy.

A regra "esta morada é de Gaia?" vive numa classe pequena (por exemplo
`App\Shop\HandDelivery`), com `available()` e `covers(string $postalCode)`. A
compra, o carrinho e as Definições usam todos essa classe.

### A conta (servidor)

- `CartQuoter::quote()` passa a receber a forma de entrega (`post` por omissão,
  ou `hand`). Com `hand`, os portes são 0 € (o `OrderTotalsCalculator::calculate`
  já aceita portes explícitos) e `freeShippingLeftCents` é 0. O resto (desconto,
  brinde, mínimo do Stripe) não muda.
- O `CheckoutService` (no "Pagar") é quem **decide se a entrega em mão é
  aceite**. Só aceita `hand` se `HandDelivery::available()` e
  `covers(código postal da morada)`. Caso contrário recusa com um erro no campo
  da forma de entrega ("A entrega em mão só está disponível para moradas em
  Gaia"), sem passar para `post` à socapa: o total seria outro e o cliente já
  tinha visto 0 €.
- O `expected_total_cents` continua a proteger o total. O cliente viu o total da
  forma que escolheu, e o servidor compara com esse.

### A compra (montra)

**No carrinho (`/carrinho`):** com a opção ligada e portes acima de 0 €, aparece
uma linha discreta: "Em Gaia? A entrega em mão é grátis — escolhes no passo
seguinte." *(Decisão minha: sem isto, quem é de Gaia vê 4,50 € e pode desistir
antes de chegar à morada, que é exatamente o problema a resolver.)*

**No `/finalizar`:** quando o código postal escrito é de Gaia, aparece a escolha
de entrega:

```
Entrega
 (•) Entrega em mão em Gaia — grátis
     O dia e a hora combinamos contigo depois da compra.
     Se não conseguirmos combinar, podes recebê-la pelos CTT pagando 4,50 € de portes.
     Como preferes que te contactemos?
     ( ) Telefone   ( ) WhatsApp   ( ) Email
 ( ) Envio por correio — 4,50 €  (grátis a partir de 25 €)
```

*(Decisão minha:)* a linha "Se não conseguirmos combinar…" está lá para que
ninguém seja surpreendido pela cobrança dos portes, que pode acontecer mesmo em
compras acima de 25 € (ver "Quando a entrega em mão falha"). O valor mostrado é
o dos portes nacionais (`shop.shipping.national_cents`).

- Fora de Gaia não aparece nada, e a página fica como hoje.
- Quando aparece, vem com **entrega em mão** já marcada. *(Decisão minha: é por
  isso que a opção existe.)*
- O contacto preferido é **obrigatório** com a entrega em mão e **não vem
  marcado** à partida. *(Decisão minha: um valor por omissão estragava a resposta
  que se quer saber, e custa só um clique.)* Hoje a compra já obriga a dar email
  e telefone, por isso as três opções são sempre possíveis.
- Se o cliente mudar o código postal para fora de Gaia, a escolha desaparece e
  volta o correio.
- O resumo e o total acompanham a escolha. A linha dos portes diz "Entrega em
  mão — grátis".
- A página recebe a lista de códigos postais para decidir sozinha se mostra a
  escolha. Essa lista não é segredo, e o servidor volta a conferir no "Pagar".

**Pedido:** o `StartCheckoutRequest` ganha `delivery` (`post` ou `hand`; se não
vier, é `post`, para uma página aberta antes do deploy) e `contact_preference`
(`phone`, `whatsapp` ou `email`, obrigatório quando `delivery = hand`).

**No Stripe:** com portes 0, a sessão vai sem portes, como já acontece numa
compra acima de 25 €. Confirmar no `Charge` que portes 0 não criam uma linha a
0 €.

**Depois de pagar:** a página `/compra` e o **email de confirmação** mostram, no
lugar da linha dos portes: "Entrega em mão em Gaia — combinamos contigo o dia e
a hora por {WhatsApp}." O texto fixo fica em `lang/*/store.php` e
`lang/*/emails.php`, nas quatro línguas. A introdução e o fecho do email
continuam a vir do template que o dono edita.

*(Decisão minha:)* **nenhum sítio que o cliente vê fala de envio por correio
numa entrega em mão.** Além dos dois acima:

- O "Envio para: código postal, cidade" do email de confirmação (Multibanco)
  passa a "Entrega em mão em: código postal, cidade".
- No histórico de encomendas da conta (`/conta`), a "Morada de envio" passa a
  "Morada de entrega". Os estados "Pronta a enviar" e "Enviada" passam a "Pronta
  a entregar — vamos combinar contigo" e "A caminho". "Entregue" fica igual.
- Os emails de pagamento recebido e de entrada em produção: se falarem de envio
  ou de seguimento, usam o texto da entrega em mão. Se não falarem, ficam iguais.

### O que se guarda

Migrações aditivas (mais a tabela das propostas de envio, em "Quando a entrega
em mão falha"):

- `checkouts.delivery_method`: string que pode ficar vazia (vazia significa
  `post`).
- `orders.delivery_method` e `orders.contact_preference`: strings curtas que
  podem ficar vazias. Vazio quer dizer "como até hoje".

O contacto preferido viaja no JSON `checkouts.customer`, que já guarda o nome, o
email e o telefone e se apaga quando a encomenda nasce (`CheckoutCompletion`). A
encomenda recebe:

- `delivery_method = 'hand'`, `contact_preference = …`
- `shipping_cents = 0`
- `shipping_method_name = 'Entrega em mão — Gaia'`. É o texto que o backoffice,
  o alerta do Discord e o MCP já mostram. O cliente nunca vê este texto: vê o
  traduzido, a partir do `delivery_method`.

A morada continua guardada (é para onde o dono vai).

O código decide sempre pelo `delivery_method`, e nunca pelo
`shipping_method_name`, que é texto livre que o dono pode mudar.

### Backoffice

- **Ficha da encomenda** (`admin/encomendas/show.tsx`): um destaque no topo,
  **"Entrega em mão — a combinar"**, com o contacto preferido pronto a usar:
  "Prefere WhatsApp: 912 345 678" com link `https://wa.me/351…`, `tel:` para
  telefone ou `mailto:` para email. Os campos de seguimento (transportadora,
  número) ficam escondidos nestas encomendas.
- **Lista de encomendas:** uma marca pequena "Em mão" na linha.
- **Painel "Para tratar hoje":** um cartão novo **"Entregas em mão por
  combinar"**, com as encomendas `delivery_method = hand` pagas e ainda não
  entregues, canceladas nem reembolsadas. Desaparece quando não há nenhuma.
  *(Decisão minha:)* os números que já existem ("Por enviar" no painel e o
  contador da barra lateral) continuam a contar estas encomendas. Continuam a
  ser trabalho por fazer, e o cartão novo só mostra as que falta combinar.
- **Alerta do Discord de encomenda nova:** já mostra o campo "Envio" com
  `shipping_method_name`. Ganha o campo "Contacto: WhatsApp".
- **MCP** (`order_get` / `OrderPresenter`): passa a mostrar `delivery_method` e
  `contact_preference`.

### Estados da encomenda

A encomenda continua a ter as mesmas etapas (`paid → in_production →
ready_to_ship → shipped → delivered`). Nas entregas em mão:

- **Ao passar a `delivered`**, se `shipped_at` estiver vazio, fica com a mesma
  data que `delivered_at`. A oferta para voltar a comprar (`RepeatOffers`) e o
  email de cuidados com a peça (`ShippedOrders`) contam a partir do
  `shipped_at`, e sem isto nunca chegavam a estes clientes. O pedido de
  avaliação já conta a partir do `delivered_at`, por isso esse não é afetado.
  Só para `delivery_method = hand`, para não mudar o comportamento das outras
  encomendas.
- **O email "encomenda enviada"** (`SendOrderShippedMail`) não sai para
  `delivery_method = hand`, mesmo que o dono marque `shipped` pelo caminho.

### Quando a entrega em mão falha

O cliente não responde ou não há maneira de acertar um dia. Decisão do dono: ele
**nunca** paga os portes. O cliente escolhe entre pagar os portes e receber pelos
CTT, ou não pagar, e a encomenda fica parada. **Cobra-se sempre**, mesmo numa
compra acima de 25 € que pelo correio teria tido envio grátis.

**No backoffice:** na ficha de uma encomenda com `delivery_method = hand`, paga
e ainda não entregue, cancelada nem reembolsada, aparece o botão **"Propor envio
por CTT"**. Ao carregar:

1. Nasce uma proposta de envio, numa tabela nova e aditiva (por exemplo
   `shipping_switch_offers`: `order_id`, `token`, `amount_cents`, `status`
   `offered | paid | withdrawn`, datas, sessão do Stripe). O valor fica
   congelado: são os portes nacionais desse momento
   (`shop.shipping.national_cents`). Uma encomenda tem no máximo uma proposta
   em aberto.
2. Sai um email para o cliente, na língua da encomenda (texto fixo em
   `lang/*/emails.php`, nas quatro línguas):

   ```
   A entrega em mão da tua encomenda #1234 não se conseguiu combinar.
   Podes recebê-la pelos CTT pagando os portes: 4,50 €.

           [ Pagar 4,50 € e receber pelos CTT ]

   Se preferires esperar, não precisas de fazer nada.
   ```
3. A ficha mostra o link para copiar, para o dono o mandar pelo contacto
   preferido (WhatsApp, por exemplo).
4. A encomenda passa a mostrar **"Parada — à espera do cliente"**. Sai do cartão
   "Entregas em mão por combinar" e passa a uma linha própria no "Para tratar
   hoje" (**"Paradas à espera do cliente"**), para não se perder.

**O link** (`/portes/{token}`, por exemplo) funciona como o `/pagar/{token}`: o
GET só mostra a página (a encomenda, o valor e o botão) e nunca cria sessão no
Stripe, porque as pré-visualizações do WhatsApp abrem o link. Só o POST do botão
cria a sessão, com uma linha "Portes CTT — encomenda #1234". *(Decisão minha:)*
paga-se com cartão ou MB Way, sem Multibanco, porque a referência demora dias e
o valor é pequeno. O link deixa de funcionar ("Esta proposta já não está
disponível") quando a proposta já foi paga ou retirada, ou quando a encomenda
foi entregue, cancelada ou reembolsada.

**Quando o cliente paga** (webhook do Stripe, distinguido pela `metadata` da
sessão, como hoje se distinguem `order_id` e `checkout_id`):

- a proposta passa a `paid`;
- a encomenda passa a `delivery_method = post`, `shipping_cents += valor`,
  `total_cents += valor`, `shipping_method_name = 'CTT'`, e o pagamento fica
  registado junto dos outros pagamentos da encomenda;
- aviso no Discord ("💶 Portes pagos — #1234, segue por CTT");
- daí em diante segue como uma encomenda de correio: campos de seguimento e
  email de "enviada".

Se chegar um pagamento a uma proposta que já não está em aberto (paga duas vezes,
ou a encomenda entretanto entregue), não muda nada na encomenda: fica o registo
e o aviso ao dono para reembolsar, como o `paidTwice` já faz hoje.

**Se o cliente não pagar:** a encomenda fica como está, sem prazo. Se mais tarde
se combinar a entrega em mão, o dono marca-a como entregue, como sempre, e a
proposta passa a `withdrawn`. O dono também pode **retirar a proposta** à mão
(o link deixa de funcionar). Para acabar com a encomenda, usa o cancelar ou o
reembolsar que já existem.

**Na conta do cliente** (`/conta`), uma encomenda com proposta em aberto mostra
"À espera da tua escolha" e o mesmo botão de pagar. *(Decisão minha.)*

**Reembolsos:** os portes são um segundo pagamento (outro PaymentIntent) da
mesma encomenda. Um reembolso total tem de os incluir. O construtor confirma que
o `refunded` do `StripeEvents` liga esse pagamento à encomenda certa.

### Privacidade

O `contact_preference` não identifica ninguém sozinho, mas vai junto com a
encomenda. Onde se apagam ou anonimizam os dados pessoais de uma encomenda
(apagar conta a pedido, `ContactPrivacy`), limpa-se também. O
`checkouts.customer` já é limpo e podado como hoje.

## Testes que provam

- Conta: `hand` dá portes 0 € e `freeShippingLeftCents` 0. `post` fica igual
  ao de hoje.
- "Pagar" com `hand` e código postal fora da lista → recusado, sem sessão no
  Stripe.
- "Pagar" com `hand` e a opção desligada (ou compras em `staff` sem ser admin) →
  recusado.
- "Pagar" com `hand` sem `contact_preference` → recusado.
- Total esperado que não bate (cliente viu correio, pede mão) → recusado como
  hoje.
- Código de 4 dígitos cobre todos os `NNNN-xxx`. Código de 7 dígitos cobre só
  esse.
- Encomenda nascida da compra leva `delivery_method`, `contact_preference`,
  `shipping_cents = 0` e o `shipping_method_name`.
- `shipped` numa entrega em mão não manda email. `delivered` carimba
  `shipped_at` quando falta, mas só nas entregas em mão.
- Definições: grava e lê. Recusa códigos mal formados e lista vazia com a opção
  ligada.
- Traduções: nenhuma chave nova em falta em es/en/fr.
- Proposta de envio: só nasce numa entrega em mão paga e por entregar, e no
  máximo uma em aberto por encomenda. O GET do link não cria sessão no Stripe. O
  pagamento muda a encomenda para correio e soma os portes ao total. O link
  morre depois de pago, retirado, entregue, cancelado ou reembolsado. Um
  pagamento a uma proposta fechada não mexe na encomenda e avisa o dono. Usar o
  `FakesStripe`, que recusa o que o Stripe recusa.

## Depois do deploy (passos do dono)

1. A migração corre sozinha no deploy (o Jenkins faz `db:backup` e
   `migrate --force`): colunas novas em `checkouts` e `orders`, mais a tabela das
   propostas de envio, tudo aditivo. Confirmar no log do deploy que correu.
2. Em Definições → Estado da loja, conferir a lista de códigos postais de Gaia.
3. Com as compras em `staff`, experimentar uma compra com morada de Gaia. Depois,
   ligar a opção para todos.

## Deixado ao construtor

- Nomes de classes, chaves de tradução e a forma exata dos props do Inertia,
  seguindo o que já existe (`CartPresenter`, `StoreSettings::toForm`).
- Como a página do `/finalizar` obtém o total da entrega em mão: um segundo
  total vindo do servidor no `CartPresenter`, ou o total menos os portes. Em
  qualquer dos casos, o número tem de bater certo com o que o servidor calcula.
- O aspeto do cartão "Entregas em mão por combinar" e da marca "Em mão",
  seguindo o redesenho do painel.
- Normalizar o telefone para o link do WhatsApp (indicativo `351` quando o
  número não o traz).
