#!/usr/bin/env bash
set -euo pipefail

APP_ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
WEB_GROUP="${1:-}"

if [[ "${EUID}" -ne 0 ]]; then
  echo "Bitte als root ausführen (z. B. sudo $0 www-data)." >&2
  exit 1
fi

if [[ -z "${WEB_GROUP}" ]] || ! getent group "${WEB_GROUP}" >/dev/null; then
  echo "Nutzung: sudo $0 <Webserver-Gruppe>" >&2
  echo "Beispiel: sudo $0 www-data" >&2
  exit 1
fi

if [[ -n "$(find "${APP_ROOT}" -type l -print -quit)" ]]; then
  echo "Symlinks im Projekt gefunden. Bitte vor dem Sperren manuell prüfen." >&2
  exit 1
fi

find "${APP_ROOT}" -type d -exec chown "root:${WEB_GROUP}" -- {} +
find "${APP_ROOT}" -type f -exec chown "root:${WEB_GROUP}" -- {} +
find "${APP_ROOT}" -type d -exec chmod 0750 -- {} +
find "${APP_ROOT}" -type f ! -name '*.sh' -exec chmod 0640 -- {} +
find "${APP_ROOT}" -type f -name '*.sh' -exec chmod 0750 -- {} +

echo "STAVO-Dateien gehören jetzt root und sind für die Gruppe ${WEB_GROUP} nur lesbar."
echo "Für Änderungen muss der Deployment-Admin die Berechtigungen kontrolliert anpassen."
echo "Der Webserver muss Mitglied der Gruppe ${WEB_GROUP} sein."
