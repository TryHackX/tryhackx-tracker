#!/bin/bash
# tracker-backup.sh — the backups the panel asks for, made and looked after as root.
#
# It drives Backup-serwera.sh where that is installed, and dumps the tracker's database where it is not.
# Every action prints ONE JSON object on stdout and exits 0 when it worked:
#   tracker-backup.sh check [<dir>] [<gpg recipient>]
#   tracker-backup.sh test-path <dir>
#   tracker-backup.sh list|status|cancel <dir>
#   tracker-backup.sh run <dir> <profile> [--items a,b] [--nice N] [--gpg-recipient KEY] [--verify] [--db NAME]
#                         [--keep N] [--keep-full N] [--keep-days N] [--max-gb N] [--force]
#   tracker-backup.sh verify <dir> <id> [--deep]
#   tracker-backup.sh trial <dir> <id> --db NAME          loads the dump of NAME into a database of its own, counts it, removes it
#   tracker-backup.sh prune <dir> <keep> <keep-days> <max-gb> [--keep-full N] [--dry-run]
#   tracker-backup.sh delete|cat <dir> <id>
#   tracker-backup.sh restore <dir> <id> --items a,b [--dry-run]
#   tracker-backup.sh restore-db <dir> <id> --db NAME --confirm NAME [--dry-run] [--force]
#
# The web server's user may run it with any arguments, so nothing here trusts them:
#   www-data ALL=(root) NOPASSWD: /usr/local/sbin/tracker-backup.sh
# Backups go to /var/backups/tracker. Another place has to be named by root, in /etc/tracker-backup.conf:
#   dir=/mnt/backups
#   pause=tracker-metadata.service tracker-whitelist-janitor.timer     (stopped while a database is being loaded)
#
# Stand-ins for the tests: BACKUP_CONF, BACKUP_SCRIPT, BACKUP_CLOSE_WAIT, BACKUP_TRIAL_MAX_MB, MARIADB_DUMP_BIN, MARIADB_BIN, SYSTEMD_RUN,
# SYSTEMCTL_BIN and BACKUP_ALLOW_ANY_DIR=1 (temporary folders only, never on a server).
set -u
LC_ALL=C
export LC_ALL
umask 077

VERSION=3
TRIAL_DB=tracker_backup_trial
TRIAL_MAX_MB="${BACKUP_TRIAL_MAX_MB:-4096}"      # of SQL: the light copies, not the ones with the whole index
DEFAULT_DIR=/var/backups/tracker
CONF="${BACKUP_CONF:-/etc/tracker-backup.conf}"
PAUSE_DEFAULT="tracker-whitelist-janitor.timer tracker-whitelist-janitor.service tracker-janitor-heavy.service tracker-federation.timer tracker-federation.service tracker-metadata.service"
STATE_NAME=".tracker-backup-state.json"
LOG_NAME=".tracker-backup.log"
LOCK_NAME=".tracker-backup.lock.d"
LOG_TAIL_LINES=25
MAX_ARCHIVES=500
EXTENSIONS=".tar.gz.gpg .tar.gz .zip.gpg .zip .sql.gz.gpg .sql.gz"
SPARE_BYTES=$(( 2 * 1024 * 1024 * 1024 ))
CLOSE_WAIT="${BACKUP_CLOSE_WAIT:-12}"   # the site asks every 10 seconds whether it has to close
DIR=""           # the backup directory of this call, checked and written in its simplest form
LOCKED=0
PAUSED=""
PART=""          # a file of this run that is not finished yet
TRIAL_CNF=""     # the sign-in of the trial account, a file of this run
NOW=0
SUM=0
J=""
V=""
ID=""
STATE=""
ARCHIVE=""
MEMBER=""
declare -A ST=() META=()

# ── JSON ─────────────────────────────────────────────────────────────────────
jset() {  # jset <text>   the text as a JSON string, in J
    J="${1-}"
    J="${J//\\/\\\\}"
    J="${J//\"/\\\"}"
    J="${J//$'\t'/\\t}"
    J="${J//$'\r'/}"
    J="${J//$'\n'/\\n}"
    case "$J" in *[[:cntrl:]]*) J="$(printf '%s' "$J" | tr -d '\000-\037')" ;; esac
    J="\"$J\""
}
jstr() { jset "${1-}"; printf '%s' "$J"; }
jbool() { [ "${1:-0}" = 1 ] && printf true || printf false; }
fail() { jset "$1"; printf '{"ok":false,"error":%s}\n' "$J"; printf '%s\n' "$1" >&2; exit "${2:-2}"; }

is_uint() { case "${1-}" in ''|*[!0-9]*) return 1 ;; *) return 0 ;; esac; }
is_root() { [ "$(id -u 2>/dev/null || echo 1)" = 0 ]; }
have() { command -v "$1" >/dev/null 2>&1; }
clock() { printf -v NOW '%(%s)T' -1; }

# ── what may be used ─────────────────────────────────────────────────────────
owner_of() { stat -c %u -- "$1" 2>/dev/null; }
others_write() { case "$(stat -c %a -- "$1" 2>/dev/null)" in *[2367]?|*?[2367]) return 0 ;; esac; return 1; }
roots_own() { [ ! -L "$1" ] && [ "$(owner_of "$1")" = 0 ] && ! others_write "$1"; }

