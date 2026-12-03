# Comunicações, Fase 1: notas de deploy

O deploy é à mão: push para o `main` e o Jenkins faz o resto
(`docker compose up -d`, depois `db:backup`, `migrate`, `mcp:install`,
`db:seed`, `cache:clear`, `storage:link`, `optimize`, `images:variants` e
`queue:restart`; se um destes passos falhar, ou o health check, volta à imagem
anterior sem reverter migrações). Esta lista é o que fica de fora do pipeline.

Logo a seguir ao `docker compose up -d`, o Jenkins para o worker da fila e o
agendador (`supervisorctl stop 'queue-worker:*' 'scheduler:*'`) e só os volta a
arrancar depois do `migrate`, do `optimize` e do `chown`. Sem isto, o
supervisor arrancava-os com o código novo antes de as tabelas novas existirem,
e um email nessa janela falhava (o pior: a confirmação da encomenda com a
referência Multibanco). Os emails que entrarem na fila entretanto esperam e
saem quando o worker volta. Num rollback, o container da imagem anterior
arranca-os sozinho (`autostart=true`).

O stop tenta durante até um minuto, porque o supervisor pode ainda estar a
arrancar. Se o build for interrompido (abort ou timeout), o `post { aborted }`
só volta a arrancar os dois quando já não há migrações pendentes; com uma a
meio, ficam parados e o aviso no Discord ("Build interrompido") diz que é preciso
correr o migrate e o `supervisorctl start` no container. O worker
corre com `--backoff=60`: um job que apanhe a janela tenta outra vez um minuto
depois, já com as tabelas novas.

**Antes do primeiro push com isto:** confirmar no servidor que
`docker compose exec -T app supervisorctl status` responde (lista o
`queue-worker` e o `scheduler`). Se não responder, o stop e o start falham e
todos os deploys voltam à imagem anterior.

## Antes do push

1. **Segredo do webhook no `.env` de produção, antes do push.** Gera um valor
   longo e aleatório (por exemplo `openssl rand -hex 32`) e põe-no em
   `BREVO_WEBHOOK_SECRET`. O pipeline corre `php artisan optimize`, que
   guarda a configuração em cache: se o segredo entrar depois, é preciso
   correr outra vez `php artisan optimize` no container.
2. **Versão do SQLite ≥ 3.25.** Os Contactos usam `row_number()`. Confirma no
   container com `sqlite3 --version` ou, no `php artisan tinker`,
   `DB::select('select sqlite_version() as v')`.
3. **Nenhuma newsletter a sair.** Corre
   `select id, status from newsletters where status = 'sending';` e tem de
   vir vazio. Com as horas de silêncio e o limite diário, uma newsletter pode
   ficar em `sending` durante a noite.
   - Não faças deploy enquanto houver uma a sair: o código antigo lê
     `newsletter_deliveries` e o novo lê `outbound_emails`, e a mesma pessoa
     pode receber duas vezes.
   - O Jenkins volta sozinho à imagem anterior se um passo do deploy ou o
     health check falhar, e as migrações ficam. Se o Discord disser
     "rollback feito", o código antigo está no ar sobre `outbound_emails` já
     migrado: não envies newsletters, não voltes a fazer deploy por cima com
     uma em `sending`, e corre `php artisan queue:failed` (jobs da fila postos
     pelo código novo podem falhar no antigo).
   - A migração copia as entregas de `newsletter_deliveries` para
     `outbound_emails` e não apaga nada (é aditiva).

## Durante e depois do deploy

4. **Jobs que falharam na troca.** Os containers trocam antes do `migrate`.
   O worker fica parado até ao fim das migrações, mas o web já está no ar e
   pode, nesses segundos, falhar um pedido que precise das tabelas novas; e
   um job pode falhar se o worker não tiver parado (o Jenkins avisa). O
   `NewsletterConfirmationMail` e o `NewsletterInviteMail` têm `tries=1`.
   Depois do deploy:
   - `php artisan queue:failed` para ver se há algum;
   - `php artisan queue:retry all` (ou pelo id) para os repor.

   O `queue:restart` já corre no pipeline, por isso não o repitas à mão.

## Brevo

5. **Criar o webhook transacional** na Brevo para
   `https://<domínio>/webhooks/email/<segredo>` (o mesmo valor de
   `BREVO_WEBHOOK_SECRET`), com os eventos `hard_bounce`, `invalid_email` e
   `spam`.
