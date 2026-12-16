# Checkout em passos e lembrete do carrinho: notas de deploy

Ramo `feat/checkout-passos`. Desenho: `docs/superpowers/specs/2026-12-15-checkout-passos-lembrete-design.md`.

> **Atualização (ramo `feat/caixa-newsletter`):** a rota (b) e o seu interruptor saíram, e a caixa do 1.º passo passou a ser de novidades, ofertas e lembretes. O que está abaixo sobre a rota (b), o texto provisório da caixa e o rodapé do lembrete ficou para trás. O deploy desse ramo está na secção «Caixa de novidades, ofertas e lembretes (ramo `feat/caixa-newsletter`)», no fim.

## Resumo

Tudo nasce desligado. Nada é enviado por email até o dono ligar a automação do carrinho abandonado. O interruptor da rota (b) fica desligado.

## Integração

- Este ramo nasceu do ramo "entrega em mão em Gaia" (`feat/entrega-em-mao-gaia`). Tem de entrar junto com ele ou depois dele, nunca antes.
- Toca na zona do cookie do carrinho e da sessão, que o ramo "carrinho segue a conta" também toca. Integrar com cuidado e ler os conflitos, não os resolver às cegas.

## Passos, por ordem

0. **Antes do deploy: ver Marketing → Automações.** Se a automação `abandoned_cart` (Carrinho abandonado) estiver ligada, desligá-la **antes** do `migrate`. Só se volta a ligar no passo 3, depois de publicar a política de privacidade: ligada, a caixa do lembrete aparece logo no 1.º passo e os lembretes a visitantes começam a sair.
1. **`php artisan migrate`.** Só aditivo (prefixo `2026_12_16_*`): colunas novas em `carts` (`email`, `email_at`, `reminder_consent_id`, `reminder_mode`) e duas tabelas novas (`cart_reminder_consents` e `reminder_opt_outs`, a das recusas, só com hash). Não toca em dados existentes.
2. **Publicar a política de privacidade** (pt, es, en, fr) a partir de `docs/paginas-legais/legal-{pt,es,en,fr}.json` / `docs/paginas-legais-para-colar.html`. Só depois disto se liga a automação.
3. **Só então ligar (ou voltar a ligar) a automação `abandoned_cart`** (Marketing). É isto que faz a caixa do lembrete aparecer no 1.º passo e que deixa os lembretes sair.
4. **O interruptor "Lembrete a quem não recusou" (rota b) fica desligado** até haver parecer de um jurista. Só o dono o muda e pede a palavra-passe. Ligado, a caixa passa a ser de recusa ("Não quero um lembrete desta compra por email.") e é preciso acrescentar à política o parágrafo que está em comentário HTML em `docs/paginas-legais-rascunho.md` (a seguir ao comentário dos cookies), e regenerar e republicar nas 4 línguas.

## Agendamento e limpeza (já no código)

- `carts:forget-emails` corre todos os dias às 04:40 (está no `routes/console.php`). Esquece o email do carrinho 30 dias depois de dado, se não houve compra.
- `CartReminderConsent` está no `model:prune`: a prova do consentimento vive 3 anos (1095 dias).
- O carrinho continua a viver 60 dias (`shop.cart.days`).

## Textos que o dono ainda tem de escolher (provisórios)

- **Texto da caixa do 1.º passo.** Está o da proposta 1, "Se eu não terminar, enviem-me este carrinho por email.", com a nota "Um único email, só sobre esta compra. Não entras em nenhuma lista." As outras propostas estão no desenho, secção 6. **Se o texto mudar, subir `CartReminderConsent::TEXT_VERSION`** (hoje 1), porque cada prova guarda a versão do texto que a pessoa viu.
- **Rodapé do email de lembrete**, `emails.opt_out.reminder` (decisão R12): "Recebes este email porque deixaste este endereço ao finalizar uma compra na loja e ela ficou por terminar. É o único lembrete desta compra." mais o link "Não quero mais lembretes". Verdadeiro nas rotas (a) e (b). Se o dono quiser outro texto, mudar nas 4 línguas.

## Regras que o dono deve conhecer

