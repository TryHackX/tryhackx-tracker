#!/bin/bash
# tracker-instance.sh: how opentracker's service runs (priority, CPU weight, cores, open files, UDP workers), for the panel.
#
# Settings of the unit are in one file, /etc/systemd/system/opentracker.service.d/90-tracker-panel.conf. Files of others there are never
# changed. The number of workers is a line of opentracker's own configuration, in both mode files, and waits for a restart.
#
#   tracker-instance.sh status [port]            what is set, who overrules it, what runs and how the receiving goes
#   tracker-instance.sh check                    whether this machine can do it at all
#   tracker-instance.sh apply <nice> <weight> <affinity> <nofile> [--dry-run]
#   tracker-instance.sh workers <n> [--dry-run]
#   tracker-instance.sh reset [--dry-run]        deletes the file of the unit; the workers stay
#   tracker-instance.sh restart
#
# The web server's user may run it with any arguments, so nothing here trusts them:
#   www-data ALL=(root) NOPASSWD: /usr/local/sbin/tracker-instance.sh
#
# Stand-ins for the tests: OT_UNIT, OT_DROPIN_DIR, OT_CONFS, OT_PROC, SYSTEMCTL_BIN.
set -u
LC_ALL=C
export LC_ALL

UNIT="${OT_UNIT:-opentracker}"
DROPIN_DIR="${OT_DROPIN_DIR:-/etc/systemd/system/${UNIT}.service.d}"
DROPIN="$DROPIN_DIR/90-tracker-panel.conf"
# Both mode files, kept alike: a switch of the mode only moves a link.
CONFS="${OT_CONFS:-/home/tracker/opentracker.conf.white /home/tracker/opentracker.conf.black}"
PROC="${OT_PROC:-/proc}"
SYSTEMCTL="${SYSTEMCTL_BIN:-}"
[ -n "$SYSTEMCTL" ] || SYSTEMCTL="$(command -v systemctl 2>/dev/null || echo /usr/bin/systemctl)"

NICE_MIN=-20; NICE_MAX=19
WEIGHT_MIN=1; WEIGHT_MAX=10000
NOFILE_MIN=1024; NOFILE_MAX=1048576
WORKERS_MAX=64
tmp=""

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
fail() { printf '{"ok":false,"error":%s}\n' "$(jstr "$1")"; printf '%s\n' "$1" >&2; exit "${2:-2}"; }
is_int()  { local n="${1-}"; n="${n#-}"; case "$n" in ''|*[!0-9]*) return 1 ;; *) return 0 ;; esac; }
is_uint() { case "${1-}" in ''|*[!0-9]*) return 1 ;; *) return 0 ;; esac; }
is_root() { [ "$(id -u 2>/dev/null || echo 1)" = "0" ]; }
have_systemctl() { [ -n "$SYSTEMCTL" ] && [ -x "$SYSTEMCTL" ]; }

want_range() {  # want_range <value> <min> <max> <label>
    is_int "${1-}" || fail "$4 must be a whole number."
    [ "$1" -ge "$2" ] && [ "$1" -le "$3" ] || fail "$4 must be between $2 and $3."
}

# "0 2 4" or "2-5": with anything else in its file the unit would not start.
valid_affinity() {
    [ -z "${1-}" ] && return 0
    case "$1" in *[!0-9,\ -]*) return 1 ;; esac
    printf '%s' "$1" | grep -Eq '^[0-9]+(-[0-9]+)?([ ,][0-9]+(-[0-9]+)?)*$' || return 1
    local cpus; cpus=$(nproc 2>/dev/null || echo 1)
    local part lo hi
    for part in $(printf '%s' "$1" | tr ',' ' '); do
        case "$part" in
            *-*) lo="${part%%-*}"; hi="${part##*-}" ;;
            *)   lo="$part"; hi="$part" ;;
        esac
        is_uint "$lo" && is_uint "$hi" || return 1
        [ "$lo" -le "$hi" ] || return 1
        [ "$hi" -lt "$cpus" ] || return 1
    done
    return 0
}

unit_prop() { have_systemctl && "$SYSTEMCTL" show "$UNIT" -p "$1" --value 2>/dev/null; }

# The last assignment counts, as in systemd.
dropin_value() {  # dropin_value <file> <Key>
    [ -r "$1" ] || return 0
    awk -F= -v k="$2" '$1 == k { v = substr($0, length(k) + 2) } END { gsub(/^[ \t]+|[ \t\r]+$/, "", v); if (v != "") print v }' "$1"
}

