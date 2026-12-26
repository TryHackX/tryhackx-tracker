#!/usr/bin/env bash
# tracker-dbmem.sh: seven memory settings of MariaDB or MySQL, for the panel.
#
#   tracker-dbmem.sh status | check | version
#   tracker-dbmem.sh apply   <key=value>...      at once where the server allows it, and into the file
#   tracker-dbmem.sh persist <key=value>...      into the file only
#   tracker-dbmem.sh restart
#
# The database serves more than the tracker and the sudo rule takes any arguments, so every value is checked here, and SQL is made of a known
# key and a whole number alone. Nothing but `restart` ever restarts the server.
set -u
LC_ALL=C
export LC_ALL
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin   # not the caller's
export PATH

VERSION=3

# Stand-ins for the tests, refused as root below: sudo drops them today, and one line in sudoers could change that.
HOOKS_SET="${DBMEM_CONF_DIR:-}${DBMEM_CONF_NAME:-}${DBMEM_CLIENT:-}${DBMEM_DEBIAN_CNF:-}${SYSTEMCTL_BIN:-}${DBMEM_MEMINFO:-}${DBMEM_RESTART_WAIT:-}${DBMEM_RESTART_STAMP:-}${DBMEM_DATADIR_FREE:-}"
CONF_DIR="${DBMEM_CONF_DIR:-}"          # empty = pick by engine
CONF_NAME="${DBMEM_CONF_NAME:-70-tracker-panel.cnf}"
CLIENT_BIN="${DBMEM_CLIENT:-}"
DEBIAN_CNF="${DBMEM_DEBIAN_CNF:-/etc/mysql/debian.cnf}"
SYSTEMCTL_BIN="${SYSTEMCTL_BIN:-systemctl}"
MEMINFO="${DBMEM_MEMINFO:-/proc/meminfo}"
RESTART_WAIT="${DBMEM_RESTART_WAIT:-90}"
RESTART_STAMP="${DBMEM_RESTART_STAMP:-/run/tracker-dbmem.last-restart}"   # in /run: a restart of the machine clears it
RESTART_MIN_GAP=120                     # seconds between two restarts from the panel
DATADIR_FREE="${DBMEM_DATADIR_FREE:-}"
DB_TIMEOUT=20                           # seconds one client call may take
SYSTEMCTL_TIMEOUT=300                   # seconds `systemctl restart` may take

jesc() {
    local s="${1-}"
    s="${s//\\/\\\\}"
    s="${s//\"/\\\"}"
    s="${s//$'\t'/\\t}"
    s="${s//$'\r'/}"
    s="${s//$'\n'/\\n}"
    case "$s" in *[[:cntrl:]]*) s="$(printf '%s' "$s" | tr -d '\000-\037')" ;; esac
    printf '%s' "$s"
}
jstr() { printf '"%s"' "$(jesc "${1-}")"; }
jbool() { [ "${1:-0}" = "1" ] && printf 'true' || printf 'false'; }
fail() { printf '{"ok":false,"error":%s}\n' "$(jstr "${1:-error}")"; exit "${2:-1}"; }
# On stderr: parse_pairs runs inside $(...), where this would be taken for its answer.
failerr() { printf '{"ok":false,"error":%s}\n' "$(jstr "${1:-error}")" >&2; exit "${2:-1}"; }

is_uint() { case "${1-}" in ''|*[!0-9]*) return 1 ;; *) return 0 ;; esac; }
num_or_zero() { local v="${1-}"; is_uint "$v" && printf %s "$v" || printf 0; }
is_root() { [ "$(id -u 2>/dev/null || echo 1)" = "0" ]; }
if [ -n "$HOOKS_SET" ] && is_root; then
    fail "the DBMEM_*/SYSTEMCTL_BIN hooks are for the test suite and are not accepted as root" 3
fi
bounded() {   # $1 = seconds, then the command
    local secs="$1"; shift
    if command -v timeout >/dev/null 2>&1; then timeout -k 3 "$secs" "$@"; else "$@"; fi
}

