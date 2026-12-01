#!/usr/bin/env bash
set -euo pipefail

# PostgreSQL 18+ backup script intended to run on the administrator's machine
# using ~/.pg_service.conf (never store credentials in this script or repository).

PG_SERVICE="${PG_SERVICE:-todo-prod}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/todo-backups}"
DAILY_KEEP="${DAILY_KEEP:-14}"
WEEKLY_KEEP="${WEEKLY_KEEP:-8}"

for arg in "$@"; do
  case "$arg" in
    --service=*) PG_SERVICE="${arg#--service=}" ;;
    --dir=*) BACKUP_DIR="${arg#--dir=}" ;;
    --daily-keep=*) DAILY_KEEP="${arg#--daily-keep=}" ;;
    --weekly-keep=*) WEEKLY_KEEP="${arg#--weekly-keep=}" ;;
    -h|--help)
      echo "Použitie: $0 [--service=todo-prod] [--dir=~/todo-backups] [--daily-keep=14] [--weekly-keep=8]"
      exit 0
      ;;
    *)
      echo "CHYBA [backup]: Neznámy parameter: $arg" >&2
      exit 2
      ;;
  esac
done

find_pg_bin() {
  local name="$1"
  local found
  found="$(command -v "$name" || true)"
  if [ -n "$found" ]; then
    printf '%s\n' "$found"
    return
  fi
  for candidate in \
    "/opt/homebrew/opt/libpq/bin/$name" \
    "/usr/local/opt/libpq/bin/$name" \
    "/opt/homebrew/opt/postgresql@18/bin/$name" \
    "/usr/local/opt/postgresql@18/bin/$name"
  do
    if [ -x "$candidate" ]; then
      printf '%s\n' "$candidate"
      return
    fi
  done
}

PG_DUMP_BIN="${PG_DUMP_BIN:-$(find_pg_bin pg_dump)}"
PG_RESTORE_BIN="${PG_RESTORE_BIN:-$(find_pg_bin pg_restore)}"

if [ -z "$PG_DUMP_BIN" ] || [ -z "$PG_RESTORE_BIN" ]; then
  echo "CHYBA [backup]: Vyžaduje sa pg_dump a pg_restore (PostgreSQL klient verzie 18+)." >&2
  exit 1
fi

DUMP_VERSION_RAW="$("$PG_DUMP_BIN" --version)"
DUMP_MAJOR="$(printf '%s\n' "$DUMP_VERSION_RAW" | sed -E 's/.* ([0-9]+)(\.[0-9]+)?.*/\1/')"
if ! [[ "$DUMP_MAJOR" =~ ^[0-9]+$ ]] || [ "$DUMP_MAJOR" -lt 18 ]; then
  echo "CHYBA [backup]: Nájdený nekompatibilný pg_dump ($DUMP_VERSION_RAW). Vyžaduje sa verzia 18+." >&2
  exit 1
fi

umask 077
DAILY_DIR="$BACKUP_DIR/daily"
WEEKLY_DIR="$BACKUP_DIR/weekly"
mkdir -p "$DAILY_DIR" "$WEEKLY_DIR"

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
WEEK_STAMP="$(date -u +%G-W%V)"
TMP_FILE="$DAILY_DIR/.todo-${STAMP}.dump.tmp"
DAILY_FILE="$DAILY_DIR/todo-${STAMP}.dump"
WEEKLY_FILE="$WEEKLY_DIR/todo-${WEEK_STAMP}.dump"

trap 'rm -f "$TMP_FILE"' EXIT

echo "==> Vytváram zálohu (service=${PG_SERVICE})..."
"$PG_DUMP_BIN" -Fc --no-owner --no-privileges -f "$TMP_FILE" "service=${PG_SERVICE}"

echo "==> Overujem čitateľnosť archívu (pg_restore --list)..."
"$PG_RESTORE_BIN" --list "$TMP_FILE" >/dev/null

chmod 600 "$TMP_FILE"
mv "$TMP_FILE" "$DAILY_FILE"
echo "Denná záloha uložená: $DAILY_FILE"

# Keep one weekly snapshot per ISO week
if [ ! -f "$WEEKLY_FILE" ]; then
  cp -p "$DAILY_FILE" "$WEEKLY_FILE"
  chmod 600 "$WEEKLY_FILE"
  echo "Týždenná záloha uložená: $WEEKLY_FILE"
fi

rotate_dir() {
  local dir="$1"
  local keep="$2"
  local files=()
  while IFS= read -r f; do
    [ -n "$f" ] && files+=("$f")
  done < <(find "$dir" -maxdepth 1 -type f -name 'todo-*.dump' | sort)

  local total="${#files[@]}"
  if [ "$total" -gt "$keep" ]; then
    local to_remove=$((total - keep))
    for ((i = 0; i < to_remove; i++)); do
      rm -f "${files[$i]}"
      echo "Rotácia: zmazaná stará záloha ${files[$i]}"
    done
  fi
}

rotate_dir "$DAILY_DIR" "$DAILY_KEEP"
rotate_dir "$WEEKLY_DIR" "$WEEKLY_KEEP"

echo "==> Zálohovanie dokončené úspešne."
