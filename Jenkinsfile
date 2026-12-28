// Pipeline adaptado do projeto qrcode: testes por suite com budgets de tempo,
// lint, build com tag :previous para rollback e health-gate com rollback
// automatico.
//
// APP_DIR e so o diretorio de ESTADO do servidor (.env + storage/), criado
// pelo docker/bootstrap-env.sh — nao e um checkout do repo como no qrcode. O
// codigo e os assets chegam sempre pela imagem; nada em APP_DIR e servido.

// Aviso no #sistema do Discord (deploy comecou / OK / falhou / rollback).
//
// Quem envia e a app que esta no ar (`alerts:deploy`), com o webhook das
// Definicoes -> Alertas. Se ela nao conseguir (container em baixo, canal sem
// webhook, versao ainda sem o comando), fica de reserva a credencial "Secret
// text" `12studio-discord-webhook-sistema`, que e opcional.
//
// Nunca parte o build: sem nenhuma das duas, ou com o Discord em baixo, o
// deploy segue calado. Por isso withCredentials aqui e nao credentials() no
// environment — esse exige que a credencial exista, senao nenhum build arranca.
//
// O texto chega a app pelo stdin e nao pelo withEnv, que expande $VARIAVEIS
// nos valores: um commit com "$REDIS_PASSWORD" na mensagem punha a password
// no Discord. Corre como `application` para nao deixar logs do root, que o
// php-fpm depois nao escrevia. A seguir a um rollback o container acabou de
// arrancar, por isso ai tenta durante uns segundos.
//
// O JSON e montado a mao (com escape) em vez de JsonOutput, que a sandbox do
// Jenkins pode pedir para aprovar. O curl e o do agente, ou o da imagem da app
// quando o agente nao o tem.
def discord(String title, String level, String description = '') {
    def colors = [info: 3900150, success: 2278750, danger: 15680580]
    def escape = { String text -> text.replace('\\', '\\\\').replace('"', '\\"').replace('\n', '\\n').replace('\r', '') }
    def json = '{"embeds":[{"title":"' + escape(title) + '","description":"' + escape(description) +
        '","color":' + colors[level] + '}],"allowed_mentions":{"parse":[]}}'

    try {
        writeFile file: '.discord-message.txt', text: title + '\n' + description, encoding: 'UTF-8'
        def sent = withEnv(["ALERT_LEVEL=${level}"]) {
            sh(returnStatus: true, script: '''
                # Uma app presa no arranque nao pode segurar o build: o seguinte
                # fica a espera deste (disableConcurrentBuilds).
                limit=''
                if command -v timeout > /dev/null 2>&1; then limit='timeout 30'; fi
                tries=1
                if [ -f .deploy-rolled-back ]; then tries=6; fi
                for i in $(seq 1 $tries); do
                    if $limit docker compose exec -T -u application app php artisan alerts:deploy php://stdin --level="$ALERT_LEVEL" < .discord-message.txt; then
                        exit 0
                    fi
                    if [ "$i" -lt "$tries" ]; then sleep 5; fi
                done
                exit 1
            ''') == 0
        }

        if (sent) {
            return
        }

        writeFile file: '.discord-payload.json', text: json, encoding: 'UTF-8'
        withCredentials([string(credentialsId: '12studio-discord-webhook-sistema', variable: 'DISCORD_WEBHOOK')]) {
            sh '''
                # O URL do webhook vai pelo stdin (`-K -`, printf e do shell)
                # e nao como argumento: assim nao aparece no `ps` da maquina,
                # que e partilhada.
                if command -v curl > /dev/null 2>&1; then
                    printf 'url = "%s"' "$DISCORD_WEBHOOK" | curl -fsS -m 10 -K - -H 'Content-Type: application/json' -d @.discord-payload.json > /dev/null || true
                else
                    docker run --rm -i -e DISCORD_WEBHOOK ${IMAGE_NAME}:latest \
                        sh -c 'curl -fsS -m 10 -H "Content-Type: application/json" -d @- "$DISCORD_WEBHOOK"' \
                        < .discord-payload.json > /dev/null 2>&1 || true
                fi
            '''
        }
    } catch (err) {
        echo "Aviso do Discord nao saiu, nem pela app nem pela credencial (${err.getMessage()}) — o deploy continua."
    }
}