6. Se as definições da Brevo deixarem mandar um cabeçalho próprio ou um
   bearer token, é preferível passar o segredo para aí mais tarde (sai do
   caminho e dos logs).
7. **Um envio a sério para confirmar.** Manda um email real e compara o
   `outbound_emails.provider_message_id` dessa linha com o `message-id` que o
   webhook da Brevo traz. A supressão funciona pelo endereço mesmo que não
   batam, mas marcar o problema (`problem`) na linha do email certo depende
   disto.

## Logs

8. O nginx de dentro do container já não regista `/webhooks/email/…`, mas o
   **Nginx Proxy Manager** do host regista. Regista também o `?q=<email>` da
   pesquisa dos Contactos. Desliga o registo desses caminhos no proxy host do
   NPM (Advanced, com um `location` e `access_log off;`).
   - Se não der, aceita e roda o segredo se algum log sair para fora.
   - O `error_log` do nginx pode levar o caminho num 502/504, com o segredo.

## Chaves

9. **Nunca rodes o `APP_KEY` sem saber o que se perde.** O `Suppressions::hash`
   usa-o: as supressões de apagamento (`erasure`) deixam de bater com o
   email, e a pessoa que pediu para ser apagada volta a poder receber. Os
   links das fichas de contacto (`ContactKey`) também deixam de abrir.

## Política de privacidade

10. A política de privacidade (`docs/paginas-legais*`, fora desta fase) tem de
    falar da lista de supressão (fica só um hash do email, para não voltar a
    escrever a quem pediu) e do registo dos emails enviados, guardado 24
    meses (`outbound_emails`, apagado pelo `model:prune`).

## Pedidos do RGPD sem ficha de contacto

11. Quem só está na lista "em breve" (`notify_subscriptions`), só tem
    avisos de stock (`stock_alerts`) ou só tem encomendas por pagar não
    aparece nos Contactos, por isso não há botões de exportar nem de apagar. Faz-se à mão, no container, com o mesmo código
    da ficha:
    - `php artisan tinker`
    - acesso: `app(App\Marketing\ContactPrivacy::class)->export('email@exemplo.pt')`
    - apagamento: `app(App\Marketing\ContactPrivacy::class)->erase('email@exemplo.pt')`

    O `erase` apaga `newsletter_subscriptions`, `notify_subscriptions`,
    `contact_notes`, `outbound_emails`, `automation_runs` e `stock_alerts`,
    desativa os `promo_codes` pessoais
    por usar, marca `users.marketing_opt_out_at` e deixa uma supressão
    `erasure` em `email_suppressions` (só o hash).

    Ficam de fora e decidem-se caso a caso:
    - `orders` (e as linhas delas): registo fiscal até ao `orders:anonymize`.
      Uma encomenda nunca paga não é registo fiscal: se a pessoa pedir, apaga-se
      ou anonimiza-se à mão;
    - `conversations` (as conversas por email), que o `export` não traz: num
      pedido de acesso, junta-as à mão.

## Fase 3: automações

O que muda no deploy:

- **Migrações, todas aditivas:**
  - duas colunas novas em `outbound_emails` (`automation_run_id`, com índice único, e `template_version`);
  - as tabelas `automations`, `automation_runs` e `stock_alerts`;
  - a coluna `carts.user_id`, sem chave estrangeira, para o SQLite não reconstruir a tabela.

  Nada é copiado nem preenchido para trás.
- **Agendador:**
  - o `emails:send` (de minuto a minuto) substitui o `newsletter:send`: manda primeiro os emails das automações e depois a newsletter, com um só orçamento por minuto;
  - o `automations:scan` corre de 10 em 10 minutos e sai logo enquanto a loja não estiver a vender;
  - o `offers:send` saiu do agendador e fica só como comando.
- **O email "a encomenda foi enviada"** passou para um listener do evento de mudança de estado. Sai na mesma, pela fila.

12. **As ofertas para voltar a comprar podem já estar ligadas.** A automação
    `repeat_offer` usa o interruptor das definições da montra
    (`StoreSettings::offers()['enabled']`), e não a tabela `automations`. Se
    esse interruptor estiver ligado em produção, a automação fica ligada logo
    com o deploy, agora pelo gate (horas de silêncio e limite de um email por
    dia). As ofertas e os códigos de antes continuam a impedir uma segunda
    oferta. Antes do push, vê o interruptor na montra e decide se fica ligado.