dir_writable() {
    local d="${1-}" probe
    [ -d "$d" ] || return 1
    probe="$d/.tracker-panel-probe.$$"
    if ( : >"$probe" ) 2>/dev/null; then rm -f "$probe" 2>/dev/null; return 0; fi
    return 1
}

mem_total_kb()     { awk '/^MemTotal:/ {print $2; exit}' "$MEMINFO" 2>/dev/null || printf 0; }
mem_available_kb() { awk '/^MemAvailable:/ {print $2; exit}' "$MEMINFO" 2>/dev/null || printf 0; }

# Which way in has worked: root over the socket, or the account the Debian packages keep for themselves.
DB_AUTH=""
find_client() {
    if [ -n "$CLIENT_BIN" ]; then printf '%s' "$CLIENT_BIN"; return 0; fi
    local c
    for c in mariadb mysql; do
        if command -v "$c" >/dev/null 2>&1; then command -v "$c"; return 0; fi
    done
    return 1
}
db_try() {   # $1 = auth mode, $2 = sql
    local client; client="$(find_client)" || return 1
    case "$1" in
        socket) bounded "$DB_TIMEOUT" "$client" --protocol=socket -uroot --connect-timeout=5 -N -B -e "$2" 2>/dev/null ;;
        debian) [ -r "$DEBIAN_CNF" ] || return 1; bounded "$DB_TIMEOUT" "$client" --defaults-file="$DEBIAN_CNF" --connect-timeout=5 -N -B -e "$2" 2>/dev/null ;;
        stub)   bounded "$DB_TIMEOUT" "$client" -N -B -e "$2" 2>/dev/null ;;
        *) return 1 ;;
    esac
}
# In the calling shell: DB_AUTH set inside $(...) would be lost, and every question would look for the way in again.
db_connect() {
    local m
    [ -n "$DB_AUTH" ] && return 0
    if [ -n "$CLIENT_BIN" ]; then
        db_try stub "SELECT 1" >/dev/null 2>&1 && { DB_AUTH=stub; return 0; }
        return 1
    fi
    for m in socket debian; do
        if db_try "$m" "SELECT 1" >/dev/null 2>&1; then DB_AUTH="$m"; return 0; fi
    done
    return 1
}
db_sql() {
    local sql="$1"
    [ -n "$DB_AUTH" ] || db_connect || return 1
    db_try "$DB_AUTH" "$sql"
}

ENGINE=""; VER=""; VER_NUM=0
detect_engine() {
    local v
    db_connect || return 1
    v="$(db_sql "SELECT VERSION()" | head -n1)" || return 1
    [ -n "$v" ] || return 1
    VER="$v"
    case "$v" in *MariaDB*|*mariadb*) ENGINE=mariadb ;; *) ENGINE=mysql ;; esac
    # 11.8.6-MariaDB-0+deb13u1 -> 011008006
    VER_NUM="$(printf '%s' "$v" | sed -E 's/^([0-9]+)\.([0-9]+)\.([0-9]+).*/\1 \2 \3/' | awk '{printf "%03d%03d%03d", $1, $2, $3}')"
    is_uint "$VER_NUM" || VER_NUM=0
    refresh_vars
    return 0
}
ver_at_least() { [ "$(num_or_zero "$VER_NUM")" -ge "$(printf '%03d%03d%03d' "$1" "$2" "$3")" ]; }

