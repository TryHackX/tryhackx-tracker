#!/bin/bash
# Gives the site an account and a PHP pool of its own, so that another site on the same server can neither read its
# database password nor start its programs. As root, on a server with Apache and php-fpm:
#
#   bash tools/own-account.sh                does it; what was before is kept
#   bash tools/own-account.sh --check        says what it would do and changes nothing
#   bash tools/own-account.sh --back         back to the account from before
#
#   --site DIR     the site, when this file does not lie in it
#   --name NAME    the account (trackerweb)
#
# It asks the site's pages at the end and goes back by itself when they do not answer. It never touches opentracker, the
# firewall or the database.
set -Eeuo pipefail
export LC_ALL=C

NAME=trackerweb; MODE=move; SITE=
while [ $# -gt 0 ]; do
  case "$1" in
    --check) MODE=check ;;
    --back) MODE=back ;;
    --site) shift; SITE=${1:-} ;;
    --name) shift; NAME=${1:-} ;;
    -h|--help) sed -n '2,14s/^# \{0,1\}//p' "$0"; exit 0 ;;
    *) printf 'own-account.sh: unknown: %s (see --help)\n' "$1" >&2; exit 1 ;;
  esac
  shift
done
die()  { printf 'own-account.sh: %s\n' "$*" >&2; exit 1; }
step() { printf '\n== %s\n' "$*"; }
[ -n "$SITE" ] || SITE=$(cd "$(dirname "$0")/.." && pwd)
[ -f "$SITE/config/database.php" ] || die "$SITE is not an installed site"
[[ "$NAME" =~ ^[a-z][a-z0-9_-]{1,30}$ ]] || die 'the name of the account may have small letters, digits, _ and -'
[ "$(id -u)" = 0 ] || die 'run it as root'
KEPT=/var/backups/tracker

if [ "$MODE" = back ]; then
  LAST=$(ls -d "$KEPT"/account-*/ 2> /dev/null | sort | tail -1 || true)
  [ -n "$LAST" ] || die 'there is nothing to go back to'
  exec bash "$LAST/back.sh"
fi

