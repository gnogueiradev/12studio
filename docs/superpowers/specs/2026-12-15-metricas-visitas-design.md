# Métricas de visitas no backoffice — desenho

Data: 2026-12-15 · Ramo: `gn/online-people-metrics-a026a3` (worktree `.claude/worktrees/online-people-metrics-a026a3`, a partir de `main`)

## Intenção

O dono quer perceber **se está a receber pessoas na loja, por onde andam e onde
as perde**: quantas entram, quantas veem produtos, quantas põem coisas no
carrinho, quantas criam conta, quantas compram — e em que ponto desistem. Hoje
a loja não conta visitas anónimas em lado nenhum: só há o "Viu e não comprou"
(clientes com sessão, desligado), a origem UTM na sessão e o Pixel da Meta (com
consentimento). Os degraus de baixo do funil (carrinhos, contas, encomendas) já
estão na BD; falta o de cima.

Tudo isto é **para o backoffice**: cartões no painel inicial e uma página com
mais detalhe. Nada aparece aos visitantes.

## O que o dono decidiu

- **Cartões no painel + uma página com mais informação**, ambos no backoffice.
- **A mistura dos dois níveis de dados:**
  - **Para toda a gente, sem consentimento:** contagens agregadas — entradas,
    páginas vistas, de onde vêm, aparelho, país, "online agora" e os degraus do
    funil. Números completos.
  - **Só de quem aceitar "Estatísticas" no aviso de cookies:** o percurso de
    cada visita e a página exata onde saiu. A página diz sempre sobre quantas
    visitas se calcula ("com base em 212 de 1 200 visitas").

## Propostas minhas que o dono não corrigiu

- O percurso por visita **sai aos 90 dias** (como `product_views`); as
  contagens diárias ficam para sempre, porque não identificam ninguém.
- **A equipa e os bots não contam.**
- **Dois interruptores, ambos a nascer desligados** (padrão `ViewTracking`),
  na página `/admin/marketing/estatisticas` (o dono liga-os lá, com
  confirmação da palavra-passe):
  - **"Contar visitas"**: liga a recolha agregada. Desligado, o beacon nem
    carrega e os cartões/página dizem "a contagem está desligada". *(Minha
    decisão depois da revisão: a política de privacidade ainda diz "não usamos
    estatísticas" e não está gravada em produção; ligar a contagem antes de a
    política mudar contradizia-a.)*
  - **"Percurso das visitas (com consentimento)"**: só se pode ligar com o
    primeiro ligado; faz o aviso oferecer "Estatísticas" e grava o percurso
    de quem aceitar.
- **Nada sai do servidor**: sem Google Analytics, sem Cloudflare Web Analytics.
  Os números têm de cruzar com carrinhos, contas e encomendas, que vivem cá.

## Objetivos, não-objetivos, anti-objetivos

**Objetivos**
- Ver num relance, no painel: online agora e entradas de hoje (vs ontem).
- Ver numa página: entradas por dia, páginas mais vistas, origens, aparelhos,
  países, o funil por degrau e — da amostra com consentimento — páginas de
  saída e percursos mais comuns.

