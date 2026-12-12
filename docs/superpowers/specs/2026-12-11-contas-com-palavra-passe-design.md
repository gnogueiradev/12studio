# Contas de cliente com palavra-passe — desenho

Data: 2026-12-11. Substitui a "entrada por link, sem password" do desenho de
2026-11-19 (`2026-11-19-contas-de-cliente-design.md`).

## Decisões do dono

- Entra-se com **email + palavra-passe**. O link por email deixa de ser forma
  de entrar: fica só para "Esqueci-me da palavra-passe" e para quem já é
  cliente (ou comprou sem conta) definir a primeira.
- Criar conta envia um **email de confirmação**. A conta **só funciona depois
  de confirmar**: antes disso não se entra.
- O "Continuar com o Google" fica como está.

## Fluxos

### Criar conta — `GET/POST /criar-conta`

Nome, email, palavra-passe (com confirmação, regras do `Password::defaults()`)
e a caixa da newsletter (nunca marcada). A resposta é **sempre a mesma**
("enviámos-te um email para confirmar"), haja conta ou não:

| Quem é o email (`CustomerDirectory::loginOwner`) | O que acontece |
|---|---|
| Ninguém (`null`) ou cliente-sombra por confirmar | Fica um **registo pendente** (`customer_registrations`) e sai o email "Confirma a tua conta" (vale 24 h). Os pendentes anteriores desse email morrem. |
| Cliente já confirmado (link, Google, registo) | Sai o email "Já tens conta": entra ou define nova palavra-passe. Nada muda na conta. |
| Equipa, conta desativada, email ambíguo (`false`) | Não sai nada. |

**A palavra-passe escolhida não vai para a conta antes da confirmação.** Fica
em hash no registo pendente. Se fosse logo para um cliente-sombra, quem
registasse o email de outra pessoa ficava com a palavra-passe da conta dela
assim que ela carregasse num email "confirma a tua conta" que não pediu.

### Ativar — `GET /criar-conta/{token}`, `POST /criar-conta/{token}/ativar`

O GET só mostra a página (os leitores de email abrem os links sozinhos). A
página pede **a palavra-passe escolhida no registo**: só quem criou o registo a
sabe, e quem recebe um email que não pediu não consegue ativar nada. Errada,
o link não se gasta (limite `login-link-enter`).

Certa, numa transação: o link gasta-se (atómico), a conta é criada ou o
cliente-sombra recebe a palavra-passe (e o nome, se ainda não tinha), o
`remember_token` roda, e `proveEmail` marca o email (liga as encomendas
antigas e, na primeira prova, o `Registered` dá os 5 € de boas-vindas). A
newsletter só se liga aqui, com o email provado. Entra logo e vai para
`return_to` ou `/conta`.

### Entrar — `GET/POST /entrar`

Email + palavra-passe + "Manter a sessão iniciada". Só entram clientes
confirmados (`loginOwner` devolve um `User` com `email_verified_at`). A
mensagem de erro é sempre a mesma; sem conta, faz-se um `Hash::check` de
fachada para o tempo de resposta não dizer quem tem conta.

Se o email tem um registo pendente e a palavra-passe é a desse registo, a
mensagem passa a "Ainda não confirmaste o email", com um botão para reenviar
(`POST /criar-conta/reenviar`, resposta sempre igual, limite `customer-login`).
Só o sabe quem escreveu a palavra-passe certa.

Limite novo `customer-password`: 5 por minuto por email + IP, 20 por hora por
email, como o `login` da equipa.

### Esqueci-me / definir palavra-passe — `GET /entrar/recuperar`

É o link por email que já existia (`CustomerLoginLinks`, 20 minutos, uso
único, hash sha256, verificação "outro browser"). Muda:

- só sai para **contas de cliente que já existem** (incluindo as sombra);
  um email sem conta não recebe nada (quem chama responde sempre o mesmo);
- a página do link (`/entrar/{token}`) pede a nova palavra-passe (com
  confirmação); o POST grava-a, roda o `remember_token`, prova o email e entra;
- o email passa a dizer "Define a tua palavra-passe".

### A conta — `PATCH /conta/palavra-passe`

"Alterar a palavra-passe": a atual + a nova (com confirmação). Quem não sabe
a atual (entrou sempre com o Google, ou era sombra) usa o "Esqueci-me".

## Dados

Migração **aditiva**: tabela nova `customer_registrations` (email, nome, hash
da palavra-passe, hash do token, newsletter, idioma, `return_to`,
`expires_at`, `used_at`). `Prunable` como os tokens de entrada (usada ou
expirada há mais de um dia, sai). O `AccountErasure` também a apaga.

Nada muda em `users`.

## Fora deste trabalho

- O checkout continua a criar clientes-sombra; quem quiser conta define a
  palavra-passe pelo "Esqueci-me" ou cria conta com o mesmo email.
- 2FA para clientes.

## Revisão de segurança (2026-12-12)

- **Sessões**: o `AuthenticateSession` do Laravel só olha para a guarda por
  omissão (`web`). A sessão de cliente fica marcada com um HMAC da
  palavra-passe ao entrar (`CustomerSession`), e o `EndStaleCustomerSession`
  (em todos os pedidos web) tira-a quando a palavra-passe mudou noutro sítio.
  Sessões sem marca (de antes do deploy, ou que voltaram pelo cookie "manter a
  sessão") são marcadas no primeiro pedido.
- **Tempo de resposta**: o "Entrar" faz sempre um bcrypt (um hash de engodo,
  `DecoyHash`, quando não há conta ou é uma conta-sombra), e o "Criar conta"
  faz o `Hash::make` antes de decidir o caminho.
- **Restos**: escolher uma palavra-passe (link, conta, confirmação) acaba com
  os links de "Esqueci-me" e os registos por confirmar desse email. Um registo
  nunca muda a palavra-passe de uma conta já provada.
- "Manter a sessão" só quando a pessoa o escolhe: o link e a confirmação não o
  ligam, e mudar a palavra-passe na conta mantém o que estava.
- Mudar a palavra-passe na conta tem limite por conta (10 por hora), além do IP.
- `?voltar=/criar-conta` deixa de ser aceite.
- Fica como está (de propósito): os limites por caixa de correio contam todos
  os pedidos, e quem quiser pode gastá-los para incomodar uma pessoa. Sem
  eles, adivinhava-se a palavra-passe de qualquer email a partir de muitos IPs.

## Depois do deploy

1. `php artisan migrate` (tabela nova, aditiva).
2. Acrescentar `criar-conta/` à location sem access log do
   `docker/nginx-performance.conf` (já feito no ramo) e correr `nginx -t`.
3. Quem criou conta pelo link no dia do deploy recebe um link de 7 dias para
   escolher a palavra-passe (decisão do dono, 2026-12-12). Primeiro contar,
   depois enviar:

   ```
   php artisan customers:password-setup-links --since=2026-12-12
   php artisan customers:password-setup-links --since=2026-12-12 --send
   ```

   Ficam de fora quem entra pelo Google, quem já se registou com
   palavra-passe e quem já tem um destes links por usar (correr duas vezes não
   manda dois). Os clientes mais antigos usam "Esqueci-me da palavra-passe".
