#!/bin/bash
set -u
MODE=""; ITEMS=""; OUT=""; DRY=0; ARCH=""
while [ $# -gt 0 ]; do
  case "$1" in
    --backup) MODE=backup ;;
    --restore) MODE=restore; shift; ARCH="${1-}" ;;
    --items) shift; ITEMS="${1-}" ;;
    --out) shift; OUT="${1-}" ;;
    --dry-run) DRY=1 ;;
    --yes|--no-gpg|--gpg|-y) : ;;
  esac
  shift || true
done
[ -n "${STUB_FAIL:-}" ] && { echo "stub: deliberate failure" >&2; exit 7; }
if [ "$MODE" = backup ]; then
  [ -n "${STUB_SLOW:-}" ] && sleep "${STUB_SLOW}"
  W="$(mktemp -d)"; mkdir -p "$W/db" "$W/pozycje"
  echo "MANIFEST for: $ITEMS" > "$W/MANIFEST.txt"
  case "$ITEMS" in
    *tracker-db-lekka*) echo "-- dump of tracker without the index tables" > "$W/db/tracker-bez-index.sql"
                        echo "tracker|db/tracker-bez-index.sql" > "$W/pozycje/tracker-db-lekka.baza" ;;
    *tracker-db*)       printf -- '-- dump of tracker\nCREATE TABLE t (id INT);\n' > "$W/db/tracker.sql"
                        echo "tracker|db/tracker.sql" > "$W/pozycje/tracker-db.baza" ;;
  esac
  case "$ITEMS" in *tracker-config*) echo "app config" > "$W/pozycje/tracker-config.files" ;; esac
  # Backup-serwera.sh 2.0 streams the dump through gzip: db/<db>.sql.gz, never a raw .sql on disk.
  # STUB_GZ_DUMP=1 makes this stub do the same; STUB_GZ_DUMP=corrupt leaves a member that is not gzip at all.
  if [ -n "${STUB_GZ_DUMP:-}" ] && [ -f "$W/db/tracker.sql" ]; then
    rm -f "$W/db/tracker.sql"
    if [ "$STUB_GZ_DUMP" = corrupt ]; then echo "this is not gzip" > "$W/db/tracker.sql.gz"
    else printf -- '-- gz dump of tracker\nCREATE TABLE g (id INT);\n' | gzip -c > "$W/db/tracker.sql.gz"; fi
    echo "tracker|db/tracker.sql.gz" > "$W/pozycje/tracker-db.baza"
  fi
  ( cd "$W" && find . -type f ! -name SUMY.sha256 -exec sha256sum {} + > SUMY.sha256 )
  S="$(date '+%Y%m%d-%H%M%S')"
  install -m 0600 /dev/null "$OUT/backup-tryhackx-$S.tar.gz"
  tar -czf "$OUT/backup-tryhackx-$S.tar.gz" -C "$W" .
  rm -rf "$W"
  echo "archiwum: $OUT/backup-tryhackx-$S.tar.gz"
  exit 0
fi
if [ "$MODE" = restore ]; then
  [ -f "$ARCH" ] || { echo "no archive" >&2; exit 2; }
  tar -tzf "$ARCH" >/dev/null || exit 3
  if [ "$DRY" = "1" ]; then echo "[dry-run] would restore: $ITEMS"; else echo "restored: $ITEMS"; fi
  case "$ITEMS" in *tracker-db*) echo "Tryb nieinteraktywny — POMIJAM odtwarzanie bazy 'tracker'." ;; esac
  exit 0
fi
echo "stub: nothing to do" >&2; exit 1
