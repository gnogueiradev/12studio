# Conversas pelo MCP — desenho

Aprovado pelo dono a 2026-12-16.

## Porquê

O dono gere a loja pelo Claude, também no telemóvel. As conversas da montra
(contacto, interesse, peça personalizada, envio para fora) só se tratavam no
backoffice. O aviso já chega ao #conversas do Discord; com isto, o passo
seguinte ("responde à #0042") faz-se no Claude.

## Objetivos

- O Claude consulta e trata as conversas como o backoffice: listar, ler,
  responder, notas internas, fechar, reabrir, marcar lida, passar a rascunho
  de encomenda.
- **Nenhuma resposta chega a um cliente sem o dono aprovar o texto.**

## Não-objetivos

- Anexar ficheiros a uma resposta (fica no backoffice).
- Abrir conversas novas em nome de clientes.
- Tratar conversas pelo Discord (projeto à parte, por desenhar).

## Anti-objetivos (falhou, mesmo a funcionar)

- Um texto escrito por um cliente consegue pôr o Claude a responder, fechar ou
  criar rascunhos sem o dono ter pedido.
- O texto das mensagens (do cliente ou da resposta) aparece no Discord.
- O Claude ler uma conversa tira-a do "por ler" do backoffice.

## Abordagens

1. **Ferramentas MCP por cima do `ConversationService`, resposta em dois passos
   com `ConfirmationTokens`** — escolhida. É o padrão das campanhas, templates
   e automações; o dono aprova dentro do Claude.
2. Resposta gravada como rascunho no backoffice e enviada lá — obriga a abrir o
   backoffice, que é o que o dono quer evitar.
3. Resposta direta, sem aprovação — o dono pediu aprovação; e um texto
   injetado numa mensagem chegava ao cliente numa só chamada.

## Ferramentas

| Nome | Tipo | Notas |
|---|---|---|
| `conversations_list` | leitura | filtros `status`, `type`, `search` (referência ou assunto, nunca nome/email); paginada; as abertas primeiro; contagens por estado |
| `conversation_get` | leitura | não marca lida; mensagens com o texto do cliente em `<dados_cliente>`; o da equipa por `McpFormat::redact`; anexos só nome e tamanho; envio para fora sem morada |
| `conversation_reply` | escrita, 2 passos | 1.º devolve o texto exato, destinatário mascarado, língua e `confirmacao`; 2.º envia. A confirmação prende-se à conversa, ao texto, à última mensagem do cliente, à conta e ao token |
| `conversation_note` | escrita | nota interna, o cliente não a vê |
| `conversation_close` / `conversation_reopen` | escrita | |
| `conversation_mark_read` | escrita | |
| `conversation_to_order_draft` | escrita | devolve o id e o link do rascunho no backoffice |

## Decisões do dono

- Aprovar antes de enviar (resposta em dois passos).
- O Claude pode fazer tudo o resto sem aprovação.

## Decisões minhas (o dono pode corrigir)

- A confirmação cai se o cliente escrever entretanto.
- O texto (argumento `message`) não vai para o rasto do MCP nem para o #seguranca: fica
  só o tamanho.
- Pesquisa só por referência e assunto, como o `orders_list` (só pelo número).
- Instruções do servidor ganham a secção "Conversas".

## Para quem constrói

- Ferramentas herdam `StudioTool` / `WriteTool`; texto de clientes por
  `McpFormat::untrusted`; nome por `shortName`, email por `mask`.
- Sem migrações.
