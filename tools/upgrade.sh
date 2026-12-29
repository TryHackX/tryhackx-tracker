#!/bin/bash
# Brings the site to another release and back, always the same way. As root, on the server:
#
#   bash tools/upgrade.sh                    to the newest release
#   bash tools/upgrade.sh v1.101.0           to that one
#   bash tools/upgrade.sh --check            says what would be done and changes nothing
#   bash tools/upgrade.sh --rollback         back to what was before the last upgrade
#   bash tools/upgrade.sh --list             the kept copies
#
#   --site DIR        the site, when this file does not lie in it
#   --with-index      the copy of the database takes the big tables of the index too
#   --with-data       with --rollback: the database goes back as well, and what came since is lost
#   --overwrite       files of the site changed by hand are replaced (they are in the copy)
#   --yes             asks nothing
#
# It copies the database, the files, the root helpers and the worker, puts the new ones in place, upgrades the database, looks whether the
# site answers, and goes back by itself when it does not. It never touches opentracker, the rules of the firewall or config/.
set -Eeuo pipefail
export LC_ALL=C

REPO=${UPGRADE_REPO:-https://github.com/TryHackX/tryhackx-tracker.git}
SOURCE=${UPGRADE_SOURCE:-/opt/tryhackx-tracker}
KEEP_IN=${UPGRADE_BACKUPS:-/var/backups/tracker}
SBIN=${UPGRADE_SBIN:-/usr/local/sbin}
UNITS=${UPGRADE_UNITS:-/etc/systemd/system}
WORKER=${UPGRADE_WORKER:-/opt/tracker-metadata}
KEEP=3
BIG_TABLES='index_files index_hashes index_catalog name_facts'
HELPERS='mode netlimit sysctl instance backup cluster dbmem livesync'
WORKER_UNITS='tracker-metadata.service tracker-federation.service tracker-federation.timer'
NOT_THE_SITE='^(tests|worker|config|\.github)(/|$)|^(install\.php|CHANGELOG\.md|INSTALL\.md|README\.md|LICENSE|\.gitattributes|\.gitignore)$|^assets/img/screenshots(/|$)|^tools/opentracker(/|$)'

say()  { printf '%s\n' "$*"; }
step() { printf '\n== %s\n' "$*"; }
die()  { printf 'upgrade.sh: %s\n' "$*" >&2; exit 1; }
ask()  { [ -n "$YES" ] && return 0; [ -t 0 ] || die "$1 Nobody to ask here: add --yes."; local a; read -r -p "$1 [y/N] " a; [ "$a" = y ] || [ "$a" = Y ]; }

MODE=upgrade; WANT=; SITE=; YES=; WITH_INDEX=; WITH_DATA=; OVERWRITE=
while [ $# -gt 0 ]; do
  case "$1" in
    --check) MODE=check ;;
    --rollback) MODE=rollback ;;
    --list) MODE=list ;;
    --site) shift; SITE=${1:-} ;;
    --with-index) WITH_INDEX=1 ;;
    --with-data) WITH_DATA=1 ;;
    --overwrite) OVERWRITE=1 ;;
    --yes) YES=1 ;;
    -h|--help) sed -n '2,17s/^# \{0,1\}//p' "$0"; exit 0 ;;
    v[0-9]*.[0-9]*.[0-9]*) WANT=$1 ;;
    20[0-9][0-9][0-9][0-9][0-9][0-9]-[0-9][0-9][0-9][0-9][0-9][0-9]) WANT=$1 ;;
    *) die "unknown: $1 (see --help)" ;;
  esac
  shift
done
[ -n "$SITE" ] || SITE=$(cd "$(dirname "$0")/.." && pwd)
[ -f "$SITE/includes/functions.php" ] && [ -f "$SITE/config/database.php" ] || die "$SITE is not an installed site"
[ "$MODE" = check ] || [ -n "${UPGRADE_ANYBODY:-}" ] || [ "$(id -u)" = 0 ] || die 'run it as root'