**Não-objetivos**
- Mostrar números aos visitantes ("5 pessoas a ver isto").
- Mapas de calor, gravação de sessões, eventos de clique.
- Seguir uma pessoa identificada ao longo do tempo (isso é o "Viu e não
  comprou", que já existe e fica como está).
- MCP: nesta primeira versão as métricas não vão para o MCP.

**Anti-objetivos (falha mesmo que funcione)**
- Gravar de forma duradoura IP, user-agent completo ou qualquer identificador
  **sem** consentimento. *(Minha decisão: chaves curtas de segurança e de
  "online agora" são aceitáveis — o throttle por IP que o Laravel já usa em todo
  o site, e o `tab` aleatório, gerado em memória e sem ligação ao aparelho, na
  cache por 2 minutos. Nenhuma chega às tabelas das métricas.)* A contagem agregada não pode ler nem escrever nada no
  aparelho do visitante para fins de estatística (Lei 41/2004, art. 5.º — a
  mesma regra que o `ProductViews` já segue).
- Atrasar ou partir uma página da montra por causa da medição.
- Contar o dono a mexer na loja, ou robôs, como visitas.
- Apresentar a amostra com consentimento como se fosse o total.

## Restrições do projeto

- **A BD tem dados em produção:** só migrações aditivas (tabelas novas), sem
  preenchimento, avisadas.
- `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`.
  Não há Redis.
- CSP sem scripts inline (o Pixel da Meta já contorna isto); o beacon é JS do
  bundle e fala com o próprio domínio.
- Cloudflare à frente: o país vem do cabeçalho `CF-IPCountry`, que só é de
  confiança quando o `CloudflareClientIp` confirma que o pedido veio da
  Cloudflare. Fora disso, país "desconhecido".
- Tudo o que mexe em privacidade nasce desligado e é ligado pelo dono no
  backoffice (não pelo MCP).
- Montra multilingue (pt/es/en/fr): os textos novos do aviso de cookies têm de
  existir nas quatro línguas.

## Abordagens consideradas

1. **Beacon no browser (escolhida).** O `StoreLayout` manda um pedido curto ao
   servidor a cada página vista (incluindo navegações do Inertia) e um
   "ainda aqui" a cada 30–60 s enquanto o separador está visível.
   - Filtra a maior parte dos robôs (não correm JS).
   - O "ainda aqui" dá o "online agora" e, na amostra com consentimento, a
     última página e o tempo na página.
   - Custo: um pedido a mais por página; quem bloqueia JS não conta.
2. **Middleware no servidor.** Contar cada pedido da montra no servidor.
   Simples e apanha tudo, mas conta robôs (só filtrados por user-agent), não
   sabe se o separador ainda está aberto ("online agora" fraco) nem quando a
   pessoa saiu.
3. **Cloudflare Web Analytics + API.** Sem código de recolha, mas os dados
   ficam na Cloudflare, são amostrados e não cruzam com carrinhos, contas nem
   encomendas — que é metade do que o dono quer. Descartada.

O dono deixou o "como" comigo ("avança"); vou com a 1.

## Desenho

### Recolha (montra)

- `resources/js/lib/visit-beacon.ts` (nome do construtor): em cada navegação do
  Inertia (`router.on('navigate')`) e no primeiro carregamento envia
  `POST /v` (rota própria, sem sessão nova, throttle) com:
  - `path` normalizado (sem query string; os parâmetros UTM extraem-se antes);
  - `entry`: se é a primeira página desta visita (carregamento completo com
    `document.referrer` de fora ou vazio);
  - a origem (domínio do referrer ou `utm_source`) — só na entrada;
  - `tab`: um id aleatório **guardado só em memória JS** (morre com o
    separador; não é cookie nem storage), usado apenas para o "online agora";
  - com "Estatísticas" aceite: `visit`, um id aleatório guardado em
    `sessionStorage` (morre ao fechar o separador).
- O "ainda aqui" (heartbeat) só corre com `document.visibilityState ===
  'visible'`; manda `tab` (e `visit`, com consentimento).
- Envio com `navigator.sendBeacon`/`fetch keepalive`; erros ignorados em
  silêncio. Nunca bloqueia a página.
- Na pré-visualização do editor e com sessão de equipa (`web` guard, staff) o
  beacon não arranca; o servidor confirma de novo.

### Servidor

- O controlador do `POST /v`:
  - descarta: HEAD, user-agents de robôs (lista simples + vazio), staff,
    pré-visualização, paths fora da montra;
  - classifica, **sem gravar o bruto**: aparelho (telemóvel/tablet/computador,
    a partir do UA), país (`CF-IPCountry` se de confiança), origem em classes
    (Google, Bing, Instagram, Facebook, Etsy, Pinterest, email/newsletter,
    direto, outro site, campanha UTM);
  - incrementa os contadores do dia (`site_daily_counts` — nome do
    construtor): chave (dia, métrica, dimensão, valor) → contagem. Métricas:
    `page_view` por path, `entry` por origem/aparelho/país, `product_view`;
  - "online agora": guarda o `tab` na cache com validade de 2 min; o cartão
    conta as chaves vivas. Nunca vai para tabela.
  - com o interruptor ligado **e** `CookieConsent::allows(STATISTICS)` e um
    `visit` válido: grava a linha do percurso (`site_visit_hits`: visit id,
    path, momento, última vez visto) — 90 dias, `Prunable`.
- Escrita depois da resposta (`defer`), como o `ProductViews`; um erro vai ao
  relatório só com a classe da exceção.

### Funil (por dia, todos os visitantes)

| Degrau | Fonte |
|---|---|
| Entraram | `entry` dos contadores |
| Viram um produto | páginas de produto vistas (contagem de páginas, não de pessoas — rotulado assim) |
| Carrinho com coisas | contado **no momento** em que um carrinho recebe a primeira linha (contador do dia, no `CartService`) |
| Criaram conta | contado **no momento** em que o registo se confirma ou o Google cria a conta (contador do dia, em `CustomerRegistrations` e `GoogleSignIn`) |
| Foram pagar | contado **no momento** em que nasce o primeiro `Checkout` do carrinho, ou seja no clique em "Pagar" (o `CheckoutService` reserva o stock), e não quando `/finalizar` abre (contador do dia) |
| Compraram | contado **no momento** em que o checkout cria a encomenda (contador do dia, em `CheckoutCompletion`) |

*(Minha decisão depois da revisão: os cinco degraus cobrem o mesmo período
(desde que a contagem foi ligada), por isso as contas e as encomendas contam-se
no momento, como os outros; `carts` e `checkouts` sem encomenda são
apagados ao fim de uns dias, por isso consultá-los mais tarde contava menos nos
dias antigos. Contar no momento mantém o histórico honesto; começa no dia em
que a contagem for ligada, como as visitas.)*

Sem identificador comum entre degraus, o funil compara **contagens do mesmo
período**, não segue as mesmas pessoas. A página diz isso numa linha.

Da amostra com consentimento sai, em cima disto: **página de saída** (a última
de cada visita), **percursos mais comuns** (as 3 primeiras páginas) e **tempo
médio na visita**.

### Backoffice

- **Painel inicial** (`Admin/DashboardController` + `dashboard.tsx`): cartões
  "Online agora" (com quantos em páginas de produto) e "Entradas hoje" (com a
  variação face a ontem à mesma hora), a ligar para a página.
- **Página "Visitas"** no grupo Marketing da barra lateral
  (`/admin/marketing/estatisticas`; a entrada do menu continua "Visitas"): escolha 7/30/90 dias; gráfico de entradas por
  dia; páginas mais vistas; origens; aparelhos; países; funil; e um bloco
  "Percurso (com consentimento)" com páginas de saída, percursos e a amostra
  ("com base em X de Y visitas"). Com o interruptor desligado, esse bloco
  explica o que é e onde se liga.
- **Os dois interruptores** nesta mesma página, só do dono, com confirmação da
  palavra-passe.

### Aviso de cookies

- Nova categoria `statistics` em `CookieConsent` (constante, `clean()`,
  `offered()` só com o interruptor ligado). Uma categoria nova nas oferecidas
  já volta a mostrar o aviso a quem tinha escolhido — **não é preciso subir a
  `VERSION`**.
- `cookie-consent.tsx`: entrada no mapa de cookies da categoria
  (`sessionStorage` do id da visita, dura até fechar o separador) e textos
  `cookies.category.statistics.title/text` em `lang/{pt,es,en,fr}`.

### Páginas legais

As páginas ainda não estão gravadas em produção (`docs/paginas-legais*`); as
alterações vão para o rascunho e para os quatro JSON, e entram quando o dono as
gravar.

Na **Política de privacidade** (termos e envios não mudam):
1. "Quando visitas o site": acrescentar que contamos as páginas vistas, de onde
   vens, o tipo de aparelho e o país, **só em números totais**, sem cookies e
   sem guardar o IP.
2. Retirar "Não usamos ferramentas de estatística" (duas frases: o fim de
   "Que dados" e o início de "Cookies") — passa a "Usamos estatísticas próprias,
   sem empresas de fora".
3. "Para que os usamos": estatísticas agregadas — interesse legítimo;
   percurso da visita — consentimento.
4. Cookies opcionais: novo item "Estatísticas" (o id da visita no browser,
   até fechar o separador; o percurso fica 90 dias).

Os pontos 1–3 têm de estar gravados antes de ligar "Contar visitas"; o ponto 4
e a parte do percurso, antes de ligar "Percurso das visitas". O ecrã das
Definições lembra isto ao lado de cada interruptor.

## Deixado ao construtor

- Nomes de tabelas, classes, rota e intervalos exatos (heartbeat 30–60 s,
  "online" 2 min).
- A lista de robôs e a forma de classificar aparelho e origem.
- Como apurar "começaram o checkout" a partir do que já existe; se não houver
  sinal fiável, o degrau sai e a página diz porquê.
- Índices e forma de agregar os contadores (upsert por chave diária).
- Testes: recusa sem consentimento (nenhuma linha em `site_visit_hits`),
  staff/robôs não contam, interruptor desligado não oferece a categoria, o
  beacon nunca parte a página, poda aos 90 dias.