ALL_KEYS="innodb_buffer_pool_size innodb_buffer_pool_size_max innodb_log_file_size max_connections tmp_table_size max_heap_table_size table_open_cache"
key_known() { case "${1-}" in innodb_buffer_pool_size|innodb_buffer_pool_size_max|innodb_log_file_size|max_connections|tmp_table_size|max_heap_table_size|table_open_cache) return 0 ;; *) return 1 ;; esac; }
key_unit() { case "$1" in max_connections|table_open_cache) printf count ;; *) printf bytes ;; esac; }
key_min() {
    case "$1" in
        innodb_buffer_pool_size)     printf 67108864 ;;     # 64 MiB
        innodb_buffer_pool_size_max) printf 67108864 ;;
        innodb_log_file_size)        printf 16777216 ;;     # 16 MiB
        max_connections)             printf 10 ;;
        tmp_table_size)              printf 1048576 ;;      # 1 MiB
        max_heap_table_size)         printf 1048576 ;;
        table_open_cache)            printf 100 ;;
    esac
}
# The redo log is on that disk, and MariaDB from 10.9 on takes the room the moment it is set.
datadir_free_bytes() {
    if [ -n "$DATADIR_FREE" ]; then num_or_zero "$DATADIR_FREE"; return; fi
    local d; d="$(cached_value datadir)"; [ -d "$d" ] || d=/var/lib/mysql; [ -d "$d" ] || d=/
    num_or_zero "$(df -P -B1 "$d" 2>/dev/null | awk 'NR==2 {print $4; exit}')"
}
key_max() {
    local mem free cap; mem="$(( $(num_or_zero "$(mem_total_kb)") * 1024 ))"
    case "$1" in
        innodb_buffer_pool_size)     [ "$mem" -gt 536870912 ] && printf '%s' "$(( mem - 536870912 ))" || printf 536870912 ;;
        innodb_buffer_pool_size_max) [ "$mem" -gt 0 ] && printf '%s' "$mem" || printf 4294967296 ;;
        innodb_log_file_size)
            # At most a quarter of what is free: MySQL keeps two such files, and a full disk stops every database on it.
            cap=8589934592; free="$(datadir_free_bytes)"
            if [ "$free" -gt 0 ] && [ "$(( free / 4 ))" -lt "$cap" ]; then cap="$(( free / 4 ))"; fi
            [ "$cap" -lt "$(key_min innodb_log_file_size)" ] && cap="$(key_min innodb_log_file_size)"
            printf '%s' "$cap" ;;
        max_connections)             printf 10000 ;;
        tmp_table_size)              printf 4294967296 ;;   # 4 GiB
        max_heap_table_size)         printf 4294967296 ;;
        table_open_cache)            printf 1000000 ;;
    esac
}
key_dynamic() {
    case "$1" in
        innodb_buffer_pool_size)
            if [ "$ENGINE" = mariadb ]; then ver_at_least 10 2 2; else ver_at_least 5 7 5; fi ;;
        innodb_buffer_pool_size_max) return 1 ;;                     # MariaDB 11.x: startup only
        innodb_log_file_size)
            if [ "$ENGINE" = mariadb ]; then ver_at_least 10 9 0; else return 1; fi ;;
        max_connections|tmp_table_size|max_heap_table_size|table_open_cache) return 0 ;;
        *) return 1 ;;
    esac
}
# The server is asked, not its version: innodb_buffer_pool_size_max came to older lines as well, and a file that names an unknown variable
# keeps the database from starting.
key_supported() { [ -n "$(cached_value "$1")" ]; }

conf_dir() {
    if [ -n "$CONF_DIR" ]; then printf '%s' "$CONF_DIR"; return; fi
    if [ "$ENGINE" = mariadb ] && [ -d /etc/mysql/mariadb.conf.d ]; then printf /etc/mysql/mariadb.conf.d; return; fi
    if [ "$ENGINE" = mysql ] && [ -d /etc/mysql/mysql.conf.d ]; then printf /etc/mysql/mysql.conf.d; return; fi
    if [ -d /etc/mysql/conf.d ]; then printf /etc/mysql/conf.d; return; fi
    if [ -d /etc/my.cnf.d ]; then printf /etc/my.cnf.d; return; fi
    printf /etc/mysql/conf.d
}
conf_file() { printf '%s/%s' "$(conf_dir)" "$CONF_NAME"; }

