# Checkout em passos, email cedo e lembrete do carrinho

**Data:** 2026-12-15
**Estado:** desenho, por aprovar pelo dono
**Parte de:** `feat/entrega-em-mao-gaia` (ver "Restrições")

## Porquê

O dono quer vender mais. Hoje o `/finalizar` é uma página só, e o email da
pessoa só chega ao servidor quando ela carrega em "Pagar" (fica no JSON
`checkouts.customer`). Quem sai antes disso perde-se: não há email, não há
lembrete. E mesmo depois do "Pagar", o lembrete (pagamento abandonado) só vai
a quem já tem base (regra D1(a), `FamilyByLegalBase`): cliente da base ou
inscrito com o tema "lembretes". Um visitante novo fica `no_base`.

O dono pediu o checkout em passos, para ter o email logo no início e poder
mandar o carrinho abandonado.

## O enquadramento legal (resumo do que foi discutido)

Não é parecer jurídico. É a leitura que orientou as decisões.

- **Pedir e guardar o email no 1.º passo é legal**: serve a compra (RGPD,
  art. 6.º-1-b). Tem de se dizer para que serve e apagá-lo se a compra não
  acontecer.
- **Mandar o lembrete é marketing direto** na leitura da maioria das
  autoridades europeias. A uma pessoa nova, só com consentimento prévio e
  expresso (Lei 41/2004, art. 13.º-A, n.º 1). A exceção do n.º 3 (o "soft
  opt-in") fala de "clientes" e de produtos "análogos aos transacionados", ou
  seja, pressupõe uma venda feita.
- **Informar não é consentir.** Uma tooltip ("Utilizado para a confirmação de
  encomenda e lembretes do carrinho", como a de uma loja Shopify que o dono
  mostrou) cumpre o dever de informar. Não cria consentimento: o RGPD pede um
  ato positivo (considerando 32).
- Há quem defenda que o lembrete é uma mensagem de serviço e não marketing.
  É a leitura em que assenta a tooltip da Shopify. Que se saiba, a CNPD não
  se pronunciou. O dono só a quer ligar com parecer de um jurista: é o
  interruptor descrito abaixo.

| Quem não terminou | Recebe o lembrete? |
|---|---|
| Cliente da base que não recusou as ofertas | Sim (como hoje, D1(a)) |
| Inscrito confirmado com o tema "lembretes" | Sim (como hoje) |
| Pessoa nova que marcou a caixa | **Sim, novo**: um único lembrete desta compra |
| Pessoa nova que não marcou | Não. Só com o interruptor ligado |
| Quem recusou (ofertas ou lembretes) | Nunca |

## Decisões do dono (2026-12-15)

1. **Rota (a): consentimento por uma caixa por marcar** no 1.º passo.
2. **Alcance A: a caixa vale para um único lembrete deste carrinho.** Não
   cria inscrição na newsletter, não entra nos Contactos como inscrito, não
   autoriza lembretes futuros.
3. **Checkout em passos** (o dono gostou dos passos).
4. **Interruptor "Lembrete a quem não recusou"**: desligado, só o dono, para
   ligar só com parecer jurídico. Ligado, o lembrete vai também a quem deu o
   email e não recusou, e a caixa e a ajuda do email mudam de sentido.
5. **O texto da caixa fica por escolher pelo dono.** Não gostou da primeira
   proposta. As propostas que estão em cima da mesa estão em "Textos".

## Objetivos

- O email fica gravado no carrinho antes do "Pagar", no "Continuar" do 1.º
  passo.
- O lembrete chega:
  - a clientes da base e inscritos com "lembretes" que saem nos passos 2 ou 3
    (hoje não chega, porque o email nunca existiu);
  - a pessoas novas que marcaram a caixa;
  - com o interruptor ligado, a quem não recusou.
- O dono vê no funil das Visitas quantas pessoas chegam a dar o email.

## Não objetivos

- Página única com gravação ao sair do campo, botões de pagamento expresso
  (Shop Pay, PayPal, Google Pay), pedir telefone para SMS.
- Inscrever na newsletter a partir do checkout.
- Descontos no lembrete (D4 continua).
- Guardar a morada ou o nome antes do "Pagar".

## Anti-objetivos (falha mesmo que funcione)

- Uma caixa já marcada, ou um texto que esconda que é um email.
- Gravar o email enquanto a pessoa escreve ou quando sai do campo.
- A mesma compra gerar dois lembretes (carrinho e pagamento).
- Um lembrete a quem recusou, ou a quem já comprou depois.
- A resposta do 1.º passo deixar perceber se um email já é cliente.
- Um cliente com sessão iniciada ter mais atrito do que hoje.

## Restrições

- **Parte do ramo `feat/entrega-em-mao-gaia`** (pronto a 2026-12-15, ainda
  fora do `main`). Esse ramo acrescenta 218 linhas ao `checkout.tsx` (a
  escolha da entrega em mão), mexe no `CheckoutController` e no
  `StartCheckoutRequest`. Os passos reescrevem o mesmo ecrã, por isso o
  trabalho tem de partir desse ramo. Ao mesmo tempo, o funil (`DailyCounter`)
  só existe no `main`, que está 27 commits à frente da base comum. **Base do
  trabalho (decisão do dono, 2026-12-15):** um ramo novo a partir de
  `feat/entrega-em-mao-gaia`, que recebe o merge do `main` logo no início.
  Os conflitos resolvem-se aí. O merge de Gaia no `main` fica para quando o
  dono o pedir.
- **A BD tem dados em produção**: só migrações aditivas, avisadas no deploy.
- **Tudo o que manda emails nasce desligado.** A caixa só aparece com a
  automação `abandoned_cart` ligada: não se pede consentimento para algo que
  não vai sair.
- O motor de envio fica com as regras de hoje: horas de silêncio, limite por
  dia, supressão, recusa, link para deixar de receber.
- Quatro línguas (pt/es/en/fr) em tudo o que a pessoa lê.
- A equipa não conta no funil (`visitStats.track`, `DailyCounter`).
- A política de privacidade tem de ser atualizada e publicada antes de ligar
  a automação para visitantes.

## Abordagens consideradas

| | Como | Troca | Decisão |
|---|---|---|---|
| **A** | Email e consentimento no carrinho. A caixa vale para um lembrete desta compra. Prova numa tabela própria. | Apanha só quem marca a caixa. Se alguém escrever o email de outra pessoa, o estrago fica num email. Não toca nas inscrições. | **Escolhida** |
| B | A caixa cria uma inscrição confirmada só com "lembretes". | A automação fica quase igual, mas a pessoa fica inscrita para sempre sem o email provado, que é o que a newsletter evita hoje. | Posta de lado |
| C | Página única com o email no topo, gravado ao sair do campo (como a Shopify). | Menos cliques. Grava o que a pessoa ainda não "entregou". | Posta de lado: o dono quer os passos |

## O desenho

### 1. Os passos no `/finalizar`

Uma só página Inertia (`store/checkout`), com três passos:

1. **Contacto**: o email (com a ajuda visível por baixo do campo), a caixa do lembrete, e "Já tens
   conta? Entrar". Botão "Continuar".
2. **Entrega**: nome, telefone, NIF, morada, ou a entrega em mão em Gaia (o
   que o ramo de Gaia trouxe). Botão "Continuar".
3. **Pagamento**: resumo, código de desconto, "Não quero receber ofertas",
   termos e "Pagar". O "Pagar" faz o mesmo que hoje.

**Minhas escolhas, que o dono pode corrigir:**
- No 1.º passo só o email. O nome, o telefone e o NIF passam para o 2.º, para
  que dar o email custe um campo só.
- **Com sessão iniciada:** o 1.º passo mostra o email da conta (fixo) e a
  caixa. Se a conta já recebe lembretes (cliente da base, ou inscrita com
  "lembretes"), a caixa não aparece e a página abre no 2.º passo.
- O passo vai no URL (`?passo=2`) e no histórico do browser, para que
  "Voltar" recue um passo.
- Ao recarregar **na mesma sessão do browser**, abre no 2.º passo com o email
  que foi dado. Noutra sessão, abre no 1.º passo com o campo vazio, mesmo que
  o carrinho tenha email: num browser partilhado, a pessoa seguinte não pode
  ver o email da anterior. É a mesma regra do `lastCustomer`, decidida na
  revisão de segurança de 2026-12-10. O email continua no carrinho para o
  lembrete. Os campos do 2.º passo não se guardam no servidor nem no browser:
  ao recarregar ficam vazios, como hoje (salvo a reposição pela sessão do
  Stripe que já existe).
- A validação do 2.º passo no "Continuar" é só no browser, para dar o erro
  cedo. O servidor valida tudo no "Pagar", como hoje. Um erro do "Pagar" num
  campo do 2.º passo leva de volta a esse passo.
- Mudar o email depois (voltar ao 1.º passo) volta a gravar.

### 2. Gravar o email (`POST /finalizar/email`)

- Recebe `email` e `reminder` (booleano). Com sessão iniciada, o email é
  sempre o da conta: o que vier no pedido ignora-se.
- Grava no carrinho, em colunas novas e anuláveis (migração aditiva):
  - `carts.email`: normalizado como `PromoCode::normalizeEmail`;
  - `carts.email_at`: quando foi dado;
  - `carts.reminder_consent_id`: a prova do consentimento em vigor, ou nulo.
- **Prova do consentimento**: tabela nova `cart_reminder_consents`, com
  `cart_id`, `email`, `text_version`, `locale`, `action` (`granted` ou
  `withdrawn`) e `created_at`. É o mesmo espírito da `cookie_consents`: o
  texto exato que a pessoa viu está no código, indexado pela versão.
  - Desmarcar ou mudar de email grava `withdrawn` e anula o
    `reminder_consent_id`.
  - Retenção: as linhas apagam-se ao fim de 3 anos (`model:prune`), como a
    `cookie_consents`, e de imediato com "Apagar contacto".
- **O email no carrinho tem prazo próprio:** `carts.email` e `email_at`
  limpam-se 30 dias depois do `email_at` (o mesmo prazo do
  `Checkout::PRUNE_DAYS`), mesmo que o carrinho viva os 60 dias de
  `shop.cart.days`.
- **Funil:** o `DailyCounter` ganha o degrau `email` ("Deram o email"), entre
  `cart` e `checkout`. Conta uma vez por carrinho e não conta a equipa.
- **Abuso e fugas de informação:**
  - limite por IP próprio (`throttle`, a par do `checkout`) e um teto de
    emails diferentes por carrinho. Ao passar o teto, o passo **continua sem
    gravar** o email e não mostra erro. A venda nunca fica bloqueada: só se
    perde o lembrete;
  - a resposta é igual seja o email de quem for: não diz se é cliente, se
    está inscrito, nem se já recebeu lembretes;
  - o teto do `PromoEmailProbes` (3 por carrinho, 5 por IP em 24 h) só conta
    quando o carrinho tem código de desconto, como hoje. Aí o 1.º passo conta
    para ele, como o `/finalizar/codigo`. Sem código, o passo não lhe toca.

### 3. A automação do carrinho abandonado

A `AbandonedCartAutomation` hoje só olha para carrinhos com `user_id`. Passa
a olhar também para carrinhos com `carts.email` e sem `user_id`, com as
regras que já tem: janela de 24 a 72 horas desde a última escrita, só o
carrinho mais recente de cada email, nada se houve checkout desse carrinho
nas últimas 72 horas (esse é o pagamento abandonado), nada se o email comprou
depois, no máximo um a cada 14 dias por email, uma corrida por carrinho.

**A família de cada candidato** (extensão do `FamilyByLegalBase`, pela
ordem):

1. Inscrição confirmada sem o tema "lembretes" → nada (como hoje).
2. Recusou as ofertas → nada. A recusa lê-se onde vive hoje:
   `users.marketing_opt_out_at` da conta com esse email, ou
   `checkouts.marketing_opt_out` num checkout anterior desse email. A caixa
   "Não quero receber ofertas" continua no 3.º passo e só se grava no
   "Pagar", como hoje. **Escolha minha:** uma conta com
   `marketing_opt_out_at` não vê a caixa do lembrete; a recusa dela ganha.
   Com o interruptor ligado, a recusa do lembrete passa a estar no 1.º passo
   (secção 4), e por isso quem sai no 2.º ou no 3.º já teve onde recusar.
2a. Deixou de receber lembretes (ver abaixo) depois do último consentimento
   → nada.
3. Cliente da base → `customer` (como hoje).
4. Inscrito confirmado com "lembretes" → `marketing` com o tema (como hoje).
5. **Novo:** o carrinho tem `reminder_consent_id` válido para este email →
   pode sair, só para este carrinho.
6. **Novo, só com o interruptor ligado:** deu o email e não recusou → pode
   sair.
7. Senão → `no_base`, sem email.

Os casos 5 e 6 não têm inscrição. O `OutboxGate` hoje só deixa sair
`customer` com `CustomerBase::includes` e `marketing` com uma inscrição que
aceite o tema.

**Escolha minha: uma família nova, `reminder`.**
- Entra nas famílias com ritmo (`PACED`): horas de silêncio e limite por dia,
  partilhado com os outros emails.
- Não conta como cliente nos relatórios nem nos ecrãs de Clientes.
- O gate só a deixa sair com o aval desta corrida: um consentimento válido
  deste carrinho (caso 5), ou o interruptor ligado e sem recusa (caso 6).
  Volta a verificar à hora de sair.
- Aplicam-se a supressão por devoluções e queixas e a de "deixar de receber
  lembretes" (abaixo).
- Não abre caminho a nenhum outro email.

**"Deixar de receber" para quem não tem inscrição nem conta. Escolha minha:**
- Hoje o `OptOutLink::for` devolve nulo nestes casos. Os lembretes da família
  `reminder` levam um link assinado próprio, "Não quero mais lembretes", com
  uma página de confirmação.
- Esse link bloqueia só os lembretes de compras (carrinho e pagamento
  abandonados) para esse email. As confirmações de encomenda e o resto
  continuam a chegar.
- Grava-se numa tabela própria, ou numa razão de supressão nova limitada aos
  lembretes, à escolha do construtor.
- **Só uma caixa marcada com o email provado levanta o bloqueio**, ou seja,
  por um cliente com sessão iniciada cujo email da conta é esse. Uma caixa
  marcada por um visitante não prova que o email é dele: quem escrevesse o
  email de outra pessoa desfazia a recusa dela. Por isso, sem sessão, o
  bloqueio ganha à caixa. Com o interruptor ligado (caso 6) o bloqueio também
  fica. (Corrigido a 2026-12-16, depois de uma revisão de segurança.)
- Pela mesma razão, uma supressão `erasure` ("apagar contacto") só deixa sair
  um lembrete com um consentimento provado (`verified`) posterior ao
  apagamento.

**O pagamento abandonado** (`AbandonedPaymentAutomation`) aceita o mesmo
consentimento: o `checkouts.cart_id` leva ao carrinho e ao
`reminder_consent_id`, desde que o email do checkout seja o mesmo. Continua a
haver um lembrete por compra: se houve checkout, é o pagamento abandonado; se
não houve, é o carrinho abandonado.

O lembrete de um visitante usa o template `abandoned_cart` que já existe, sem
nome (a saudação sem nome que o motor já usa), e o link
`store.cart.recover-cart` que já existe.

### 4. O interruptor "Lembrete a quem não recusou"

- Definição `marketing.cart_reminder_without_consent`, com o padrão do
  `ViewTracking`: desligada por omissão, só o dono a muda, e pede a
  palavra-passe. Fica no painel de Marketing, junto das automações, com um
  aviso: "Ligar só com parecer jurídico. Trata o lembrete como mensagem de
  serviço."
- O MCP só a lê (no `automations_list`).
- **Desligado (rota a):** a caixa pede o lembrete (por marcar) e a ajuda
  diz que o email só serve para o lembrete se a caixa for marcada.
- **Ligado (rota b):** a caixa passa a ser de recusa ("Não quero um lembrete
  desta compra", por marcar) e a ajuda diz que o email serve para a
  confirmação e para lembretes do carrinho. Marcar a recusa grava `withdrawn`
  e tira o carrinho da automação.
- Mudar o interruptor não toca em consentimentos já dados nem em corridas já
  agendadas. O `stillApplies` volta a perguntar à hora de sair.

### 5. Backoffice

- A lista de carrinhos abandonados (`AbandonedCarts`) já conta os carrinhos
  anónimos. Um carrinho com email passa a aparecer como linha própria, com o
  email e o estado do lembrete: com consentimento, sem consentimento ou
  recusou.
- **Exportar e apagar contacto** (`ContactPrivacy`): o export inclui os
  carrinhos com esse email e as provas de consentimento. O apagar limpa
  `carts.email` e `email_at` e apaga as provas.
- Um email que só existe num carrinho **não** passa a ser um Contacto (não é
  cliente nem inscrito).
- Hoje o export e o apagar só se chegam a partir de uma linha de Clientes
  (`Contacts::find`, `ContactKey`). **Escolha minha:** um campo "Pedido RGPD
  por email" no ecrã de Clientes, só para o dono. Escreve-se o email e corre
  o export ou o apagar do `ContactPrivacy`, seja o email um Contacto ou não.
  Serve também quem só está na lista "em breve" ou só tem encomendas por
  pagar, casos que hoje se tratam à mão.

### 6. Textos

**Caixa do lembrete (rota a): por escolher pelo dono.** As propostas
discutidas:
1. "Se eu não terminar, enviem-me este carrinho por email."
2. "Quero um lembrete por email se me distrair a meio da compra."
3. "Guardem-me o carrinho por email, caso não termine agora."
4. "Avisem-me por email se deixar esta compra a meio. Só uma vez."

Por baixo, em letra pequena: "Um único email, só sobre esta compra. Não entras
em nenhuma lista."

**Caixa com o interruptor ligado (rota b):** "Não quero um lembrete desta
compra por email."

**Ajuda do email** (texto visível por baixo do campo, não uma tooltip; o `checkout.email_help`, que hoje diz "Enviamos para
aqui a confirmação da compra."):
- rota a: "Enviamos para aqui a confirmação da compra e, se marcares a caixa,
  um lembrete desta compra.";
- rota b: "Enviamos para aqui a confirmação da compra e um lembrete se não a
  terminares."

Cada texto da caixa tem uma `text_version`. Mudar o texto obriga a subir a
versão. O construtor faz es/en/fr a partir do pt.

**Política de privacidade** (`docs/paginas-legais*`, nas 4 línguas):
- o email pedido no 1.º passo, para quê, e que se apaga aos 30 dias se não
  houver compra;
- o lembrete com consentimento e a prova guardada durante 3 anos;
- um comentário HTML com o parágrafo da rota (b), para acrescentar se o
  interruptor for ligado (como o do ViewTracking).

## O que fica para o construtor

- Como o `OutboxGate` reconhece o aval de uma só corrida (casos 5 e 6),
  dentro das regras da secção 3.
- O nome e a forma exata das colunas, dos índices e da tabela de prova.
- Como se partem os componentes do `checkout.tsx` por passos e como se mostra
  o progresso (1-2-3).
- Onde vive hoje a recusa das ofertas para o caso 2 da família.
- Os testes: os testes atuais do `/finalizar` e do "Pagar" continuam verdes
  sem mudar o que verificam. Há testes novos para:
  - o 1.º passo: grava, respostas iguais, limites, sessão iniciada;
  - cada ramo da família, incluindo o interruptor ligado e desligado;
  - um só lembrete por compra;
  - o prazo de 30 dias do email;
  - o export e o apagar.

## Depois do deploy

- `migrate`: colunas em `carts` e a tabela `cart_reminder_consents`, só
  aditivas.
- Rever e publicar a política de privacidade antes de ligar a automação
  `abandoned_cart` para visitantes.
- O interruptor fica desligado até haver parecer jurídico.

## Decisões durante a execução

- R5: anular uma recusa no modo "opt-out" grava a ação `unrefused`; só a caixa de consentimento concede.
- R9: o rascunho do checkout (dados, passos alcançados) vive num store ao nível do módulo, para o Voltar do browser não perder dados.
- R11: um carrinho de visitante só sai como `reminder`, nunca como cliente nem marketing, porque o email não está provado; os carrinhos com conta têm prioridade no dedup.
- R12: o rodapé do lembrete diz que o email foi deixado ao finalizar uma compra e que é o único lembrete dessa compra; o dono pode querer outro texto.
- R13: um lembrete por compra vale entre as duas automações (carrinho e pagamento abandonado).
- R14: o apagamento RGPD não levanta o "não quero mais lembretes"; guarda-se só o hash, porque é uma oposição que continuamos a respeitar.
- R15: o 1.º passo grava a caixa que a página mostrou (`carts.reminder_mode`); só concede com a caixa de pedido dos dois lados e marcada, a caixa de recusa marcada é sempre recusa, e a rota (b) só vale para `reminder_mode = opt_out`.
- R16: um carrinho ou checkout de visitante sem família não gera corrida: o email não provado não fica em `automation_runs`.
- R17: se o 1.º passo não grava e o email é outro, o do carrinho perde o consentimento (e, com a caixa de recusa, fica recusado).
- R18: um erro que não é de validação no 1.º passo (429, 5xx, rede) segue para o 2.º passo sem gravar.
- 2026-12-15, depois do deploy: a caixa do 1.º passo passou a ser de novidades, ofertas e lembretes, a rota (b) e a caixa de ofertas do 3.º passo saíram, e o `carts.reminder_mode` ficou sem uso. Ver `2026-12-15-caixa-newsletter-checkout-design.md`.
