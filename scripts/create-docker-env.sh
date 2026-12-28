#!/bin/sh
set -eu

if [ -e .env ] || [ -L .env ]; then
    printf '%s\n' "Die Datei .env existiert bereits; sie wird nicht überschrieben." >&2
    exit 1
fi

if ! command -v openssl >/dev/null 2>&1 || ! command -v tr >/dev/null 2>&1; then
    printf '%s\n' "OpenSSL und tr werden benötigt, um sichere Zufallswerte zu erzeugen." >&2
    exit 1
fi

umask 077
database_password=$(openssl rand -hex 32)
root_password=$(openssl rand -hex 32)
app_key=$(openssl rand -base64 32 | tr -d '\n')

{
    printf 'STAVO_DB_NAME=stavo\n'
    printf 'STAVO_DB_USER=stavo_app\n'
    printf 'STAVO_DB_PASS=%s\n' "$database_password"
    printf 'MARIADB_ROOT_PASSWORD=%s\n' "$root_password"
    printf 'STAVO_APP_KEY=%s\n' "$app_key"
    printf 'STAVO_HTTP_PORT=8080\n'
    printf 'STAVO_REQUIRE_HTTPS=0\n'
    printf 'STAVO_TRUST_PROXY_HEADERS=0\n'
    printf 'STAVO_PUBLIC_URL=\n'
} > .env

chmod 600 .env
printf '%s\n' "Sichere .env-Datei mit neuen Datenbank- und MFA-Geheimnissen erstellt."