# 1536M, 1.5G or 1610612736 -> bytes
to_bytes() {
    local v="${1-}" n u
    v="$(printf '%s' "$v" | tr -d '\r"'"'" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
    n="$(printf '%s' "$v" | sed -E 's/^([0-9]+(\.[0-9]+)?)[[:space:]]*([KkMmGgTt]?)([Ii]?[Bb])?$/\1/')"
    u="$(printf '%s' "$v" | sed -E 's/^([0-9]+(\.[0-9]+)?)[[:space:]]*([KkMmGgTt]?)([Ii]?[Bb])?$/\3/' | tr 'kmgt' 'KMGT')"
    case "$n" in ''|*[!0-9.]*) printf 0; return ;; esac
    case "$u" in
        K) awk -v n="$n" 'BEGIN{printf "%d", n*1024}' ;;
        M) awk -v n="$n" 'BEGIN{printf "%d", n*1024*1024}' ;;
        G) awk -v n="$n" 'BEGIN{printf "%d", n*1024*1024*1024}' ;;
        T) awk -v n="$n" 'BEGIN{printf "%d", n*1024*1024*1024*1024}' ;;
        *) awk -v n="$n" 'BEGIN{printf "%d", n}' ;;
    esac
}
human_bytes() {
    awk -v b="$(num_or_zero "${1-}")" 'BEGIN{ u="B KiB MiB GiB TiB"; split(u,a," "); i=1; v=b; while (v>=1024 && i<5) {v/=1024; i++}; if (i==1) printf "%d %s", v, a[i]; else printf "%.2f %s", v, a[i] }'
}

file_values() {   # $1 = file ; prints key<TAB>bytes for managed keys found under any section
    [ -f "$1" ] || return 0
    local k v
    # `loose-` and dashes instead of underscores are spellings the server takes.
    grep -E '^[[:space:]]*(loose[-_])?(innodb[-_]buffer[-_]pool[-_]size|innodb[-_]buffer[-_]pool[-_]size[-_]max|innodb[-_]log[-_]file[-_]size|max[-_]connections|tmp[-_]table[-_]size|max[-_]heap[-_]table[-_]size|table[-_]open[-_]cache)[[:space:]]*=' "$1" 2>/dev/null \
    | while IFS= read -r line; do
        k="$(printf '%s' "$line" | sed -E 's/^[[:space:]]*(loose[-_])?([a-z_-]+)[[:space:]]*=.*/\2/' | tr '-' '_')"
        key_known "$k" || continue
        v="$(printf '%s' "$line" | sed -E 's/^[^=]*=[[:space:]]*//; s/[[:space:]]*(#.*)?$//')"
        case "$(key_unit "$k")" in bytes) v="$(to_bytes "$v")" ;; *) v="$(num_or_zero "$v")" ;; esac
        printf '%s\t%s\n' "$k" "$v"
    done
}
emit_file_values() {
    local first=1 k v
    printf '{'
    while IFS=$'\t' read -r k v; do
        [ -n "$k" ] || continue
        [ $first = 1 ] || printf ','; first=0
        printf '%s:%s' "$(jstr "$k")" "$(num_or_zero "$v")"
    done < <(file_values "$(conf_file)")
    printf '}'
}
# Every file the server reads.
conflict_files() {
    local dir seen="" f
    dir="$(conf_dir)"
    for f in "$dir"/*.cnf /etc/mysql/conf.d/*.cnf /etc/mysql/mariadb.conf.d/*.cnf /etc/mysql/mysql.conf.d/*.cnf \
             /etc/mysql/my.cnf /etc/mysql/mariadb.cnf /etc/my.cnf /etc/my.cnf.d/*.cnf; do
        [ -f "$f" ] || continue
        case "$seen" in *"|$f|"*) continue ;; esac
        seen="$seen|$f|"
        printf '%s\n' "$f"
    done
}
# Does what this file says count instead of ours? Files of one directory are read by name, conf.d before the engine's
# own directory, and a line of a top-level file counts only when it stands below the line that includes our directory.
read_after_ours() {   # $1 = file, $2 = key
    local f="$1" mine dir include line
    mine="$(conf_file)"; dir="$(dirname -- "$f")"
    if [ "$dir" = "$(dirname -- "$mine")" ]; then [[ "$(basename -- "$f")" > "$(basename -- "$mine")" ]]; return; fi
    case "$dir" in */conf.d) return 1 ;; */*.conf.d|*/my.cnf.d) return 0 ;; esac
    include="$(grep -nE '^[[:space:]]*!includedir' "$f" 2>/dev/null | tail -1 | cut -d: -f1)"
    line="$(grep -nE "^[[:space:]]*(loose[-_])?$(printf '%s' "$2" | sed 's/_/[-_]/g')[[:space:]]*=" "$f" 2>/dev/null | tail -1 | cut -d: -f1)"
    [ -n "$include" ] && [ -n "$line" ] && [ "$line" -gt "$include" ]
}
emit_conflicts() {
    local first=1 f k v mine
    mine="$(conf_file)"
    printf '['
    while IFS= read -r f; do
        [ -n "$f" ] || continue
        [ "$f" = "$mine" ] && continue
        while IFS=$'\t' read -r k v; do
            [ -n "$k" ] || continue
            [ $first = 1 ] || printf ','; first=0
            printf '{"file":%s,"key":%s,"value":%s,"wins":%s}' "$(jstr "$f")" "$(jstr "$k")" "$(num_or_zero "$v")" "$(read_after_ours "$f" "$k" && echo true || echo false)"
        done < <(file_values "$f")
    done < <(conflict_files)
    printf ']'
}

