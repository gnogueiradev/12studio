# Personalização de produtos — desenho

Data: 2026-12-15 · Estado: aprovado

## Para quê

Algumas peças levam uma gravação: porta-chaves com nome, medalhas de coleira, placas com data, letreiros. O cliente tem de dizer o que quer gravado e o dono tem de o receber sem erros, junto com a encomenda.

Do lado do cliente, o caminho quase todo já existe. A página do produto mostra os campos, o carrinho valida-os e guarda-os por linha, e a encomenda, o quadro de produção, a conta do cliente e a importação da Etsy levam o texto. O que falta é configurar: hoje não há forma de dizer que um produto é personalizável, nem no backoffice nem pelo MCP. Também faltam dois tipos de campo (escolha e nota) e os emails ainda não repetem o texto.

## Objetivos

1. O dono configura a personalização de um produto no backoffice, no formulário do produto.
2. O mesmo se configura pelo MCP (`product_create`, `product_update`) e lê-se em `product_get`, com as mesmas regras.
3. Há quatro tipos de campo: texto curto, número, escolha de uma lista e nota livre.
4. O cliente revê o que escreveu antes de pagar e volta a vê-lo no email de confirmação. O dono vê-o na encomenda no backoffice. O alerta de encomenda nova no Discord só leva os rótulos e as escolhas (opções definidas pelo dono); o texto e as notas do cliente não saem do backoffice, pela regra do dono de que nenhum texto de cliente vai para o Discord (`OrderAlerts`).

## Fora de âmbito

- Pré-visualização do texto em cima da peça.
- Envio de imagens ou ficheiros pelo cliente.
- Preço por letra ou por campo. Continua a haver uma sobretaxa única por produto.
- Enviar a configuração de personalização para o anúncio da Etsy. As encomendas da Etsy já trazem a personalização da Etsy. Fica como trabalho seguinte.
- Modelos de personalização reutilizáveis entre produtos (abordagem B).

## O que não pode acontecer

- Uma linha do carrinho ou uma encomenda antiga deixa de se ler porque o campo mudou de rótulo ou foi apagado.
- O MCP grava uma configuração que a montra não sabe mostrar ou que o carrinho não sabe validar.
- O cliente paga a sobretaxa só por ter escrito uma nota.
- Migrações na tabela de produtos. A BD tem dados em produção e tudo cabe no JSON que já existe.

## Abordagens consideradas

- **A. Campos editados dentro de cada produto (escolhida).** O formulário do produto ganha uma secção "Personalização" e o MCP aceita os mesmos dados. Usa as colunas que já existem (`personalization_fields` em JSON e `personalization_surcharge_cents`), por isso não há migração.
- **B. Modelos reutilizáveis.** Precisa de uma tabela nova e de uma migração. Com um catálogo pequeno, ainda não compensa.
- **C. Só pelo MCP.** É o mais barato, mas o dono não conseguia mexer nos campos no backoffice.

O dono escolheu a A.

## Como é feito

### Forma de cada campo (JSON em `products.personalization_fields`)

```json
{
  "key": "nome",
  "label": "Nome a gravar",
  "label_i18n": { "en": "Name to engrave" },
  "type": "text",
  "required": true,
  "maxLength": 12,
  "options": [
    { "value": "Redonda", "label_i18n": { "en": "Rounded" } }
  ]
}
```

- `type`: `text`, `number`, `choice` ou `note`. A montra trata qualquer tipo desconhecido como texto, por isso os dados antigos continuam a funcionar.
- `key`: gerada a partir do rótulo quando o campo nasce, em minúsculas, sem acentos e com `_`, e única no produto. **Nunca muda depois**, mesmo quando o rótulo muda. As linhas do carrinho e das encomendas guardam o valor por chave, e o `personalization_hash` do carrinho também depende dela.
- `options`: só nos campos `choice`, com 2 a 20 opções. Guarda-se o `value` em português. As traduções ficam em `label_i18n`, como já acontece com o rótulo.
- `maxLength`: vale para `text` e `note`. O teto é o `CartService::MAX_PERSONALIZATION_LENGTH` (200). Por omissão, uma `note` fica com 200 e um `text` com 40.
- Cada produto tem no máximo 5 campos.

### Regras de validação (uma só fonte)

Fica uma classe de regras partilhada pelo `StoreProductRequest`/`UpdateProductRequest` e pelas ferramentas do MCP. Valida os tipos, as chaves únicas, os rótulos com 1 a 60 caracteres, as opções e os limites.

A sobretaxa é em euros com IVA, como os outros preços. Vai de 0 a 50 € e grava-se em cêntimos. Só se aceita quando há pelo menos um campo que não seja `note`.

### Backoffice: formulário do produto

Há uma secção "Personalização" com a lista de campos (acrescentar, remover, reordenar) e a sobretaxa.

```
Personalização                                   Sobretaxa [ 3,00 ] €
┌ Nome a gravar        Texto  · obrigatório · máx. 12      ↑ ↓ ✕
├ Tipo de letra        Escolha · Redonda, Recta, Manuscrita ↑ ↓ ✕
└ Nota para o 12studio Nota   · opcional                   ↑ ↓ ✕
[ + Acrescentar campo ]
```

