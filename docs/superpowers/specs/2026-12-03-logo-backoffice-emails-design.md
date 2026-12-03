# Logotipo no backoffice e nos emails — design (curto)

Data: 2026-12-03 · Tamanho: alteração pequena

## Porquê

O dono carregou (ou quer carregar) o logotipo da loja e não encontrou onde. O upload
existe em Montra → Tema, mas só chega ao topo e ao rodapé da montra: o backoffice
mostra sempre o "12" desenhado no código (`app-logo.tsx`) e os emails mostram o nome
da loja em texto (`vendor/mail/html/message.blade.php`).

## Objetivos

- O logotipo carregado aparece na barra lateral do backoffice, nas páginas de entrada
  (login, 2FA, etc.) e no cabeçalho dos emails.
- Encontra-se onde se procura: o campo aparece também em **Definições**, ao lado do
  nome da loja.

## Fora do âmbito

- Uma versão escura do logotipo, ou um símbolo quadrado à parte.
- Mudar o favicon do backoffice.

## Anti-objetivos

- Partir o que existe sem logotipo: sem logotipo carregado, tudo fica exatamente como hoje.
- Um email com uma imagem partida: se o logotipo não servir para email, fica o nome em texto.

## Caminhos considerados

1. **Um só logotipo para tudo** — escolhido pelo dono. Um upload, muda em todo o lado.
2. Logotipo largo + símbolo quadrado opcional para a barra lateral — mais cuidado,
   mas dois uploads e mais um conceito. Posto de parte.
3. Versões clara e escura — a montra também só tem uma; seria um projeto à parte.

## Desenho

- **Uma só fonte:** o `logo` do `ThemeSettings` (tabela `settings`). Sem migrações.
  O campo novo em Definições grava nesse mesmo valor; os dois ecrãs mostram sempre o mesmo.
- **Definições:** um campo "Logotipo" no bloco da marca (`definicoes/index.tsx`), com o
  mesmo seletor de imagem do Tema. Nota no campo: "Para aparecer nos emails, usa PNG ou JPG."
- **Backoffice:** com logotipo, a barra lateral mostra a imagem (contida na largura da
  barra, altura até ~32px) no lugar do "12" + nome; com a barra recolhida, fica o "12".
  As páginas de entrada mostram o logotipo no lugar do "12".
- **Emails:** com logotipo PNG/JPG, o cabeçalho mostra `<img>` com URL absoluto (a partir
  do `APP_URL`), `alt` = nome da loja, altura máxima ~48px. Com webp ou sem logotipo, fica
  o nome em texto como hoje. A versão em texto simples não muda.

## Decisões minhas (a confirmar ao ler)

- Páginas de entrada incluídas em "backoffice".
- Barra recolhida mantém o "12" (o logotipo largo não cabe em 32px).
- Webp não vai para emails (o Outlook do computador não o mostra) — em vez de converter,
  cai para o nome.

## Para quem construir

- Como partilhar o URL do logotipo com o Inertia (no `brand` partilhado ou à parte).
- Testes: email com e sem logotipo (e com webp), prop partilhada, gravar a partir das
  Definições reflete-se no Tema.
