# Entrar com o Google e newsletter mensal — desenho

Data: 2026-11-19. Segue-se às contas de cliente
(`2026-11-19-contas-de-cliente-design.md`), que já estão no `main`: a entrada
por link no email, a conta em `/conta` e as ofertas automáticas para voltar a
comprar.

## Para quê

O dono quer melhorar a entrada e o registo dos clientes e poder mandar
marketing. Em concreto, pediu duas coisas:

1. **Entrar com uma conta social.** Hoje só se entra com um link no email.
   Um botão "Continuar com o Google" tira um passo (abrir o email) a quem
   prefere assim.
2. **Uma newsletter**: novidades e promoções, só para quem aceitou, uma vez por
   mês, escrita e enviada a partir do backoffice.

As duas peças tocam no mesmo sítio: a página `/entrar` passa a ter o botão do
Google e a caixa para aceitar a newsletter.

## O que o dono decidiu

- Entrar com conta social, a começar pelo Google.
- A newsletter tem novidades e promoções, vai só a quem aceitou e sai uma vez
  por mês.
- Escreve-se e envia-se **dentro do backoffice** (abordagem A, abaixo), não
  numa ferramenta externa.
- O serviço de email de produção **fica em aberto**: o desenho não pode
  depender de nenhum fornecedor em particular.

## Fora de âmbito

- **Apple e Facebook.** A Apple obriga a uma conta de programador paga (cerca
  de 99 €/ano) e devolve muitas vezes um email escondido, que não se liga às
  compras antigas. O Facebook pede uma revisão da app à Meta. Ficam para mais
  tarde, se fizerem falta; o desenho do Google não lhes fecha a porta.
- **Estatísticas de aberturas e cliques.** Exigiam um píxel de rastreio e links
  reescritos, que são, eles próprios, dados pessoais a explicar na política de
  privacidade. Conta-se só quantos emails saíram e quantos falharam.
- **Tratamento de devoluções (bounces) e queixas.** Depende do serviço de email
  que se escolher; fica para quando houver um.
- **Newsletter noutras línguas.** Sai em português, como os outros emails da
  loja.
- **Formulário de inscrição no rodapé da montra** para quem não tem conta nem
  comprou. Pode vir depois, com a mesma confirmação por email da parte 2.
- **Agendar envios.** Envia-se quando o dono carrega em "Enviar".
- **Segmentar** (só quem comprou, só uma língua…). Todos os inscritos recebem a
  mesma newsletter.
- Mudanças ao login da equipa (`/login`), que continua com password, 2FA e
  passkeys.

## Anti-objetivos

Falha, mesmo que funcione, se:

- alguém recebe a newsletter sem nunca ter dito que sim, ou depois de ter dito
  que não;
- entrar com o Google dá acesso a uma conta que não é da pessoa (por exemplo,
  a conta de um email que o Google não verificou), ou a uma conta da equipa;
- um envio falhado a meio manda o mesmo email duas vezes à mesma pessoa, ou
  perde quem ficou por enviar;
- sair da newsletter obriga a entrar na conta, ou leva mais do que um clique;
- os emails da newsletter, ou o seu registo, chegam ao Discord com dados de
  clientes (regra da casa desde fa15b66).

## Base legal da newsletter

A newsletter é marketing para quem pode nunca ter comprado, por isso **não**
cabe na exceção da Lei 41/2004 que cobre as ofertas automáticas (produtos
análogos, a clientes, com direito a recusar). Precisa de consentimento prévio,
livre e explícito (RGPD, art. 7.º, e Lei 41/2004, art. 13.º-A):

- **Uma caixa por marcar**, com o texto "Quero receber novidades e promoções da
  12studio por email (1 por mês)". Nunca vem marcada.
- **Prova do consentimento.** Cada inscrição guarda de onde veio, quando a
  pessoa aceitou, quando confirmou o email e a versão do texto que viu.
- **O email tem de ser da pessoa.** Quando a loja ainda não provou o email
  (quem aceita a partir da página da compra, ou quem se inscreveu na página
  "em breve"), sai primeiro um email de confirmação, e a inscrição só conta
  depois do clique (confirmação dupla). Quando o email já está provado, porque
  a pessoa acabou de entrar pelo link ou pelo Google, a inscrição conta logo.
- **Sair** é gratuito e leva um clique, a partir de cada newsletter, sem sessão
  iniciada (link assinado, com `List-Unsubscribe` e `List-Unsubscribe-Post`,
  RFC 8058), e também na área de conta.