# A program that root alone could have put there; otherwise "--script" would run anybody's file as root.
script_is_trusted() {
    [ "$(basename -- "$1")" = Backup-serwera.sh ] && [ -f "$1" ] && roots_own "$1" && roots_own "$(dirname -- "$1")"
}
BACKUP_SCRIPT="${BACKUP_SCRIPT:-}"
SCRIPT_GIVEN=()
if [ "${1-}" = --script ]; then
    shift
    case "${1-}" in
        /*) if [ -e "$1" ]; then
                script_is_trusted "$1" || fail "--script refused: it has to be a Backup-serwera.sh that belongs to root, in a folder that belongs to root, and nobody else may write to either ($1)" 1
                BACKUP_SCRIPT="$1"; SCRIPT_GIVEN=(--script "$1")
            fi ;;
        *)  fail "--script needs an absolute path" 1 ;;
    esac
    shift
fi
if [ -z "$BACKUP_SCRIPT" ]; then
    for c in /usr/local/sbin/Backup-serwera.sh /usr/local/bin/Backup-serwera.sh /opt/tryhackx/Backup-serwera.sh /root/Backup-serwera.sh; do
        [ -x "$c" ] && BACKUP_SCRIPT="$c" && break
    done
fi
[ -n "$BACKUP_SCRIPT" ] || BACKUP_SCRIPT=/usr/local/sbin/Backup-serwera.sh
MARIADB_DUMP="${MARIADB_DUMP_BIN:-$(command -v mariadb-dump 2>/dev/null || command -v mysqldump 2>/dev/null || true)}"
MARIADB="${MARIADB_BIN:-$(command -v mariadb 2>/dev/null || command -v mysql 2>/dev/null || true)}"
SYSTEMD_RUN="${SYSTEMD_RUN:-systemd-run}"
SYSTEMCTL="${SYSTEMCTL_BIN:-systemctl}"

conf_values() { [ -f "$CONF" ] && [ ! -L "$CONF" ] && sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$CONF" 2>/dev/null | sed 's/[[:space:]]*$//'; }
allowed_dirs() {
    local listed; listed="$(conf_values dir)"
    printf '%s\n' "${listed:-$DEFAULT_DIR}"
}

# Prints the directory in its simplest form, or why it cannot be used (and fails).
valid_dir() {
    local d="${1-}" up
    [ -n "$d" ] || { printf 'The backup directory is not configured.'; return 1; }
    case "$d" in
        *[[:cntrl:]]*) printf 'The backup directory has characters that do not belong in a path.'; return 1 ;;
        /*) ;;
        *) printf 'The backup directory must be an absolute path (got "%s").' "$d"; return 1 ;;
    esac
    d="$(realpath -m -s -- "$d" 2>/dev/null)" && [ "$d" != / ] || { printf 'The backup directory cannot be the root of the disk.'; return 1; }
    if [ "${BACKUP_ALLOW_ANY_DIR:-0}" = 1 ]; then printf '%s' "$d"; return 0; fi
    case "$d/" in
        /home/|/root/|/srv/|/var/|/mnt/|/media/|/opt/|/var/backups/)
            printf 'Refusing to use %s as the backup directory: pick a directory of its own, for example %s.' "$d" "$DEFAULT_DIR"; return 1 ;;
        /var/www/*|/srv/www/*|/usr/share/nginx/*)
            printf 'The backup directory must be OUTSIDE the web root: archives contain database passwords. Pick something like %s.' "$DEFAULT_DIR"; return 1 ;;
        /bin/*|/boot/*|/dev/*|/etc/*|/lib/*|/lib32/*|/lib64/*|/proc/*|/run/*|/sbin/*|/sys/*|/tmp/*|/usr/*|/var/lib/*|/var/tmp/*|/var/spool/*|/var/run/*|/var/cache/*|/var/log/*)
            printf 'Refusing to use %s as the backup directory: it belongs to the system. Pick a directory of its own, for example %s.' "$d" "$DEFAULT_DIR"; return 1 ;;
    esac
    allowed_dirs | grep -qxF -- "$d" || {
        printf 'The panel may not use %s. As root, add the line dir=%s to %s (and dir=%s, if you still want that one).' "$d" "$d" "$CONF" "$DEFAULT_DIR"; return 1; }
    if [ -e "$d" ] || [ -L "$d" ]; then
        roots_own "$d" || { printf '%s has to belong to root, be no link, and nobody else may write to it: sudo chown root:root %s; sudo chmod 0700 %s' "$d" "$d" "$d"; return 1; }
        case "$(stat -c %a -- "$d" 2>/dev/null)" in 700|750) ;; *) printf '%s can be read by everybody, and archives contain database passwords: sudo chmod 0700 %s' "$d" "$d"; return 1 ;; esac
    fi
    up="$(dirname -- "$d")"
    while :; do
        if [ -e "$up" ]; then
            [ -z "${SUDO_UID:-}" ] || [ "$SUDO_UID" = 0 ] || [ "$(owner_of "$up")" != "$SUDO_UID" ] || { printf '%s belongs to the web server, so what is under it is not safe there.' "$up"; return 1; }
            ! others_write "$up" || { printf 'Others may write to %s, so what is under it is not safe there.' "$up"; return 1; }
        fi
        [ "$up" != / ] || break
        up="$(dirname -- "$up")"
    done
    printf '%s' "$d"
}
require_dir() { DIR="$(valid_dir "${1-}")" || fail "$DIR"; }

# An archive is a file this program or Backup-serwera.sh made, never a path.
valid_id() {
    case "${1-}" in
        ''|*[!A-Za-z0-9_-]*) return 1 ;;
        backup-tryhackx-*|tracker-db-*|before-restore-*) return 0 ;;
        *) return 1 ;;
    esac
}
valid_items() { case "${1-}" in ''|*[!a-z0-9,-]*) return 1 ;; *) return 0 ;; esac; }
valid_db() { case "${1-}" in ''|*[!A-Za-z0-9_]*) return 1 ;; *) return 0 ;; esac; }
valid_recipient() { case "${1-}" in -*|*[!A-Za-z0-9@._+-]*) return 1 ;; *) return 0 ;; esac; }
have_key() { have gpg && gpg --batch --list-keys -- "$1" >/dev/null 2>&1; }

profile_items() {
    case "$1" in
        tracker-lekki) printf 'tracker-db-lekka,tracker-config,tracker-listy,tracker-opentracker,tracker-worker,tracker-janitor,tracker-siec,tracker-sudoers' ;;
        tracker-pelny) printf 'tracker-db,tracker-config,tracker-listy,tracker-opentracker,tracker-worker,tracker-janitor,tracker-siec,tracker-sudoers' ;;
        tracker-baza)  printf 'tracker-db' ;;
        *) return 1 ;;
    esac
}

# ── files in the directory ───────────────────────────────────────────────────
plain_file() { [ -f "$1" ] && [ ! -L "$1" ]; }
note() { [ -L "$DIR/$LOG_NAME" ] || printf '[%(%Y-%m-%d %H:%M:%S)T] %s\n' -1 "$1" >>"$DIR/$LOG_NAME"; }

# The only place that removes anything: names in the backup directory, never a path.
drop() {  # drop <name>...
    local name
    for name in "$@"; do
        case "$name" in ''|.|..|*/*) fail "refusing to remove '$name'" 1 ;; esac
        rm -rf -- "${DIR:?}/$name"
    done
}

archive_path() {
    local ext
    for ext in $EXTENSIONS; do
        plain_file "$DIR/$1$ext" && { printf '%s/%s%s' "$DIR" "$1" "$ext"; return 0; }
    done
    return 1
}
id_from() {  # id_from <path>   the name without its ending, in ID
    local ext; ID="${1##*/}"
    for ext in $EXTENSIONS; do case "$ID" in *"$ext") ID="${ID%"$ext"}"; return ;; esac; done
}
# Time, size and path, a line each; oldest first, or newest first with -r.
listing() {
    local order=(); [ "$1" != -r ] || { order=(-r); shift; }
    find "$DIR" -maxdepth 1 -type f \( "$@" \) ! -name '*.meta.json' ! -name '*.part' -printf '%T@\t%s\t%p\n' 2>/dev/null | sort -n ${order[@]+"${order[@]}"}
}
archives() { listing "$@" -name 'backup-tryhackx-*' -o -name 'tracker-db-*'; }
read_meta() {  # read_meta <id>   what was written down about an archive, in META
    local line
    META=([profile]="" [items]="" [mode]="" [sha256]="" [verified]=null [tried]=0 [triedok]=null [triedsaid]="")
    plain_file "$DIR/$1.meta.json" || return 0
    while IFS= read -r line; do
        [[ $line =~ ^\"([a-z0-9]+)\":\"?([^\"]*) ]] && META[${BASH_REMATCH[1]}]="${BASH_REMATCH[2]%,}"
    done <"$DIR/$1.meta.json"
    case "${META[verified]}" in true|false) ;; *) META[verified]=null ;; esac
    case "${META[triedok]}" in true|false) ;; *) META[triedok]=null ;; esac
    is_uint "${META[tried]}" || META[tried]=0
}
free_bytes() { df -P -B1 "${1:-$DIR}" 2>/dev/null | awk 'NR == 2 { n = $4 } END { printf "%.0f", n + 0 }'; }
size_of() { stat -c %s -- "$1" 2>/dev/null || echo 0; }

