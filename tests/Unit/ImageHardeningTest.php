<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guarda as escolhas de infraestrutura da revisao de seguranca de
 * 2026-11-27, irmao do PublicDocumentRootTest e do EnvFilePermissionsTest.
 * Nesta maquina nao ha Docker: o primeiro build do Jenkins e que as prova a
 * serio; isto impede que voltem atras sem ninguem dar por isso.
 */
class ImageHardeningTest extends TestCase
{
    private function file(string $relativePath): string
    {
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.$relativePath;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function test_node_comes_from_the_official_image_and_not_from_a_piped_script(): void
    {
        $dockerfile = $this->file('Dockerfile');

        $this->assertDoesNotMatchRegularExpression('/curl[^\n]*\|\s*(ba)?sh/', $dockerfile, 'Um script da rede a correr como root no build.');
        $this->assertMatchesRegularExpression('/^FROM node:\d+[\w.-]* AS node$/m', $dockerfile);
        $this->assertStringContainsString('COPY --from=node /usr/local/bin/node /usr/local/bin/node', $dockerfile);
    }

    public function test_the_code_is_not_writable_by_the_web_user(): void
    {
        // Um bug de escrita de ficheiros (upload, importacao) virava codigo
        // a correr para sempre, se o php-fpm pudesse escrever no /app.
        $dockerfile = $this->file('Dockerfile');
        $entrypoint = $this->file('docker/entrypoint-permissions.sh');

        $this->assertDoesNotMatchRegularExpression('/chown\s+-R\s+application:application\s+\/app\s*$/m', $dockerfile);
        $this->assertDoesNotMatchRegularExpression('/chown\s+-R[^\n]*\/app\/public/', $entrypoint);
        $this->assertMatchesRegularExpression('/chown\s+-R\s+application:application\s+\/app\/storage\s+\/app\/bootstrap\/cache/', $entrypoint);
    }

    public function test_the_production_autoloader_has_no_dev_rules(): void
    {
        $this->assertStringContainsString('composer dump-autoload --optimize --no-dev', $this->file('Dockerfile'));
    }

    public function test_the_database_and_backups_are_closed_to_other_accounts(): void
    {
        $this->assertMatchesRegularExpression(
            '/chmod\s+700\s+\/app\/storage\/database\s+\/app\/storage\/backups/',
            $this->file('docker/entrypoint-permissions.sh'),
        );
    }

    public function test_only_main_builds_and_deploys(): void
    {
        $jenkinsfile = $this->file('Jenkinsfile');

        foreach (['Build', 'Deploy', 'Health Check'] as $stage) {
            $this->assertMatchesRegularExpression(
                "/stage\\('{$stage}'\\)\\s*\\{\\s*when\\s*\\{\\s*expression\\s*\\{\\s*isMain\\(\\)\\s*\\}\\s*\\}/",
                $jenkinsfile,
                "O stage {$stage} corre em qualquer ramo.",
            );
        }
    }

    public function test_an_unknown_branch_does_not_deploy(): void
    {
        // Falha fechada: sem saber o ramo, nao ha deploy (e o Discord diz
        // "sem deploy"). Antes, um ramo desconhecido contava como o main.
        $jenkinsfile = $this->file('Jenkinsfile');

        $this->assertStringNotContainsString("branch == ''", $jenkinsfile);
        $this->assertStringContainsString('git rev-parse --verify refs/remotes/origin/main', $jenkinsfile);
        $this->assertDoesNotMatchRegularExpression('/rev-parse\s+origin\/main/', $jenkinsfile);
    }

    public function test_secrets_stay_off_the_command_line(): void
    {
        // A maquina do Jenkins e partilhada: o que vai como argumento aparece
        // no `ps` de toda a gente.
        $jenkinsfile = $this->file('Jenkinsfile');

        $this->assertStringNotContainsString('REDIS_PASSWORD="${REDIS_PASSWORD}"', $jenkinsfile);
        $this->assertDoesNotMatchRegularExpression('/curl[^\n]*-d @\.discord-payload\.json "\$DISCORD_WEBHOOK"/', $jenkinsfile);
    }

    public function test_the_deploy_does_not_run_composer_as_root_in_the_live_container(): void
    {
        $this->assertStringNotContainsString('composer install --no-dev --optimize-autoloader', $this->file('Jenkinsfile'));
    }

    public function test_the_deploy_does_not_hand_the_bootstrap_code_back_to_the_web_user(): void
    {
        // O chown do deploy dava ao php-fpm o bootstrap/ inteiro (app.php,
        // providers.php e o bundle do SSR), desfazendo o "codigo do root".
        $jenkinsfile = $this->file('Jenkinsfile');

        $this->assertDoesNotMatchRegularExpression('/chown\s+-R\s+application:application\s+\/app\/bootstrap\s/', $jenkinsfile);
        $this->assertStringContainsString('chown -R application:application /app/bootstrap/cache /app/storage', $jenkinsfile);
    }

    public function test_the_worker_and_the_scheduler_wait_for_the_migrations(): void
    {
        // O supervisor arranca-os com o container novo, antes das tabelas
        // novas: um email nessa janela falhava. Param logo depois do `up -d`
        // e so voltam depois do migrate e do optimize.
        $jenkinsfile = $this->file('Jenkinsfile');
        $programs = "'queue-worker:*' 'scheduler:*'";

        $up = strpos($jenkinsfile, 'docker compose up -d --remove-orphans');
        $stop = strpos($jenkinsfile, "supervisorctl stop {$programs}");
        $migrate = strpos($jenkinsfile, 'php artisan migrate --force');
        $optimize = strpos($jenkinsfile, 'php artisan optimize');
        $start = strpos($jenkinsfile, "supervisorctl start {$programs}");

        $this->assertNotFalse($up);
        $this->assertNotFalse($stop, 'O deploy nao para o worker e o agendador antes das migracoes.');
        $this->assertNotFalse($migrate);
        $this->assertNotFalse($optimize);
        $this->assertNotFalse($start, 'O deploy nao volta a arrancar o worker e o agendador.');
        $this->assertGreaterThan($up, $stop);
        $this->assertLessThan($migrate, $stop);
        $this->assertGreaterThan($optimize, $start);

        // Os nomes tem de ser os dos programas do supervisor; o autostart
        // fica, para os reinicios depois de um crash.
        $this->assertStringContainsString('[program:queue-worker]', $this->file('docker/queue-worker.conf'));
        $this->assertStringContainsString('[program:scheduler]', $this->file('docker/scheduler.conf'));
        $this->assertStringContainsString('autostart=true', $this->file('docker/queue-worker.conf'));
        $this->assertStringContainsString('autostart=true', $this->file('docker/scheduler.conf'));
    }

    public function test_an_aborted_deploy_starts_the_worker_again_and_warns(): void
    {
        // Um abort ou o timeout do deploy nao passam pelo `failure`: sem isto,
        // um build parado entre o stop e o start deixava os emails na fila.
        $jenkinsfile = $this->file('Jenkinsfile');
        $aborted = strpos($jenkinsfile, 'aborted {');

        $this->assertNotFalse($aborted, 'O pipeline nao trata o build interrompido.');
        $block = substr($jenkinsfile, $aborted, 1800);
        $this->assertStringContainsString("supervisorctl start 'queue-worker:*' 'scheduler:*'", $block);
        $this->assertStringContainsString('Build interrompido', $block);
        $this->assertStringContainsString('isMain()', $block);

        // So arranca sem migracoes pendentes: com uma a meio, o codigo novo
        // falhava os emails. Senao fica parado e o aviso diz isso.
        $pending = strpos($block, 'migrate:status --pending');
        $start = strpos($block, 'supervisorctl start');
        $this->assertNotFalse($pending, 'O abort arranca o worker sem ver as migracoes.');
        $this->assertLessThan($start, $pending);
        $this->assertStringContainsString('PARADOS', $block);
    }

    public function test_a_retry_waits_for_the_migrations_and_the_stop_has_time(): void
    {
        // Um job que apanhe a janela do deploy tenta outra vez um minuto
        // depois, ja com as tabelas novas; e o stop espera ate um minuto pelo
        // supervisor (o arranque faz antes um chown de /app/storage).
        $this->assertStringContainsString('--backoff=60', $this->file('docker/queue-worker.conf'));
        $this->assertStringContainsString('seq 1 30', $this->file('Jenkinsfile'));
    }

    public function test_a_failed_build_outside_main_does_not_say_deploy(): void
    {
        $this->assertStringContainsString('Testes falharam (sem deploy', $this->file('Jenkinsfile'));
    }

    public function test_deploy_alerts_go_through_the_app_and_fall_back_to_the_credential(): void
    {
        $jenkinsfile = $this->file('Jenkinsfile');
        $app = strpos($jenkinsfile, 'php artisan alerts:deploy php://stdin');
        $credential = strpos($jenkinsfile, "withCredentials([string(credentialsId: '12studio-discord-webhook-sistema'");

        $this->assertNotFalse($app, 'O Jenkins nao pede a app que avise.');
        $this->assertNotFalse($credential, 'Sem reserva, uma app em baixo nao avisa ninguem.');
        $this->assertLessThan($credential, $app);

        // Como root, um log criado aqui ficava do root e o php-fpm nao o escrevia.
        $this->assertStringContainsString('exec -T -u application app php artisan alerts:deploy', $jenkinsfile);

        // O texto do commit vai pelo stdin: o withEnv expande $VARIAVEIS nos
        // valores, e um commit com $REDIS_PASSWORD punha a password no Discord.
        $this->assertStringContainsString('< .discord-message.txt', $jenkinsfile);
        $this->assertStringContainsString('withEnv(["ALERT_LEVEL=${level}"])', $jenkinsfile);
    }

    public function test_the_ssr_server_only_listens_inside_the_container(): void
    {
        // Reverificacao de 2026-11-28: o servidor SSR do Inertia ouvia em
        // 0.0.0.0:13714, com um /shutdown sem autenticacao, ao alcance dos
        // outros containers das redes Docker partilhadas. O Laravel so lhe
        // fala por 127.0.0.1.
        $this->assertMatchesRegularExpression("/inertia\\(\\{\\s*ssr:\\s*\\{\\s*host:\\s*'127\\.0\\.0\\.1'/", $this->file('vite.config.ts'));
    }

    public function test_dynamic_oauth_registration_starts_closed(): void
    {
        // O registo dinamico aberto deixava um atacante criar um conector e
        // mandar ao dono um link de "religar o Claude" (phishing de
        // consentimento). Liga-se so enquanto se cria um conector.
        $this->assertStringContainsString("env('MCP_OAUTH_REGISTRATION', false)", $this->file('config/mcp.php'));
        $this->assertStringContainsString('MCP_OAUTH_REGISTRATION=false', $this->file('.env.example'));
    }
}