version_of() { sed -n "s/^const TRACKER_VERSION = '\([0-9.]*\)'.*/v\1/p" "$1/includes/functions.php"; }
as_web()     { if [ "$(id -u)" = 0 ]; then runuser -u "$WEB" -- "$@"; else "$@"; fi; }
WEB=$(stat -c %U "$SITE/config/database.php")
NOW=$(version_of "$SITE")

if [ "$MODE" = list ]; then
  for d in "$KEEP_IN"/upgrade-*/; do if [ -f "$d/what" ]; then printf '%s  %s\n' "$(basename "$d" | cut -c9-)" "$(cat "$d/what")"; fi; done
  exit 0
fi

# ── the database, asked as the site itself does ──
DBCNF=$(mktemp); TMP=$(mktemp -d)
trap 'rm -rf "$DBCNF" "$TMP"' EXIT
chmod 0600 "$DBCNF"
database() {
  [ -z "${DB:-}" ] || return 0
  cat > "$TMP/db.php" <<'PHP'
<?php
$t = (string)file_get_contents($argv[1]);
$one = static fn(string $what): string => preg_match($what, $t, $m) ? $m[1] : '';
$put = static fn(string $s): string => '"' . addcslashes($s, "\\\"") . '"';
$user = stripslashes($one("/DB_USER'\)\s*\?:\s*'((?:[^'\\\\]|\\\\.)*)'/"));
$pass = stripslashes($one("/DB_PASS'\)\s*\?:\s*'((?:[^'\\\\]|\\\\.)*)'/"));
$host = $one("/host=([^;']+)/") ?: $one("/DB_HOST'\)\s*\?:\s*'([^']+)'/") ?: 'localhost';
file_put_contents($argv[2], "[client]\nhost=" . $put($host) . "\nuser=" . $put($user) . "\npassword=" . $put($pass) . "\n" . (($p = $one('/port=(\d+)/')) !== '' ? "port=$p\n" : ''));
echo $one("/dbname=([^;']+)/") ?: $one("/DB_NAME'\)\s*\?:\s*'([^']+)'/");
PHP
  DB=$(php "$TMP/db.php" "$SITE/config/database.php" "$DBCNF")
  [ -n "$DB" ] || die 'the name of the database is not in config/database.php'
  # root on the machine of the database needs no password, and may copy what the site's own account may not
  if mariadb --no-defaults -N -e "SELECT 1 FROM \`$DB\`.settings LIMIT 1" > /dev/null 2>&1; then printf '[client]\n' > "$DBCNF"; fi
  mariadb --defaults-extra-file="$DBCNF" -N -e 'SELECT 1' "$DB" > /dev/null || die 'the database does not answer'
}

fpm_reload() { local u; for u in $(systemctl list-units --plain --no-legend --state=running 'php*-fpm.service' 2> /dev/null | awk '{print $1}'); do systemctl reload "$u"; done; }
timer() { local t; for t in tracker-janitor.timer tracker-whitelist-janitor.timer; do [ -f "$UNITS/$t" ] && systemctl "$1" "$t"; done; return 0; }
janitor_done() { local i u; for i in $(seq 1 120); do u=$(pgrep -f "$SITE/tools/janitor.php" || true); [ -z "$u" ] && return 0; sleep 1; done; pkill -f "$SITE/tools/janitor.php" || true; }

# Puts a tree of files over the site: only what differs, each file in one move; what the list of before has and the new one has not goes.
lay() {
  local from=$1 before=$2 f own
  own=$(stat -c %u:%g "$SITE/index.php")
  (cd "$from" && find . -type f -printf '%P\n' | sort) > "$TMP/new"
  while IFS= read -r f; do
    cmp -s "$from/$f" "$SITE/$f" && continue
    mkdir -p "$SITE/$(dirname "$f")"
    cp "$from/$f" "$SITE/$f.upgrade"
    if [ -e "$SITE/$f" ]; then chown --reference="$SITE/$f" "$SITE/$f.upgrade" 2> /dev/null || true; chmod --reference="$SITE/$f" "$SITE/$f.upgrade"; else chown "$own" "$SITE/$f.upgrade" 2> /dev/null || true; chmod 0644 "$SITE/$f.upgrade"; fi
    mv -f "$SITE/$f.upgrade" "$SITE/$f"
  done < "$TMP/new"
  comm -23 "$before" "$TMP/new" | while IFS= read -r f; do rm -f "$SITE/$f"; done
}
site_files() { (cd "$SITE" && find . -type f -printf '%P\n') | grep -vE "$NOT_THE_SITE" | grep -vE '^(thumbs|\.git)/|^lang/\.prev/' | sort; }

