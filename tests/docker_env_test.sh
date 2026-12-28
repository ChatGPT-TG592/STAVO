#!/bin/sh
set -eu

repo_root=$(CDPATH= cd "$(dirname "$0")/.." && pwd)
generator="$repo_root/scripts/create-docker-env.sh"
starter="$repo_root/scripts/start-stavo.sh"
temp_dir=$(mktemp -d)
wrapper_root="$temp_dir/wrapper"
cleanup() {
    rm -f "$temp_dir/.env"
    rm -f "$wrapper_root/scripts/create-docker-env.sh" "$wrapper_root/scripts/start-stavo.sh" "$wrapper_root/fake-bin/docker" "$wrapper_root/.env"
    rmdir "$wrapper_root/scripts" "$wrapper_root/fake-bin" "$wrapper_root" 2>/dev/null || true
    rmdir "$temp_dir"
}
trap cleanup EXIT

sh -n "$starter"
grep -Fq 'docker compose up -d --build --wait' "$starter"

(
    cd "$temp_dir"
    sh "$generator"
    test "$(stat -c '%a' .env)" = "600"
    app_key=$(sed -n 's/^STAVO_APP_KEY=//p' .env)
    test "$(printf '%s' "$app_key" | base64 -d | wc -c)" -eq 32

    before=$(sha256sum .env)
    if sh "$generator" >/dev/null 2>&1; then
        printf '%s\n' "Generator hat eine vorhandene .env-Datei überschrieben." >&2
        exit 1
    fi
    test "$before" = "$(sha256sum .env)"
)

mkdir -p "$wrapper_root/scripts" "$wrapper_root/fake-bin"
cp "$generator" "$wrapper_root/scripts/create-docker-env.sh"
cp "$starter" "$wrapper_root/scripts/start-stavo.sh"
cat > "$wrapper_root/fake-bin/docker" <<'STUB'
#!/bin/sh
set -eu
if [ "$1" = "compose" ] && [ "$2" = "version" ]; then
    printf '%s\n' "Docker Compose version test"
elif [ "$1" = "compose" ] && [ "$2" = "up" ]; then
    test -f .env
    test "$(stat -c '%a' .env)" = "600"
else
    printf '%s\n' "Unerwarteter Docker-Aufruf." >&2
    exit 1
fi
STUB
chmod +x "$wrapper_root/fake-bin/docker"
(
    cd "$wrapper_root"
    PATH="$wrapper_root/fake-bin:$PATH" sh scripts/start-stavo.sh
    before=$(sha256sum .env)
    PATH="$wrapper_root/fake-bin:$PATH" sh scripts/start-stavo.sh
    test "$before" = "$(sha256sum .env)"
)

echo "Docker environment checks passed."