# ── the state the panel reads ────────────────────────────────────────────────
say() {  # say <state> [key=value]...   keeps what was said before
    local k kv out lines=() tail=""
    ST[state]="$1"; shift
    for kv in "$@"; do ST["${kv%%=*}"]="${kv#*=}"; done
    jset "${ST[state]}"; out="{\"state\":$J"
    for k in "${!ST[@]}"; do
        case "$k" in
            state) ;;
            started_at|finished_at|pid|bytes|loaded) out+=",\"$k\":${ST[$k]:-0}" ;;
            encrypted|verified|cancelled) out+=",\"$k\":${ST[$k]:-null}" ;;
            *) jset "${ST[$k]}"; out+=",\"$k\":$J" ;;
        esac
    done
    if plain_file "$DIR/$LOG_NAME"; then
        mapfile -t lines <"$DIR/$LOG_NAME"
        k=$(( ${#lines[@]} > LOG_TAIL_LINES ? ${#lines[@]} - LOG_TAIL_LINES : 0 ))
        [ ${#lines[@]} = 0 ] || printf -v tail '%s\n' "${lines[@]:k}"
    fi
    jset "${tail%$'\n'}"; clock
    printf '%s,"log_tail":%s,"ts":%s}\n' "$out" "$J" "$NOW" >"$DIR/.tbstate.$$" && mv -f -- "$DIR/.tbstate.$$" "$DIR/$STATE_NAME"
}
load_state() { STATE=""; ! plain_file "$DIR/$STATE_NAME" || STATE="$(<"$DIR/$STATE_NAME")"; }
num() { V=""; [[ $STATE =~ \"$1\":([0-9]+) ]] && V="${BASH_REMATCH[1]}"; }
str() { V=""; [[ $STATE =~ \"$1\":\"([^\"]*)\" ]] && V="${BASH_REMATCH[1]}"; }
recall() {  # what the state file says, to be changed and written again
    local k
    for k in id mode profile items step archive safety_dump db unit; do str "$k"; ST[$k]="$V"; done
    for k in started_at bytes loaded pid; do num "$k"; ST[$k]="$V"; done
}

# A number of a process proves nothing after a restart: ask systemd, or look at what that process is.
worker_alive() {  # worker_alive <pid> <unit>
    if [ -n "${2-}" ] && have "$SYSTEMCTL"; then
        case "$("$SYSTEMCTL" is-active "$2" 2>/dev/null)" in active|activating|deactivating|reloading) return 0 ;; esac
        return 1
    fi
    is_uint "${1-}" && [ "$1" -gt 0 ] && kill -0 "$1" 2>/dev/null || return 1
    local look line=""
    for look in 1 2 3; do
        [ -r "/proc/$1/cmdline" ] || return 0
        line="$(tr '\0' ' ' <"/proc/$1/cmdline" 2>/dev/null)"
        [ -z "$line" ] || break
        sleep 0.2
    done
    [[ $line =~ \ _(worker|restore|trial)\  ]]
}

# One at a time: a backup, a restore of files or a restore of the database.
acquire_lock() {  # acquire_lock <unit>
    local ld="$DIR/$LOCK_NAME" pid="" unit=""
    if ! mkdir "$ld" 2>/dev/null; then
        [ ! -f "$ld/pid" ] || pid="$(<"$ld/pid")"
        [ ! -f "$ld/unit" ] || unit="$(<"$ld/unit")"
        ! worker_alive "$pid" "$unit" || return 1
        drop "$LOCK_NAME"
        mkdir "$ld" 2>/dev/null || return 1
    fi
    printf '%s' "$$" >"$ld/pid"
    printf '%s' "${1-}" >"$ld/unit"
    LOCKED=1
}
release_lock() { [ "$LOCKED" = 0 ] || drop "$LOCK_NAME"; LOCKED=0; }

emit_status() {
    local running=false pid written=0
    clock; load_state
    [ -n "$STATE" ] || { printf '{"state":"idle","running":false,"now":%s}\n' "$NOW"; return; }
    num pid; pid="${V:-0}"
    str state
    if [ "$V" = running ]; then
        str unit
        if worker_alive "$pid" "$V"; then running=true
        else
            load_state; str state; [ "$V" = running ] || { emit_status; return; }   # it ended between the two looks
            num started_at
            if [ "$pid" = 0 ] && [ $(( NOW - ${V:-0} )) -le 120 ]; then running=true   # started, but it has not said its number yet
            else
                recall
                say failed step=lost pid=0 finished_at="$NOW" error="It is gone without finishing: it was killed, ran out of memory, or the machine restarted."
                load_state
            fi
        fi
    fi
    [ $running = false ] || written="$(find "$DIR" -maxdepth 1 -type f -name '.*.part' -printf '%s\n' 2>/dev/null | sort -n | tail -1)"
    printf '%s,"running":%s,"written":%s,"now":%s}\n' "${STATE%\}*}" "$running" "${written:-0}" "$NOW"
}

# ── looking around ───────────────────────────────────────────────────────────
emit_check() {
    local errs="" hints="" key=null d="${1-}" rec="${2-}"
    [ -n "$MARIADB_DUMP" ] || { errs="No MariaDB/MySQL dump client (mariadb-dump / mysqldump) was found."; hints="Install it: sudo apt install mariadb-client"; }
    if [ -n "$d" ]; then
        if ! DIR="$(valid_dir "$d")"; then errs="${errs:+$errs | }$DIR"
        elif [ ! -d "$DIR" ]; then hints="${hints:+$hints | }The directory does not exist yet; it will be created 0700 root on the first run."; fi
    fi
    if [ -n "$rec" ]; then
        if valid_recipient "$rec" && have_key "$rec"; then key=true
        else key=false; errs="${errs:+$errs | }There is no public key for $rec, so no backup will be made. Import it as root: sudo gpg --import key.asc"; fi
    fi
    printf '{"ok":%s,"version":%s,"root":%s,"script":%s,"script_path":%s,"mariadb_dump":%s,"mariadb_dump_path":%s,"mariadb":%s,"gpg":%s,"gpg_key":%s,"systemd_run":%s,"nice":%s,"mode":%s,"error":%s,"hint":%s}\n' \
        "$([ -z "$errs" ] && echo true || echo false)" "$VERSION" "$(is_root && echo true || echo false)" \
        "$([ -x "$BACKUP_SCRIPT" ] && echo true || echo false)" "$(jstr "$BACKUP_SCRIPT")" \
        "$([ -n "$MARIADB_DUMP" ] && echo true || echo false)" "$(jstr "$MARIADB_DUMP")" "$([ -n "$MARIADB" ] && echo true || echo false)" \
        "$(have gpg && echo true || echo false)" "$key" "$(have "$SYSTEMD_RUN" && echo true || echo false)" "$(have ionice && echo true || echo false)" \
        "$([ -x "$BACKUP_SCRIPT" ] && jstr script || jstr builtin)" "$(jstr "$errs")" "$(jstr "$hints")"
    [ -z "$errs" ]
}

emit_test_path() {
    local errs="" hints="" exists=0 writable=0 count=0 used=0 where
    if ! DIR="$(valid_dir "$1")"; then
        printf '{"ok":false,"path":%s,"errors":[%s],"suggestions":[%s]}\n' "$(jstr "$1")" "$(jstr "$DIR")" "$(jstr "Pick a directory of its own outside the web root, e.g. $DEFAULT_DIR.")"
        return 1
    fi
    if [ -d "$DIR" ]; then
        exists=1
        if [ -w "$DIR" ]; then writable=1; else errs="The directory exists but is not writable by root: check the mount and its permissions."; fi
        count="$(archives | grep -c .)"
        used="$(du -sb "$DIR" 2>/dev/null | cut -f1)"
    elif [ ! -d "$(dirname -- "$DIR")" ]; then
        errs="Neither the directory nor its parent exists: $(dirname -- "$DIR")"; hints="sudo install -d -m 0700 $DIR"
    else hints="It does not exist yet: the first run creates it 0700 root."; fi
    where="$([ -d "$DIR" ] && printf '%s' "$DIR" || dirname -- "$DIR")"
    printf '{"ok":%s,"path":%s,"exists":%s,"writable":%s,"mode":%s,"owner":%s,"archives":%s,"used_bytes":%s,"free_bytes":%s,"errors":[%s],"suggestions":[%s]}\n' \
        "$([ -z "$errs" ] && echo true || echo false)" "$(jstr "$DIR")" "$(jbool $exists)" "$(jbool $writable)" \
        "$(jstr "$(stat -c %a -- "$DIR" 2>/dev/null || true)")" "$(jstr "$(stat -c %U:%G -- "$DIR" 2>/dev/null || true)")" "${count:-0}" "${used:-0}" \
        "$(free_bytes "$where")" "$([ -z "$errs" ] || jstr "$errs")" "$([ -z "$hints" ] || jstr "$hints")"
    [ -z "$errs" ]
}

emit_archives() {  # reads a listing, adds the sizes up in SUM
    local first=1 ts size p enc k
    SUM=0
    while IFS=$'\t' read -r ts size p; do
        [ -n "$p" ] || continue
        id_from "$p"; read_meta "$ID"
        case "$p" in *.gpg) enc=true ;; *) enc=false ;; esac
        [ $first = 1 ] || printf ','
        first=0; SUM=$(( SUM + size ))
        jset "$ID"; printf '{"id":%s' "$J"
        jset "${p##*/}"; printf ',"file":%s,"size":%s,"ts":%s,"encrypted":%s,"verified":%s,"tried":%s,"triedok":%s' "$J" "$size" "${ts%.*}" "$enc" "${META[verified]}" "${META[tried]}" "${META[triedok]}"
        for k in profile items mode sha256 triedsaid; do jset "${META[$k]}"; printf ',"%s":%s' "$k" "$J"; done
        printf '}'
    done
}
emit_list() {
    local total
    [ -d "$DIR" ] || { printf '{"ok":true,"dir":%s,"archives":[],"safety":[],"total_bytes":0,"safety_bytes":0,"free_bytes":0}\n' "$(jstr "$DIR")"; return; }
    printf '{"ok":true,"dir":%s,"archives":[' "$(jstr "$DIR")"
    emit_archives <<<"$(archives -r | head -n $MAX_ARCHIVES)"; total=$SUM
    printf '],"safety":['
    emit_archives <<<"$(listing -r -name 'before-restore-*')"
    printf '],"total_bytes":%s,"safety_bytes":%s,"free_bytes":%s}\n' "$total" "$SUM" "$(free_bytes)"
}

# ── making a backup ──────────────────────────────────────────────────────────
db_bytes() {  # db_bytes <database> <light>   the rows alone, without indexes
    [ -n "$MARIADB" ] || { echo 0; return; }
    "$MARIADB" -N -B -e "SELECT COALESCE(SUM(DATA_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$1'$([ "$2" = 1 ] && printf " AND TABLE_NAME NOT IN ('index_hashes', 'index_files')")" 2>/dev/null | tr -dc 0-9
}
room_for() {  # room_for <database> <light> <what>   a dump takes about a third of its rows once compressed
    local rows free; rows="$(db_bytes "$1" "$2")"; rows="${rows:-0}"; free="$(free_bytes)"
    [ "$free" -ge $(( rows / 3 + SPARE_BYTES )) ] && return 0
    printf 'Not enough room in %s for %s: the database holds %s MB, which needs about %s MB there, and %s MB is free. Nothing was changed.' \
        "$DIR" "$3" $(( rows / 1048576 )) $(( (rows / 3 + SPARE_BYTES) / 1048576 )) $(( free / 1048576 ))
    return 1
}

start_detached() {  # start_detached <unit> <nice> <args>...   outlives the request, without the caller's sudo variables
    local unit="$1" nice="$2"; shift 2
    local self=("$0" ${SCRIPT_GIVEN[@]+"${SCRIPT_GIVEN[@]}"})
    if have "$SYSTEMD_RUN"; then
        "$SYSTEMD_RUN" --quiet --collect --unit="$unit" --property="Nice=$nice" --property="IOSchedulingClass=idle" -- "${self[@]}" "$@" >>"$DIR/$LOG_NAME" 2>&1 \
            || { say failed step=failed error="systemd-run refused to start it: see the log below."; fail "systemd-run refused to start it: see $DIR/$LOG_NAME" 3; }
    elif have setsid; then
        env -u SUDO_UID -u SUDO_USER setsid nice -n "$nice" "${self[@]}" "$@" </dev/null >>"$DIR/$LOG_NAME" 2>&1 & disown 2>/dev/null || true
    else
        env -u SUDO_UID -u SUDO_USER nice -n "$nice" "${self[@]}" "$@" </dev/null >>"$DIR/$LOG_NAME" 2>&1 & disown 2>/dev/null || true
    fi
}
detached_unit() { ! have "$SYSTEMD_RUN" || printf '%s.service' "$1"; }
open_dir() {
    [ -d "$DIR" ] || install -d -m 0700 "$DIR" || fail "cannot create $DIR"
    [ ! -L "$DIR/$LOG_NAME" ] && [ ! -L "$DIR/$STATE_NAME" ] || fail "there is a link in $DIR where the log or the state should be; remove it first"
    acquire_lock "" || fail "Something is already going on in $DIR: a backup or a restore. Wait for it to finish, or cancel it." 5
    release_lock
    : >"$DIR/$LOG_NAME"
}

action_run() {
    local profile="$2"; require_dir "$1"; shift 2
    local items="" nice=15 recipient="" verify=0 keep=0 keepfull="" keepdays=0 maxgb=0 db=tracker force=0 v light=0 why stamp id mode unit
    while [ $# -gt 0 ]; do
        case "$1" in
            --items) items="${2-}"; shift ;;
            --nice) nice="${2-}"; shift ;;
            --gpg-recipient) recipient="${2-}"; shift ;;
            --verify) verify=1 ;;
            --keep) keep="${2-}"; shift ;;
            --keep-full) keepfull="${2-}"; shift ;;
            --keep-days) keepdays="${2-}"; shift ;;
            --max-gb) maxgb="${2-}"; shift ;;
            --db) db="${2-}"; shift ;;
            --force) force=1 ;;
            *) fail "unknown option for run: $1" 1 ;;
        esac
        shift || true
    done
    keepfull="${keepfull:-$keep}"
    if [ "$profile" = custom ]; then valid_items "$items" || fail "The custom profile needs a list of items: lowercase letters, digits, '-' and ',' only."
    else items="$(profile_items "$profile")" || fail "Unknown profile '$profile' (known: tracker-lekki, tracker-pelny, tracker-baza, custom)."; fi
    is_uint "$nice" && [ "$nice" -le 19 ] || nice=15
    for v in "$keep" "$keepfull" "$keepdays" "$maxgb"; do is_uint "$v" || fail "keep / keep-full / keep-days / max-gb must be whole numbers."; done
    valid_db "$db" || fail "Invalid database name."
    valid_recipient "$recipient" || fail "Invalid GPG recipient (letters, digits and @ . _ + - only)."
    is_root || fail "must run as root"
    [ -z "$recipient" ] || have_key "$recipient" || fail "There is no public key for $recipient on this machine, so the backup would lie there unencrypted. Nothing was made. Import the key as root: sudo gpg --import key.asc" 3

    open_dir
    printf -v stamp '%(%Y%m%d-%H%M%S)T' -1
    if [ -x "$BACKUP_SCRIPT" ]; then mode=script; id="backup-tryhackx-$stamp"
    else
        mode=builtin; id="tracker-db-$stamp"
        case "$items" in *tracker-db-lekka*) items=tracker-db-lekka; light=1 ;; *) items=tracker-db ;; esac
        [ "$force" = 1 ] || why="$(room_for "$db" "$light" "a copy of $db")" || fail "$why" 4
    fi
    unit="$(detached_unit "tracker-backup-$stamp")"
    clock
    say running id="$id" mode="$mode" profile="$profile" items="$items" unit="$unit" pid=0 started_at="$NOW" step=starting bytes=0 archive="" error=""
    start_detached "tracker-backup-$stamp" "$nice" _worker "$DIR" "$id" "$mode" "$items" "$profile" "$recipient" "$verify" "$keep" "$keepfull" "$keepdays" "$maxgb" "$db" "$unit"
    printf '{"ok":true,"started":true,"id":%s,"mode":%s,"profile":%s,"items":%s,"dir":%s}\n' \
        "$(jstr "$id")" "$(jstr "$mode")" "$(jstr "$profile")" "$(jstr "$items")" "$(jstr "$DIR")"
}