live_vars() {   # prints name<TAB>value for the managed keys plus the ones the sizing depends on
    db_sql "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('innodb_buffer_pool_size','innodb_buffer_pool_size_max','innodb_buffer_pool_chunk_size','innodb_buffer_pool_instances','innodb_log_file_size','max_connections','tmp_table_size','max_heap_table_size','table_open_cache','datadir')"
}
live_status() {
    db_sql "SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_buffer_pool_pages_total','Innodb_buffer_pool_pages_free','Innodb_buffer_pool_reads','Innodb_buffer_pool_read_requests','Innodb_buffer_pool_resize_status','Threads_connected','Max_used_connections','Created_tmp_disk_tables','Created_tmp_tables','Uptime')"
}
# Read once, and again after every SET: a server that hangs costs one call, not twenty.
LIVE_VARS=""
refresh_vars() { LIVE_VARS="$(live_vars)"; }
cached_value() { printf '%s\n' "$LIVE_VARS" | awk -F'\t' -v k="$1" '$1==k {print $2; exit}'; }
emit_kv_json() {   # stdin: name<TAB>value -> {"name":value,...} (numbers unquoted)
    local first=1 k v
    printf '{'
    while IFS=$'\t' read -r k v; do
        [ -n "$k" ] || continue
        [ $first = 1 ] || printf ','; first=0
        if is_uint "$v"; then printf '%s:%s' "$(jstr "$k")" "$v"; else printf '%s:%s' "$(jstr "$k")" "$(jstr "$v")"; fi
    done
    printf '}'
}

emit_keys() {   # per key: unit, min, max, dynamic, supported
    local first=1 k
    printf '{'
    for k in $ALL_KEYS; do
        [ $first = 1 ] || printf ','; first=0
        printf '%s:{"unit":%s,"min":%s,"max":%s,"dynamic":%s,"supported":%s}' \
            "$(jstr "$k")" "$(jstr "$(key_unit "$k")")" "$(key_min "$k")" "$(key_max "$k")" \
            "$(key_dynamic "$k" && echo true || echo false)" "$(key_supported "$k" && echo true || echo false)"
    done
    printf '}'
}