- **Distinta das ofertas automáticas.** Dizer que não à newsletter não muda as
  ofertas, e vice-versa: são duas escolhas com regras próprias.

A política de privacidade (`docs/paginas-legais-rascunho.md`) tem de falar da
newsletter e da entrada com o Google antes de estas ligarem em produção.

## Parte 1 — Entrar com o Google

### Do lado do cliente

A página `/entrar` passa a ter, por esta ordem:

```
Entrar na tua conta
[ ] Quero receber novidades e promoções da 12studio por email (1 por mês)
[ Continuar com o Google ]
──────── ou ────────
Email [______________]  [ Enviar-me o link ]
```

- **A caixa desta página só vale para o Google.** Fica agarrada ao botão do
  Google porque só quem controla a conta Google pode concluir esse caminho.
- **No link por email, a caixa não viaja.** Qualquer pessoa pode escrever o
  email de outra em `/entrar`. Se a caixa fosse com o link, o dono do email
  ficava inscrito sem nunca a ter visto. Por isso a página de confirmação do
  link (`store/account/confirm`, "Vais entrar como …") tem a sua própria caixa
  por marcar, mesmo antes do botão "Entrar". Quem decide é quem abriu o email.
- O botão do Google só aparece se as chaves do Google estiverem configuradas.
  Sem elas, a página fica como está hoje.
- Como hoje, `/entrar` só existe com as compras ligadas (`shop.open`).

### O fluxo

1. "Continuar com o Google" é um formulário (POST) para `/entrar/google`. Leva
   a caixa da newsletter, que fica na sessão, junto com o idioma da página e o
   endereço para onde voltar (a conta, ou o checkout se a pessoa veio de lá).
   Depois redireciona para o Google.
2. O Google volta a um endereço fixo, sem idioma: `/entrar/google/retorno`.
   É um só endereço para registar na consola do Google. O idioma vem da
   sessão. O `state` do Socialite protege este passo contra pedidos forjados.
3. A loja decide a conta (regras abaixo), inicia a sessão na guarda `customer`
   com "lembrar-me" (60 dias, como o link) e regenera a sessão.
4. Se a caixa vinha marcada, a inscrição fica logo confirmada (o Google provou
   o email).
5. A pessoa volta à página de onde veio, no idioma dela.

**Voltar à página de onde se veio vale para os dois caminhos.** Hoje o link
leva sempre a `/conta`. Passa a guardar o caminho de volta (só caminhos locais
da montra, validados) na linha do token, porque o link pode abrir-se noutro
aparelho. O Google guarda-o na sessão. Sem caminho, ambos vão para `/conta`.

Se a pessoa cancelar no Google, ou se o Google devolver um erro, volta a
`/entrar` com "Não foi possível entrar com o Google. Tenta outra vez ou usa o
link por email."

### Que conta é

- **Só com email verificado.** Se o Google não disser que o email está
  verificado (`email_verified`), não se entra.
- **Primeiro pelo identificador do Google.** Uma coluna nova,
  `users.google_id` (anulável e única, migração aditiva), guarda o `sub` do
  Google. Se já houver uma conta com esse `google_id`, entra-se nela, mesmo que
  o email no Google tenha mudado entretanto. O email da conta não muda.
- **Depois pelo email** (em minúsculas, como no resto das contas). Se houver um
  cliente com esse email, a conta passa a ter o `google_id` e entra-se nela.
- **Sem conta, cria-se uma**, com o nome que o Google der. Conta como a
  primeira prova do email, tal como o primeiro link: liga as encomendas antigas
  com o mesmo email e sem cliente, e dispara `Registered`, que dá os 5 € de
  boas-vindas a quem nunca comprou. Esta lógica já existe em
  `CustomerLoginLinks::enter`. Passa a viver num sítio só, usado pelos dois
  caminhos, para não divergir.
- **A mesma prova para uma conta existente por verificar.** Uma conta-sombra
  (criada numa compra, com `email_verified_at` vazio) que entra pela primeira
  vez com o Google recebe a mesma prova do email, com as mesmas consequências.
- **Nunca equipa, nunca desativadas, nunca ambíguas.** Um email da equipa, uma
  conta desativada ou um email que bate em duas contas não entra. A mensagem é
  a mesma de qualquer falha, para não revelar que o email existe.

### Configuração e infraestrutura