given() {   # the copies of the helpers in the site, which the panel tells you to install from: only those that lie there, never the programs in bin/
  local f own="$SITE/tools/opentracker"
  [ -d "$own" ] || return 0
  (cd "$own" && find . -type f -not -path './bin/*' -printf '%P\n') | while IFS= read -r f; do
    [ -f "$1/$f" ] || continue
    cmp -s "$1/$f" "$own/$f" || { cat "$1/$f" > "$own/$f"; say "  tools/opentracker/$f"; }
  done
}

put_programs() {   # from a tree with worker/ and tools/opentracker/
  local h u
  for h in $HELPERS; do
    [ -f "$SBIN/tracker-$h.sh" ] && [ -f "$1/tools/opentracker/tracker-$h.sh" ] || continue
    cmp -s "$1/tools/opentracker/tracker-$h.sh" "$SBIN/tracker-$h.sh" && continue
    bash -n "$1/tools/opentracker/tracker-$h.sh"
    install -m 0755 "$1/tools/opentracker/tracker-$h.sh" "$SBIN/tracker-$h.sh"
    say "  helper tracker-$h.sh"
  done
  given "$1/tools/opentracker"
  [ -f "$WORKER/worker.py" ] || return 0
  if ! diff -rq --exclude=__pycache__ --exclude='*.md' --exclude='*.service' --exclude='*.timer' --exclude='*.example' "$1/worker" "$WORKER" > /dev/null 2>&1; then
    rm -f "$WORKER"/*.py; install -m 0644 "$1"/worker/*.py "$WORKER/"; say '  the program that fetches names'
  fi
  for u in $WORKER_UNITS; do [ -f "$UNITS/$u" ] && [ -f "$1/worker/$u" ] && install -m 0644 "$1/worker/$u" "$UNITS/$u"; done
  systemctl daemon-reload
  systemctl is-enabled -q tracker-metadata 2> /dev/null && systemctl restart tracker-metadata || true
}

answers() {   # does the site work: its own look at itself, and its pages from outside
  local url out code page
  database
  url=$(mariadb --defaults-extra-file="$DBCNF" -N -e "SELECT value FROM settings WHERE \`key\` = 'site_url'" "$DB" | sed 's#/*$##')
  for page in '' '?action=info' '?action=search' '?action=login'; do
    [ -n "$url" ] || break
    out=$(curl -sk -m 30 -w '\n%{http_code}' "$url/$page") || { say "  $url/$page does not answer"; return 1; }
    code=${out##*$'\n'}
    case "$code" in 200|30[1278]|403|404) ;; *) say "  $url/$page answers $code"; return 1 ;; esac
    if grep -qE 'Fatal error|<b>Warning</b>' <<< "$out"; then say "  $url/$page shows an error"; return 1; fi
  done
  [ -z "$url" ] || say '  its pages answer'
  [ -f "$SITE/tools/doctor.php" ] || return 0
  (cd "$SITE" && as_web php tools/doctor.php) > "$TMP/doctor" || code=$?
  grep -E '^\[(fail|warn)' "$TMP/doctor" | sed 's/^/  /' || true
  return 0
}

go_back() {   # $1 = the copy, $2 = with the data
  local c=$1
  [ -f "$c/site.tar.gz" ] || die "there is no copy in $c"
  timer stop; janitor_done
  rm -rf "$TMP/old"; mkdir "$TMP/old"; tar -xzf "$c/site.tar.gz" -C "$TMP/old"
  site_files > "$TMP/there"
  lay "$TMP/old" "$TMP/there"
  if [ -d "$c/programs" ]; then
    given "$c/programs/given"
    local h; for h in "$c"/programs/sbin/tracker-*.sh; do [ -f "$h" ] && install -m 0755 "$h" "$SBIN/"; done
    if ls "$c"/programs/worker/*.py > /dev/null 2>&1; then rm -f "$WORKER"/*.py; install -m 0644 "$c"/programs/worker/*.py "$WORKER/"; fi
    for h in "$c"/programs/units/*; do [ -f "$h" ] && install -m 0644 "$h" "$UNITS/"; done
    systemctl daemon-reload; systemctl is-enabled -q tracker-metadata 2> /dev/null && systemctl restart tracker-metadata || true
  fi
  if [ -n "${2:-}" ]; then database; gunzip -c "$c/database.sql.gz" | mariadb --defaults-extra-file="$DBCNF" "$DB"; say '  the database is as it was'; fi
  fpm_reload
  timer start
}

# ── back ──
if [ "$MODE" = rollback ]; then
  COPY=$KEEP_IN/upgrade-$WANT
  [ -n "$WANT" ] || COPY=$(for d in "$KEEP_IN"/upgrade-*/; do if [ -f "$d/what" ] && [ "$(cut -d' ' -f1 "$d/what")" != "$NOW" ]; then echo "$d"; fi; done | sort | tail -1)
  COPY=${COPY%/}
  [ -n "$COPY" ] && [ -f "$COPY/what" ] || die 'there is no copy to go back to'
  WAS=$(cut -d' ' -f1 "$COPY/what")
  say "Back from $NOW to $WAS ($COPY)."
  if [ -n "$WITH_DATA" ]; then ask "The database goes back too: everything written since $(date -d "@$(stat -c %Y "$COPY/database.sql.gz")" '+%Y-%m-%d %H:%M') is lost. Go on?" || exit 1
  else say 'The database stays as it is: older versions of the site work with a newer one.'; ask 'Go on?' || exit 1; fi
  go_back "$COPY" "$WITH_DATA"
  answers || true
  say "The site is $(version_of "$SITE") again."
  exit 0