give_up() {  # give_up <code> <why>
    note "FAILED: $2"
    clock
    say failed step=failed pid=0 finished_at="$NOW" error="$2"
    exit "$1"
}
worker_exit() { [ -z "$PART" ] || drop "$PART"; resume_services; release_lock; }

dump_db() {  # dump_db <database> <light>   the SQL on stdout
    local skip=() empty=""
    if [ "$2" = 1 ]; then
        skip=(--ignore-table="$1.index_hashes" --ignore-table="$1.index_files")
        # The two big tables go in empty: without them a restored site would never make them again.
        empty="$("$MARIADB_DUMP" --single-transaction --no-data -- "$1" index_hashes index_files 2>>"$DIR/$LOG_NAME")" \
            || { empty=""; note "WARNING: the empty index_hashes and index_files are not in this dump; restore it onto a database the installer has just built"; }
    fi
    "$MARIADB_DUMP" --single-transaction --routines --triggers --quick ${skip[@]+"${skip[@]}"} -- "$1" || return 1
    [ -z "$empty" ] || printf '\n%s\n' "$empty"
}
dump_to() {  # dump_to <name> <database> <light>   a finished file or none
    PART=".$1.part"
    ( set -o pipefail; dump_db "$2" "$3" | gzip -c >"$DIR/$PART" ) 2>>"$DIR/$LOG_NAME" || return 1
    mv -f -- "$DIR/$PART" "$DIR/$1" && PART=""
}