13. **Todas as outras nascem desligadas.** Liga-as uma de cada vez, em
    Marketing → Automações, e só depois de veres o número "Se ligares agora,
    saem N emails". Se o número mudar entre abrir o diálogo e confirmar, nada
    se liga e a página pede para veres outra vez. Pelo MCP é igual:
    `automations_list`, e depois `automation_enable` em dois passos.

    O pagamento abandonado e o carrinho abandonado, antes de ligar: estes
    vão também, como marketing, a quem só está na newsletter. O
    consentimento atual da newsletter fala em novidades e promoções, 1 por
    mês. Confirmar se cobre isto (decisão do dono, ver política de
    privacidade); se não, esperar pelo consentimento v2 da Fase 4.
14. **Ordem sugerida:**
    1. as de serviço, que só reagem a eventos e não mandam nada para trás: encomenda em produção, cancelada, reembolsada, Multibanco a expirar;
    2. o pedido de opinião, depois de pôr o link;
    3. os cuidados, o pagamento abandonado e o carrinho abandonado;
    4. o "voltou ao stock" e o "Saudades" (`win_back`).

    Entre cada uma, vê no dia seguinte os números da página: saíram, à espera, saltados e porquê.
15. **O link das opiniões.** O pedido de opinião só tem botão quando há um
    link `https` guardado na própria automação (Marketing → Automações). Sem
    link, o email sai sem botão. Põe o link antes de a ligar.
16. **O "avisa-me quando voltar"** aparece nas páginas de produto sem stock
    quando a loja está a vender, e só com a automação `back_in_stock` ligada.
    Desligada, o formulário não aparece e nada se guarda.
    - Ligar apanha as reposições feitas com ela desligada: o número do
      diálogo conta-as, e o `automations:scan` agenda-as.
    - Limite por IP: 5 pedidos por minuto e 20 por dia.
    - Cada email pode ter até 5 avisos pendentes, e um endereço suprimido não fica guardado.
    - O endereço não é confirmado: quem escrever o email de outra pessoa pode fazer-lhe chegar até 5 avisos de stock.
    - Se isto vier a ser um problema, a saída é uma confirmação por clique, como na newsletter.
17. **Política de privacidade** (junta ao ponto 10):
    - os avisos de stock: ficam até 12 meses por mandar e 30 dias depois de mandados;
    - o registo das automações (`automation_runs`): 24 meses;
    - o carrinho e o pagamento abandonados: vão a quem é cliente, ou a quem
      só está na newsletter, como marketing e com o link para sair.

    O `model:prune` apaga estes três. O `erase` da ficha de contacto também apaga as corridas e os avisos de stock.

## Fase 4: campanhas

O que muda no deploy:

- **Migrações, as duas aditivas:**
  - `2026_12_04_000010`: `newsletter_subscriptions.topics` (json, anulável) e `outbound_emails.topic`;
  - `2026_12_04_000020`: em `newsletters`, as colunas `type`, `segment`, `scheduled_at` e `cancelled_at`, mais um índice.

  Nada é preenchido para trás:
  - uma inscrição antiga (`topics` nulo) continua a valer só para o resumo mensal;
  - uma newsletter antiga (`type` nulo) é do tipo newsletter.
- **Agendador:** nada de novo. O `emails:send` começa agora por arrancar as campanhas agendadas que já estão na hora, e só depois manda o resto.
- **PHP 8.4:** o agendamento pelo MCP conta com transações `IMMEDIATE` no SQLite, e o Laravel só as faz a partir do PHP 8.4. A imagem de produção (`webdevops/php-nginx:8.4`) já está nessa versão. Não baixar a versão.

18. **Consentimento v2 e os quatro temas.** Quem se inscreve agora escolhe
    entre resumo mensal, novidades, promoções e lembretes de compras por
    acabar. Quem já estava inscrito fica só com o resumo mensal: nunca recebe
    novidades, promoções nem a série de boas-vindas sem escolher no centro de
    preferências. Os textos novos (pt/es/en/fr) já não prometem "1 por mês".
    Vê-os antes do push e junta-os à política de privacidade (ponto 10).
19. **Centro de preferências** (`/email/preferencias/...`, link assinado em
    todos os emails de marketing).
    - Quem está confirmado pode pôr e tirar temas pelo link, sem nova confirmação. É o costume dos centros de preferências.
    - Um link reencaminhado deixa outra pessoa mudar os temas desse endereço.
    - Quem está pendente ou saiu passa sempre pela confirmação por email: o link nunca cria nem reaviva um consentimento.
    - "Sair de tudo" tira também o endereço das ofertas da conta de cliente.
    - Tirar "lembretes" corta os emails de carrinho e de pagamento abandonados, mesmo a clientes.
