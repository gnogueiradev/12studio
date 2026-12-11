#!/usr/bin/env bash
# Corre no arranque do container (webdevops entrypoint.d): garante que os
# diretorios escritos em runtime pertencem ao user "application" — os bind
# mounts do host (storage/, public/) chegam com dono errado apos deploys.
set -e

# `database` e obrigatorio: no primeiro deploy o bind mount do host chega
# vazio e quem cria o .sqlite em falta e o `migrate --force`, com um touch()
# — que rebenta se o diretorio pai nao existir. O Laravel nunca deixa o PDO
# criar o ficheiro sozinho: o SQLiteConnector verifica-o e lanca excecao.
mkdir -p /app/storage/backups /app/storage/database /app/storage/logs \
    /app/storage/app/public /app/storage/app/private /app/storage/framework/{cache,sessions,views}

# So o que a app escreve. O resto do /app (codigo, vendor, public/) fica do
# root: um bug de escrita de ficheiros nao vira codigo a correr (revisao de
# seguranca de 2026-11-27). O public/storage e um link para
# storage/app/public, ja coberto.
chown -R application:application /app/storage /app/bootstrap/cache

# A BD e as copias (clientes, moradas, passwords cifradas) so para o dono do
# processo.
chmod 700 /app/storage/database /app/storage/backups

# Os logs (emails, moradas em erros de SQL) e o disco privado (anexos das
# conversas, ficheiros das encomendas) tambem: no bind mount chegavam em 755,
# legiveis por qualquer conta do host (revisao de seguranca de 2026-12-10).
chmod 700 /app/storage/logs /app/storage/app/private

# Chaves do Passport: o league/oauth2-server so aceita 400/440/600/640/660 e
# verifica a PUBLICA a cada pedido ao /mcp. Com 644 o /mcp respondia 500 a
# todos os tokens (o Laravel faz excecao do E_USER_NOTICE). Corrigido aqui
# para que cada deploy o garanta, sem depender de alguem correr mcp:install.
if [ -f /app/storage/oauth-private.key ]; then
    chmod 600 /app/storage/oauth-private.key
fi
if [ -f /app/storage/oauth-public.key ]; then
    chmod 640 /app/storage/oauth-public.key
fi