# Runs on its own; the panel sees only the state file.
action_worker() {
    [ -z "${SUDO_UID:-}" ] || fail "_worker is not a command: this program starts it itself" 1
    require_dir "$1"
    local id="$2" mode="$3" items="$4" profile="$5" recipient="$6" verify="$7" keep="$8" keepfull="$9"; shift 9
    local keepdays="$1" maxgb="$2" db="$3" unit="${4-}" v archive rc=0 size encrypted=false verified=null pruned="" started
    valid_id "$id" && valid_items "$items" && valid_db "$db" && valid_recipient "$recipient" || fail "bad arguments" 1
    for v in "$keep" "$keepfull" "$keepdays" "$maxgb"; do is_uint "$v" || fail "bad arguments" 1; done
    is_root || fail "must run as root"
    acquire_lock "$unit" || { note "another run holds the lock"; exit 0; }
    trap worker_exit EXIT
    trap 'exit 143' TERM INT
    clock; started=$NOW
    say running id="$id" mode="$mode" profile="$profile" items="$items" unit="$unit" pid="$$" started_at="$started" step=starting \
        bytes=0 archive="" error="" encrypted=false verified=null
    note "backup start: id=$id mode=$mode profile=$profile items=$items"

    if [ "$mode" = script ]; then
        [ -x "$BACKUP_SCRIPT" ] || give_up 2 "Backup-serwera.sh is not where it was a moment ago ($BACKUP_SCRIPT)."
        say running step="running Backup-serwera.sh"
        # Its own encryption asks for a passphrase at a terminal; a public key is used below instead.
        "$BACKUP_SCRIPT" --backup --items "$items" --out "$DIR" --no-gpg --yes >>"$DIR/$LOG_NAME" 2>&1 || rc=$?
        [ "$rc" = 0 ] || give_up "$rc" "Backup-serwera.sh exited with code $rc: see the log below."
        IFS=$'\t' read -r v size archive <<<"$(listing -r -name 'backup-tryhackx-*' ! -name '*.gpg' -newermt "@$(( started - 5 ))")"
        [ -n "${archive:-}" ] || give_up 4 "Backup-serwera.sh reported success but no archive appeared in $DIR."
        id_from "$archive"; id="$ID"
    else
        [ -n "$MARIADB_DUMP" ] || give_up 2 "No mariadb-dump/mysqldump on this machine and no Backup-serwera.sh either."
        archive="$DIR/$id.sql.gz"
        say running step="dumping database $db"
        dump_to "$id.sql.gz" "$db" "$([ "$items" = tracker-db-lekka ] && echo 1 || echo 0)" || give_up 3 "mariadb-dump failed: see the log below."
    fi
    chmod 0600 "$archive" 2>/dev/null || true

    if [ -n "$recipient" ]; then
        say running id="$id" step="encrypting for $recipient"
        PART="${archive##*/}.gpg"
        if gpg --batch --yes --trust-model always --encrypt --recipient "$recipient" -o "$archive.gpg" -- "$archive" >>"$DIR/$LOG_NAME" 2>&1; then
            PART=""; drop "${archive##*/}"; archive="$archive.gpg"; encrypted=true
        else
            drop "${archive##*/}"
            give_up 3 "Encrypting for $recipient failed, so the backup was not kept: unencrypted it would hold every password. See the log below."
        fi
    fi

    size="$(size_of "$archive")"
    say running id="$id" step=checksumming bytes="$size" archive="$archive" encrypted=$encrypted
    write_meta "$id" "$archive" "$(sha256sum -- "$archive" 2>/dev/null | cut -d' ' -f1)" "$profile" "$items" "$mode" null
    if [ "$verify" = 1 ]; then
        say running step=verifying
        if v="$(verify_archive "$id" 0)"; then verified=true; else verified=false; fi
        set_verdict "$id" "$verified"
        note "verify: $v"
        [ "$verified" = true ] || { ST[verified]=false; give_up 6 "The archive did not pass the check ($v). It stays, marked as bad, and nothing older was removed."; }
    fi
    [ "$keep$keepfull$keepdays$maxgb" = 0000 ] || pruned="$(prune_archives "$keep" "$keepfull" "$keepdays" "$maxgb" 0)"
    [ -z "$pruned" ] || note "pruned: $pruned"
    note "backup done: $archive ($size bytes)"
    clock
    say "done" step=finished pid=0 finished_at="$NOW" verified=$verified pruned="$pruned"
}

# One key a line: this program and the toolkit read it line by line.
write_meta() {  # write_meta <id> <archive> <sha256> <profile> <items> <mode> <verified>
    clock
    printf '{\n"id":%s,\n"ts":%s,\n"profile":%s,\n"items":%s,\n"mode":%s,\n"size":%s,\n"sha256":%s,\n"encrypted":%s,\n"verified":%s,\n"file":%s\n}\n' \
        "$(jstr "$1")" "$NOW" "$(jstr "$4")" "$(jstr "$5")" "$(jstr "$6")" "$(size_of "$2")" "$(jstr "$3")" \
        "$(case "$2" in *.gpg) echo true ;; *) echo false ;; esac)" "$7" "$(jstr "${2##*/}")" >"$DIR/.tbmeta.$$" && mv -f -- "$DIR/.tbmeta.$$" "$DIR/$1.meta.json"
}
set_tried() {  # set_tried <id> <true|false> <what was found>
    plain_file "$DIR/$1.meta.json" || return 0
    clock; jset "$3"
    { sed -e '/^"tried/d' -e '$d' "$DIR/$1.meta.json" | sed '$s/,\{0,1\}$/,/'; printf '"tried":%s,\n"triedok":%s,\n"triedsaid":%s\n}\n' "$NOW" "$2" "$J"; } >"$DIR/.tbmeta.$$" && mv -f -- "$DIR/.tbmeta.$$" "$DIR/$1.meta.json"
}
set_verdict() { ! plain_file "$DIR/$1.meta.json" || sed -i -E "s/^\"verified\":[a-z]+/\"verified\":$2/" "$DIR/$1.meta.json" 2>/dev/null || true; }

action_cancel() {
    require_dir "$1"
    is_root || fail "must run as root"
    load_state; str state
    [ "$V" = running ] || fail "There is nothing to cancel."
    recall
    local pid="${ST[pid]:-0}" unit="${ST[unit]}" left
    worker_alive "$pid" "$unit" || { emit_status >/dev/null; fail "It is not running any more."; }
    case "${ST[mode]}/${ST[step]}" in restore-db/loading|restore-db/undoing) fail "The database is being loaded; stopping now would leave half of it. Wait for the end: the one from before is saved in ${ST[safety_dump]}." ;; esac
    if [ -n "$unit" ] && have "$SYSTEMCTL"; then "$SYSTEMCTL" stop "$unit" >/dev/null 2>&1 || true
    else
        kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true
        sleep 1
        ! worker_alive "$pid" "" || kill -KILL -- "-$pid" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
    fi
    for left in "$DIR"/.*.part; do [ ! -e "$left" ] || drop "${left##*/}"; done
    drop "$LOCK_NAME"
    note "cancelled by the panel"
    clock
    say failed step=cancelled pid=0 finished_at="$NOW" error="Cancelled from the panel." cancelled=true
    printf '{"ok":true,"cancelled":true,"pid":%s}\n' "$pid"
}