# By bytes, as systemd does it.
sorts_after_ours() {
    local LC_ALL=C
    [[ "$1" > "$(basename "$DROPIN")" ]]
}

# systemd reads the files by name and the last one to set a value wins, so an override.conf overrules ours. The keys where the loaded value is
# not ours; `by`: the files here that set it later. Nothing while a daemon-reload is owed: then the loaded value is only old.
emit_overridden() {
    local first=1 key want eff by f nm
    printf '['
    if [ -f "$DROPIN" ] && have_systemctl && [ "$(unit_prop NeedDaemonReload)" != yes ]; then
        for key in Nice CPUWeight LimitNOFILE; do
            want="$(dropin_value "$DROPIN" "$key")"; [ -n "$want" ] || continue
            eff="$(unit_prop "$key")"; [ -n "$eff" ] || continue
            [ "$eff" = "$want" ] && continue
            by=""
            for f in "$DROPIN_DIR"/*.conf; do
                [ -f "$f" ] || continue
                nm="$(basename "$f")"
                sorts_after_ours "$nm" || continue
                grep -Eq "^[[:space:]]*${key}=" "$f" 2>/dev/null || continue
                by="${by:+$by,}$(jstr "$nm")"
            done
            [ "$first" = 1 ] || printf ','
            first=0
            printf '{"key":%s,"wanted":%s,"effective":%s,"by":[%s]}' "$(jstr "$key")" "$(jstr "$want")" "$(jstr "$eff")" "$by"
        done
    fi
    printf ']'
}

read_workers() {
    local f
    for f in $CONFS; do
        [ -r "$f" ] || continue
        awk '/^[[:space:]]*listen\.udp\.workers[[:space:]]+[0-9]+/ { print $2; exit }' "$f"
        return 0
    done
}

# One file edited by hand would make the number depend on the mode.
workers_consistent() {
    local first="" cur f seen=0
    for f in $CONFS; do
        [ -r "$f" ] || continue
        cur="$(awk '/^[[:space:]]*listen\.udp\.workers[[:space:]]+[0-9]+/ { print $2; exit }' "$f")"
        seen=$((seen + 1))
        [ "$seen" = 1 ] && { first="$cur"; continue; }
        [ "$cur" = "$first" ] || return 1
    done
    return 0
}

dir_writable() {
    local d="${1:-$DROPIN_DIR}"
    [ -d "$d" ] || return 1
    local probe="$d/.wtest.$$"
    if ( : >"$probe" ) 2>/dev/null; then rm -f "$probe" 2>/dev/null; return 0; fi
    return 1
}

# An empty answer would leave `"key":` behind, which is no JSON.
num_or_zero() { local v="${1-}"; is_uint "$v" && printf %s "$v" || printf 0; }
rmem_max() { num_or_zero "$(sysctl -n net.core.rmem_max 2>/dev/null)"; }
socket_drops() {
    # `d<number>` in what ss says: the packets this very socket has dropped.
    num_or_zero "$(printf '%s\n' "${1-}" | awk -F',d' 'NF>1 {n=$2; sub(/[^0-9].*/, "", n); if (n != "") s += n} END {print s+0}')"
}
PORT=6969
ss_udp() { ss -ulnpm 2>/dev/null | grep -A1 ":$PORT[[:space:]]"; }
udp_sockets() { num_or_zero "$(printf '%s\n' "${1-}" | grep -c ":$PORT[[:space:]]")"; }
uptime_cs() { num_or_zero "$(awk '{printf "%d", $1 * 100 + 0.5}' "$PROC/uptime" 2>/dev/null)"; }

# The process of our unit: another opentracker on the machine has numbers of its own.
tracker_pid() {
    local pid
    if ! have_systemctl; then pgrep -x opentracker 2>/dev/null | head -1; return; fi
    pid="$(unit_prop MainPID)"
    is_uint "$pid" && [ "$pid" -gt 0 ] && [ -d "$PROC/$pid" ] && printf %s "$pid"
}