service_unit() {
    local u
    for u in mariadb.service mysql.service mysqld.service; do
        if "$SYSTEMCTL_BIN" list-unit-files "$u" 2>/dev/null | grep -q "^$u"; then printf '%s' "$u"; return 0; fi
    done
    return 1
}

action_status() {
    detect_engine || fail "the database did not answer (no client found, or root cannot connect over the socket)"
    local unit out; unit="$(service_unit || printf '')"
    out='{"ok":true'
    out="$out,\"version\":$VERSION"
    out="$out,\"engine\":$(jstr "$ENGINE")"
    out="$out,\"server_version\":$(jstr "$VER")"
    out="$out,\"unit\":$(jstr "$unit")"
    out="$out,\"auth\":$(jstr "$DB_AUTH")"
    out="$out,\"mem_total_kb\":$(num_or_zero "$(mem_total_kb)")"
    out="$out,\"mem_available_kb\":$(num_or_zero "$(mem_available_kb)")"
    out="$out,\"vars\":$(printf '%s\n' "$LIVE_VARS" | emit_kv_json)"
    out="$out,\"status\":$(live_status | emit_kv_json)"
    out="$out,\"keys\":$(emit_keys)"
    out="$out,\"file\":$(jstr "$(conf_file)")"
    out="$out,\"file_present\":$([ -f "$(conf_file)" ] && echo true || echo false)"
    out="$out,\"file_values\":$(emit_file_values)"
    out="$out,\"conflicts\":$(emit_conflicts)"
    out="$out,\"dir_writable\":$(dir_writable "$(conf_dir)" && echo true || echo false)"
    out="$out,\"is_root\":$(is_root && echo true || echo false)"
    printf '%s}\n' "$out"
}

action_check() {
    local notes="" ok=1 client
    is_root || { notes="$notes not running as root (sudo rule missing?);"; ok=0; }
    client="$(find_client)" || { notes="$notes no mariadb/mysql client on PATH;"; ok=0; }
    if [ $ok = 1 ] && ! detect_engine; then notes="$notes root cannot query the server over the socket (nor via $DEBIAN_CNF);"; ok=0; fi
    if [ $ok = 1 ]; then
        dir_writable "$(conf_dir)" || notes="$notes $(conf_dir) is read-only here — the drop-in write will be deferred to the janitor;"
    fi
    printf '{"ok":%s,"engine":%s,"server_version":%s,"client":%s,"file":%s,"notes":%s}\n' \
        "$(jbool "$ok")" "$(jstr "$ENGINE")" "$(jstr "$VER")" "$(jstr "${client:-}")" "$(jstr "$(conf_file)")" "$(jstr "$notes")"
    [ $ok = 1 ] || exit 1
}

# Prints a line for each pair, key<TAB>value, or fails.
parse_pairs() {
    local p k v seen=""
    for p in "$@"; do
        k="${p%%=*}"; v="${p#*=}"
        [ "$p" != "$k" ] || failerr "argument '$p' is not key=value"
        key_known "$k" || failerr "unknown key '$k'"
        key_supported "$k" || failerr "$k is not a variable of this server ($ENGINE $VER) — a drop-in naming it would stop the engine from starting"
        is_uint "$v" || failerr "$k must be a whole number of $(key_unit "$k")"
        [ "$v" -ge "$(key_min "$k")" ] || failerr "$k below the floor ($(key_min "$k"))"
        [ "$v" -le "$(key_max "$k")" ] || failerr "$k above the ceiling ($(key_max "$k")) for this machine"
        case " $seen " in *" $k "*) failerr "$k given twice" ;; esac
        seen="$seen $k"
        printf '%s\t%s\n' "$k" "$v"
    done
}