fi

# ── what there is to do ──
for c in git tar curl php mariadb mariadb-dump cmp; do command -v "$c" > /dev/null || die "$c is not installed"; done
exec 9> "${UPGRADE_LOCK:-/run/lock/tracker-upgrade.lock}" || die 'the lock cannot be taken'
flock -n 9 || die 'another upgrade is running'
if [ -z "$WANT" ]; then
  WANT=$(git ls-remote --tags --refs "$REPO" 'v*' | sed 's#.*refs/tags/##' | sort -V | tail -1)
  [ -n "$WANT" ] || die "no release found in $REPO"
fi
[ -d "$SOURCE/.git" ] || git clone -q --depth 1 "$REPO" "$SOURCE"
G() { git -c safe.directory='*' -c core.autocrlf=false -C "$SOURCE" "$@"; }
G rev-parse -q --verify "refs/tags/$WANT^{commit}" > /dev/null || G fetch -q --depth 1 "$REPO" "refs/tags/$WANT:refs/tags/$WANT" || die "there is no release $WANT"
mkdir "$TMP/all" "$TMP/site"
G archive "$WANT" | tar -x -C "$TMP/all"
[ "$(version_of "$TMP/all")" = "$WANT" ] || die "the release $WANT says it is $(version_of "$TMP/all")"
base=$(sed -n 's/^RewriteBase //p' "$SITE/.htaccess" 2> /dev/null | head -1)
[ -z "$base" ] || sed -i "s|^RewriteBase .*|RewriteBase $base|" "$TMP/all/.htaccess"
(cd "$TMP/all" && find . -type f -printf '%P\n') | grep -vE "$NOT_THE_SITE" | (cd "$TMP/all" && tar -T - -cf -) | tar -x -C "$TMP/site"