20. **Formulário no rodapé da montra.**
    - Funciona com a loja fechada.
    - Limite por IP: 5 por minuto e 20 por dia.
    - Pede sempre a confirmação por email, e a resposta é igual quer o endereço exista quer não.
    - Para o mesmo endereço, uma nova confirmação só sai 10 minutos depois da anterior.
    - Depois do deploy, vê o rodapé num ecrã largo e num telemóvel: passou a ter cinco colunas.
21. **Campanhas** (Marketing → Campanhas). Há cinco tipos:

    | Tipo | Família | Tema |
    |---|---|---|
    | newsletter | marketing | resumo mensal |
    | lançamento | marketing | novidades |
    | promoção | marketing | promoções |
    | clientes | cliente | — |
    | aviso de serviço | transacional, sem cupão nem produtos | — |

    - **Destinatários:** cada campanha escolhe um segmento pronto e mostra a frase dos destinatários antes de mandar.
    - **Agendar:** das 9:00 às 19:59 (Lisboa), entre 10 minutos e 90 dias à frente.
    - **Envio:** sai uma campanha de cada vez. O aviso de serviço não espera pelas outras.
    - **Atraso:** uma campanha que fique mais de 2 horas atrasada por outra razão volta a rascunho, e chega um alerta. Por exemplo, um agendador parado, ou um fornecedor de email em baixo mais de 2 horas.
    - **Exceções ao atraso:**
      - uma campanha à espera de outra que ainda está a sair não volta a rascunho: arranca quando a outra acabar;
      - se o agendador parar a meio de um envio, as campanhas que ficaram na hora durante a paragem arrancam mais tarde, sem alerta;
      - o marketing continua a esperar pelas 9:00.
    - **Recusas:** uma campanha que deixe de ser válida também volta a rascunho, com alerta. O mesmo vale para uma campanha sem destinatários.
    - **Contagens:** a newsletter simples deixou de escrever linhas para quem está suprimido ou não tem o tema. A contagem de destinatários desce, e essas pessoas já não aparecem como "saltadas".
22. **MCP das campanhas:**
    - Ferramentas: `campaigns_list`, `campaign_get`, `campaign_save_draft`, `campaign_send_test` (só para o teu próprio email, 10 por hora por chave), `campaign_schedule` em dois passos e `campaign_cancel`.
    - Não há "mandar já" pelo MCP.
    - O primeiro passo do agendamento mostra o assunto, o conteúdo, os destinatários, a hora e o aviso de newsletter recente.
    - A confirmação dura 10 minutos, serve uma só vez e fica presa ao conteúdo, ao número de destinatários, à hora, à conta e à chave. Se alguma coisa mudar, nada se agenda.
23. **Boas-vindas da newsletter** (`newsletter_welcome`) nasce desligada. Tem dois emails:
    - "A história da 12studio", a quem confirmar depois de a ligares e escolher novidades;
    - 4 dias depois de o primeiro sair, até ao 11.º dia, "Os mais procurados": as peças mais vendidas nos últimos 90 dias ou, sem vendas, as mais recentes. Sem peças visíveis, não sai.

    **Antes de ligar, revê o texto do primeiro email** em Marketing → Templates. Ele afirma coisas sobre a loja.
24. **A lista de espera**, ao confirmar o convite, fica com resumo mensal,
    novidades e promoções, sem lembretes, porque o convite não os menciona.
    Se essa pessoa vier a comprar, não recebe lembretes de carrinho nem de
    pagamento até os marcar no centro de preferências.

## Fase 5: métricas

O que muda no deploy:

- **Migração aditiva** `2026_12_05_000010`:
  - a tabela nova `email_links`;
  - `carts.attribution` e `checkouts.attribution` (json, anuláveis);
  - em `orders`, as colunas anuláveis `attribution_link_id`, `attribution_source_type` e `attribution_source_id`, com índices.

  Nada é preenchido para trás. As encomendas antigas ficam sem origem.
- **Agendador:** nada de novo. O `model:prune` passa a apagar as `email_links` com mais de 24 meses.
- **PHP 8.4:** continua a valer o aviso da Fase 4. Não baixar a versão da imagem.

25. **A medição de cliques nasce desligada** (Marketing → Painel, só o dono,
    com a password). Desligada:
    - nenhum link é trocado;
    - os links `/e/...` já mandados continuam a abrir, mas não contam;
    - as compras até 7 dias depois de cliques já registados continuam a ser atribuídas.

    **Antes de ligar, a política de privacidade tem de falar dos cliques** (ponto 26).
