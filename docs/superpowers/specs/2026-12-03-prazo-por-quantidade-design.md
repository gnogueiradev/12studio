# Prazo de entrega por quantidade — design (curto)

Data: 2026-12-03 · Tamanho: alteração pequena a média

## Porquê

A montra promete o mesmo prazo ("1 a 3 dias úteis") para 1 peça e para 10. Na
realidade, até encher um prato da impressora o prazo é o mesmo; quando passa para um
segundo prato, cresce. O dono quer um prazo que acompanhe a quantidade e o que cabe
num prato.

## Como está hoje

- `ProductDetail::leadDays($product, $availability)`: pronto a enviar → `[1, 2]`
  (`READY_DAYS`); por encomenda → `[production_time_days, production_time_days + 2]`;
  sem dias declarados → `null`.
- Chamado em três sítios: a página do produto (`ProductDetail`), cada linha do
  carrinho (`CartQuoter::line`) e a página da compra (`PurchaseController::leadDays`,
  o mais longo entre as linhas).
- Cada variante já tem `printing_time_minutes`, **por peça** (confirmado pelo dono),
  editado por tamanho na aba "Produção" do produto (`UpdateVariantProductionRequest`).
- Uma linha que pede mais do que o stock passa **toda** a ser feita por encomenda.
- A loja tem uma impressora (Bambu Lab A1); os produtos ativos são todos por encomenda.

## Objetivos

- O prazo por encomenda cresce com o número de pratos que a quantidade ocupa.
- Página do produto (a mudar com o seletor de quantidade), carrinho (por linha) e
  página da compra (encomenda inteira) usam a mesma conta e nunca se contradizem.

## Fora do âmbito

- O prazo de processamento da Etsy (fixo por perfil de envio).
- Pronto a enviar: continua `[1, 2]`.
- Planear a fila real da impressora (encomendas de outros clientes já em produção).

## Anti-objetivos

- Prometer menos do que hoje: sem dados (peças por prato ou minutos por peça), o
  prazo fica exatamente como hoje.
- Contas diferentes no PHP e no TypeScript.

## Caminhos considerados

1. **Arrumar pratos em dias de capacidade fixa** — escolhido. Um prato não se parte;
   o salto acontece quando a quantidade passa para o prato seguinte, como o dono descreveu.
2. Dividir as horas totais pela capacidade — mais simples, mas finge meio prato hoje e
   meio amanhã, e esconde o salto.
3. "Cada prato a mais soma 1 dia" — ignora o tamanho do prato (6 pratos de porta-chaves
   cabem num dia).

## Desenho

- **Dado novo:** `variants.pieces_per_plate` (unsigned smallint, nullable). Migração
  aditiva, sem tocar nos dados existentes. Editado por tamanho na aba "Produção" (como os
  minutos), no formulário da variante, e nas ferramentas MCP `variant_create` /
  `variant_update`.
- **Capacidade:** setting `production.print_hours_per_day`, por omissão **10**, editável
  em Definições → Preços e produção (1 a 24).
- **A conta (um serviço só):**
  1. Por linha por encomenda: pratos = ⌈qtd ÷ peças por prato⌉; cada prato dura
     peças por prato × minutos por peça (o último prato com as peças que sobram).
  2. Arrumam-se os pratos, por ordem, em dias de `print_hours_per_day` horas: se o prato
     não cabe no que sobra do dia, vai para o dia seguinte; um prato maior que um dia
     ocupa ⌈horas ÷ capacidade⌉ dias.
  3. Dias ocupados `d` (≥ 1). Prazo = `[base + d − 1, base + d + 1]`, com
     `base = production_time_days` (o maior entre as linhas, na compra).
  - Linha sem peças por prato, sem minutos, ou produto sem `production_time_days` →
    essa linha conta como hoje (não acrescenta dias). Nenhuma linha com dados → igual a hoje.
- **Página do produto:** o servidor manda, por variante, o prazo para cada quantidade
  de 1 até `shop.cart.max_qty` (20); o seletor só escolhe da tabela. Nada de conta no TS.
- **Carrinho:** cada linha com a sua conta. **Página da compra:** todos os pratos das
  linhas por encomenda arrumados juntos.

## Decisões minhas (a confirmar ao ler)

- A margem de +2 dias mantém-se.
- Nas linhas pronto a enviar nada muda; uma linha acima do stock já é toda por
  encomenda (comportamento de hoje), e conta inteira.
- 10 h por dia útil, prudente para uma impressora com trocas de prato à mão.

## Para quem construir

- Nome do serviço e onde vive (`app/Store` ou `app/Shop`).
- Testes: os exemplos (porta-chaves 20 min, 5/prato: 10 peças → 1–3; escultura 4 h,
  2/prato: 10 peças → 5–7), prato maior que um dia, sem dados = igual a hoje, carrinho
  com duas linhas, a tabela por quantidade da página do produto.