// "abc1234 — mensagem do commit", para os avisos.
// So o main vai para producao (revisao de seguranca de 2026-11-27). Num job
// multibranch o ramo vem no BRANCH_NAME; num job de pipeline simples, no
// GIT_BRANCH ("origin/main"). Sem nenhum dos dois, o commit tem de ser o do
// origin/main. Falha fechada: sem saber o ramo nao ha deploy, e o aviso do
// Discord diz "sem deploy".
def isMain() {
    def branch = (env.BRANCH_NAME ?: env.GIT_BRANCH ?: '').replaceFirst('^origin/', '')

    if (branch != '') {
        return branch == 'main'
    }

    // A referencia completa e com --verify: um ramo ou uma tag chamados
    // "origin/main" nao a podem tapar, e qualquer falha conta como "nao e".
    def same = sh(
        script: 'h=$(git rev-parse --verify HEAD) && m=$(git rev-parse --verify refs/remotes/origin/main) && [ -n "$h" ] && [ "$h" = "$m" ]',
        returnStatus: true,
    )

    return same == 0
}

def commitLabel() {
    try {
        return sh(script: 'git log -1 --pretty="%h — %s"', returnStdout: true).trim()
    } catch (err) {
        return env.GIT_COMMIT ?: '?'
    }
}