26. **Política de privacidade** (junta ao ponto 10). Com a medição ligada:
    - os links da própria loja nos emails de marketing e de cliente passam por `/e/...`;
    - guarda-se por link de cada email quantas vezes foi aberto, o primeiro clique e o último, durante 24 meses;
    - não se guarda IP nem browser, e o clique não põe cookies;
    - se a pessoa já tinha carrinho, o clique fica lembrado nesse carrinho;
    - uma compra paga até 7 dias depois do clique é ligada ao email (pelo carrinho ou pelo mesmo endereço de email), para saber que campanha a trouxe;
    - não se medem aberturas;
    - o exportar da ficha de contacto inclui os cliques (sem os links) e a origem das encomendas;
    - o apagar remove os cliques e tira a origem das encomendas.
27. **O log do proxy (NPM) regista o IP, o browser e o `/e/<token>` de cada
    clique.** A promessa "sem IP" vale para a base de dados da loja. No proxy,
    depende do tempo que esse log é guardado (ver a secção Logs).
    O `laravel.log` também pode ficar com um bocado do token: o rasto de
    um erro no `/e/` mostra os primeiros 15 caracteres, a não ser que o PHP
    tenha `zend.exception_ignore_args=On`. Esse é o valor de produção do
    php.ini. Confirma no servidor:
    `docker compose exec -T app php -i | grep exception_ignore_args`.
    Com 15 dos 32 caracteres não se abre o link, mas o combinado é não
    haver tokens nos logs.
28. **Antivírus e filtros de email abrem links sozinhos.** Contam como
    cliques, por isso "pessoas que clicaram" fica inflacionado. Pelo
    caminho do email, um destes cliques pode até ligar uma compra a uma
    campanha. Lê os números como tendência, não como contagem exata.
29. **O que conta como venda de uma campanha:**
    - só encomendas da montra pagas (não as manuais, as da Etsy nem as registadas no backoffice);
    - o clique mais recente dos 7 dias antes do pagamento;
    - as encomendas canceladas ou reembolsadas saem da receita.

    Os números estão nas campanhas, nas automações (últimos 30 dias), no painel (este mês e o anterior) e no MCP (`campaigns_list`, `campaign_get`, `automations_list`, `marketing_overview`).

## Fase 6: línguas

O que muda no deploy:

- **Migração aditiva** `2026_12_06_000010`:
  - a coluna anulável `locale` em `users`, `orders`, `newsletter_subscriptions`, `stock_alerts`, `notify_subscriptions`, `outbound_emails` e `newsletters`;
  - `email_templates.locale`, com o valor constante `'pt'`;
  - o índice único `email_templates_key_unique` é trocado por `email_templates_key_locale_unique` (`key`, `locale`), com `DROP INDEX` e `CREATE UNIQUE INDEX`. Nenhuma tabela é reconstruída.

  Nada é preenchido para trás. Quem já existe fica em português até voltar a comprar, entrar ou inscrever-se.
- **Fila:** o `queue:restart` do deploy chega. Os emails já na fila saem como até aqui, em português.
- **PHP 8.4:** continua a valer o aviso da Fase 4.

30. **"Emails na língua do cliente" nasce desligado** (Marketing → Templates, no topo, só o dono, com a password). Desligado:
    - os emails automáticos, de encomenda e de conta saem em português, como hoje, mesmo para quem tem outra língua guardada;
    - a língua de cada pessoa continua a ser guardada, para quando ligares.

    Duas coisas não dependem do interruptor:
    - **as campanhas** saem na língua escolhida em cada uma (ponto 33);
    - **as respostas às conversas** já saíam na língua da conversa antes desta fase.

    O link de confirmar a newsletter também já seguia a língua da página onde a pessoa se inscreveu, e continua a seguir.
31. **Antes de ligar, rever os textos em espanhol, inglês e francês.** Fomos nós que os escrevemos, a partir dos textos de origem em português.
    - Estão em `lang/{es,en,fr}/emails.php`. No editor de cada template, escolhe a língua e manda um teste a ti próprio.
    - **Os textos em português que já alteraste no backoffice não passam para as outras línguas.** Cada língua começa no texto de origem traduzido. Se mudaste um assunto ou uma introdução em português, faz o mesmo em cada língua.
    - O francês usa espaços normais antes de `: ; ? !`, não os espaços finos da tipografia francesa.
    - Quando não há nome, a saudação usa "there" (en) e "à toi" (fr). Confirma que te soa bem.
    - Os nomes das variantes (tamanho, cor) ficam em português em todas as línguas, porque são os do registo da encomenda. Os nomes dos produtos saem traduzidos quando há tradução.
