# Checkout em passos e lembrete do carrinho: notas de deploy

Ramo `feat/checkout-passos`. Desenho: `docs/superpowers/specs/2026-12-15-checkout-passos-lembrete-design.md`.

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

## Antes de ligar o interruptor "Lembrete a quem não recusou" (rota b)

Além do parecer jurídico, há quatro correções de código a fazer antes de ligar o interruptor. Nenhuma tem efeito com o interruptor desligado.

1. **Página do checkout** (`checkout.tsx`): quando o modo muda com a página aberta, repor o visto da caixa e gravar o modo no momento em que se marca. Hoje um "Não quero" marcado pode reaparecer marcado como "Quero".
2. **Falha no passo 1 em modo de recusa:** com R18, um 429/5xx no passo 1 avança sem gravar. Em modo de recusa, a recusa marcada perde-se. É preciso guardá-la ou repetir o pedido.
3. **Recusa recusada pelo limite de emails:** quando o limite de emails por carrinho recusa o próprio email do carrinho, `CartEmail::abandon` sai cedo e não grava a recusa. Gravar a recusa nesse caso também.
4. **Textos:** a descrição da automação "Carrinho abandonado" (`AbandonedCartAutomation::description()`) ainda diz "cliente com sessão iniciada". A nota do backoffice deve dizer que a rota (b) só apanha emails dados com a caixa de recusa à vista (R15). Falta também um teste da rota (b) para pagamentos de visitantes.

Nota para quem já correu a migração `2026_12_16_000010` numa BD local antes do R15: a coluna `carts.reminder_mode` só existe se a migração voltar atrás e correr de novo. Em produção a migração ainda não correu.
