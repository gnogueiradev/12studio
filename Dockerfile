# Multi-stage adaptado do projeto qrcode: base -> dependencies -> build ->
# production. A imagem e auto-suficiente: traz o codigo, os assets do Vite e o
# bundle de SSR. Em runtime so o .env e o storage/ vem do host — o public/
# NUNCA se monta, sob pena de tapar o index.php (ver docker-compose.yml).

# Node da imagem oficial (revisao de seguranca de 2026-11-27): antes vinha do
# script de instalacao da NodeSource, descarregado e corrido como root no
# build. A tag segue a 22 (o --pull do Jenkins traz as
# correcoes); e Debian como a imagem base, que tem a glibc e a libstdc++.
FROM node:22-bookworm-slim AS node

FROM webdevops/php-nginx:8.4 AS base
# CVE-2026-109618 / CVE-2026-109619 (RCE, corrigidos no PHP 8.4.27). A tag
# 8.4 e flutuante: um servidor com a imagem base antiga em cache construia
# um PHP vulneravel sem ninguem dar por isso. Falha o build em vez disso — o
# Jenkins faz --pull, logo isto so dispara se a imagem nova nao tiver chegado.
RUN php -r 'if (version_compare(PHP_VERSION, "8.4.27", "<")) { fwrite(STDERR, "PHP " . PHP_VERSION . " vulneravel (CVE-2026-109618/109619): refazer o build com --pull\n"); exit(1); }'
ENV WEB_DOCUMENT_ROOT=/app/public
# Node para o build do Vite/SSR (nao usado em runtime alem do SSR bundle).
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -sf /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && node --version && npm --version

FROM base AS dependencies
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY package.json package-lock.json ./
RUN npm ci

FROM dependencies AS build
WORKDIR /app
COPY . .
# Envs fixados para o artisan funcionar em build (sem .env real): sqlite em
# memoria, tudo sync/array — nada disto sobrevive para runtime.
ENV APP_ENV=production \
    DB_CONNECTION=sqlite \
    DB_DATABASE=:memory: \
    SESSION_DRIVER=array \
    CACHE_STORE=array \
    QUEUE_CONNECTION=sync \
    MAIL_MAILER=array
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && echo "APP_KEY=" > .env \
    && php artisan key:generate --force \
    && php artisan wayfinder:generate --with-form \
    && npm run build:ssr \
    && npm prune --omit=dev \
    && rm -f .env

FROM base AS production
WORKDIR /app
COPY --from=build /app /app
# Supervisor: worker das filas, scheduler e SSR ao lado do nginx+fpm.
COPY docker/queue-worker.conf docker/scheduler.conf docker/inertia-ssr.conf /opt/docker/etc/supervisor.d/
COPY docker/php.ini /opt/docker/etc/php/php.ini
COPY docker/nginx-performance.conf /opt/docker/etc/nginx/vhost.common.d/20-performance.conf
COPY docker/entrypoint-permissions.sh /opt/docker/provision/entrypoint.d/20-permissions.sh
# O codigo fica do root, so de leitura para o php-fpm: um bug de escrita de
# ficheiros (upload, importacao) nao vira codigo a correr. So o que a app
# escreve e dela; nos bind mounts quem o garante e o entrypoint (revisao de
# seguranca de 2026-11-27).
RUN chmod +x /opt/docker/provision/entrypoint.d/20-permissions.sh \
    && chown -R application:application /app/storage /app/bootstrap/cache

# Uploads (imagens de produto, e GLB na fase do visualizador 3D) precisam de
# mais do que o 1m default do nginx puro. NAO declarar client_max_body_size num
# .conf nosso: a imagem base ja a poe em vhost.common.d/10-general.conf e inclui
# todo o vhost.common.d/*.conf no MESMO bloco server — a segunda declaracao e um
# "duplicate", o nginx recusa arrancar e o container fica em loop de reinicio.
# Esta env var e o marcador que o entrypoint da imagem substitui nesse template
# (o default dela seria 50m). Guardado por tests/Unit/NginxVhostConfigTest.php.
# O PHP tem o seu proprio tecto (upload_max_filesize/post_max_size), fixado em
# docker/php.ini abaixo deste valor de proposito: quem excede leva um 413 limpo
# do nginx em vez de um erro mudo do PHP. Subir aqui sem subir la nao chega —
# guardado por tests/Unit/PhpUploadLimitsTest.php.
ENV SERVICE_NGINX_CLIENT_MAX_BODY_SIZE=25m

# O healthcheck do compose/Jenkins bate no /up do Laravel.
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS http://localhost/up || exit 1