- O "Não quero mais lembretes" guarda-se só como hash e sobrevive ao apagamento RGPD (decisão R14): é uma oposição que continuamos a respeitar, e a política di-lo em "Durante quanto tempo".
- Um visitante (sem conta) só recebe o lembrete como `reminder`, e só se marcou a caixa (rota a). Nunca como cliente nem marketing, porque o email que escreveu não está provado (R11).
- Um só lembrete por compra, mesmo entre o carrinho abandonado e o pagamento abandonado (R13), quando o primeiro email foi um `reminder` (o da caixa ou o do interruptor). Os emails de família `customer` a clientes com conta mantêm o comportamento de antes deste ramo.
- O 1.º passo grava a caixa que a pessoa viu (`carts.reminder_mode`, R15): só concede com a caixa de pedido mostrada, o servidor na mesma caixa e marcada; a caixa de recusa marcada é sempre recusa, mesmo que o interruptor tenha mudado entretanto. A rota (b) só vale para carrinhos cujo email foi dado com a caixa de recusa à vista: ligar o interruptor não mete na rota (b) quem deu o email antes.
- Um carrinho ou um checkout de visitante sem base legal (sem a caixa, sem o interruptor) não gera corrida nenhuma (R16): o email escrito não fica 24 meses em `automation_runs` e não tira o lembrete do carrinho da conta do dono desse email. O painel de automações deixa de contar estes casos em "no_base".
- Quando o 1.º passo não grava (um dos tetos, o dos códigos, a equipa) e o email escrito é outro, o email que estava no carrinho perde o consentimento, e com a caixa de recusa à vista fica recusado (R17).
- Um erro que não é de validação no 1.º passo (429, 5xx, sem rede) leva na mesma ao 2.º passo, sem gravar (R18): a venda nunca fica bloqueada, só se perde o lembrete.
- Com a medição de cliques ligada, os links dos lembretes (`reminder`) também são medidos, como os dos emails `customer` e `marketing`. O texto da política sobre a medição de cliques tem de os cobrir antes de se ligar a automação.
- No backoffice, o ecrã de Clientes ganhou o cartão "Pedido RGPD por email" (só o dono), para exportar ou apagar um email que só existe num carrinho.

## Comportamento anterior a este ramo (não foi introduzido aqui)

Um email de pagamento abandonado a um checkout de visitante, cujo email escrito pertence a um cliente já existente, usa a base de cliente (CUSTOMER). É anterior a este trabalho; o dono deve saber que existe. (Um checkout de visitante **sem** base nenhuma deixou de gerar corrida: R16.)

## Depois de ligar

- Fazer uma compra de teste com a caixa marcada, deixar o carrinho por terminar e confirmar que chega um só lembrete, com o rodapé e o link de recusa a funcionar.
- Confirmar no backoffice que o carrinho aparece com o email e o estado do lembrete.

Nota para quem já correu a migração `2026_12_16_000010` numa BD local antes do R15: a coluna `carts.reminder_mode` só existe se a migração voltar atrás e correr de novo. Em produção a migração já correu e não volta a correr; a coluna `carts.reminder_mode` fica lá, sem uso (ver a secção seguinte).

## Caixa de novidades, ofertas e lembretes (ramo `feat/caixa-newsletter`)

Desenho: `docs/superpowers/specs/2026-12-15-caixa-newsletter-checkout-design.md`. Plano: `docs/superpowers/plans/2026-12-15-caixa-newsletter-checkout.md`.

### O que muda

- O 1.º passo do finalizar fica só com o email e uma caixa opcional, por marcar: «Enviem-me novidades, ofertas e lembretes de compra por e-mail.» Aparece a visitantes e a clientes com sessão, mesmo que a automação `abandoned_cart` esteja desligada, porque também é a inscrição na newsletter.
- **Caixa marcada:**
  - o lembrete desse carrinho fica autorizado logo;
  - depois de pagar, o email da encomenda entra na newsletter com todos os temas, com a fonte `checkout`;
  - com a sessão iniciada e o email da conta igual ao da encomenda, a inscrição fica confirmada logo e a recusa de ofertas da conta levanta-se. Se a pessoa recusou as ofertas ou saiu da newsletter depois do "Pagar", essa escolha ganha: não se inscreve nem se levanta nada;
  - nos outros casos sai um email de confirmação depois do pagamento, e a newsletter só começa quando a pessoa confirmar.
- **Caixa por marcar:** não muda nada do que a pessoa já tinha.
- Sai a caixa «Não quero receber ofertas» do 3.º passo.
- Sai a rota (b): o interruptor «Lembrete a quem não recusou», a sua rota, o painel e o campo do MCP.

### Passos, por ordem

