#!/usr/bin/env bash
set -euo pipefail

# External monitoring helper: checks /healthz availability and TLS certificate expiration.
# Usage: ./bin/check-health.sh https://todo.example.org/healthz [min_cert_days]

HEALTHZ_URL="${1:-${HEALTHZ_URL:-}}"
MIN_CERT_DAYS="${2:-${MIN_CERT_DAYS:-14}}"

if [ -z "$HEALTHZ_URL" ]; then
  echo "Použitie: $0 https://todo.example.org/healthz [min_cert_days]" >&2
  exit 2
fi

if ! [[ "$MIN_CERT_DAYS" =~ ^[0-9]+$ ]]; then
  echo "CHYBA [monitor]: min_cert_days musí byť nezáporné celé číslo." >&2
  exit 2
fi

# 1. Check /healthz HTTP status and JSON body
HTTP_BODY="$(curl -fsS --max-time 10 "$HEALTHZ_URL")"
if [[ "$HTTP_BODY" != *'"status":"ok"'* ]]; then
  echo "CHYBA [monitor]: /healthz nevrátil očakávanú odpoveď ok." >&2
  exit 1
fi
echo "OK [healthz]: $HEALTHZ_URL"

# 2. Check TLS certificate validity for HTTPS URLs
if [[ "$HEALTHZ_URL" == https://* ]]; then
  if ! command -v openssl >/dev/null 2>&1; then
    echo "UPOZORNENIE [monitor]: openssl nie je dostupný, kontrola TLS certifikátu preskočená." >&2
    exit 0
  fi

  HOST_PORT="${HEALTHZ_URL#https://}"
  HOST_PORT="${HOST_PORT%%/*}"
  if [[ "$HOST_PORT" == *:* ]]; then
    HOST="${HOST_PORT%:*}"
    PORT="${HOST_PORT##*:}"
  else
    HOST="$HOST_PORT"
    PORT="443"
  fi

  MIN_SECONDS=$((MIN_CERT_DAYS * 86400))
  CERT_PEM="$(openssl s_client -servername "$HOST" -connect "${HOST}:${PORT}" </dev/null 2>/dev/null | openssl x509 2>/dev/null || true)"
  if [ -z "$CERT_PEM" ]; then
    echo "CHYBA [monitor]: Nepodarilo sa načítať TLS certifikát pre ${HOST}:${PORT}." >&2
    exit 1
  fi

  END_DATE="$(printf '%s\n' "$CERT_PEM" | openssl x509 -noout -enddate | sed 's/^notAfter=//')"
  if ! printf '%s\n' "$CERT_PEM" | openssl x509 -noout -checkend "$MIN_SECONDS" >/dev/null; then
    echo "CHYBA [monitor]: TLS certifikát pre ${HOST} vyprší o menej ako ${MIN_CERT_DAYS} dní (${END_DATE})." >&2
    exit 1
  fi

  echo "OK [tls]: certifikát pre ${HOST} je platný do ${END_DATE} (>= ${MIN_CERT_DAYS} dní)."
fi