- O pacote é o `laravel/socialite`, o oficial. Instala-se com
  `composer require laravel/socialite`, **sem** `-W`. O Laravel está preso na
  13.34 (`composer update` parte o tsc e o PHPStan); se o Socialite exigir
  outra versão do Laravel, para-se e fala-se com o dono.
- As chaves vêm do `.env`: `GOOGLE_CLIENT_ID` e `GOOGLE_CLIENT_SECRET`
  (`config/services.php`). O endereço de retorno monta-se a partir do
  `APP_URL`, nunca do pedido.
- O retorno leva o `code` do Google no endereço. Já fica fora do access log:
  `/entrar/google/retorno` cai na location
  `^/([a-z][a-z]/)?(entrar|ofertas/sair)/` de `docker/nginx-performance.conf`.
- O POST para `/entrar/google` tem limite de pedidos, como o envio do link.

## Parte 2 — Quem aceitou a newsletter

### Os dados

Uma tabela nova, `newsletter_subscriptions` (migração aditiva):

- `email` em minúsculas, único;
- `user_id`, anulável, liga à conta quando há uma (`nullOnDelete`);
- `status`: `pending` (à espera da confirmação), `confirmed` ou
  `unsubscribed`;
- `source`: `login_link`, `google`, `purchase`, `account` ou `waitlist`;
- `consent_version`, a versão do texto da caixa que a pessoa viu (uma
  constante no código, que sobe quando o texto muda);
- `confirmation_token_hash`, `confirmation_sent_at`, `confirmed_at`,
  `unsubscribed_at`, e os timestamps.

Não se guarda IP nem user-agent, pelo mesmo motivo que a página "em breve" já
não os guarda: a fonte e as datas chegam para provar o consentimento.

### Onde se aceita

| Onde | Email provado? | Fica |
|---|---|---|
| `/entrar`, pelo link no email | sim, ao abrir o link | `confirmed` |
| `/entrar`, pelo Google | sim | `confirmed` |
| Página da compra, depois de pagar | não | `pending` + email de confirmação |
| Área de conta (`/conta`), um interruptor | sim | `confirmed` |
| Página "em breve" (`notify_subscriptions`), por convite | não | `pending` + email de confirmação |

- **Pelo link no email**, a caixa está na página de confirmação do link. A
  inscrição nasce quando a pessoa entra com ela marcada.
- **Na página da compra** aparece um bloco "Queres receber novidades e
  promoções (1 email por mês)?", com um botão, ao lado do "Guarda os teus
  dados para a próxima". Usa o email da encomenda.
  - **O checkout não leva uma segunda caixa.** Já tem "Não quero receber
    ofertas", onde marcar é recusar. Uma caixa ao lado em que marcar é aceitar
    seria fácil de confundir.
- **Na área de conta**, o bloco de ofertas passa a ter dois interruptores:
  "Ofertas para voltar a comprar" e "Newsletter mensal".
- **A página "em breve"** prometeu avisar quando a loja abrisse, não uma
  newsletter. Um comando, `newsletter:invite-waitlist`, que o dono corre uma
  vez, manda a esses emails um só convite: "A loja abriu. Queres receber
  novidades e promoções?", com um botão de confirmação. Quem não clicar não
  recebe nada.
  - O convite fica marcado numa coluna nova, `notify_subscriptions.invited_at`
    (anulável, migração aditiva). Não fica na inscrição pendente, porque essa
    é apagada aos 30 dias e um segundo convite voltaria a sair.
  - O comando não volta a convidar quem já foi convidado, nem quem já está
    inscrito ou saiu.

### Confirmar e sair

- O email de confirmação leva um link com um token aleatório, de que só se
  guarda o sha256, como no login. Vale 7 dias.
- Abrir o link mostra uma página com um botão "Confirmar" (POST), para que os
  scanners de links do email não confirmem por engano.
- Inscrições `pending` com mais de 30 dias são apagadas.
- Pedir outra vez a inscrição de um email `pending` reenvia a confirmação, com
  limite de pedidos por email e por IP.
- Sair: `/newsletter/sair/{subscription}` com URL assinado (`signed:relative`),
  com uma página e um POST de um clique, como `ofertas/sair`. Sem sessão. O
  POST entra na lista de exceções de CSRF de `bootstrap/app.php`, ao lado de
  `ofertas/sair/*`, porque o pedido de um clique (RFC 8058) chega do cliente de
  email sem token.
