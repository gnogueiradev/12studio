# Layout dos emails das automações, montado pelo MCP — design

Data: 2026-12-03 · Tamanho: projeto

## Intenção e porquê

O dono quer pedir ao Claude, pelo MCP, coisas como "muda o layout do email do carrinho
abandonado" e ter um email novo, já pronto a sair nas automações. Hoje não dá: nos
templates das automações só se mudam o assunto, a introdução e o fecho. A estrutura
(lista de artigos, botão, ordem, imagens) está fixa no Blade
(`resources/views/mail/automations/*.blade.php`).

A loja já sabe montar emails a partir de blocos — as campanhas (`NewsletterSections`,
`NewsletterRenderer`, `campaign_save_draft`) e os modelos de newsletter
(`EmailTemplate::TYPE_BLOCKS`, `section-editor.tsx`). O projeto leva essa capacidade aos
templates das automações.

O dono deixou o "como" e o aspeto em aberto ("propõe tu"): o que se escolheu está aqui
como decisão de quem desenhou, para ele confirmar ao ler.

## Objetivos

- Cada template de automação pode ter um **layout** opcional: uma lista de secções.
- O MCP lê, propõe e grava esse layout, com a mesma proteção de hoje: pré-visualização,
  "sim" do dono, confirmação de uso único.
- O dono vê no backoffice o email com o layout proposto (HTML a sério, com dados de
  exemplo) antes de dizer que sim, e consegue repor o layout original.
- Sem layout gravado, o email sai exatamente como hoje.

## Fora do âmbito (fase 1)

- Editar o layout à mão no backoffice (fase 2: reaproveita `section-editor.tsx`).
- Emails transacionais (`order_*`, `multibanco_expiring`, `newsletter_confirmation`,
  `newsletter_invite`) e as ofertas (`repeat_offer*`, `welcome_promo_code`): ficam como estão.
- HTML livre.

## Anti-objetivos

- Um email de automação partido ou sem a ação dele (o carrinho abandonado sem o link para
  retomar o carrinho).
- Um modelo enganado a mudar, numa só chamada, o que os clientes recebem.
- Links ou HTML que não passaram pela mesma limpeza das campanhas.
- Algo que só o MCP vê: tudo o que o MCP grava vê-se e desfaz-se no backoffice.

## Restrições

- A BD tem dados em produção: sem migrações (o layout vive no `content` JSON da linha do
  template, que já tem versão e revisões).
- Cada língua tem o seu texto e a sua versão (`email_templates.locale`): o layout segue
  a mesma regra.
- O rodapé e a saída (opt-out) da família ficam sempre fixos, fora do layout.

## Caminhos considerados

1. **Secções das campanhas + blocos dinâmicos de cada template** — escolhido pelo dono.
   Reaproveita a limpeza (Purifier), os links absolutos, a validação de cupões e o texto
   simples do motor das campanhas; os dados de cada cliente vêm sempre da loja. (Nota: os
   emails, campanhas incluídas, são só claros — `color-scheme: light` no layout de mail.)
2. HTML livre com marcadores — liberdade total, mas frágil entre clientes de email, um HTML
   por língua, só editável como código e com links quaisquer. Posto de parte.
3. Três ou quatro estilos prontos — o mais seguro, mas não é "um layout novo". Posto de parte.

## Desenho

### Que templates

As automações: `abandoned_cart`, `abandoned_payment`, `browse_abandonment`, `care_tips`,
`review_request`, `win_back`, `first_order_anniversary`, `back_in_stock`,
`newsletter_welcome_1`, `newsletter_welcome_2`.

### O layout

Uma lista de secções guardada em `content.layout` da linha do template (por língua).
`null` ou ausente = Blade de hoje. Dois tipos de secção:

- **Secções das campanhas**, validadas pelo `NewsletterSections` tal como estão: `heading`,
  `text`, `image`, `button`, `products`, `coupon`, `divider`, `columns`. Nos textos
  (título, texto, rótulo do botão, colunas) valem as variáveis do template (`{{nome}}`,
  `{{marca}}`…), com os mesmos fallbacks de hoje.
- **Blocos dinâmicos**, sem conteúdo próprio — só a posição; a loja preenche-os ao enviar:

| Bloco | O que mostra | Templates | Obrigatório em |
|---|---|---|---|
| `title` | o título traduzido de hoje (`# …` do Blade) | todos | — |
| `intro` | o campo "Introdução" do template | todos | — |
| `outro` | o campo "Fecho" | todos | — |
| `cart_items` | os artigos (partial `items`) **e** a nota `emails.common.cart_prices_note` | `abandoned_cart`, `abandoned_payment` | os dois |
| `recover_button` | o botão para retomar (`$recoverLink`), rótulo de hoje | `abandoned_cart`, `abandoned_payment` | os dois |
| `viewed_items` | as peças vistas | `browse_abandonment` | — |
| `product_button` | o botão para o produto (`$productLink`) | `back_in_stock` | `back_in_stock` |
| `review_button` | o botão para opinar (`$reviewLink`); sem link, o texto "responde a este email" de hoje | `review_request` | `review_request` |
| `shop_button` | o botão para a loja (`$shopLink`) | os que o têm hoje | — |
| `best_sellers` | os mais vendidos (ou os mais recentes, como hoje) | só `newsletter_welcome_2` | — |