1. **Deploy do código e `php artisan migrate`.** A migração `2026_12_16_000020_add_consent_source_and_newsletter_opt_in` só acrescenta duas colunas nulas, `cart_reminder_consents.source` e `checkouts.newsletter_opt_in`. Não toca em dados existentes. A `2026_12_16_000010` já correu em produção e não volta a correr.
2. **Logo a seguir, atualizar a página de Privacidade** em Montra → Páginas, nas 4 línguas, e publicá-la. O texto novo está em `docs/paginas-legais/legal-{pt,es,en,fr}.json`, e o pt pronto a colar em `docs/paginas-legais-para-colar.html`. Pode deixar-se o rascunho preparado antes do deploy, mas só se publica depois: até lá, a página publicada diz «Não te inscreve em nenhuma lista nem em newsletters», que deixa de ser verdade com o deploy. Encurtar este intervalo.
3. **Ao mesmo tempo, atualizar os Termos** em Montra → Páginas, nas 4 línguas, e publicá-los. Só muda o segundo parágrafo de «Códigos de desconto»: a página publicada ainda diz «Podes recusar estes emails no checkout», e a caixa de recusa saiu. O texto novo está nos mesmos `docs/paginas-legais/legal-{pt,es,en,fr}.json` e, o pt, em `docs/paginas-legais-para-colar.html`.

### Notas

- **`carts.reminder_mode`** fica na BD, sem uso. Nada de migrações destrutivas. O código já não o lê, e o 1.º passo grava-o a `null`.
- **Setting `marketing.cart_reminder_without_consent`:** se existir na BD (o antigo interruptor da rota b), é ignorado, porque nada o lê. Não é preciso apagá-lo.
- **Recusas antigas** continuam a valer: a ação `withdrawn`, os `reminder_opt_outs` («Não quero mais lembretes», só em hash) e os `checkouts.marketing_opt_out = true` (a caixa antiga do 3.º passo).
- **Versão do texto:** `CartReminderConsent::TEXT_VERSION` passa a 2, e cada prova nova leva `source = 'checkout'`. Um visto vindo de uma página aberta antes do deploy (que ainda manda `reminder_mode`) grava a versão 1. A versão 1 só autoriza o lembrete do carrinho, nunca inscreve na newsletter e não faz a caixa nova aparecer marcada. Um visto na caixa de recusa da rota (b) (`reminder_mode = opt_out`) queria dizer «Não quero um lembrete»: conta como desmarcar e não grava consentimento. Se o texto da caixa mudar, subir a versão e rever `CheckoutSignup::MARKETING_TEXT_VERSION`.
- **Páginas antigas no «Pagar»:** o «Pagar» novo manda o estado da caixa (`newsletter`), que só pode estreitar o que ficou gravado no 1.º passo. Uma página antiga não o manda e nada estreita. Se uma página antiga ainda mandar a caixa «Não quero receber ofertas» marcada, com a sessão de cliente iniciada, a recusa passa para a conta (`marketing_opt_out_at`) e a compra não inscreve.
- **Checkouts antigos:** um checkout começado antes do deploy e pago depois (por exemplo, Multibanco) não inscreve ninguém, porque o seu `newsletter_opt_in` é `null`.
- **Base de clientes para ofertas:** quem marca a caixa fica com `checkouts.marketing_opt_out = false` e entra na base de clientes (oferta para voltar a comprar) quando a encomenda é paga, mesmo antes de confirmar a newsletter. Quem não marca não entra. A política descreve-o assim.
- **Rodapé do lembrete** (`emails.opt_out.reminder`, 4 línguas): passa a dizer que a pessoa, ao finalizar uma compra, marcou a caixa para receber lembretes de compra, e mantém o link «Não quero mais lembretes». É verdade tanto para uma prova da versão 1 (a caixa antiga, só do lembrete) como da 2.
- **Prazos iguais:** o email no carrinho fica 30 dias, a prova 3 anos, e o «Não quero mais lembretes» fica em hash.

### Depois do deploy

- **Compra de teste sem sessão, com a caixa marcada:** depois de pagar chega o email de confirmação da newsletter. Ao confirmar, a subscrição fica `confirmed`, com a fonte `checkout` e todos os temas.
- **Compra de teste com sessão e o email da conta, com a caixa marcada:** a subscrição fica confirmada logo, sem email de confirmação.
- **Compra de teste com a caixa por marcar:** nada muda na subscrição nem na conta.