# What the file will hold: the pairs given now and everything else it held, in ALL. What it held and this machine or
# engine no longer takes goes to DROPPED.
ALL=""; DROPPED=""
merge_file() {   # $1 = the pairs given now
    local k v; local -A had=() now=()
    ALL=""; DROPPED=""
    while IFS=$'\t' read -r k v; do [ -z "$k" ] || had[$k]="$v"; done < <(file_values "$(conf_file)")
    while IFS=$'\t' read -r k v; do [ -z "$k" ] || now[$k]="$v"; done <<<"$1"
    for k in $ALL_KEYS; do
        v="${now[$k]-}"
        if [ -z "$v" ]; then
            v="${had[$k]-}"
            [ -n "$v" ] || continue
            if ! key_supported "$k" || ! is_uint "$v" || [ "$v" -lt "$(key_min "$k")" ] || [ "$v" -gt "$(key_max "$k")" ]; then
                DROPPED="$DROPPED,$(jstr "$k=$v")"; continue
            fi
        fi
        ALL="$ALL$k"$'\t'"$v"$'\n'
    done
}
emit_dropped() { printf '[%s]' "${DROPPED#,}"; }

write_conf() {   # stdin: key<TAB>value ; writes the drop-in; returns 2 when the directory is read-only
    local dir file tmp k v
    dir="$(conf_dir)"; file="$(conf_file)"
    [ -d "$dir" ] || return 2
    dir_writable "$dir" || return 2
    tmp="$file.tmp.$$"
    {
        printf '# Written by the tracker panel (tracker-dbmem.sh) — do not edit by hand, the next apply rewrites it.\n'
        printf '# Values are bytes (or counts); the human form is the comment. Remove this file and restart\n'
        printf '# the service to return to the engine defaults.\n'
        printf '[mysqld]\n'
        while IFS=$'\t' read -r k v; do
            [ -n "$k" ] || continue
            # `loose-`: an older server that does not know the key writes a warning instead of refusing to start.
            case "$k" in innodb_buffer_pool_size_max) k="loose-$k" ;; esac
            case "$(key_unit "${k#loose-}")" in
                bytes) printf '%-36s = %s   # %s\n' "$k" "$v" "$(human_bytes "$v")" ;;
                *)     printf '%-36s = %s\n' "$k" "$v" ;;
            esac
        done
    } >"$tmp" 2>/dev/null || { rm -f "$tmp"; return 2; }
    chmod 0644 "$tmp" 2>/dev/null
    mv -f "$tmp" "$file" 2>/dev/null || { rm -f "$tmp"; return 2; }
    return 0
}

action_persist() {
    detect_engine || fail "the database did not answer"
    local pairs; pairs="$(parse_pairs "$@")" || exit 1
    merge_file "$pairs"
    if printf '%s\n' "$ALL" | write_conf; then
        printf '{"ok":true,"persisted":true,"file":%s,"file_values":%s,"dropped":%s}\n' "$(jstr "$(conf_file)")" "$(emit_file_values)" "$(emit_dropped)"
    else
        printf '{"ok":true,"persisted":false,"deferred":true,"file":%s,"hint":%s}\n' "$(jstr "$(conf_file)")" \
            "$(jstr "$(conf_dir) is read-only from here; the janitor writes the file on its next tick")"
    fi
}

