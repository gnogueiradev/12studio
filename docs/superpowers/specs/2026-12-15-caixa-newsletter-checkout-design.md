# Uma caixa de novidades, ofertas e lembretes no finalizar

Data: 2026-12-15. Aprovado pelo dono na conversa: o pedido escrito e as respostas às três perguntas.

Parte de `2026-12-15-checkout-passos-lembrete-design.md`, que já está em produção (merge 2a67d32). Este documento só descreve o que muda.

## Porquê

O dono quer o passo de contacto do finalizar mais limpo, ao estilo do Shopify:
- só o campo do email e uma caixa;
- a caixa dá um consentimento verdadeiro de marketing (novidades, ofertas e lembretes), e não apenas um lembrete do carrinho.

O que já existe chega quase todo:
- a newsletter com dupla confirmação e temas (monthly, news, promos, reminders);
- a prova do consentimento ligada ao carrinho (`cart_reminder_consents`);
- o gate `ReminderPermission`;
- a deduplicação (R13);
- o "Não quero mais lembretes".

## Objetivos

- **Passo 1:** o campo do email, sem textos de ajuda por baixo, e uma caixa opcional, por marcar, com este texto:
  - pt: «Enviem-me novidades, ofertas e lembretes de compra por e-mail.»
  - es: «Enviadme novedades, ofertas y recordatorios de compra por email.»
  - en: «Email me news, offers and purchase reminders.»
  - fr: «Envoyez-moi des nouveautés, des offres et des rappels d'achat par e-mail.»

  Não leva texto por baixo. Avança-se marcada ou não. Aparece a visitantes e a clientes com sessão iniciada, mesmo a quem já está inscrito.
- **Prova do consentimento:** ao avançar, grava-se o email e o estado da caixa no carrinho (como hoje). A prova passa a ter também a origem, `source = 'checkout'` (coluna nova), e a versão do texto passa a 2.
- **Caixa marcada:**
  1. o lembrete deste carrinho fica autorizado logo (rota a, como hoje);
  2. **depois de pagar**, o email da encomenda entra na newsletter com todos os temas:
     - se a sessão estava iniciada e o email da conta é o da compra, fica confirmado logo (`subscribeVerified`) e levanta o `marketing_opt_out_at` da conta;
     - senão, sai o email de confirmação (`request`), e a newsletter (com as novidades e as ofertas dela) só começa depois de a pessoa confirmar. A oferta pessoal para voltar a comprar pode chegar sem essa confirmação: assenta no tique explícito mais a compra (Lei n.º 41/2004, art. 13.º-A n.º 3, produtos semelhantes), e cada email leva o link de recusa.

  A fonte da inscrição é `checkout`. O que conta é o estado da caixa no último passo 1, para que desmarcar depois de marcar seja respeitado.
- **Caixa por marcar:** não muda nada do que a pessoa já tinha (subscrição, temas, `marketing_opt_out_at` da conta). Esta compra não a põe na base de clientes para ofertas.
- **A caixa do passo 3 sai** («Não quero receber ofertas»). O `checkouts.marketing_opt_out` passa a ter três estados:
  - `false` com a caixa marcada (entra na base de clientes);
  - `null` por marcar (não escolheu, não entra);
  - `true` só nos checkouts antigos (recusa explícita, que continua a valer para sempre).
- **A rota (b) sai:**
  - o interruptor "Lembrete a quem não recusou" (`CartReminderSwitch`), a sua rota e o painel;
  - o campo do MCP;
  - o modo `opt_out` da caixa e o seu código (`refuse`/`unrefuse` no passo 1, a regra (b) do `ReminderPermission`).

  A coluna `carts.reminder_mode` fica na BD, sem uso (nada de migrações destrutivas). As recusas antigas (`withdrawn`, `ReminderOptOut`) continuam a ser respeitadas.
- **Rodapé do lembrete:** passa a dizer que a pessoa pediu novidades, ofertas e lembretes ao finalizar uma compra, e mantém o link «Não quero mais lembretes». A newsletter já tem o seu próprio link para sair.
- **Página da compra:** a caixa "Quero a newsletter" não aparece a quem marcou a caixa nessa compra, porque a confirmação já saiu.
- **Política de privacidade** (rascunho no repo e página na montra): passa a dizer que a caixa inscreve na newsletter, com confirmação por email para visitantes depois da compra, e autoriza o lembrete do carrinho. Sai a frase «não te inscreve em nenhuma lista». Os prazos não mudam.

## Não objetivos

- Mudar a newsletter, os seus temas ou os seus emails.
- Apagar dados ou colunas.
- Mudar a página de preferências.

## Restrições

- A BD tem dados em produção: a migração é nova e só acrescenta, porque a `2026_12_16_000010` já correu em produção.
- O preenchimento do email nunca vale como consentimento.
- Um email não provado nunca levanta recusas (R2).
- Nada de pedidos ao servidor que bloqueiem a venda (R18).

## Abordagens

1. **Reutilizar o consentimento do carrinho e a newsletter, inscrever no pagamento.** (Escolhida.) Um só ponto, o pagamento, decide a inscrição a partir da última escolha. Usa `request`/`subscribeVerified`, que já existem.
2. Inscrever logo no passo 1. Foi rejeitada pelo dono: não quer emails a meio da compra, e quem não compra fica só com o lembrete.
3. Inscrever sem confirmação, como o Shopify. Rejeitada: quem escrevesse o email de outra pessoa inscrevia-a.

## Fica com o construtor

- O sítio exato do gancho do pagamento (`StripeEvents`, também no Multibanco pago mais tarde).
- Como ligar a encomenda ao carrinho e à prova.
- Os nomes internos.