32. **Os emails para a equipa ficam sempre em português.** As encomendas manuais, as da Etsy e as escritas no backoffice não têm língua, por isso os emails delas saem em português.
33. **Campanhas por língua** (Marketing → Campanhas, campo "Língua"):
    - "Todas, em português" é o que há hoje: vai a toda a gente, em português.
    - Escolher uma língua manda a campanha só a quem tem essa língua guardada (primeiro a da inscrição, depois a da conta com o mesmo email), já nessa língua. Quem não tem língua guardada conta como português.
    - Para falar com todos na língua de cada um, faz uma campanha por língua.
    - **Uma língua que a loja desligou fica sem destinatários.** Uma campanha nessa língua é recusada ao agendar ou ao enviar, por "sem destinatários". Nunca sai em português às escondidas.
    - O agendamento pelo MCP (`campaign_schedule`) prende o código de confirmação à língua: mudar a língua obriga a pedir outro código.
34. **Desligar uma língua da loja mais tarde:**
    - Os links de sair, das preferências e de confirmar a newsletter já mandados continuam a abrir. Mostram a página em português, porque o link de sair nunca expira.
    - O `List-Unsubscribe` é sempre sem prefixo de língua.
    - **Os links de produtos e da loja em emails já mandados nessa língua (`/fr/produtos/...`) passam a dar 404.** É o mesmo que acontece na montra.
35. **Templates por língua no MCP:** `template_get`, `template_preview` e `template_save` aceitam `locale` (por omissão `pt`). Uma língua que a loja não tem é recusada. O código de confirmação do `template_save` fica preso à língua. O `templates_list` mostra que línguas têm texto gravado. Não há ferramenta MCP para o interruptor: fica só no backoffice, só para o dono.
36. **Voltar atrás com a migração** (`migrate:rollback`): só funciona enquanto não houver templates gravados noutras línguas. Se houver, o `down()` para com uma mensagem a pedir para os apagar primeiro. Apagar um template de outra língua não mexe no português.

## Fase 7: horas e limite de envio

O que muda no deploy:

- **Não há migração.** Os valores ficam na tabela `settings`, como as outras definições.
- **Nada muda sem tu mexeres.** Sem nada gravado, as regras são as de hoje: envios entre as 9:00 e as 20:00 de Lisboa e 1 email de marketing ou de cliente por pessoa e por dia.

37. **Horas e limite de envio** (Marketing → Painel, cartão "Horas e limite de envio"). Qualquer admin vê os valores; só tu os mudas, com a password.
    - Começar: entre as 7:00 e as 12:00.
    - Parar: entre as 17:00 e as 22:00.
    - Limite: de 1 a 3 emails por pessoa e por dia, somando marketing e cliente.

    Os emails de encomenda e de conta não esperam nem contam, como até aqui.
38. **O que acontece ao mudar:**
    - os emails que já estão à espera saem à hora que tinham marcada e só então passam pelas regras novas (antecipar o início ou subir o limite não os liberta mais cedo);
    - a janela de agendar campanhas (no backoffice e no MCP) passa a ser a nova: do início até um minuto antes do fim;
    - **uma campanha já agendada fora da janela nova continua agendada.** Quando arranca, os emails esperam pela hora de início seguinte. Se não for isso que queres, muda-lhe a hora.
39. **MCP:** o `marketing_overview` mostra as regras (`sending_rules`). Não há ferramenta para as mudar.
40. **Subir o limite para 2 ou 3** faz chegar mais emails às mesmas pessoas no mesmo dia. Com um domínio novo, mantém 1 nas primeiras semanas (ver Riscos no desenho: entregabilidade).

## Fase 8: aniversário da 1.ª compra

No deploy não muda nada: não há migração e o agendador fica igual. A automação nova entra no varrimento das automações, que já corre a cada 10 minutos.

41. **"Aniversário da primeira compra"** (Marketing → Automações) **nasce desligada.**
    - Quando a ligares, manda um email no dia (de Lisboa) em que faz um, dois, três... anos da primeira compra paga na montra.
    - Não leva desconto.
    - Família cliente: só sai a quem está na base de clientes. Respeita as horas e o limite de envio.