action_apply() {
    detect_engine || fail "the database did not answer"
    local pairs; pairs="$(parse_pairs "$@")" || exit 1
    local k v first=1 live landed restart why at sizemax out
    sizemax="$(num_or_zero "$(cached_value innodb_buffer_pool_size_max)")"
    out="{\"ok\":true,\"engine\":$(jstr "$ENGINE"),\"applied\":{"
    while IFS=$'\t' read -r k v; do
        [ -n "$k" ] || continue
        [ $first = 1 ] || out="$out,"; first=0
        live=0; restart=0; why=""; at=0; landed=""
        if key_dynamic "$k"; then
            if [ "$k" = innodb_buffer_pool_size ] && [ "$ENGINE" = mariadb ] && [ "$sizemax" -gt 0 ] && [ "$v" -gt "$sizemax" ]; then
                # MariaDB 11 grows the pool only up to innodb_buffer_pool_size_max, which it reads at its start.
                restart=1; why=above_max; at="$sizemax"
            else
                if db_sql "SET GLOBAL $k = $v" >/dev/null; then
                    live=1
                    refresh_vars; landed="$(cached_value "$k")"
                    # MySQL rounds the pool to chunk x instances, MariaDB below 11 to chunks.
                    if [ "$k" = innodb_buffer_pool_size ] && [ "$(num_or_zero "$landed")" != "$v" ]; then why=rounded; at="$landed"; fi
                else
                    restart=1; why=refused
                fi
            fi
        else
            restart=1; why=startup_only
        fi
        out="$out$(printf '%s:{"wanted":%s,"landed":%s,"live":%s,"restart_required":%s,"why":%s,"at":%s}' \
            "$(jstr "$k")" "$v" "$(num_or_zero "${landed:-$(cached_value "$k")}")" "$(jbool "$live")" "$(jbool "$restart")" "$(jstr "$why")" "$(num_or_zero "$at")")"
    done <<EOF
$pairs
EOF
    merge_file "$pairs"
    out="$out},\"dropped\":$(emit_dropped)"
    if printf '%s\n' "$ALL" | write_conf; then
        out="$out,\"persisted\":true,\"deferred\":false"
    else
        out="$out,\"persisted\":false,\"deferred\":true,\"hint\":$(jstr "$(conf_dir) is read-only from here; the janitor writes the file on its next tick")"
    fi
    refresh_vars
    printf '%s,"file":%s,"file_values":%s,"vars":%s,"status":%s}\n' "$out" "$(jstr "$(conf_file)")" "$(emit_file_values)" "$(printf '%s\n' "$LIVE_VARS" | emit_kv_json)" "$(live_status | emit_kv_json)"
}

action_restart() {
    is_root || fail "restart needs root"
    local unit t=0 last now
    unit="$(service_unit)" || fail "no mariadb/mysql service unit found"
    if [ -f "$RESTART_STAMP" ]; then
        last="$(num_or_zero "$(stat -c %Y "$RESTART_STAMP" 2>/dev/null)")"; now="$(date +%s)"
        if [ "$last" -gt 0 ] && [ $(( now - last )) -lt "$RESTART_MIN_GAP" ]; then
            fail "the database was restarted $(( now - last )) s ago; wait $(( RESTART_MIN_GAP - (now - last) )) s before the next one"
        fi
    fi
    : >"$RESTART_STAMP" 2>/dev/null
    DB_AUTH=""
    bounded "$SYSTEMCTL_TIMEOUT" "$SYSTEMCTL_BIN" restart "$unit" >/dev/null 2>&1 || fail "systemctl restart $unit failed (or took more than ${SYSTEMCTL_TIMEOUT}s) — check journalctl -u $unit"
    while [ $t -lt "$RESTART_WAIT" ]; do
        if "$SYSTEMCTL_BIN" is-active --quiet "$unit" && detect_engine 2>/dev/null; then
            printf '{"ok":true,"unit":%s,"seconds":%s,"server_version":%s,"vars":%s}\n' "$(jstr "$unit")" "$t" "$(jstr "$VER")" "$(printf '%s\n' "$LIVE_VARS" | emit_kv_json)"
            return 0
        fi
        DB_AUTH=""
        sleep 1; t=$((t+1))
    done
    fail "$unit did not come back within ${RESTART_WAIT}s — check journalctl -u $unit"
}

case "${1-}" in
    status)  action_status ;;
    check)   action_check ;;
    apply)   shift; [ $# -gt 0 ] || fail "apply needs key=value arguments"; action_apply "$@" ;;
    persist) shift; [ $# -gt 0 ] || fail "persist needs key=value arguments"; action_persist "$@" ;;
    restart) action_restart ;;
    version) printf '{"ok":true,"version":%s}\n' "$VERSION" ;;
    *) fail "usage: tracker-dbmem.sh status|check|apply k=v...|persist k=v...|restart" 2 ;;
esac