pipeline {
    agent any

    environment {
        IMAGE_NAME = '12studio'
        COMPOSE_FILE = 'docker-compose.yml'
        APP_DIR = '/home/cinhos/projects/12studio/app/12studio'
        // Redis PARTILHADO da rede `Projects` — o container chama-se mesmo
        // `redis` e o DNS do Docker resolve-o a partir do app. O 12studio nao
        // corre instancia propria (ver docker-compose.yml).
        REDIS_HOST = 'redis'
        // A instancia corre com --requirepass. A password NAO pode viver aqui:
        // este ficheiro esta no git. Vem de uma credencial "Secret text" do
        // Jenkins com este ID — que TEM de existir, senao nenhum build arranca.
        // Usar credentials() em vez de uma string tem um segundo efeito que
        // interessa: o Jenkins mascara o valor na consola, e sem isso o `sh`
        // imprimia a password no log a cada build.
        REDIS_PASSWORD = credentials('12studio-redis-password')
    }

    options {
        // Um build de cada vez (verificacao de 2026-11-30). Dois pushes
        // seguidos punham o segundo num `workspace@2`, que para o compose e
        // outro projeto: nascia um segundo `app` sobre o mesmo storage/ e a
        // mesma SQLite, com dois agendadores e dois workers (emails e backups
        // em duplicado). O segundo build espera pelo primeiro.
        disableConcurrentBuilds()
    }

    stages {
        stage('Test Unit') {
            steps {
                timeout(time: 6, unit: 'MINUTES') {
                    sh '''
                        docker build --pull --target build -t ${IMAGE_NAME}-test .
                        docker run --rm \
                            -e APP_ENV=testing -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
                            -e SESSION_DRIVER=array -e CACHE_STORE=array -e QUEUE_CONNECTION=sync \
                            -e MAIL_MAILER=array -e BCRYPT_ROUNDS=4 \
                            ${IMAGE_NAME}-test sh -c '
                                composer install --no-interaction &&
                                echo "APP_KEY=" > .env && php artisan key:generate &&
                                php artisan test --testsuite=Unit
                            '
                    '''
                }
            }
        }

        stage('Test Feature') {
            steps {
                timeout(time: 12, unit: 'MINUTES') {
                    sh '''
                        docker run --rm \
                            -e APP_ENV=testing -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
                            -e SESSION_DRIVER=array -e CACHE_STORE=array -e QUEUE_CONNECTION=sync \
                            -e MAIL_MAILER=array -e BCRYPT_ROUNDS=4 \
                            ${IMAGE_NAME}-test sh -c '
                                composer install --no-interaction &&
                                echo "APP_KEY=" > .env && php artisan key:generate &&
                                php artisan test --testsuite=Feature
                            '
                    '''
                }
            }
        }

        stage('Lint') {
            steps {
                timeout(time: 6, unit: 'MINUTES') {
                    sh '''
                        docker run --rm ${IMAGE_NAME}-test sh -c '
                            composer install --no-interaction &&
                            vendor/bin/pint --parallel --test &&
                            vendor/bin/phpstan analyse --no-progress
                        '
                    '''
                }
            }
        }

        // Portoes do frontend. O `vite build` nao verifica tipos: sem este
        // stage um erro de TypeScript, uma regra de hooks (ou do React
        // Compiler) violada ou um ficheiro por formatar chegavam a producao
        // com o build verde. Sao os mesmos comandos do `composer ci:check`, com
        // os testes do que corre no browser (Vitest, resources/js/test): a
        // logica do /finalizar que nenhum teste PHP ve.
        //
        // A imagem de teste e o stage `build` do Dockerfile, que acaba com
        // `npm prune --omit=dev`: o eslint e o prettier ja la nao estao, e o
        // `npm ci` repoe-os — so neste container, que e descartado. As rotas
        // do Wayfinder (resources/js/{actions,routes,wayfinder}), de que o tsc
        // precisa, ja vem geradas na imagem.
        stage('Lint Frontend') {
            steps {
                timeout(time: 10, unit: 'MINUTES') {
                    sh '''
                        docker run --rm ${IMAGE_NAME}-test sh -c '
                            npm ci &&
                            npm run lint:check &&
                            npm run format:check &&
                            npm run types:check &&
                            npm test
                        '
                    '''
                }
            }
        }

        stage('Build') {
            when { expression { isMain() } }
            steps {
                sh '''
                    # O .env de producao vive em APP_DIR, fora do workspace, e
                    # e a primeira coisa de que o deploy precisa. Se ainda nao
                    # existir, nasce do .env.example — ver docker/bootstrap-env.sh.
                    #
                    # Corre dentro da imagem de teste (ja construida, tem PHP e
                    # openssl) com APP_DIR montado: o agente do Jenkins e um
                    # container, e o compose resolve os mounts no HOST. Escrever
                    # o caminho a partir daqui punha o ficheiro do lado errado.
                    docker run --rm -v ${APP_DIR}:/appdir \
                        -e REDIS_HOST -e REDIS_PASSWORD \
                        ${IMAGE_NAME}-test \
                        sh /app/docker/bootstrap-env.sh /app/.env.example /appdir/.env

                    # Tag de rollback: a imagem atual passa a :previous ANTES
                    # do build — um deploy mau reverte com um re-tag.
                    docker tag ${IMAGE_NAME}:latest ${IMAGE_NAME}:previous || true

                    docker compose build --pull

                    # Smoke da config do nginx ANTES do swap. O entrypoint da
                    # imagem corre o provisioning (go-replace nos templates)
                    # seja qual for o comando, e so depois faz exec — por isso
                    # este `nginx -t` valida exatamente a config com que o
                    # container vai arrancar. Sem esta linha, um erro de config
                    # so aparece no health check, com o container antigo ja
                    # trocado e a fila de deploy a reverter (aconteceu: uma
                    # diretiva duplicada matava o nginx em loop de reinicio).
                    docker run --rm ${IMAGE_NAME}:latest nginx -t
                '''
            }
        }

        stage('Deploy') {
            when { expression { isMain() } }
            options {
                // Com um build de cada vez (disableConcurrentBuilds), um
                // migrate preso num tranco da SQLite parava todos os builds
                // seguintes. Um deploy normal leva um ou dois minutos.
                timeout(time: 15, unit: 'MINUTES')
            }
            steps {
                script {
                    discord('🚀 Deploy começou', 'info', commitLabel())
                }
                sh '''
                    # 1. Swap do container. Os assets NAO se constroem aqui:
                    #    vem dentro da imagem (Dockerfile, npm run build:ssr),
                    #    por isso codigo e assets trocam ao mesmo tempo e um
                    #    rollback da imagem repoe os dois em conjunto. Construi-
                    #    los para um public/ montado punha assets novos a servir
                    #    por codigo antigo — e o vite esvazia o build/ antes de
                    #    escrever, deixando o container em producao sem assets
                    #    durante o build.
                    docker compose up -d --remove-orphans

                    # 1b. O worker da fila e o agendador param ate as migracoes
                    #     correrem. O supervisor arranca-os com o container
                    #     (autostart=true, que fica para os reinicios depois de
                    #     um crash), ja com o codigo novo e antes das tabelas
                    #     novas: um email enviado nessa janela falhava (o pior,
                    #     a confirmacao da encomenda com a referencia
                    #     Multibanco). Voltam a arrancar no passo 3, depois do
                    #     migrate e do optimize. Num rollback, o `up -d` da
                    #     imagem anterior cria o container de novo e o
                    #     supervisor arranca-os com ela. As tentativas: o
                    #     supervisor pode ainda nao estar a ouvir logo a seguir
                    #     ao `up -d` (o arranque do container faz antes um chown
                    #     de /app/storage, que demora com muitas fotografias) —
                    #     ate um minuto. Se o build for interrompido a meio, o
                    #     `post { aborted }` volta a arranca-los.
                    workers_stopped=0
                    for i in $(seq 1 30); do
                        if docker compose exec -T app supervisorctl stop 'queue-worker:*' 'scheduler:*'; then
                            workers_stopped=1
                            break
                        fi
                        sleep 2
                    done
                    if [ "$workers_stopped" -ne 1 ]; then
                        echo "Aviso: nao consegui parar o worker e o agendador antes das migracoes."
                    fi

                    # 2. BACKUP DA BD ANTES do migrate: o rollback repoe a
                    #    imagem, nao as migracoes —
                    #    com SQLite, o backup pre-migracao e o ponto de restauro.
                    #
                    #    mcp:install logo a seguir ao migrate (precisa da tabela
                    #    oauth_clients): cria as chaves RSA do Passport e o
                    #    cliente de chaves pessoais so se faltarem. Era um passo
                    #    manual e foi esquecido — sem ele criar uma chave de API
                    #    dava 500. Corre como root, mas o chown do passo 3 da as
                    #    chaves ao application; sem isso a oauth-private.key
                    #    ficava root:root 600 e o php-fpm nao a lia (outro 500).
                    #
                    #    images:variants poe na fila as versoes reduzidas das
                    #    fotografias (produtos e biblioteca da montra) que ainda
                    #    nao as tem ou a quem falta uma largura nova das
                    #    ImageVariants::WIDTHS. Normalmente sao zero (cada upload
                    #    faz as suas); apanha as anteriores a elas e as que
                    #    falharam. Antes do queue:restart, para o worker novo as
                    #    pegar.
                    #
                    #    Se um destes passos falhar, o stage falha e o Health
                    #    Check nem corre: ficava no ar o container novo, a
                    #    meio, sem rollback e sem o chown do passo 3 (ficheiros
                    #    do root que o php-fpm nao escreve). Por isso o `if`:
                    #    o chown corre sempre, e uma falha volta a imagem
                    #    anterior como o Health Check faz (verificacao de
                    #    2026-11-30). As migracoes que ja correram NAO se
                    #    revertem — sao aditivas, e o backup do passo 2 e o
                    #    ponto de restauro.
                    if docker compose exec -T app sh -c '
                        php artisan db:backup &&
                        php artisan migrate --force &&
                        php artisan mcp:install &&
                        php artisan db:seed --force &&
                        php artisan cache:clear &&
                        php artisan storage:link &&
                        php artisan optimize &&
                        php artisan images:variants &&
                        php artisan queue:restart
                    '; then
                        steps_ok=1
                    else
                        steps_ok=0
                    fi

                    # 3. Ownership dos mounts partilhados.
                    #    So a cache do bootstrap/: o resto (app.php, providers.php,
                    #    o bundle do SSR) e codigo e fica do root.
                    docker compose exec -T app chown -R application:application /app/bootstrap/cache /app/storage || steps_ok=0

                    # O worker e o agendador voltam (parados no passo 1b), ja
                    # com as tabelas novas e os ficheiros do application.
                    if [ "$steps_ok" -eq 1 ]; then
                        docker compose exec -T app supervisorctl start 'queue-worker:*' 'scheduler:*' || steps_ok=0
                    fi

                    if [ "$steps_ok" -eq 1 ]; then
                        exit 0
                    fi

                    echo "Um passo do deploy falhou. Estado e logs do container:"
                    docker compose ps app || true
                    docker compose logs --tail 50 app || true

                    # A mesma guarda do Health Check: no primeiro deploy nao ha
                    # :previous para onde voltar.
                    if docker image inspect ${IMAGE_NAME}:previous > /dev/null 2>&1; then
                        echo "Rollback para ${IMAGE_NAME}:previous."
                        docker tag ${IMAGE_NAME}:previous ${IMAGE_NAME}:latest
                        docker compose up -d --remove-orphans
                        docker compose exec -T app chown -R application:application /app/bootstrap/cache /app/storage || true
                        # O container novo ja os arranca (autostart); isto so
                        # garante que nao ficam parados com a imagem anterior.
                        docker compose exec -T app supervisorctl start 'queue-worker:*' 'scheduler:*' || true
                        touch .deploy-rolled-back
                    else
                        echo "Nao existe ${IMAGE_NAME}:previous (primeiro deploy) — nao ha para onde reverter."
                    fi

                    exit 1
                '''
            }
        }

        stage('Health Check') {
            when { expression { isMain() } }
            steps {
                timeout(time: 3, unit: 'MINUTES') {
                    sh '''
                        # O /up e batido DE DENTRO do container. O agente do
                        # Jenkins e ele proprio um container e o servico app nao
                        # publica portas (vive atras do Nginx Proxy Manager), por
                        # isso um `curl http://localhost/up` daqui batia no
                        # proprio Jenkins — o gate respondia por uma maquina que
                        # nada tem a ver com o deploy. E o mesmo /up que a
                        # imagem ja usa no seu HEALTHCHECK (ver Dockerfile).
                        ok=0
                        for i in $(seq 1 24); do
                            if docker compose exec -T app curl -fsS -o /dev/null http://localhost/up; then
                                ok=1
                                break
                            fi
                            sleep 5
                        done

                        if [ "$ok" -eq 1 ]; then
                            echo "Health check OK — /up responde dentro do container."
                            exit 0
                        fi

                        echo "Health check falhou. Estado e logs do container:"
                        docker compose ps app || true
                        docker compose logs --tail 50 app || true

                        # A tag :previous so passa a existir no segundo deploy.
                        # Sem esta guarda o `docker tag` falha, o shell morre no
                        # -e e o rollback fica a meio: imagem por trocar e
                        # container velho no ar, sem ninguem dizer porque.
                        if docker image inspect ${IMAGE_NAME}:previous > /dev/null 2>&1; then
                            echo "Rollback para ${IMAGE_NAME}:previous."
                            docker tag ${IMAGE_NAME}:previous ${IMAGE_NAME}:latest
                            docker compose up -d --remove-orphans
                            # Marca para o aviso do post: "falhou" e "falhou e
                            # voltou atras" sao coisas diferentes para quem le.
                            touch .deploy-rolled-back
                        else
                            echo "Nao existe ${IMAGE_NAME}:previous (primeiro deploy) — nao ha para onde reverter."
                            echo "O container fica como esta, para poderes investigar."
                        fi

                        exit 1
                    '''
                }
            }
        }
    }

    post {
        success {
            script {
                // Num ramo que nao o main so correm os testes: nao houve deploy.
                discord(isMain() ? '✅ Deploy OK' : '✅ Testes OK (sem deploy: não é o main)', 'success', commitLabel())
            }
        }

        failure {
            script {
                def rolledBack = fileExists('.deploy-rolled-back')
                discord(
                    rolledBack ? '↩️ Deploy falhou — rollback feito' : (isMain() ? '❌ Deploy falhou' : '❌ Testes falharam (sem deploy: não é o main)'),
                    'danger',
                    commitLabel() + '\n' + (rolledBack
                        ? 'Um passo do deploy ou o health check falhou e o container voltou à imagem anterior. As migrações NÃO foram revertidas. '
                        : 'Ver a consola do Jenkins: ') + (env.BUILD_URL ?: '')
                )
            }
        }

        // Um build interrompido (abort a mao ou o timeout de 15 minutos do
        // deploy, por exemplo um migrate preso num tranco da SQLite) nao passa
        // pelo `failure`. Se parou entre o stop e o start do worker, os emails
        // ficavam na fila sem ninguem os mandar e sem aviso. So volta a
        // arrancar os dois (no-op se ja estavam a correr) quando ja nao ha
        // migracoes pendentes — com uma a meio, o codigo novo falhava os
        // emails contra tabelas que ainda nao existem; ai ficam parados e o
        // aviso pede para intervir. O abort mata o `docker compose exec`, nao
        // o migrate dentro do container: pode ainda estar a correr.
        aborted {
            script {
                if (isMain()) {
                    def started = sh(returnStatus: true, script: '''
                        if docker compose exec -T app php artisan migrate:status --pending --no-ansi 2>/dev/null | grep -q 'No pending migrations'; then
                            docker compose exec -T app chown -R application:application /app/bootstrap/cache /app/storage || true
                            docker compose exec -T app supervisorctl start 'queue-worker:*' 'scheduler:*'
                        else
                            exit 1
                        fi
                    ''') == 0
                    discord('⏹️ Build interrompido', 'danger', commitLabel() + '\nO build foi interrompido. ' + (started
                        ? 'Não há migrações pendentes: o worker e o agendador estão a correr. '
                        : 'O worker e o agendador podem estar PARADOS (há migrações pendentes, ou o container não respondeu): os emails ficam na fila até alguém intervir. Correr o migrate e depois `supervisorctl start` no container. ') + (env.BUILD_URL ?: ''))
                }
            }
        }

        cleanup {
            sh 'rm -f .deploy-rolled-back .discord-message.txt .discord-payload.json'
        }

        always {
            sh '''
                # A imagem de testes traz PHP, node, vendor/ e node_modules —
                # e reconstruida a cada build e ficava para tras COM TAG. O
                # `image prune` sozinho nunca lhe tocava (so apaga imagens
                # orfas, sem tag nenhuma), por isso a cada rebuild sobrava mais
                # uma copia das camadas antigas sem ninguem a apagar.
                docker image rm -f ${IMAGE_NAME}-test || true

                # Camadas orfas, incluindo a :latest destronada por este build.
                docker image prune -f

                # A cache do BuildKit e o que mais cresce numa maquina de CI e o
                # `image prune` NAO lhe toca. Uma semana chega para os builds
                # seguintes continuarem rapidos sem a deixar crescer sem fim.
                docker builder prune -f --filter until=168h

                # NUNCA por aqui `system prune -a` nem `--volumes`: a maquina e
                # partilhada. O `-a` levava a imagem :previous — que e o unico
                # rollback que ha — e as imagens dos outros projetos; o
                # `--volumes` levava os dados do Redis partilhado e o resto.
                docker system df
            '''
        }
    }
}