say "$SITE is $NOW, the release is $WANT."
[ "$NOW" != "$WANT" ] || { [ "$MODE" = check ] && exit 0; ask 'It is that one already. Put its files in place once more?' || exit 0; }
CHANGED=
if G rev-parse -q --verify "refs/tags/$NOW^{commit}" > /dev/null; then
  mkdir "$TMP/was"; G archive "$NOW" | tar -x -C "$TMP/was"
  [ -z "$base" ] || sed -i "s|^RewriteBase .*|RewriteBase $base|" "$TMP/was/.htaccess"
  CHANGED=$(site_files | while IFS= read -r f; do [ -f "$TMP/was/$f" ] && ! cmp -s "$TMP/was/$f" "$SITE/$f" && echo "$f"; done || true)
  [ -z "$CHANGED" ] || { say 'Changed by hand on this server:'; printf '  %s\n' $CHANGED; }
else
  say "The files of $NOW are not here to compare with. Whatever you have changed in them by hand will be in the copy only."
fi
n=$(cd "$TMP/site" && find . -type f -printf '%P\n' | while IFS= read -r f; do cmp -s "$f" "$SITE/$f" || echo "$f"; done | wc -l)
say "Files to be put in place: $n."
[ "$MODE" != check ] || exit 0
[ -z "$CHANGED" ] || [ -n "$OVERWRITE" ] || die 'nothing was done. Carry your changes over yourself, or add --overwrite'
ask "Upgrade from $NOW to $WANT?" || exit 1

# ── the copy ──
COPY=$KEEP_IN/upgrade-$(date +%Y%m%d-%H%M%S)
step "The copy: $COPY"
umask 077
mkdir -p "$COPY/programs/sbin" "$COPY/programs/worker" "$COPY/programs/units" "$COPY/programs/given"
database
skip=(); [ -n "$WITH_INDEX" ] || for t in $BIG_TABLES; do skip+=("--ignore-table=$DB.$t"); done
mariadb-dump --defaults-extra-file="$DBCNF" --single-transaction --quick "${skip[@]}" "$DB" | gzip > "$COPY/database.sql.gz"
gunzip -c "$COPY/database.sql.gz" | tail -1 | grep -q 'Dump completed' || die 'the copy of the database is not whole; nothing was changed'
site_files | (cd "$SITE" && tar -T - -czf "$COPY/site.tar.gz")
tar -czf "$COPY/config.tar.gz" -C "$SITE" config
for h in $HELPERS; do [ -f "$SBIN/tracker-$h.sh" ] && cp -p "$SBIN/tracker-$h.sh" "$COPY/programs/sbin/"; done
cp -p "$WORKER"/*.py "$COPY/programs/worker/" 2> /dev/null || true
[ ! -d "$SITE/tools/opentracker" ] || tar --exclude=./bin -cf - -C "$SITE/tools/opentracker" . | tar -xf - -C "$COPY/programs/given"
for u in $WORKER_UNITS; do [ -f "$UNITS/$u" ] && cp -p "$UNITS/$u" "$COPY/programs/units/"; done
printf '%s before %s%s\n' "$NOW" "$WANT" "${WITH_INDEX:+, with the index}" > "$COPY/what"
umask 022
say "  $(du -sh "$COPY" | cut -f1)"

# ── the change ──
back() { trap - ERR; say; say "Something went wrong (line $1). Going back to $NOW."; go_back "$COPY"; mv "$COPY" "$KEEP_IN/failed-${COPY##*upgrade-}"; say "The site is $(version_of "$SITE") again. What was tried is in $KEEP_IN/failed-${COPY##*upgrade-}."; exit 1; }
trap 'back $LINENO' ERR
step 'The site'
timer stop; janitor_done
site_files > "$TMP/there"
lay "$TMP/site" "$TMP/there"
fpm_reload
(cd "$SITE" && as_web php tools/janitor.php --migrate)
step 'The programs beside it'
put_programs "$TMP/all"
step 'Does it work'
answers
timer start
trap - ERR
G checkout -q "$WANT" 2> /dev/null || true
forget() { local d; for d in $(ls -d "$KEEP_IN/$1"-*/ 2> /dev/null | sort | head -n "-$2" || true); do rm -rf "$d"; done; }
forget upgrade "$KEEP"
forget failed 1
say
say "The site is $(version_of "$SITE"). Back again: bash $SITE/tools/upgrade.sh --rollback"