# ── verifying ────────────────────────────────────────────────────────────────
# The sum against the one written down catches a file that changed; --deep also checks every file inside.
verify_archive() {  # verify_archive <id> <deep>
    local p sha want how="checksum ok"
    p="$(archive_path "$1")" || { printf 'no such archive'; return 2; }
    sha="$(sha256sum -- "$p" 2>/dev/null | cut -d' ' -f1)"
    read_meta "$1"; want="${META[sha256]}"
    if [ -z "$want" ]; then
        case "$p" in *.gpg) printf 'no sum was written down for this archive and it is encrypted, so there is nothing to compare it with'; return 1 ;; esac
        how="no sum was written down before, so it is now"
    elif [ "$sha" != "$want" ]; then printf 'checksum mismatch: the archive changed since it was written'; return 1; fi
    case "$p" in
        *.gpg) printf '%s (encrypted archives are not unpacked here)' "$how"; return 0 ;;
        *.sql.gz) gzip -t -- "$p" 2>/dev/null || { printf 'gzip reports the dump is corrupt'; return 1; } ;;
        *.zip) ! have unzip || unzip -tq "$p" >/dev/null 2>&1 || { printf 'zip reports the archive is corrupt'; return 1; } ;;
        *) tar -tzf "$p" >/dev/null 2>&1 || { printf 'tar cannot read the archive'; return 1; } ;;
    esac
    [ -n "$want" ] || write_meta "$1" "$p" "$sha" "${META[profile]}" "${META[items]}" "${META[mode]}" null
    if [ "$2" = 1 ] && [ -x "$BACKUP_SCRIPT" ]; then
        case "$p" in *.tar.gz|*.zip)
            "$BACKUP_SCRIPT" --restore "$p" --dry-run --yes >>"$DIR/$LOG_NAME" 2>&1 || { printf 'the deep check failed: see the log'; return 1; }
            how="$how, and every file inside matches SUMY.sha256" ;;
        esac
    fi
    printf '%s, the archive reads well' "$how"
}
action_verify() {
    require_dir "$1"; valid_id "$2" || fail "Invalid archive id."
    local msg rc=0 deep=0; [ "${3-}" != --deep ] || deep=1
    msg="$(verify_archive "$2" $deep)" || rc=$?
    [ "$rc" = 2 ] || set_verdict "$2" "$([ "$rc" = 0 ] && echo true || echo false)"
    printf '{"ok":%s,"id":%s,"deep":%s,"message":%s}\n' "$([ "$rc" = 0 ] && echo true || echo false)" "$(jstr "$2")" "$(jbool $deep)" "$(jstr "$msg")"
    [ "$rc" = 0 ]
}

# ── trying a restore ─────────────────────────────────────────────────────────
# A copy that nobody has ever loaded is a hope. The dump goes into a database of its own, through an account that can reach
# nothing else, is counted, and the database is gone again. The tracker's own one is only asked which tables it has.
trial_account() { "$MARIADB" -e "DROP DATABASE IF EXISTS \`$TRIAL_DB\`; DROP USER IF EXISTS '$TRIAL_DB'@'localhost'" >>"$DIR/$LOG_NAME" 2>&1; }
ask_db() { "$MARIADB" -N -B -e "$1" 2>>"$DIR/$LOG_NAME"; }

action_trial() {
    require_dir "$1"; local id="$2" db="" size stamp unit room; shift 2
    while [ $# -gt 0 ]; do
        case "$1" in --db) db="${2-}"; shift ;; *) fail "unknown option for trial: $1" 1 ;; esac
        shift || true
    done
    valid_db "$db" && [ "$db" != "$TRIAL_DB" ] || fail "Invalid database name."
    [ -n "$MARIADB" ] || fail "No MariaDB client on this machine."
    is_root || fail "must run as root"
    readable_archive "$id"
    find_dump "$db"
    size="$(set -o pipefail; read_dump 2>/dev/null | wc -c)" && [ "$size" -gt 0 ] || fail "The dump cannot be read to its end (gzip or tar says it is corrupt)." 3
    [ $(( size / 1048576 )) -le "$TRIAL_MAX_MB" ] || fail "This copy holds $(( size / 1073741824 )) GB of SQL, the whole index with it. A trial is for the light ones: up to $(( TRIAL_MAX_MB / 1024 )) GB." 4
    room="$(free_bytes "$(ask_db 'SELECT @@datadir')")"
    [ "$room" -ge $(( size * 3 + SPARE_BYTES )) ] || fail "Not enough room for the trial database: it needs about $(( (size * 3 + SPARE_BYTES) / 1048576 )) MB, and $(( room / 1048576 )) MB is free." 4
    open_dir
    printf -v stamp '%(%Y%m%d-%H%M%S)T' -1
    unit="$(detached_unit "tracker-trial-$stamp")"
    clock
    say running id="$id" mode=trial db="$db" unit="$unit" pid=0 started_at="$NOW" step=starting bytes="$size" loaded=0 error="" said=""
    start_detached "tracker-trial-$stamp" 19 _trial "$DIR" "$id" "$db" "$size" "$unit"
    printf '{"ok":true,"started":true,"id":%s,"db":%s,"dump_bytes":%s}\n' "$(jstr "$id")" "$(jstr "$db")" "$size"
}