# What the running process has, against what `systemctl show` says it will be started with. Nothing while it does not run.
emit_running() {  # emit_running <ss output>
    local pid nice files cores workers
    pid="$(tracker_pid)"
    [ -n "$pid" ] || { printf null; return 0; }
    nice="$(sed 's/.*)//' "$PROC/$pid/stat" 2>/dev/null | awk '{print $17}')"
    files="$(awk '/^Max open files/ {print $4}' "$PROC/$pid/limits" 2>/dev/null)"
    cores="$(awk '/^Cpus_allowed_list:/ {print $2}' "$PROC/$pid/status" 2>/dev/null)"
    # One socket per worker on each address it listens on (opentracker 2.0). A single one says nothing: older builds share it.
    workers="$(printf '%s\n' "${1-}" | awk -v p=":$PORT" '{ for (i = 1; i <= NF; i++) if (substr($i, length($i) - length(p) + 1) == p) { n[$i]++; break } }
                                                         END { for (a in n) if (n[a] > m) m = n[a]; print m + 0 }')"
    printf '{"pid":%s,"nice":%s,"limit_nofile":%s,"cpu_affinity":%s,"workers":%s}' "$pid" \
        "$(is_int "$nice" && printf %s "$nice" || printf null)" "$(is_uint "$files" && printf %s "$files" || printf null)" "$(jstr "$cores")" \
        "$([ "$(num_or_zero "$workers")" -gt 1 ] && printf %s "$workers" || printf null)"
}

recv_syscalls() {
    case "$(uname -m 2>/dev/null)" in
        x86_64) printf '45 47 299' ;;
        aarch64|arm64) printf '207 212 243' ;;
    esac
}
udp_inodes() { awk 'FNR > 1 && $10 ~ /^[0-9]+$/ {print $10}' "$PROC/net/udp" "$PROC/net/udp6" 2>/dev/null; }

thread_role() {
    local pid="$1" tid="$2" inodes="$3" nrs="$4" try line nr fd link ino
    [ "$tid" = "$pid" ] && { printf main; return 0; }
    if [ -n "$nrs" ] && [ -n "$inodes" ]; then
        for try in 1 2 3 4 5; do
            line="$(cat "$PROC/$pid/task/$tid/syscall" 2>/dev/null)" || break
            case "$line" in running|'') sleep 0.02; continue ;; esac
            nr="${line%% *}"
            case " $nrs " in *" $nr "*) ;; *) break ;; esac
            fd="$(printf '%s' "$line" | awk '{print $2}')"
            case "$fd" in 0x[0-9a-fA-F]*) fd=$((fd)) ;; *) break ;; esac
            link="$(readlink "$PROC/$pid/fd/$fd" 2>/dev/null)"
            ino="${link#socket:\[}"; ino="${ino%\]}"
            if [ -n "$link" ] && [ "$ino" != "$link" ] && printf '%s\n' "$inodes" | grep -qx "$ino"; then
                printf udp; return 0
            fi
            break
        done
    fi
    printf other
}