- Quem saiu só volta a entrar por uma ação explícita: a caixa ou o
  interruptor. Nunca por um envio, nem por uma confirmação antiga.
- Os endereços de confirmar e sair levam segredos. Entram na mesma location
  sem access log do nginx, com o teste de guarda de
  `tests/Unit/NginxVhostConfigTest.php` atualizado.

## Parte 3 — Escrever e enviar

### O ecrã "Newsletter" no backoffice

Só para o dono e os administradores, não para a produção.

- **A lista**: rascunhos e enviadas, com a data e os números de cada uma
  (destinatários, enviados, falhados). Mostra quantos inscritos confirmados há
  agora.
- **O editor**, em secções que se empilham:
  - título;
  - texto (rich text, purificado como o do construtor de páginas);
  - imagem, da biblioteca de imagens da montra;
  - botão, com texto e link para uma página da montra;
  - produtos: até 6, escolhidos do catálogo.
- Mais o assunto e o pré-cabeçalho (o texto que aparece a seguir ao assunto
  na caixa de entrada).
- **Os produtos** mostram-se com foto, nome, preço e link. Um produto que já não
  está à venda quando se carrega em "Enviar" sai da newsletter, sem a partir.
- **Pré-visualizar** mostra o email tal como sai.
- **"Enviar um teste para mim"** manda-o ao email de quem está no backoffice, a
  qualquer momento, sem contar como envio.
- **"Enviar"** pede confirmação com o número exato de destinatários. Se houve
  um envio há menos de 25 dias, avisa: "A caixa promete 1 email por mês; a
  última saiu há X dias." Pede uma segunda confirmação, mas não bloqueia.

### O email