Apagar um campo não mexe nas encomendas que já existem: o valor fica gravado nelas pela chave.

A tradução dos rótulos continua no bloco de traduções que já existe, e passa a incluir as opções dos campos `choice`.

### MCP

- `product_create` e `product_update` aceitam `personalization_fields` e `personalization_surcharge` (texto em euros, como os outros preços). Mandar `personalization_fields` substitui a lista inteira, como acontece com `tags`. Uma lista vazia tira a personalização.
- No `product_update`, um campo enviado sem `key` mas com o mesmo rótulo de um campo existente mantém a chave antiga. A descrição da ferramenta explica isto.
- Substituir a lista não apaga traduções. Quando a lista chega sem `label_i18n`, cada campo herda as traduções do campo com a mesma chave, e cada opção as da opção com o mesmo `value`. Uma `label_i18n` enviada dentro de `personalization_fields` é ignorada e as traduções gravadas mantêm-se; as traduções definem-se com `product_translation_set` ou no bloco Traduções do formulário. Isto vale também para gravar o formulário do backoffice.
- O `product_get` já devolve os campos. Passa a devolver também a sobretaxa em euros e em cêntimos.
- O `product_translation_set` passa a aceitar também traduções das opções.
- As alterações ficam no registo de alterações, como as outras do `product_update`.

### Montra e carrinho

- `choice` aparece como lista de escolha, com as opções no idioma do cliente. Grava-se o `value` português, e o carrinho, o checkout e o email voltam a mostrá-lo traduzido quando a opção ainda existe.
- `note` aparece como caixa de texto de várias linhas, com contador de caracteres.
- O `CartService::personalizationFor` passa a validar `choice`: o valor tem de ser uma das opções.
- A sobretaxa aplica-se quando a linha tem pelo menos um valor preenchido que não seja `note`. Hoje aplica-se com qualquer valor, em `CartQuoter`.
- No checkout, as linhas personalizadas levam o aviso "Confere o texto: a peça é feita tal como escreveste."

### Quando a configuração muda com linhas já no carrinho

A validação acontece só quando o artigo entra no carrinho, como hoje. O checkout não valida outra vez: uma linha que já está no carrinho é feita tal como está. O "voltar a encomendar" e a recuperação do carrinho passam por `CartService::add`, que volta a validar pelo `personalizationFor`: uma opção entretanto removida, ou um campo novo obrigatório, faz a linha cair em `skipped` em vez de entrar no carrinho.

- No editor, o `value` de uma opção já gravada não se edita, tal como a chave do campo. Para "renomear" remove-se a opção e acrescenta-se outra. Assim a opção guardada nas linhas antigas continua a ser uma identidade estável e as traduções seguem-na.
- Na sobretaxa, só contam valores cuja chave corresponde a um campo atual do produto que não seja `note`. Um valor de um campo apagado ou que passou a nota não cobra.
- Na apresentação, se a opção ou o campo já não existir, mostra-se o valor guardado e a chave formatada.

### Formulário "Tenho interesse" (peças que não se compram diretamente)

As peças que não se podem comprar, como as de `fulfillment_mode = custom`, mostram os mesmos campos no formulário de conversa (`conversation-form.tsx`). Os tipos novos aplicam-se lá também:

- `choice` aparece como lista de escolha e `note` como caixa de texto.
- O `OpenConversationRequest` e o `ConversationService::personalization` validam pelos mesmos tipos e limites. Deixam de cortar tudo a 100 caracteres e passam a respeitar o `maxLength` do campo, com o teto de 200.

### Encomenda, emails e alertas

- O email de confirmação (`mail.orders.confirmation`) mostra a personalização debaixo de cada artigo, com os rótulos e as opções no idioma do email.
- O alerta de encomenda nova no Discord (`OrderAlerts::created`) mostra a personalização em cada linha de artigo.
- No backoffice, o `OrderPresenter::personalization` passa a usar o rótulo do campo do produto quando ele ainda existe. Se não existir, usa a chave formatada, como hoje.

### Traduções da interface

As frases novas (tipos de campo, aviso do checkout, mensagens de erro de `choice`) entram em `lang/{pt,es,en,fr}`.

## Decisões minhas (para o dono conferir)

- Uma nota sozinha não cobra sobretaxa.
- A chave é imutável e gerada a partir do rótulo.
- No máximo 5 campos por produto, 20 opções por campo, e sobretaxa entre 0 e 50 €.
- Grava-se o valor português da opção e mostra-se traduzido.
- Mudar a configuração não invalida linhas que já estão no carrinho: a peça é feita como o cliente a escolheu. O valor de uma opção, tal como a chave de um campo, não se edita depois de gravado.
- Substituir a lista de campos (MCP ou formulário) mantém as traduções que já existiam, por chave e por opção.
- O formulário "Tenho interesse" usa os mesmos tipos e limites que o carrinho.

## Deixado a quem constrói

- O componente de edição dos campos no formulário e como se reordena.
- Onde vive a classe de regras partilhada.
- Os testes: seguir os padrões de `tests/Feature/Shop/CartQuoterTest.php` e dos testes das ferramentas do MCP.