42. **O que conta como primeira compra:** a encomenda da montra paga mais antiga da pessoa, pela conta ou pelo email.
    - Não contam as encomendas canceladas ou reembolsadas.
    - Não contam as da Etsy, as manuais nem as registadas no backoffice.
    - Quem fez uma compra paga nos últimos 30 dias, por qualquer canal, não recebe o email desse ano.
    - Quem comprou a 29 de fevereiro recebe-o a 28 de fevereiro nos anos que não são bissextos.
43. **Um dia sem agendador perde os aniversários desse dia.** Não há recuperação.
44. **Antes de ligar, revê o texto** (Marketing → Templates, "Aniversário da primeira compra") e as traduções em espanhol, inglês e francês.

## Fase 9: calendário de datas sazonais

No deploy há uma migração aditiva: a tabela nova `marketing_dates`, para as tuas próprias datas. O `php artisan migrate` do deploy trata dela. O agendador fica igual.

45. **"Próximas datas"** (Marketing → Painel) mostra as datas sazonais dos próximos 90 dias e até quando convém preparar a campanha de cada uma. A contagem é feita pelo dia de Lisboa.
    - Datas do catálogo: Ano Novo, Dia dos Namorados, Dia do Pai, Páscoa, Dia da Mãe, Dia da Criança, regresso às aulas, Halloween, Black Friday, Cyber Monday e Natal.
    - O calendário só sugere. Não agenda nem manda nada.
46. **"Criar campanha"** abre uma campanha nova do tipo Promoção, com um assunto sugerido. Os assuntos não prometem descontos. Podes mudar tudo antes de gravar.
47. **"Gerir datas":** acrescenta as tuas próprias datas (nome, dia, dias de antecedência de 0 a 90, assunto opcional) ou esconde as do catálogo que não te interessam.
    - Qualquer admin pode fazê-lo, sem password, porque nada disto manda emails.
    - Uma data a 29 de fevereiro aparece a 28 nos anos que não são bissextos.
48. **MCP:** a ferramenta de leitura `marketing_calendar` dá as mesmas datas (por omissão, 90 dias a partir de hoje, até 365).

## Fase 10: bloco de colunas

No deploy não muda nada: não há migração e o agendador fica igual.

49. **Bloco "Colunas"** no editor de campanhas e newsletters: 2 ou 3 colunas lado a lado, cada uma com imagem (da biblioteca de imagens, como o bloco de imagem), título, texto e botão.
    - Serve nos mesmos tipos de campanha que o bloco de imagem.
    - No texto da coluna, `**assim**` sai a negrito.
    - O botão precisa de etiqueta e de link.
50. **No telemóvel as colunas empilham.** Há programas de email que ignoram esse estilo (alguns Outlook, por exemplo). Nesses, as colunas ficam lado a lado também no telemóvel. Antes da primeira campanha a sério, manda um teste para ti e vê-o no telemóvel.
51. **As campanhas sem colunas saem exatamente como até aqui:** o HTML é igual, byte a byte.
52. **MCP:** o rascunho de campanha (`campaign_save_draft`) aceita o bloco `columns`.

## Fase 11: testes A/B do assunto

O deploy traz uma migração aditiva: colunas novas, todas anuláveis, em `newsletters` e em `outbound_emails`. O `php artisan migrate` trata dela e tem de correr antes de o código novo começar a enviar, como já acontece no deploy normal.

53. **Segundo assunto (B)** no editor de campanhas. É opcional: sem ele, a campanha sai exatamente como até aqui.
    - Para usar o B, a medição de cliques tem de estar ligada e a campanha tem de ter pelo menos 100 pessoas. Sem isso, o B é recusado ao gravar, ao agendar e ao enviar.
    - Uma parte da audiência (10, 20, 30, 40 ou 50 %; por omissão 20 %) recebe metade o A e metade o B.
    - Ao fim de 1 a 24 horas (por omissão 4) ganha o assunto com mais pessoas a clicar, em proporção dos enviados. Num empate, ou sem cliques, ganha o A.
    - O resto da audiência recebe o vencedor e continua a respeitar as horas e o limite de envio.