- Segue o mesmo layout dos emails da loja.
- No fim:
  - porque está a receber ("Recebes isto porque aceitaste a newsletter da
    12studio");
  - o link para sair;
  - a identificação da loja, tirada das definições de contactos e marca.
- Cabeçalhos `List-Unsubscribe` e `List-Unsubscribe-Post`.

### O envio

- **O conteúdo fica fixo** quando se carrega em "Enviar". O email é montado uma
  vez (HTML e texto, com os produtos e preços desse instante) e guardado na
  newsletter, que deixa de se poder editar. Todos recebem o mesmo, mesmo que o
  envio demore horas. Só o link de saída muda de pessoa para pessoa.
- **A lista de destinatários também fica fixa** nesse momento: uma linha em
  `newsletter_deliveries` (`newsletter_id`, `subscription_id`, `status`,
  `attempts`, `sent_at`) por cada inscrição `confirmed` nesse instante. É única
  por (newsletter, inscrição).
- **Fila e ritmo.** Os emails saem pela fila, a um ritmo configurável
  (`config/newsletter.php`, `per_minute`), porque o serviço de email ainda não
  está escolhido e um SMTP pequeno tem limites por hora e por dia.
- **Antes de cada email**, confirma-se que a inscrição continua `confirmed`.
  Quem saiu entretanto é saltado.
- **Antes um email perdido do que um repetido.** Entre o envio ao servidor de
  email e a escrita do estado há sempre uma janela em que um crash deixa a
  dúvida. Numa newsletter, receber duas vezes incomoda mais do que perder uma.
  Por isso cada email segue estes estados:
  - `queued`: à espera;
  - `sending`: reservado de forma atómica (update `where status = queued`)
    imediatamente antes de ir ao servidor;
  - `sent`: o servidor aceitou;
  - `failed`: falhou de vez;
  - `unknown`: uma linha que ficou em `sending` mais de 15 minutos (um crash a
    meio). Nunca se reenvia sozinha.
  Um envio interrompido retoma das linhas em `queued`.
- **Falhas temporárias e definitivas.**
  - Uma recusa temporária do servidor (4xx, ligação recusada, limite por hora
    de um SMTP pequeno) volta a `queued` e tenta mais tarde, até 5 tentativas.
  - Uma recusa definitiva (5xx) fica em `failed`.
  - No fim, o ecrã mostra os falhados e um botão "Tentar outra vez os
    falhados", que só repõe as linhas `failed`, nunca as `unknown`.
- **Nada de clientes nos registos nem no Discord.** O job de envio apanha ele
  próprio todas as exceções e corre com uma só tentativa (`tries = 1`). Assim
  nenhuma exceção chega ao `SystemAlerts::exception` nem ao `jobFailed`, que
  levariam ao Discord a mensagem do servidor (que muitas vezes traz o email do
  destinatário), e o worker (`--tries=3`) nunca repete um job que já enviou.
  No registo fica a classe do erro e o código SMTP, sem o email nem a
  mensagem.
- **Uma de cada vez.** Só pode haver uma newsletter a enviar.
- **Aviso no fim.** Um aviso de sistema no Discord: "Newsletter «assunto»:
  N enviados, M falhados", sem dados de clientes.

## Abordagens consideradas

- **A. Tudo dentro do backoffice (escolhida).** O dono escreve e envia na loja,
  e os emails saem pelo mesmo caminho dos outros. Funciona com qualquer
  serviço de email e não espalha os dados dos clientes por outro fornecedor.
  - Custo: não há estatísticas de aberturas e cliques.
  - Custo: a entrega depende do serviço de email que vier a ser escolhido.
- **B. A loja recolhe, uma ferramenta de newsletters envia (Brevo,
  Mailchimp).** Dá o editor, as estatísticas e a boa entrega já feitos.
  - Obrigava a escolher já o serviço, e o dono quer deixá-lo em aberto.
  - Punha os clientes noutro fornecedor.
  - Obrigava a manter as saídas sincronizadas nos dois lados.
  - Continua possível mais tarde: os consentimentos ficam na loja.
- **C. Exportar um CSV por mês para uma ferramenta.** Afastada: com um passo à
  mão, é fácil enviar a quem já saiu.

Para entrar com uma conta social só havia uma forma sensata: o Socialite, o
pacote oficial do Laravel.

## Decisões minhas (o dono pode mudar)

- **A caixa da newsletter fica junto de quem prova o email.** Em `/entrar`
  acompanha o botão do Google. No link por email aparece na página de
  confirmação, para que ninguém inscreva o email de outra pessoa.
- **Os dois caminhos voltam à página de onde a pessoa veio**, por exemplo ao
  checkout. Sem caminho, vão para `/conta`.
- **O envio prefere perder um email a repeti-lo.** Há o estado `unknown` e um
  botão para tentar outra vez só os falhados.
- **O conteúdo da newsletter fica fixo ao carregar em "Enviar"**, com os
  produtos e os preços desse instante.
- **O convite da página "em breve" marca-se em
  `notify_subscriptions.invited_at`.**
- **A newsletter fica fora do checkout.** Aparece na página da compra, para não
  ficar ao lado da caixa "Não quero receber ofertas", que funciona ao
  contrário.
- **A página "em breve" recebe um convite**, uma só vez, em vez de os seus
  emails passarem automaticamente a inscritos.
- **Contar envios em vez de aberturas.** Não há píxel nem links reescritos.
- **25 dias entre envios** dão um aviso, não um bloqueio.
- **Confirmações duram 7 dias** e as inscrições pendentes são apagadas aos
  30 dias.
- **Um `google_id` em `users`** em vez de uma tabela de contas sociais. Chega
  para um só fornecedor. Se a Apple vier, passa a uma tabela própria.

## Deixado a quem constrói

- O ritmo de envio por omissão (`per_minute`).
- Os nomes das classes, das rotas e dos ficheiros, seguindo as convenções do
  projeto.
- O layout exato do editor da newsletter e do email.
- Os textos em inglês, espanhol e francês das páginas da montra (a newsletter
  em si é só em português).
- O limite de pedidos de cada endpoint novo.

## Ordem de construção

1. **Inscrições:** a tabela, a confirmação, a saída, o interruptor na conta e o
   bloco na página da compra. É a base das outras partes.
2. **Entrar com o Google**, com a caixa da newsletter em `/entrar` para os dois
   caminhos.
3. **O ecrã Newsletter e o envio.**
4. **O convite à lista da página "em breve".**

## Passos do dono antes de ligar

- **Google Cloud:**
  - criar um cliente OAuth na consola do Google Cloud;
  - preencher o ecrã de consentimento com o nome da loja, o logótipo e os
    links para a privacidade e os termos;
  - registar `https://<domínio>/entrar/google/retorno` como endereço de
    retorno;
  - pôr `GOOGLE_CLIENT_ID` e `GOOGLE_CLIENT_SECRET` no `.env` de produção.
- **Serviço de email:** escolhê-lo antes da primeira newsletter, com SPF e
  DKIM. Acertar `per_minute` com os limites dele.
- **Páginas legais:** atualizar a política de privacidade com o Google como
  forma de entrar e com a newsletter.