WAS=$(stat -c %U "$SITE/config/database.php")
[ "$WAS" != "$NAME" ] || die "the site runs as $NAME already"
PV=$(for d in /etc/php/*/fpm; do v=$(basename "$(dirname "$d")"); if systemctl is-active -q "php$v-fpm"; then echo "$v"; fi; done | sort -V | tail -1)
[ -n "$PV" ] || die 'no running php-fpm found'
POOLS=/etc/php/$PV/fpm/pool.d
SOCKET=/run/php/php$PV-fpm-$NAME.sock
SESSIONS=/var/lib/php/sessions-$NAME
CACHE=/etc/php/$PV/fpm/conf.d/99-own-account.ini
APACHE=$(set +u; . /etc/apache2/envvars > /dev/null 2>&1; echo "${APACHE_RUN_GROUP:-www-data}")
HOSTS=$(grep -lE "DocumentRoot[[:space:]]+\"?$SITE/?\"?[[:space:]]*$" /etc/apache2/sites-available/*.conf 2> /dev/null || true)
[ -n "$HOSTS" ] || die "no Apache host with DocumentRoot $SITE in /etc/apache2/sites-available"
RIGHTS=$(grep -lE "^$WAS[[:space:]].*/usr/local/sbin/tracker-|^$WAS[[:space:]].*systemctl" /etc/sudoers.d/* 2> /dev/null | grep -v '~$' || true)
JOB=$(grep -l "$SITE/tools/janitor.php" /etc/systemd/system/*.service 2> /dev/null | head -1 || true)
[ -n "$JOB" ] || die 'the background job (tracker-janitor.service) was not found in /etc/systemd/system'
TIMER=$(basename "${JOB%.service}.timer")
visudo -c > /dev/null || die 'visudo complains about the files there are now; put them right first'
OWN=; for d in config lang thumbs; do [ ! -d "$SITE/$d" ] || OWN="$OWN $SITE/$d"; done
setting() {
  runuser -u "$WAS" -- php -r 'foreach (["app", "database"] as $f) require_once $argv[1] . "/config/" . $f . ".php";
    $q = getDb()->prepare("SELECT value FROM settings WHERE `key` = ?"); $q->execute([$argv[2]]); echo $q->fetchColumn();' "$SITE" "$1"
}
FILES=$(for k in whitelist_path blacklist_path; do p=$(setting $k); if [ -n "$p" ] && runuser -u "$WAS" -- test -w "$p"; then echo "$p"; fi; done)
LISTS=$(for p in $FILES; do dirname "$p"; done | sort -u)
URL=$(setting site_url | sed 's#/*$##')
case "$URL" in http://?*|https://?*) ;; *) die "the site does not say its address (Settings -> General -> Site URL): $URL" ;; esac

printf 'The site %s runs as %s and will run as %s.\n' "$SITE" "$WAS" "$NAME"
printf '  %s\n' "pool: $POOLS/$NAME.conf" "Apache: $(echo $HOSTS)" "sudo: $(echo ${RIGHTS:-none})" "background job: $JOB" "folders:$OWN $(echo $LISTS)"
[ "$MODE" != check ] || exit 0

COPY=$KEPT/account-$(date +%Y%m%d-%H%M%S)
step "The copy: $COPY"
mkdir -p "$COPY"; chmod 0700 "$COPY"
tar -czf "$COPY/files.tar.gz" --absolute-names $HOSTS $RIGHTS "$JOB"
find $OWN $LISTS -printf '%U:%G %m %p\n' > "$COPY/owners.txt"
cat > "$COPY/back.sh" <<EOF
#!/bin/bash
set -u
systemctl stop $TIMER
rm -f $POOLS/$NAME.conf $CACHE
tar -xzf $COPY/files.tar.gz --absolute-names
while read -r who mode what; do [ -e "\$what" ] && chown "\$who" "\$what" && chmod "\$mode" "\$what"; done < $COPY/owners.txt
find $OWN $(echo $LISTS) -user $NAME -exec chown $WAS:$WAS {} +
systemctl daemon-reload
systemctl reload php$PV-fpm
apachectl configtest && systemctl reload apache2
systemctl start $TIMER
echo "the site runs as $WAS again"
EOF
back() { trap - ERR; bash "$COPY/back.sh"; die "something went wrong (line $1); everything is as it was"; }

step 'The account and its sessions'
id "$NAME" > /dev/null 2>&1 || adduser --system --group --no-create-home --home /nonexistent --shell /usr/sbin/nologin "$NAME" > /dev/null
install -d -o "$NAME" -g "$NAME" -m 0700 "$SESSIONS"
OLD=$(php -r 'echo ini_get("session.save_path") ?: "/var/lib/php/sessions";')
find "$OLD" -maxdepth 1 -name 'sess_*' -user "$WAS" -size +0 -exec cp -p {} "$SESSIONS/" \; 2> /dev/null || true
chown -R "$NAME:$NAME" "$SESSIONS"

step 'The PHP pool'
cat > "$POOLS/$NAME.conf" <<EOF
[$NAME]
user = $NAME
group = $NAME
listen = $SOCKET
listen.owner = root
listen.group = $APACHE
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 1000
php_admin_value[session.save_path] = $SESSIONS
php_value[session.gc_probability] = 1
php_value[session.gc_divisor] = 1000
php_value[session.gc_maxlifetime] = 43200
php_admin_flag[expose_php] = off
EOF
# PHP's own log, where there is one, belongs to the account from before: this pool writes into one beside it.
LOG=$("php-fpm$PV" -i 2> /dev/null | sed -n 's|^error_log => \(/[^ ]*\) => .*|\1|p' | head -1)
if [ -n "$LOG" ]; then
  LOG=$(dirname "$LOG")/$NAME.log
  [ -e "$LOG" ] || install -o "$NAME" -g "$NAME" -m 0640 /dev/null "$LOG"
  printf 'php_admin_value[error_log] = %s\n' "$LOG" >> "$POOLS/$NAME.conf"
fi
# The pools share one memory of compiled files: without this another site includes config/database.php from there, though it
# may not read the file.
echo 'opcache.validate_permission = 1' > "$CACHE"
trap 'back $LINENO' ERR
"php-fpm$PV" -t 2>&1 | tail -1
systemctl reload "php$PV-fpm"
for _ in $(seq 1 120); do [ ! -S "$SOCKET" ] || break; sleep 0.5; done
[ -S "$SOCKET" ]

step 'The change'
systemctl stop "$TIMER"
for _ in $(seq 1 60); do pgrep -f "$SITE/tools/janitor.php" > /dev/null || break; sleep 1; done
for f in $HOSTS; do
  if grep -q SetHandler "$f"; then sed -i -E "s#proxy:unix:/run/php/php[0-9.]*-?fpm\.sock#proxy:unix:$SOCKET#" "$f"; continue; fi
  sed -i -E "0,/^([[:space:]]*)DocumentRoot[[:space:]].*/s||&\n\1<FilesMatch \"\\\\.php\$\">\n\1    SetHandler \"proxy:unix:$SOCKET\|fcgi://localhost\"\n\1</FilesMatch>|" "$f"
done
apachectl configtest 2>&1 | tail -1
chown -R "$NAME:$NAME" "$SITE/config"
chmod -R o-rwx "$SITE/config"
[ ! -d "$SITE/thumbs" ] || chown -R "$NAME:$NAME" "$SITE/thumbs"
chown "$NAME" "$SITE/lang"
find "$SITE/lang" -user "$WAS" -exec chown "$NAME" {} +
for d in $LISTS; do
  find "$d" -maxdepth 1 -user "$WAS" -exec chown "$NAME" {} +
  find "$d" -maxdepth 1 -group "$WAS" -exec chgrp "$NAME" {} +
done
systemctl reload apache2
for f in $RIGHTS; do sed -i -E "s/^$WAS([[:space:]])/$NAME\1/" "$f"; done
visudo -c > /dev/null
sed -i -E "s/^User=$WAS\$/User=$NAME/; s/^Group=$WAS\$/Group=$NAME/" "$JOB"
systemctl daemon-reload

step 'Does it work'
for page in '' '?action=info' '?action=search' '?action=login'; do
  code=$(curl -sk -m 30 -o /dev/null -w '%{http_code}' "$URL/$page")
  printf '  %s  %s\n' "$code" "$URL/$page"
  case "$code" in 200|30[1278]|403) ;; *) false ;; esac
done
systemctl start "$(basename "$JOB")"
systemctl start "$TIMER"
for p in $FILES; do runuser -u "$NAME" -- test -w "$p"; done
"php-fpm$PV" -i 2> /dev/null | grep -qE '^opcache.validate_permission => (On|1) '
if runuser -u "$WAS" -- cat "$SITE/config/database.php" > /dev/null 2>&1; then echo "$WAS can still read the password of the database"; false; fi
echo "  $WAS can no longer read the password of the database"
trap - ERR
printf '\nThe site runs as %s. Commands of the instructions that say `sudo -u %s` are `sudo -u %s` now.\nBack again: bash %s/tools/own-account.sh --back\n' "$NAME" "$WAS" "$NAME" "$SITE"