# Counters as they are: a share needs two readings, and a web request waits for this one. A thread that has ended meanwhile is left out.
emit_threads() {
    local pid; pid="$(tracker_pid)"
    printf '['
    if [ -z "$pid" ] || [ ! -d "$PROC/$pid/task" ]; then printf ']'; return 0; fi
    local t tid line name ticks i
    local -a tids=() names=() tickses=()
    for t in "$PROC/$pid/task"/*; do
        [ -r "$t/stat" ] || continue
        line="$(cat "$t/stat" 2>/dev/null)" || continue
        [ -n "$line" ] || continue
        tid="$(basename "$t")"
        is_uint "$tid" || continue
        # The name may have spaces and brackets in it, so the fields are counted from the last bracket.
        name="$(printf %s "$line" | awk -F'[()]' '{print $2}')"
        ticks="$(printf %s "$line" | sed 's/.*)//' | awk '{print $12+$13}')"
        is_uint "$ticks" || continue
        tids+=("$tid"); names+=("$name"); tickses+=("$ticks")
    done
    local inodes nrs; inodes="$(udp_inodes)"; nrs="$(recv_syscalls)"
    for i in "${!tids[@]}"; do
        [ "$i" = 0 ] || printf ','
        printf '{"tid":%s,"name":%s,"ticks":%s,"role":"%s"}' "${tids[$i]}" "$(jstr "${names[$i]}")" "${tickses[$i]}" \
            "$(thread_role "$pid" "${tids[$i]}" "$inodes" "$nrs")"
    done
    printf ']'
}

# Waiting for the disk is idle time; what the host of a virtual machine takes away (steal) is not.
cpu_ticks() {  # cpu_ticks <awk sum of fields>
    [ -r "$PROC/stat" ] || { printf 0; return 0; }
    num_or_zero "$(awk '/^cpu /{print '"$1"'}' "$PROC/stat")"
}
cpu_busy_ticks()   { cpu_ticks '$2+$3+$4+$7+$8+$9'; }
cpu_idle_ticks()   { cpu_ticks '$5+$6'; }
cpu_iowait_ticks() { cpu_ticks '$6+0'; }

emit_status() {
    local w; w="$(read_workers)"; is_uint "$w" || w=0
    local nice weight aff nofile
    nice="$(unit_prop Nice)"; is_int "$nice" || nice=0
    weight="$(unit_prop CPUWeight)"; is_uint "$weight" || weight=0
    aff="$(unit_prop CPUAffinity)"
    nofile="$(unit_prop LimitNOFILE)"; is_uint "$nofile" || nofile=0
    local ssout; ssout="$(ss_udp)"
    local drops; drops="$(socket_drops "$ssout")"

    printf '{"ok":true,"version":2'
    printf ',"unit":%s' "$(jstr "$UNIT")"
    printf ',"active":%s' "$(have_systemctl && [ "$("$SYSTEMCTL" is-active "$UNIT" 2>/dev/null)" = active ] && echo true || echo false)"
    printf ',"cpus":%s' "$(nproc 2>/dev/null || echo 1)"
    printf ',"workers":%s' "$w"
    printf ',"workers_consistent":%s' "$(workers_consistent && echo true || echo false)"
    printf ',"nice":%s' "$nice"
    printf ',"cpu_weight":%s' "$weight"
    printf ',"cpu_affinity":%s' "$(jstr "$aff")"
    printf ',"limit_nofile":%s' "$nofile"
    printf ',"running":%s' "$(emit_running "$ssout")"
    printf ',"dropin":%s' "$(jstr "$DROPIN")"
    printf ',"dropin_present":%s' "$([ -f "$DROPIN" ] && echo true || echo false)"
    printf ',"dropin_writable":%s' "$(dir_writable && echo true || echo false)"
    printf ',"other_dropins":['
    local first=1 f
    if [ -d "$DROPIN_DIR" ]; then
        for f in "$DROPIN_DIR"/*.conf; do
            [ -f "$f" ] || continue
            [ "$f" = "$DROPIN" ] && continue
            [ "$first" = 1 ] || printf ','
            first=0
            printf '%s' "$(jstr "$(basename "$f")")"
        done
    fi
    printf ']'
    printf ',"overridden":%s' "$(emit_overridden)"
    printf ',"rmem_max":%s' "$(rmem_max)"
    printf ',"socket_drops":%s' "$drops"
    printf ',"udp_sockets":%s' "$(udp_sockets "$ssout")"
    printf ',"clk_tck":%s' "$(num_or_zero "$(getconf CLK_TCK 2>/dev/null)")"
    printf ',"uptime_cs":%s' "$(uptime_cs)"
    printf ',"cpu_busy_ticks":%s' "$(cpu_busy_ticks)"
    printf ',"cpu_idle_ticks":%s' "$(cpu_idle_ticks)"
    printf ',"cpu_iowait_ticks":%s' "$(cpu_iowait_ticks)"
    printf ',"threads":%s' "$(emit_threads)"
    printf '}\n'
}

emit_check() {
    local errs="" hints=""
    have_systemctl || { errs="systemctl was not found — unit settings cannot be changed."; hints="This helper is meant for a systemd machine."; }
    is_root || { errs="${errs:+$errs | }This helper must run as root."; hints="${hints:+$hints | }Call it through sudo: sudo -n $0 status"; }
    if is_root && have_systemctl; then
        "$SYSTEMCTL" cat "$UNIT" >/dev/null 2>&1 || {
            errs="${errs:+$errs | }There is no ${UNIT}.service on this machine."
            hints="${hints:+$hints | }These knobs belong to that unit; a tracker started in another way has to be tuned by hand."; }
        local f found=0
        for f in $CONFS; do [ -r "$f" ] && found=1; done
        [ "$found" = 1 ] || {
            errs="${errs:+$errs | }None of the opentracker config files is readable ($CONFS)."
            hints="${hints:+$hints | }The worker count lives in those files; the unit knobs still work without them."; }
        workers_consistent || {
            errs="${errs:+$errs | }The mode config files disagree about listen.udp.workers."
            hints="${hints:+$hints | }Applying a worker count from the panel writes both and settles it."; }
        dir_writable || hints="${hints:+$hints | }$DROPIN_DIR is read-only for this process (systemd ProtectSystem); apply from the janitor or add ReadWritePaths=-$DROPIN_DIR to the php-fpm drop-in."
    fi
    printf '{"ok":%s,"systemctl":%s,"root":%s,"unit":%s,"dropin_dir":%s,"dropin_writable":%s,"cpus":%s,"error":%s,"hint":%s}\n' \
        "$([ -z "$errs" ] && echo true || echo false)" \
        "$(have_systemctl && echo true || echo false)" \
        "$(is_root && echo true || echo false)" \
        "$(jstr "$UNIT")" "$(jstr "$DROPIN_DIR")" \
        "$(dir_writable && echo true || echo false)" \
        "$(nproc 2>/dev/null || echo 1)" \
        "$(jstr "$errs")" "$(jstr "$hints")"
    [ -z "$errs" ]
}

render_dropin() {  # render_dropin <nice> <weight> <affinity> <nofile>
    cat <<EOF
# $DROPIN — generated by tracker-instance.sh, do not edit by hand.
# The panel writes ONLY this file. Every other drop-in belongs to whoever put it there and is never
# touched. systemd applies them in the order of their names and the LAST one to set a value wins: this
# file (90-) beats a 10-limits.conf and yields to a name that sorts after it, such as override.conf.
# Undo everything the panel has ever changed here: tracker-instance.sh reset  (deletes this file)
[Service]
Nice=$1
CPUWeight=$2
LimitNOFILE=$4
EOF
    # An empty `CPUAffinity=` would be a setting too: it takes back what another file says.
    [ -n "$3" ] && printf 'CPUAffinity=%s\n' "$3"
}

action_apply() {
    local nice="${1-}" weight="${2-}" aff="${3-}" nofile="${4-}" dry="${5-}"
    want_range "$nice" "$NICE_MIN" "$NICE_MAX" "Nice"
    want_range "$weight" "$WEIGHT_MIN" "$WEIGHT_MAX" "CPU weight"
    want_range "$nofile" "$NOFILE_MIN" "$NOFILE_MAX" "Open file limit"
    valid_affinity "$aff" || fail "CPU affinity must be a list systemd understands (e.g. '2-5' or '0 2 4') and every core must exist on this machine ($(nproc 2>/dev/null || echo 1) cores)."
    have_systemctl || fail "systemctl was not found — cannot change unit settings."

    if [ "$dry" = "--dry-run" ]; then
        printf '{"ok":true,"dry_run":true,"file":%s,"content":%s}\n' \
            "$(jstr "$DROPIN")" "$(jstr "$(render_dropin "$nice" "$weight" "$aff" "$nofile")")"
        return 0
    fi
    is_root || fail "must run as root to write $DROPIN"
    # php-fpm runs with a read-only /etc, root included: then the janitor does it.
    if ! mkdir -p "$DROPIN_DIR" 2>/dev/null || ! dir_writable; then
        printf '{"ok":true,"applied":false,"deferred":true,"file":%s,"hint":%s}\n' \
            "$(jstr "$DROPIN")" "$(jstr "this process cannot write $DROPIN_DIR (systemd ProtectSystem); the janitor writes it within a minute")"
        return 0
    fi
    tmp="$(mktemp "${TMPDIR:-/tmp}/ot-dropin.XXXXXX")" || fail "cannot create a temporary file"
    trap 'rm -f "${tmp:-}"' EXIT
    render_dropin "$nice" "$weight" "$aff" "$nofile" >"$tmp"
    install -m 0644 "$tmp" "$DROPIN" 2>/dev/null || fail "cannot write $DROPIN" 4
    local out; out="$("$SYSTEMCTL" daemon-reload 2>&1)" || fail "daemon-reload failed: $out" 3

    # daemon-reload gives a running unit its CPUWeight. Nice is given to a process once, at its start, so the threads that run get it here. The
    # other two wait for a restart.
    local pid task
    pid="$(tracker_pid)"
    if [ -n "$pid" ]; then
        for task in "$PROC/$pid/task"/*; do renice -n "$nice" -p "$(basename "$task")" >/dev/null 2>&1; done
    fi
    printf '{"ok":true,"applied":true,"file":%s}\n' "$(jstr "$DROPIN")"
}

action_workers() {
    local n="${1-}" dry="${2-}"
    want_range "$n" 1 "$WORKERS_MAX" "UDP workers"
    local cpus; cpus=$(nproc 2>/dev/null || echo 1)
    [ "$n" -le $((cpus * 4)) ] || fail "That is more than four workers per core ($cpus cores) — well past the point where more threads help."

    local f found=0
    for f in $CONFS; do [ -r "$f" ] && found=1; done
    [ "$found" = 1 ] || fail "none of the opentracker config files is readable ($CONFS)"

    if [ "$dry" = "--dry-run" ]; then
        printf '{"ok":true,"dry_run":true,"workers":%s,"from":%s,"files":%s}\n' \
            "$n" "$(read_workers | head -1 | grep -E '^[0-9]+$' || echo 0)" "$(jstr "$CONFS")"
        return 0
    fi
    is_root || fail "must run as root to edit the opentracker config"
    local changed=0
    for f in $CONFS; do
        [ -f "$f" ] || continue
        tmp="$(mktemp "${TMPDIR:-/tmp}/ot-conf.XXXXXX")" || fail "cannot create a temporary file"
        if grep -Eq '^[[:space:]]*listen\.udp\.workers[[:space:]]+[0-9]+' "$f"; then
            sed -E "s/^[[:space:]]*listen\.udp\.workers[[:space:]]+[0-9]+.*/listen.udp.workers $n/" "$f" >"$tmp"
        else
            { printf 'listen.udp.workers %s\n' "$n"; cat "$f"; } >"$tmp"
        fi
        # The tracker's own account reads it.
        chown --reference="$f" "$tmp" 2>/dev/null || true
        chmod --reference="$f" "$tmp" 2>/dev/null || chmod 0640 "$tmp"
        mv -f "$tmp" "$f" || fail "cannot write $f" 4
        tmp=""
        changed=$((changed + 1))
    done
    printf '{"ok":true,"applied":true,"workers":%s,"files_changed":%s,"why":%s}\n' \
        "$n" "$changed" "$(jstr "opentracker reads this at start-up; a reload does not pick it up.")"
}

