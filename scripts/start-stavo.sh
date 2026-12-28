#!/bin/sh
set -eu

repo_root=$(CDPATH= cd "$(dirname "$0")/.." && pwd)
cd "$repo_root"

if ! command -v docker >/dev/null 2>&1; then
    printf '%s\n' "Docker ist nicht installiert oder nicht im PATH." >&2
    exit 1
fi

if ! docker compose version >/dev/null 2>&1; then
    printf '%s\n' "Docker Compose v2 wird benötigt." >&2
    exit 1
fi

if [ ! -e .env ] && [ ! -L .env ]; then
    sh scripts/create-docker-env.sh
fi

docker compose up -d --build --wait
printf '%s\n' "STAVO läuft. Öffne http://127.0.0.1:8080 oder den konfigurierten HTTPS-Proxy."