trial_exit() { trial_account; [ -z "$TRIAL_CNF" ] || drop "$TRIAL_CNF"; release_lock; }
trial_failed() { set_tried "$1" false "$2"; give_up 6 "$2"; }
action_trial_worker() {
    [ -z "${SUDO_UID:-}" ] || fail "_trial is not a command: this program starts it itself" 1
    require_dir "$1"; local id="$2" db="$3" size="$4" unit="${5-}" word said missing n t rows="" schema
    valid_db "$db" && is_uint "$size" || fail "bad arguments" 1
    is_root || fail "must run as root"
    readable_archive "$id"; find_dump "$db"
    acquire_lock "$unit" || { note "something else holds the lock"; exit 0; }
    TRIAL_CNF=".trial.$$.cnf"
    trap trial_exit EXIT
    trap 'exit 143' TERM INT
    clock
    say running id="$id" mode=trial db="$db" unit="$unit" pid="$$" started_at="$NOW" step=trying bytes="$size" loaded=0 archive="$ARCHIVE" error="" said=""
    note "trial of $id: $size bytes of SQL into $TRIAL_DB"
    word="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    trial_account || give_up 5 "The database server refused to make room for the trial: see the log below."
    printf '%s\n' "CREATE DATABASE \`$TRIAL_DB\` CHARACTER SET utf8mb4; CREATE USER '$TRIAL_DB'@'localhost' IDENTIFIED BY '$word'; GRANT ALL ON \`$TRIAL_DB\`.* TO '$TRIAL_DB'@'localhost';" \
        | "$MARIADB" >>"$DIR/$LOG_NAME" 2>&1 || give_up 5 "The trial database could not be made: see the log below."
    printf '[client]\nuser=%s\npassword=%s\n' "$TRIAL_DB" "$word" >"$DIR/$TRIAL_CNF"
    load_dump "$TRIAL_DB" || trial_failed "$id" "The dump does not load: see the log below."
    say running step=counting
    n="$(ask_db "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$TRIAL_DB' AND TABLE_TYPE = 'BASE TABLE'")"
    [ "${n:-0}" -gt 0 ] || trial_failed "$id" "The dump loads, but there is not a single table in it."
    missing="$(ask_db "SELECT GROUP_CONCAT(TABLE_NAME ORDER BY 1 SEPARATOR ', ') FROM information_schema.TABLES a WHERE a.TABLE_SCHEMA = '$db' AND a.TABLE_TYPE = 'BASE TABLE' AND NOT EXISTS (SELECT 1 FROM information_schema.TABLES b WHERE b.TABLE_SCHEMA = '$TRIAL_DB' AND b.TABLE_NAME = a.TABLE_NAME)")"
    schema="$(ask_db "SELECT value FROM \`$TRIAL_DB\`.settings WHERE \`key\` = 'schema_version'")"
    [ -n "$schema" ] || trial_failed "$id" "The dump loads, but its settings are not there, so a site could not start from it."
    for t in $(ask_db "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$TRIAL_DB' AND TABLE_NAME IN ('users', 'whitelist', 'banned_hashes', 'archives', 'user_messages') ORDER BY 1"); do
        rows="$rows, $t $(ask_db "SELECT COUNT(*) FROM \`$TRIAL_DB\`.\`$t\`")"
    done
    said="$n tables, schema $schema$rows"
    [ -z "$missing" ] || [ "$missing" = NULL ] || said="$said. Not in this copy, but in the site now: $missing"
    set_tried "$id" true "$said"
    note "trial done: $said"
    ST[loaded]="$size"
    clock
    say "done" step=finished pid=0 finished_at="$NOW" said="$said"
}

# ── rotation ─────────────────────────────────────────────────────────────────
# Copies with the whole database and the lighter ones are counted apart, so that seven light ones never push out the
# only full one. An archive that failed its check counts for nothing and is never removed on its own.
prune_archives() {  # prune_archives <keep> <keep-full> <keep-days> <max-gb> <dry-run>   prints the removed ids
    local ts bytes p i k removed="" total=0 limit=$(( $4 * 1073741824 ))
    local -a path=() id=() kind=() size=() stamp=(); local -A left=([full]=0 [light]=0) want=([light]="$1" [full]="$2")
    while IFS=$'\t' read -r ts bytes p; do
        [ -n "$p" ] || continue
        id_from "$p"; read_meta "$ID"
        [ "${META[verified]}" != false ] || continue
        case ",${META[items]}," in ,,|*,tracker-db,*) k=full ;; *) k=light ;; esac
        path+=("$p"); id+=("$ID"); kind+=("$k"); size+=("$bytes"); stamp+=("${ts%.*}")
        left[$k]=$(( left[$k] + 1 )); total=$(( total + bytes ))
    done <<<"$(archives)"
    clock
    for i in ${path[@]+"${!path[@]}"}; do
        k="${kind[i]}"
        [ "${left[$k]}" -gt 1 ] || continue
        if { [ "$3" -gt 0 ] && [ "${stamp[i]}" -lt $(( NOW - $3 * 86400 )) ]; } || { [ "${want[$k]}" -gt 0 ] && [ "${left[$k]}" -gt "${want[$k]}" ]; } \
            || { [ "$limit" -gt 0 ] && [ "$total" -gt "$limit" ]; }; then
            [ "$5" = 1 ] || drop "${path[i]##*/}" "${id[i]}.meta.json"
            left[$k]=$(( left[$k] - 1 )); total=$(( total - size[i] )); removed="$removed ${id[i]}"
        fi
    done
    printf '%s' "${removed# }"
}
action_prune() {
    require_dir "$1"
    local keep="$2" days="$3" maxgb="$4" full="$2" dry=0 v removed first=1; shift 4
    while [ $# -gt 0 ]; do
        case "$1" in --dry-run) dry=1 ;; --keep-full) full="${2-}"; shift ;; '') ;; *) fail "unknown option for prune: $1" 1 ;; esac
        shift || true
    done
    for v in "$keep" "$full" "$days" "$maxgb"; do is_uint "$v" || fail "keep / keep-full / keep-days / max-gb must be whole numbers."; done
    is_root || fail "must run as root"
    removed="$(prune_archives "$keep" "$full" "$days" "$maxgb" $dry)"
    printf '{"ok":true,"dry_run":%s,"removed":[' "$(jbool $dry)"
    for v in $removed; do [ $first = 1 ] || printf ','; first=0; jset "$v"; printf '%s' "$J"; done
    printf ']}\n'
}

action_delete() {
    require_dir "$1"; valid_id "$2" || fail "Invalid archive id."
    is_root || fail "must run as root"
    local p; p="$(archive_path "$2")" || fail "No archive with id '$2' in $DIR."
    drop "${p##*/}" "$2.meta.json"
    [ ! -e "$p" ] || fail "Could not remove $p"
    note "deleted $2"
    printf '{"ok":true,"deleted":%s}\n' "$(jstr "$2")"
}
action_cat() {
    require_dir "$1"; valid_id "$2" || fail "Invalid archive id."
    local p; p="$(archive_path "$2")" || fail "No archive with id '$2' in $DIR."
    note "downloaded $2"
    exec cat -- "$p"
}

# ── restoring ────────────────────────────────────────────────────────────────
readable_archive() {  # readable_archive <id>
    valid_id "$1" || fail "Invalid archive id."
    ARCHIVE="$(archive_path "$1")" || fail "No archive with id '$1' in $DIR."
    case "$ARCHIVE" in *.gpg) fail "This archive is encrypted. Decrypt it on the server first: sudo gpg -o '${ARCHIVE%.gpg}' -d '$ARCHIVE'" ;; esac
}

# Files and settings: Backup-serwera.sh keeps a copy of everything it overwrites, and never touches a database here.
action_restore() {
    require_dir "$1"; local id="$2" items="" dry=0 out rc=0; shift 2
    while [ $# -gt 0 ]; do
        case "$1" in --items) items="${2-}"; shift ;; --dry-run) dry=1 ;; *) fail "unknown option for restore: $1" 1 ;; esac
        shift || true
    done
    valid_items "$items" || fail "Restore needs an explicit list of items: it never restores everything by accident."
    is_root || fail "must run as root"
    readable_archive "$id"
    case "$ARCHIVE" in *.sql.gz) fail "This is a plain database dump, not a full archive: restore the database from it." ;; esac
    [ -x "$BACKUP_SCRIPT" ] || fail "Restoring needs Backup-serwera.sh at $BACKUP_SCRIPT."
    acquire_lock "" || fail "Something is already going on in $DIR: a backup or a restore. Wait for it to finish." 5
    trap release_lock EXIT
    note "restore $id items=$items dry=$dry"
    if [ $dry = 1 ]; then out="$("$BACKUP_SCRIPT" --restore "$ARCHIVE" --items "$items" --dry-run --yes 2>&1)" || rc=$?
    else out="$("$BACKUP_SCRIPT" --restore "$ARCHIVE" --items "$items" --yes 2>&1)" || rc=$?; fi
    printf '%s\n' "$out" >>"$DIR/$LOG_NAME"
    printf '{"ok":%s,"id":%s,"items":%s,"dry_run":%s,"code":%s,"output":%s}\n' "$([ $rc = 0 ] && echo true || echo false)" \
        "$(jstr "$id")" "$(jstr "$items")" "$(jbool $dry)" "$rc" "$(jstr "$(printf '%s' "$out" | tail -n 60)")"
    [ $rc = 0 ]
}

# The dump of one database, as SQL on stdout; nothing is unpacked to the disk.
find_dump() {  # find_dump <database>   sets MEMBER, empty for a plain dump
    MEMBER=""
    case "$ARCHIVE" in *.sql.gz) return 0 ;; *.zip) fail "The database cannot be read out of a .zip here. Unpack it on the server and load db/$1.sql.gz by hand." ;; esac
    MEMBER="$(tar -tzf "$ARCHIVE" 2>/dev/null | grep -E "^(\./)?([A-Za-z0-9_.-]+/)?db/$1(-bez-index)?\.sql(\.gz)?$" | head -1)"
    [ -n "$MEMBER" ] || fail "The archive does not contain a dump of the database '$1'."
}
packed_dump() { if [ -z "$MEMBER" ]; then cat -- "$ARCHIVE"; else tar -xzOf "$ARCHIVE" -- "$MEMBER"; fi; }
read_dump() { case "${MEMBER:-x.gz}" in *.gz) packed_dump | gzip -dc ;; *) packed_dump ;; esac; }

# A line of a dump can ask the client to run a program; a client that can be told not to is told so.
knows_sandbox() { "$MARIADB" --help 2>/dev/null | grep -q -- --sandbox; }
# Into the trial database with its own account; the names of who made a view or a trigger are left out, only root may say those.
load_sql() {
    local who=() safe=()
    [ -z "$TRIAL_CNF" ] || who=(--defaults-file="$DIR/$TRIAL_CNF")
    ! knows_sandbox || safe=(--sandbox)
    if [ -z "$TRIAL_CNF" ]; then "$MARIADB" ${safe[@]+"${safe[@]}"} -- "$1"
    else sed 's/DEFINER=`[^`]*`@`[^`]*`//g' | "$MARIADB" "${who[@]}" ${safe[@]+"${safe[@]}"} -- "$1"; fi
}
tell_loaded() {  # tell_loaded <meter>   until it is killed: how much of the dump has gone in
    local last=0
    while sleep 1; do
        V="$(tail -c 300 "$DIR/$1" 2>/dev/null | tr '\r' '\n' | sed -n 's/^\([0-9]*\) bytes.*/\1/p' | tail -1)"
        [ "${V:-0}" = "$last" ] || { last="$V"; say running loaded="$last"; }
    done
}
load_dump() {  # load_dump <database>   the dump into the database
    local meter=".loading.$$.meter" teller rc=0
    tell_loaded "$meter" & teller=$!
    ( set -o pipefail; read_dump 2>>"$DIR/$LOG_NAME" | dd bs=1M iflag=fullblock status=progress 2>"$DIR/$meter" | load_sql "$1" >>"$DIR/$LOG_NAME" 2>&1 ) || rc=1
    kill "$teller" 2>/dev/null; wait "$teller" 2>/dev/null
    drop "$meter"
    return $rc
}
pause_services() {
    have "$SYSTEMCTL" || return 0
    local u list; list="$(conf_values pause | tr '\n' ' ')"
    for u in ${list:-$PAUSE_DEFAULT}; do
        case "$u" in *[!A-Za-z0-9@._-]*|opentracker*) continue ;; esac
        [ "$("$SYSTEMCTL" is-active "$u" 2>/dev/null)" = active ] || continue
        "$SYSTEMCTL" stop "$u" >/dev/null 2>&1 || continue
        note "paused $u"
        case "$u" in *-heavy.service|*janitor.service|tracker-federation.service) ;; *) PAUSED="$PAUSED $u" ;; esac
    done
}
resume_services() {
    local u
    for u in $PAUSED; do
        if "$SYSTEMCTL" start "$u" >/dev/null 2>&1; then note "started $u again"; else note "WARNING: $u did not start again; start it by hand"; fi
    done
    PAUSED=""
}

action_restore_db() {
    require_dir "$1"; local id="$2" db="" confirm="" dry=0 force=0 size why unit stamp; shift 2
    while [ $# -gt 0 ]; do
        case "$1" in
            --db) db="${2-}"; shift ;;
            --confirm) confirm="${2-}"; shift ;;
            --dry-run) dry=1 ;;
            --force) force=1 ;;
            *) fail "unknown option for restore-db: $1" 1 ;;
        esac
        shift || true
    done
    valid_db "$db" || fail "Invalid database name (letters, digits and _ only)."
    [ "$db" = "$confirm" ] || fail "The typed database name does not match '$db': nothing was touched."
    [ -n "$MARIADB" ] || fail "No MariaDB client on this machine."
    [ -n "$MARIADB_DUMP" ] || fail "No mariadb-dump on this machine, so the current database cannot be saved first. Nothing was changed." 4
    is_root || fail "must run as root"
    readable_archive "$id"
    find_dump "$db"
    # Read to the end before anything is touched: a dump that breaks off half-way is a refusal here, not half a database.
    size="$(set -o pipefail; read_dump 2>/dev/null | wc -c)" || fail "The dump cannot be read to its end (gzip or tar says it is corrupt). Nothing was changed." 3
    [ "$size" -gt 0 ] || fail "The dump is empty. Nothing was changed." 3
    if [ $dry = 1 ]; then
        printf '{"ok":true,"dry_run":true,"id":%s,"db":%s,"dump_bytes":%s,"message":%s}\n' "$(jstr "$id")" "$(jstr "$db")" "$size" \
            "$(jstr "Would load $size bytes of SQL into '$db' after saving the current database. Nothing has been changed.")"
        return 0
    fi
    [ $force = 1 ] || why="$(room_for "$db" 0 "the copy of the current $db that is made first")" || fail "$why" 4
    if ! knows_sandbox && read_dump 2>/dev/null | grep -qaE '^[[:space:]]*(\\[!.]|system[[:space:]]|source[[:space:]])'; then
        fail "This dump holds a line that would run a program on the server. Nothing was changed." 3
    fi
    open_dir
    printf -v stamp '%(%Y%m%d-%H%M%S)T' -1
    unit="$(detached_unit "tracker-restore-$stamp")"
    clock
    say running id="$id" mode=restore-db db="$db" unit="$unit" pid=0 started_at="$NOW" step=starting bytes="$size" error=""
    start_detached "tracker-restore-$stamp" 5 _restore "$DIR" "$id" "$db" "$size" "$unit"
    printf '{"ok":true,"started":true,"id":%s,"db":%s,"dump_bytes":%s}\n' "$(jstr "$id")" "$(jstr "$db")" "$size"
}

action_restore_worker() {
    [ -z "${SUDO_UID:-}" ] || fail "_restore is not a command: this program starts it itself" 1
    require_dir "$1"; local id="$2" db="$3" size="$4" unit="${5-}" safety stamp rc=0
    valid_db "$db" && is_uint "$size" || fail "bad arguments" 1
    is_root || fail "must run as root"
    readable_archive "$id"; find_dump "$db"
    acquire_lock "$unit" || { note "something else holds the lock"; exit 0; }
    trap worker_exit EXIT
    trap 'exit 143' TERM INT
    printf -v stamp '%(%Y%m%d-%H%M%S)T' -1
    safety="before-restore-$db-$stamp"
    clock
    say running id="$id" mode=restore-db db="$db" unit="$unit" pid="$$" started_at="$NOW" step=saving bytes="$size" loaded=0 archive="$ARCHIVE" error="" safety_dump=""
    note "restore-db $id -> $db ($size bytes of SQL)"
    dump_to "$safety.sql.gz" "$db" 0 || give_up 4 "The current database could not be saved first, so nothing was loaded and nothing changed: see the log below."
    pause_services
    say running step=closing safety_dump="$DIR/$safety.sql.gz"
    sleep "$CLOSE_WAIT"
    say running step=loading loaded=0
    "$MARIADB" -e "CREATE DATABASE IF NOT EXISTS \`$db\` CHARACTER SET utf8mb4" >>"$DIR/$LOG_NAME" 2>&1 || true
    if ! load_dump "$db"; then
        note "loading failed; putting back the database as it was"
        ARCHIVE="$DIR/$safety.sql.gz"; MEMBER=""
        say running step=undoing loaded=0 bytes="$(read_dump 2>/dev/null | wc -c)"
        load_dump "$db" || rc=1
        resume_services
        [ $rc = 0 ] || give_up 5 "Loading into '$db' failed, and so did putting back what was there. It is saved; as root: tracker-backup.sh restore-db $DIR $safety --db $db --confirm $db"
        give_up 5 "Loading into '$db' failed, so the database was put back as it was. See the log below."
    fi
    resume_services
    ST[loaded]="$size"
    note "restore-db done"
    clock
    say "done" step=finished pid=0 finished_at="$NOW"
}

need() { [ "$1" -ge "$2" ] || fail "$3" 1; }
action="${1:-check}"; [ $# = 0 ] || shift
case "$action" in
    check)      emit_check "${1-}" "${2-}" ;;
    test-path)  need $# 1 "test-path needs a directory"; emit_test_path "$1" ;;
    list)       require_dir "${1-}"; emit_list ;;
    status)     require_dir "${1-}"; emit_status ;;
    run)        need $# 2 "run needs a directory and a profile"; action_run "$@" ;;
    _worker)    need $# 12 "bad arguments"; action_worker "$@" ;;
    _restore)   need $# 4 "bad arguments"; action_restore_worker "$@" ;;
    _trial)     need $# 4 "bad arguments"; action_trial_worker "$@" ;;
    cancel)     action_cancel "${1-}" ;;
    verify)     need $# 2 "verify needs a directory and an id"; action_verify "$@" ;;
    trial)      need $# 2 "trial needs a directory and an id"; action_trial "$@" ;;
    prune)      need $# 4 "prune needs <dir> <keep> <keep-days> <max-gb>"; action_prune "$@" ;;
    delete)     need $# 2 "delete needs a directory and an id"; action_delete "$@" ;;
    cat)        need $# 2 "cat needs a directory and an id"; action_cat "$@" ;;
    restore)    need $# 2 "restore needs a directory and an id"; action_restore "$@" ;;
    restore-db) need $# 2 "restore-db needs a directory and an id"; action_restore_db "$@" ;;
    profiles)   printf '{"ok":true,"profiles":{"tracker-lekki":%s,"tracker-pelny":%s,"tracker-baza":%s}}\n' "$(jstr "$(profile_items tracker-lekki)")" \
                    "$(jstr "$(profile_items tracker-pelny)")" "$(jstr "$(profile_items tracker-baza)")" ;;
    --version)  printf 'tracker-backup.sh %s\n' "$VERSION" ;;
    -h|--help|help) sed -n '2,26p' "$0" | sed 's/^# \{0,1\}//' ;;
    *) fail "unknown action '$action': use check | test-path | list | status | run | cancel | verify | trial | prune | delete | cat | restore | restore-db" 1 ;;
esac
