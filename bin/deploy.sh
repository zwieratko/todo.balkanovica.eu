#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

if [ -n "${PHP_BIN:-}" ]; then
  PHP="$PHP_BIN"
elif [ -x /usr/bin/php8.6 ]; then
  PHP="/usr/bin/php8.6"
else
  PHP="$(command -v php || true)"
fi

if [ -z "$PHP" ]; then
  echo "CHYBA [deploy]: PHP binárka sa nenašla (nastav PHP_BIN)." >&2
  exit 1
fi

cd "$APP_DIR"

echo "==> [1/4] Kontrola a aktualizácia repozitára (git pull --ff-only)"
if [ -n "$(git status --porcelain)" ]; then
  echo "CHYBA [deploy]: Pracovný adresár obsahuje necommitnuté zmeny. Nasadenie prerušené." >&2
  exit 1
fi
git pull --ff-only

echo "==> [2/4] Databázové migrácie"
"$PHP" "$APP_DIR/bin/migrate.php"

echo "==> [3/4] Aktualizácia verzie cache pre Service Worker"
mkdir -p "$APP_DIR/var"
GIT_SHA="$(git rev-parse --short HEAD)"
CACHE_VERSION="${GIT_SHA}-$(date -u +%Y%m%d%H%M%S)"
printf '%s\n' "$CACHE_VERSION" > "$APP_DIR/var/cache-version"
echo "Cache verzia: $CACHE_VERSION"

echo "==> [4/4] Kontrola dostupnosti (/healthz)"
HEALTHZ_URL="${HEALTHZ_URL:-}"
if [ -z "$HEALTHZ_URL" ] && [ -f "$APP_DIR/config/config.php" ]; then
  HEALTHZ_URL="$("$PHP" -r '
    $cfg = require $argv[1];
    $url = is_array($cfg) ? ($cfg["app"]["healthcheck_url"] ?? "") : "";
    if (is_string($url) && $url !== "" && !str_contains($url, "todo.example.org")) {
        echo $url;
    }
  ' "$APP_DIR/config/config.php")"
fi

if [ -n "$HEALTHZ_URL" ]; then
  RESPONSE="$(curl -fsS --max-time 10 "$HEALTHZ_URL")"
  if [[ "$RESPONSE" != *'"status":"ok"'* ]]; then
    echo "CHYBA [deploy]: /healthz nevrátil očakávaný stav ok." >&2
    exit 1
  fi
  echo "Healthcheck OK ($HEALTHZ_URL)"
else
  echo "UPOZORNENIE [deploy]: healthcheck_url nie je nakonfigurovaný (preskakujem HTTP kontrolu /healthz)."
fi

echo "==> Nasadenie dokončené úspešne."