action_reset() {
    local dry="${1-}"
    if [ "$dry" = "--dry-run" ]; then
        printf '{"ok":true,"dry_run":true,"would_remove":%s,"present":%s}\n' \
            "$(jstr "$DROPIN")" "$([ -f "$DROPIN" ] && echo true || echo false)"
        return 0
    fi
    is_root || fail "must run as root"
    local removed=false deferred=false
    if [ -f "$DROPIN" ]; then
        if rm -f "$DROPIN" 2>/dev/null; then
            removed=true
        elif dir_writable 2>/dev/null; then
            fail "could not remove $DROPIN — it is still overriding the unit" 4
        else
            deferred=true
        fi
    fi
    have_systemctl && "$SYSTEMCTL" daemon-reload >/dev/null 2>&1
    printf '{"ok":true,"removed":%s,"deferred":%s,"file":%s,"note":%s}\n' \
        "$removed" "$deferred" "$(jstr "$DROPIN")" \
        "$(jstr "$([ "$deferred" = true ] \
            && printf '%s' "The drop-in is still there: this process cannot write /etc, so the janitor removes it within a minute." \
            || printf '%s' "The unit drop-in is gone; listen.udp.workers is left as it is, since it is opentracker's own setting.")")"
}

action_restart() {
    have_systemctl || fail "systemctl was not found."
    is_root || fail "must run as root to restart $UNIT"
    "$SYSTEMCTL" reset-failed "$UNIT" >/dev/null 2>&1   # a unit that has just failed several times is refused otherwise
    local out; out="$("$SYSTEMCTL" restart "$UNIT" 2>&1)" || fail "restart failed: $out" 3
    sleep 1
    printf '{"ok":true,"restarted":true,"active":%s}\n' \
        "$([ "$("$SYSTEMCTL" is-active "$UNIT" 2>/dev/null)" = active ] && echo true || echo false)"
}

# Caught first and printed once: a message of some command must not land inside the JSON.
case "${1:-status}" in
    status)  if [ -n "${2-}" ]; then want_range "$2" 1 65535 "Port"; PORT="$2"; fi; _out="$(emit_status)"; printf '%s\n' "$_out" ;;
    check)   _out="$(emit_check)"; _rc=$?; printf '%s\n' "$_out"; exit "$_rc" ;;
    apply)   shift; action_apply "${1-}" "${2-}" "${3-}" "${4-}" "${5-}" ;;
    workers) shift; action_workers "${1-}" "${2-}" ;;
    reset)   shift; action_reset "${1-}" ;;
    restart) action_restart ;;
    -h|--help|help)
        sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//' ; exit 0 ;;
    *) fail "unknown action '${1:-}' — use: status | check | apply <nice> <weight> <affinity> <nofile> | workers <n> | reset | restart" 1 ;;
esac