Cada bloco dinâmico entra no máximo uma vez. Um layout sem um bloco obrigatório, ou com
um bloco de outro template, é recusado com uma mensagem que diz qual falta ou sobra.
Limite: 30 secções (os blocos dinâmicos contam).

Fica sempre fixo, fora do layout, além do rodapé e da saída: o aviso `back_in_stock.why`
(o "porque recebes isto" do `back_in_stock`, que é da família REQUEST e não tem saída).

**O layout de origem.** Cada template tem um layout de origem que reproduz o Blade de hoje
com estes blocos (ex. carrinho: `title`, `intro`, `cart_items`, `recover_button`,
`outro`). O `template_get` devolve-o quando nada está gravado, para o MCP partir do de
hoje e não de uma página em branco. Sem layout gravado, o envio continua a usar o Blade
(fixtures intactas); o layout de origem serve só como ponto de partida.

**Secções permitidas por template.** O `NewsletterSections::clean()` hoje filtra por
`CampaignType`; passa a aceitar a lista de tipos permitidos de cada template. Regras fixas:
`review_request` nunca leva `coupon` nem `products` (nunca há prémio por opinar);
`back_in_stock` (aviso pedido, família REQUEST) só leva `heading`, `text`, `image`,
`divider`. As mensagens de erro não falam em "campanha".

### Montar o email

As mails das automações (`UsesEmailTemplate`) passam a perguntar se há layout para a
língua do envio. Se houver, o HTML do corpo sai de um renderizador de secções **extraído**
do `NewsletterRenderer` (hoje os renderizadores por secção são privados e o todo recebe um
`Newsletter` e põe a sua própria moldura e rodapé — tem de se separar a parte por secção,
com as campanhas a continuarem a produzir exatamente o mesmo HTML). Os blocos dinâmicos
renderizam-se pelos mesmos partials e componentes de hoje. Fica dentro do mesmo `<x-mail::message>` (cabeçalho, rodapé, saída).
O texto simples sai do mesmo layout. O `outbound_emails.template_version` continua a
registar a versão com que saiu.

### MCP

- `template_get`: passa a devolver também `layout` (ou `null`), os `blocks` permitidos
  nesse template com os obrigatórios marcados, e a forma das secções das campanhas.
- `template_save`: aceita `layout` (uma lista, ou `null` para voltar ao de origem),
  sozinho ou com `fields`. Os mesmos dois passos e a mesma impressão digital (agora com
  o layout). No primeiro passo, além do assunto e do texto, devolve um `preview_url`: uma
  página do backoffice, só para admins com sessão, que mostra o HTML proposto com dados de
  exemplo. A proposta fica guardada junto da confirmação (cache, 10 minutos), por isso o
  link morre com ela.
- `templates_list`: indica quais têm layout próprio.
- Descrições das ferramentas em português, com um exemplo de layout do carrinho abandonado.

### Backoffice (fase 1)

- Marketing → Templates → (template): se tem layout, mostra "Layout próprio" com a
  pré-visualização e um botão **Repor layout original** (com confirmação), e a lista de
  revisões passa a incluir as mudanças de layout (restaurar uma revisão repõe também o
  layout — hoje o `EmailTemplates::restore()` só guarda os nomes dos campos do catálogo e
  deita fora o resto; tem de passar a levar `layout`).
- A página da proposta (`preview_url`), só de leitura.

## Decisões de quem desenhou (a confirmar)

- Só as 10 automações; transacionais e ofertas ficam de fora.
- Layout por língua; uma língua sem layout sai com o Blade de hoje (nessa língua).
- Botões dinâmicos com o rótulo traduzido de hoje (o dono pode pôr um `button` de campanha
  se quiser outro texto, mas o link do carrinho só o bloco o tem).
- Cupões nos layouts: **decisão do dono** — permitidos em todas as automações de marketing,
  incluindo `browse_abandonment`, `win_back` e `first_order_anniversary` (que até aqui eram
  "sem desconto" de propósito), com a mesma validação das campanhas (código público
  válido). Ficam sempre sem cupão `review_request` (nunca há prémio por opinar) e
  `back_in_stock` (aviso pedido).
- Edição à mão no backoffice fica para a fase 2.

## Para quem construir

- Como estender o `NewsletterRenderer` (ou extrair o renderizador de secções) sem mudar o
  HTML que as campanhas já produzem — as campanhas não podem mudar nem um byte.
- Onde guardar a proposta para o `preview_url` e a rota assinada ou com sessão.
- Testes: cada template com layout (incluindo os obrigatórios em falta), fallback sem layout
  idêntico às fixtures de hoje, `template_save` com layout nos dois passos, `preview_url`
  expirado, repor, restaurar revisão, outra língua sem layout.
