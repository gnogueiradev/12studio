# Cores do conjunto na página do produto

Data: 2026-12-28 · Ramo: `feat/cores-do-conjunto` · Estado: aprovado pelo dono a 2026-12-28

## Porquê

Na "Rena Canelada de Natal" (produto 56), a zona de compra tem três problemas:

1. As três perguntas "Conjunto: cor da N.ª rena" aparecem com "1 rena" escolhida, e o que lá se escolher segue na encomenda.
2. São 17 cores em listas nativas só com nomes. Os botões com a cor só existem até 12 opções.
3. O conjunto não tem cor própria: as bolinhas de cima ficam apagadas, tocar numa volta a "1 rena", e o botão do conjunto aparece tracejado, como se não estivesse disponível.

## Objetivo

Escolher as três cores com três toques, a ver a combinação, e só quando se compra o conjunto.

## Fora do âmbito

- Pré-visualização das cores na fotografia.
- Mudar preços, variantes ou o modo como as encomendas antigas se mostram.

## O que muda para o cliente

- O tamanho passa para cima da cor, em todos os produtos com as duas escolhas.
- Com "1 rena": as bolinhas de cor de hoje, sem personalização.
- Com o conjunto: no lugar das bolinhas ficam três lugares e uma paleta única.
  - Tocar numa cor preenche o lugar ativo e salta para o seguinte vazio.
  - Tocar num lugar torna-o ativo, para o corrigir. Um botão "Tirar a cor" esvazia-o, se o campo for opcional (tocar outra vez na cor não a tira: um duplo toque apagava-a).
  - Cada lugar mostra a cor e o nome dela. A mesma cor pode repetir-se.
- O botão do conjunto deixa de aparecer tracejado.
- As cores continuam opcionais. Um lugar vazio diz "Por escolher", e vale o que a descrição já promete (cores da fotografia).
- O "Corrigir" do carrinho, o brinde e o "Tenho interesse" usam o mesmo componente.

## Como

- **Campo ligado a tamanhos.** Cada campo de personalização ganha `sizes` (lista de tamanhos do produto; vazia = todos). Vive no JSON que já existe: sem migração, e os produtos atuais ficam iguais.
- **O servidor manda.** Os campos que não são do tamanho comprado não se exigem, não se gravam e não cobram sobretaxa. Vale no carrinho, no "Corrigir", no brinde, na conversa e nos carrinhos que já tenham cores a mais.
- **Tamanho que deixou de existir.** Se nenhum tamanho do campo existir no produto (por ter mudado de nome), o campo aparece em todos, como hoje: antes a mais do que desaparecer sem ninguém dar por isso.
- **Paleta automática.** Campos de escolha seguidos, com as mesmas opções e todas com cor da loja, juntam-se numa paleta. Um campo sozinho só com cores e mais de 12 opções usa a mesma paleta, sem lugares. O resto fica como está.
- **Configuração.** "Só nestes tamanhos" no editor do backoffice, e `sizes` no `product_create` e no `product_update` do MCP.
- **Acessibilidade.** Lugares e cores são botões com nome, usáveis por teclado, com o estado anunciado. Alvos de 44 px nos lugares e nas cores.

## Depois do deploy

No produto 56, ligar os três campos ao "Conjunto de 3 (cores à escolha)" e encurtar os rótulos para "1.ª rena", "2.ª rena" e "3.ª rena", nos quatro idiomas. Só com o sim do dono. Até lá, a paleta já aparece, mas também em "1 rena".

## Caminhos considerados

- **Três lugares, uma paleta (escolhido pelo dono):** três toques, compacto, vê-se a combinação. Pede um componente novo.
- **Uma fila de cores por rena:** mais direto, mas 51 bolinhas e muito alto no telemóvel.
- **Listas com a cor:** a mudança mais pequena, mas dois toques por rena e sem ver o conjunto.

## Provas

- PHP: campo com `sizes` no carrinho, no "Corrigir", no brinde, na conversa, na sobretaxa, nas validações e no MCP; produto sem `sizes` igual a hoje.
- JS: preencher e saltar, corrigir, tirar, repetir cor, obrigatório em falta, trocar de tamanho.
- Browser: telemóvel e computador, claro e escuro, numa cópia descartável da base de dados.