54. **Enquanto o teste espera, a campanha está "a enviar"**: as outras campanhas agendadas esperam pela vez delas. Com uma espera de 24 horas, uma campanha agendada para essa altura sai mais tarde.
55. **"Parar o envio do resto":** uma campanha com teste A/B pode ser parada a meio. O que já saiu fica, e o resto não sai. As campanhas sem teste ficam como até aqui: só se cancelam antes de começar.
56. **O envio de teste** de uma campanha A/B manda-te dois emails, um com cada assunto.
57. **Resultados:** a página da campanha e o `campaign_get` do MCP mostram, para o A e para o B, quantos saíram, quantas pessoas clicaram, a taxa e o vencedor.
58. **MCP:** o `campaign_save_draft` aceita `subject_b`, `ab_share` e `ab_wait_hours`. A confirmação do `campaign_schedule` muda se algum dos três mudar.
59. **Os cliques de antivírus de email contam** para as duas taxas, como em todas as estatísticas de cliques. Com amostras pequenas, o vencedor pode ser ruído.
60. **Uma campanha A/B parada a meio não se apaga.** Guarda o que saiu e os resultados. Só se apagam rascunhos e campanhas canceladas antes de arrancar.
61. **Se a enviares perto da hora de parar**, poucos emails do teste saem antes da decisão. Nesse caso o vencedor escolhe-se quase sem dados e, sem cliques, ganha o A. O painel de envio avisa disto.

## Fase 12: segmentos à medida

O deploy não tem migração: o segmento fica na coluna `segment` que já existe. O agendador também não muda.

62. **Segmento "À medida"** no editor de campanhas. Pode ter de 1 a 10 condições, combinadas com "todas" ou "qualquer uma". As condições disponíveis são:
    - comprou, ou não comprou, de uma categoria ou um produto;
    - número de compras;
    - total gasto;
    - há quanto tempo foi a última compra;
    - tem conta;
    - há quanto tempo se inscreveu (só marketing);
    - tema (só marketing).
63. **Nunca alarga a audiência.** O segmento filtra sempre dentro da população normal do tipo de campanha:
    - nas campanhas de marketing, só inscritos confirmados com o tema certo;
    - nas campanhas de clientes, só a base de clientes.

    Um comprador que não se inscreveu nunca entra numa campanha de marketing.
64. **"Compra"** quer dizer o mesmo que no CRM e nos segmentos prontos: uma encomenda paga, de qualquer canal (montra, Etsy, manual), que não foi cancelada nem reembolsada.
65. **A contagem de destinatários do editor** sai do mesmo código que o envio. O número que vês é o número que sai, menos os suprimidos e os que mudam entretanto.
66. **MCP:**
    - o `campaign_save_draft` aceita o segmento `custom`, com as mesmas regras;
    - o `campaign_get` mostra-o com a frase em português;
    - a confirmação do `campaign_schedule` muda se mudar alguma condição.

## Fase 13: "Viu e não comprou"

No deploy há uma migração aditiva: a tabela nova `product_views`. O `php artisan migrate` trata dela. O `model:prune` que já está agendado passa a limpar também esta tabela, sem mais nada a configurar.

67. **Registo de visitas a produtos** (Marketing → Painel, interruptor "Visitas a produtos"). **Nasce desligado.** Só tu o ligas, com a password.
    - Quando está ligado, guarda que produto um cliente viu, quantas vezes e quando.
    - Só regista clientes com conta e sessão iniciada. Não regista visitantes, equipa, contas desativadas, nem quem recusou ofertas ou pediu para ser apagado.
    - Não usa cookies, nem IP, nem browser.
    - As visitas apagam-se ao fim de 90 dias sem uma nova.
68. **Antes de ligar o registo, a política de privacidade tem de falar das visitas a produtos.** As páginas legais continuam por gravar.
69. **Automação "Viu e não comprou"** (Marketing → Automações). **Nasce desligada.** Precisa também do registo de visitas ligado; se desligares o registo, deixa de mandar.
    - A quem manda: quem viu produtos entre 24 e 72 horas atrás, não comprou desde a primeira dessas visitas e não tem carrinho com coisas nas últimas 72 horas (esse caso é do carrinho abandonado).
    - O que manda: um email com até 3 desses produtos que ainda estejam à venda, sem desconto.
    - Frequência: no máximo um a cada 30 dias por pessoa.
    - Quem recusou ofertas não o recebe, mesmo que esteja inscrito na newsletter com lembretes.
70. **Desligar o registo não apaga as visitas já guardadas.** Caducam sozinhas ao fim de 90 dias.
71. **Ficha de contacto:** o exportar inclui as visitas (produto, número de visitas e datas). O apagar da pessoa apaga-as.
72. **Antes de ligar, revê o texto** (Marketing → Templates, "Viu e não comprou") e as traduções em espanhol, inglês e francês.
