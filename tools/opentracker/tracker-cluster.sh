#!/usr/bin/env bash
# tracker-cluster.sh: more opentrackers beside the one the installer made, for the panel.
#
#   sudo -n /usr/local/sbin/tracker-cluster.sh status
#   sudo -n /usr/local/sbin/tracker-cluster.sh check
#   sudo -n /usr/local/sbin/tracker-cluster.sh plan    <name> <udp_port> <tcp_port>       what `create` would refuse
#   sudo -n /usr/local/sbin/tracker-cluster.sh create  <name> <udp_port> <tcp_port> [affinity] [workers]
#   sudo -n /usr/local/sbin/tracker-cluster.sh remove  <name>
#   sudo -n /usr/local/sbin/tracker-cluster.sh reload  --all | <name>
#   sudo -n /usr/local/sbin/tracker-cluster.sh restart <name>
#
# Install:
#   sudo install -m 0755 tracker-cluster.sh /usr/local/sbin/tracker-cluster.sh
#   echo 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/tracker-cluster.sh' | sudo tee /etc/sudoers.d/tracker-cluster
#   sudo chmod 0440 /etc/sudoers.d/tracker-cluster && sudo visudo -c -f /etc/sudoers.d/tracker-cluster
#
# Remove every trace, by hand:
#   for i in /home/tracker/instances/*/; do sudo /usr/local/sbin/tracker-cluster.sh remove "$(basename "$i")"; done
#   sudo rm -f /etc/systemd/system/opentracker@.service && sudo systemctl daemon-reload
#
# opentracker.service itself is never changed. Every instance runs the same program and reads the same lists; only its configuration is its
# own, in /home/tracker/instances/<name>. `primary` is the installer's unit, so no instance can have that name.
set -u
LC_ALL=C
export LC_ALL

VERSION=3

TRACKER_HOME="${TRACKER_HOME:-/home/tracker}"
INSTANCES_DIR="${INSTANCES_DIR:-$TRACKER_HOME/instances}"
TEMPLATE_UNIT="${TEMPLATE_UNIT:-/etc/systemd/system/opentracker@.service}"
PRIMARY_UNIT="${PRIMARY_UNIT:-opentracker}"
SYSTEMCTL_BIN="${SYSTEMCTL_BIN:-systemctl}"
SS_BIN="${SS_BIN:-ss}"
TRACKER_USER="${TRACKER_USER:-tracker}"
# What opentracker listens on when its configuration names no port. Such a port is taken like any other.
OT_DEFAULT_PORT="${OT_DEFAULT_PORT:-6969}"
PROC_DIR="${PROC_DIR:-/proc}"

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
is_uint() { case "${1-}" in ''|*[!0-9]*) return 1 ;; *) return 0 ;; esac; }
num_or_zero() { local v="${1-}"; is_uint "$v" && printf %s "$v" || printf 0; }
is_root() { [ "$(id -u 2>/dev/null || echo 1)" = "0" ]; }
have_systemctl() { command -v "$SYSTEMCTL_BIN" >/dev/null 2>&1; }

# The whole string, never line by line: the name becomes a path that root writes to and deletes.
valid_name() {
    case "${1-}" in primary|''|-*|*[!a-z0-9-]*) return 1 ;; esac
    [ "${#1}" -le 16 ]
}
instance_dir() {
    valid_name "${1-}" || fail "bad instance name" 2
    [ ! -L "$INSTANCES_DIR/$1" ] || fail "$INSTANCES_DIR/$1 is a link, not a folder of an instance" 2
    printf '%s/%s' "$INSTANCES_DIR" "$1"
}
drop_instance() {
    local dir; dir="$(instance_dir "$1")" || { printf '%s\n' "$dir"; exit 2; }
    rm -rf -- "$dir" "/etc/systemd/system/$(unit_of "$1").d"
}

# From the folders, not from systemd: that one forgets an instance that is stopped, and it would come back later in an old mode.
instance_names() {
    [ -d "$INSTANCES_DIR" ] || return 0
    local d n
    for d in "$INSTANCES_DIR"/*/; do
        [ -d "$d" ] || continue
        n="$(basename "$d")"
        valid_name "$n" || continue
        [ -f "$d/opentracker.conf.white" ] || [ -f "$d/opentracker.conf.black" ] || continue
        printf '%s\n' "$n"
    done
}

unit_of() { printf 'opentracker@%s.service' "$1"; }

state_of() {   # is-active prints the state and fails for every state but "active"
    have_systemctl || { printf 'unknown'; return; }
    local s; s="$("$SYSTEMCTL_BIN" is-active "$1" 2>/dev/null)"
    printf '%s' "${s:-unknown}"
}
unit_state() { state_of "$(unit_of "$1")"; }
main_pid_of() {
    have_systemctl || { printf 0; return; }
    num_or_zero "$("$SYSTEMCTL_BIN" show "$(unit_of "$1")" -p MainPID --value 2>/dev/null)"
}

# What the process runs, not where the link points.
running_build() {
    local pid t
    pid="$(main_pid_of "$1")"
    [ "$pid" -gt 0 ] 2>/dev/null || { printf 'stopped'; return; }
    t="$(readlink -f "$PROC_DIR/$pid/exe" 2>/dev/null)"
    case "$t" in *.white) printf 'white' ;; *.black) printf 'black' ;; *) printf 'unknown' ;; esac
}
conf_mode() {
    local t; t="$(readlink -f "$INSTANCES_DIR/$1/opentracker.conf" 2>/dev/null)"
    case "$t" in *.white) printf 'white' ;; *.black) printf 'black' ;; *) printf 'unknown' ;; esac
}
conf_port() {   # $1 name, $2 = udp|tcp
    local f="$INSTANCES_DIR/$1/opentracker.conf.white"
    [ -f "$f" ] || f="$INSTANCES_DIR/$1/opentracker.conf.black"
    [ -f "$f" ] || { printf 0; return; }
    num_or_zero "$(grep -E "^[[:space:]]*listen\.$2([[:space:]]|$)" "$f" 2>/dev/null | head -1 | sed 's/.*://' | tr -dc '0-9')"
}
conf_workers() {
    local f="$INSTANCES_DIR/$1/opentracker.conf.white"
    [ -f "$f" ] || f="$INSTANCES_DIR/$1/opentracker.conf.black"
    [ -f "$f" ] || { printf 0; return; }
    num_or_zero "$(grep -E '^[[:space:]]*listen\.udp\.workers' "$f" 2>/dev/null | head -1 | awk '{print $2}')"
}

primary_conf() {
    local m; m="$1"
    printf '%s' "$TRACKER_HOME/opentracker.conf.$m"
}
primary_port() {   # $1 = udp|tcp
    local f v; f="$(primary_conf white)"
    [ -f "$f" ] || f="$(primary_conf black)"
    [ -f "$f" ] || { printf %s "$OT_DEFAULT_PORT"; return; }
    v="$(grep -E "^[[:space:]]*listen\.$1([[:space:]]|$)" "$f" 2>/dev/null | head -1 | sed 's/.*://' | tr -dc '0-9')"
    is_uint "$v" && [ "$v" -gt 0 ] && { printf %s "$v"; return; }
    printf %s "$OT_DEFAULT_PORT"
}
# The panel has to say whether the port was read or assumed.
primary_port_source() {
    local f; f="$(primary_conf white)"
    [ -f "$f" ] || f="$(primary_conf black)"
    [ -f "$f" ] && grep -qE "^[[:space:]]*listen\.(udp|tcp)([[:space:]]|$)" "$f" 2>/dev/null \
        && printf 'config' || printf 'default'
}

# Neither of the two sees everything: ss no program that is stopped, the files nothing that is not opentracker. `plan` says so.
port_in_use_live() {
    "$SS_BIN" -lnu 2>/dev/null | grep -qE "[:.]$1[[:space:]]" && return 0
    "$SS_BIN" -lnt 2>/dev/null | grep -qE "[:.]$1[[:space:]]" && return 0
    return 1
}
port_in_use_conf() {
    local p="$1" f
    for f in "$TRACKER_HOME"/opentracker.conf.* "$INSTANCES_DIR"/*/opentracker.conf.*; do
        [ -f "$f" ] || continue
        if grep -qE "^[[:space:]]*listen\.(udp|tcp)[[:space:]].*:$p([[:space:]]|$)" "$f" 2>/dev/null; then
            printf '%s' "$f"; return 0
        fi
        if [ "$p" = "$OT_DEFAULT_PORT" ] && ! grep -qE "^[[:space:]]*listen\.(udp|tcp)([[:space:]]|$)" "$f" 2>/dev/null; then
            printf '%s (no listen line, so it uses opentracker default port %s)' "$f" "$OT_DEFAULT_PORT"; return 0
        fi
    done
    return 1
}
port_in_socket_unit() {
    have_systemctl || return 1
    "$SYSTEMCTL_BIN" show '*.socket' -p Listen --value 2>/dev/null | grep -qE "(^|[:.])$1 \((Stream|Datagram)\)"
}

# Made from the installer's unit: the same account, group, program and folder.
primary_value() { "$SYSTEMCTL_BIN" show "$PRIMARY_UNIT" -p "$1" --value 2>/dev/null; }
units_writable() { [ -w "$(dirname "$TEMPLATE_UNIT")" ]; }
write_template() {
    local user group bin files folder new="$TEMPLATE_UNIT.new"
    user="$(primary_value User)"; user="${user:-$TRACKER_USER}"
    group="$(primary_value Group)"; group="${group:-$user}"
    bin="$(primary_value ExecStart | sed -n 's/.*argv\[\]=\([^ ;]*\).*/\1/p' | head -1)"; bin="${bin:-$TRACKER_HOME/opentracker}"
    files="$(primary_value LimitNOFILE)"
    case "$files" in infinity) ;; ''|*[!0-9]*) files=65536 ;; *) [ "$files" -ge 65536 ] || files=65536 ;; esac
    folder="$(primary_value WorkingDirectory)"
    case "$folder" in /*) ;; *) folder="$TRACKER_HOME" ;; esac
    cat >"$new" <<UNIT || return 1
# opentracker@.service: written by tracker-cluster.sh, which writes it again whenever it makes an instance.
# Every instance runs the program of opentracker.service ($bin) and reads the same lists. That unit is not touched.
[Unit]
Description=OpenTracker instance %i (added by the tracker panel)
After=network-online.target
Wants=network-online.target
PartOf=opentracker.service

[Service]
Type=simple
User=$user
Group=$group
WorkingDirectory=$folder
ExecStart=$bin -f $INSTANCES_DIR/%i/opentracker.conf
ExecReload=/bin/kill -HUP \$MAINPID
Restart=always
RestartSec=5
LimitNOFILE=$files

[Install]
WantedBy=multi-user.target
UNIT
    if cmp -s "$new" "$TEMPLATE_UNIT"; then rm -f "$new"; return 0; fi
    chmod 0644 "$new" && mv -f "$new" "$TEMPLATE_UNIT" && "$SYSTEMCTL_BIN" daemon-reload >/dev/null 2>&1
}

emit_instance() {
    local n="$1" f
    printf '{'
    printf '"name":%s' "$(jstr "$n")"
    printf ',"unit":%s' "$(jstr "$(unit_of "$n")")"
    printf ',"state":%s' "$(jstr "$(unit_state "$n")")"
    printf ',"pid":%s' "$(main_pid_of "$n")"
    printf ',"udp_port":%s' "$(conf_port "$n" udp)"
    printf ',"tcp_port":%s' "$(conf_port "$n" tcp)"
    printf ',"workers":%s' "$(conf_workers "$n")"
    printf ',"conf_mode":%s' "$(jstr "$(conf_mode "$n")")"
    printf ',"running_build":%s' "$(jstr "$(running_build "$n")")"
    printf ',"dir":%s' "$(jstr "$INSTANCES_DIR/$n")"
    printf '}'
}

action_status() {
    local n first=1 count=0
    printf '{"ok":true'
    printf ',"version":%s' "$VERSION"
    printf ',"instances_dir":%s' "$(jstr "$INSTANCES_DIR")"
    printf ',"template":%s' "$(jstr "$TEMPLATE_UNIT")"
    printf ',"template_present":%s' "$([ -f "$TEMPLATE_UNIT" ] && echo true || echo false)"
    printf ',"primary":{"unit":%s,"state":%s,"udp_port":%s,"tcp_port":%s,"port_source":"%s"}' \
        "$(jstr "$PRIMARY_UNIT")" \
        "$(jstr "$(state_of "$PRIMARY_UNIT")")" \
        "$(primary_port udp)" "$(primary_port tcp)" "$(primary_port_source)"
    printf ',"instances":['
    for n in $(instance_names); do
        [ "$first" = 1 ] || printf ','
        first=0
        count=$(( count + 1 ))
        emit_instance "$n"
    done
    printf ']'
    printf ',"count":%s' "$count"
    printf ',"cpus":%s' "$(num_or_zero "$(nproc 2>/dev/null)")"
    printf '}\n'
}

action_check() {
    local ok=1 notes=""
    is_root || { ok=0; notes="$notes must run as root (sudo);"; }
    have_systemctl || { ok=0; notes="$notes systemctl not found;"; }
    [ -d "$TRACKER_HOME" ] || { ok=0; notes="$notes $TRACKER_HOME does not exist;"; }
    [ -e "$TRACKER_HOME/opentracker" ] || { ok=0; notes="$notes the shared binary symlink $TRACKER_HOME/opentracker is missing — every instance runs it, so nothing can be created without it;"; }
    [ "$(primary_port_source)" = "config" ] || notes="$notes the primary's config names no listen port, so opentracker's own default ($OT_DEFAULT_PORT) is assumed — an extra instance must therefore never be given that port;"
    units_writable || notes="$notes $(dirname "$TEMPLATE_UNIT") is read-only for this process, so the janitor makes and removes instances within a minute;"
    printf '{"ok":%s' "$(jbool "$ok")"
    printf ',"version":%s' "$VERSION"
    printf ',"root":%s' "$(is_root && echo true || echo false)"
    printf ',"systemctl":%s' "$(have_systemctl && echo true || echo false)"
    printf ',"shared_binary":%s' "$([ -e "$TRACKER_HOME/opentracker" ] && echo true || echo false)"
    printf ',"template_present":%s' "$([ -f "$TEMPLATE_UNIT" ] && echo true || echo false)"
    printf ',"dir_writable":%s' "$(units_writable && echo true || echo false)"
    printf ',"primary_udp":%s' "$(primary_port udp)"
    printf ',"primary_tcp":%s' "$(primary_port tcp)"
    printf ',"primary_port_source":%s' "$(jstr "$(primary_port_source)")"
    printf ',"count":%s' "$(instance_names | grep -c . | tr -d ' \n')"
    printf ',"notes":%s' "$(jstr "$(printf '%s' "$notes" | sed 's/^ *//')")"
    printf '}\n'
    [ "$ok" = 1 ] || exit 1
}

action_plan() {
    local name="$1" udp="$2" tcp="$3" problems="" warnings="" conf
    valid_name "$name" || problems="$problems name must be 1-16 chars of a-z 0-9 and -, and 'primary' is reserved for the installer's unit;"
    [ -d "$INSTANCES_DIR/$name" ] && problems="$problems an instance called $name already exists;"
    for p in $(printf '%s\n' "$udp" "$tcp" | sort -u); do
        is_uint "$p" || { problems="$problems port '$p' is not a number;"; continue; }
        [ "$p" -ge 1024 ] || problems="$problems port $p is privileged (below 1024) and is refused;"
        [ "$p" -le 65535 ] || problems="$problems port $p is out of range;"
        if port_in_use_live "$p"; then problems="$problems port $p is already bound by something running;"; fi
        conf="$(port_in_use_conf "$p")" && problems="$problems port $p is already named in $conf;"
        if port_in_socket_unit "$p"; then problems="$problems port $p belongs to a systemd .socket unit;"; fi
    done
    warnings="a third-party daemon that is stopped at this moment cannot be detected by either check, so a port that looks free may not be;"
    printf '{"ok":%s' "$([ -z "$problems" ] && echo true || echo false)"
    printf ',"name":%s,"udp_port":%s,"tcp_port":%s' "$(jstr "$name")" "$(num_or_zero "$udp")" "$(num_or_zero "$tcp")"
    problems="$(printf '%s' "$problems" | sed 's/^ *//')"
    printf ',"problems":%s,"error":%s' "$(jstr "$problems")" "$(jstr "$problems")"
    printf ',"warnings":%s' "$(jstr "$warnings")"
    printf '}\n'
    [ -z "$problems" ] || exit 2
}

# The configuration of the installer's tracker with other ports. Addresses stay (IPv4 and IPv6 alike), a file that names
# none gets one, and live peer sync does not come along: two trackers cannot hold the same port of the tunnel.
render_conf() {
    local src="$1" dst="$2" udp="$3" tcp="$4" workers="$5"
    awk -v udp="$udp" -v tcp="$tcp" -v workers="$workers" '
        function listen(kind, address, port, rest,    line) {
            line = "listen." kind " " address ":" port rest
            if (!(line in said)) { said[line] = 1; print line }
            has[kind] = 1
        }
        /^# >>> tracker-livesync/ { skip = 1 }
        skip { if (/^# <<< tracker-livesync/) skip = 0; next }
        $1 ~ /^livesync\./ { next }
        $1 == "listen.udp" || $1 == "listen.tcp" || $1 == "listen.tcp_udp" {
            address = $2; rest = ""
            for (i = 3; i <= NF; i++) rest = rest " " $i
            if (address ~ /^\[/) sub(/\]:[0-9]+$/, "]", address)
            else if (address ~ /:.*:/) address = "[" address "]"
            else sub(/:[0-9]+$/, "", address)
            if ($1 != "listen.tcp") listen("udp", address, udp, rest)
            if ($1 != "listen.udp") listen("tcp", address, tcp, rest)
            next
        }
        $1 == "listen.udp.workers" && workers > 0 { next }
        { print }
        END {
            if (!has["udp"]) listen("udp", "0.0.0.0", udp, "")
            if (!has["tcp"]) listen("tcp", "0.0.0.0", tcp, "")
            if (workers > 0) print "listen.udp.workers " workers
        }' "$src" >"$dst" || return 1
    chmod --reference="$src" "$dst" 2>/dev/null || chmod 0640 "$dst"
}

action_create() {
    local name="$1" udp="$2" tcp="$3" affinity="${4:-}" workers="${5:-0}" plan
    is_root || fail "create: must run as root" 2
    { [ -z "$workers" ] || is_uint "$workers"; } && [ "${workers:-0}" -le 64 ] || fail "create: workers must be a whole number up to 64" 2
    case "$affinity" in *[!0-9,\ -]*) fail "CPU affinity may contain only numbers, commas, spaces and ranges" 1 ;; esac
    have_systemctl || fail "create: systemctl not found" 2
    plan="$(action_plan "$name" "$udp" "$tcp")" || { printf '%s\n' "$plan"; exit 2; }
    [ -e "$TRACKER_HOME/opentracker" ] || fail "create: the shared binary symlink is missing" 3
    if ! units_writable; then printf '{"ok":true,"deferred":true,"name":%s}\n' "$(jstr "$name")"; return 0; fi

    mkdir -p "$INSTANCES_DIR/$name" || fail "create: could not make $INSTANCES_DIR/$name" 4
    local m made=0
    for m in white black; do
        [ -f "$(primary_conf "$m")" ] || continue
        render_conf "$(primary_conf "$m")" "$INSTANCES_DIR/$name/opentracker.conf.$m" "$udp" "$tcp" "$workers" \
            || fail "create: could not write the $m config" 4
        made=1
    done
    [ "$made" = 1 ] || fail "create: the primary has no config to copy from" 4

    # Read back: an instance whose file names no port starts well and shares the first one's.
    for m in white black; do
        [ -f "$INSTANCES_DIR/$name/opentracker.conf.$m" ] || continue
        grep -qE "^[[:space:]]*listen\.udp[[:space:]].*:$udp([[:space:]]|\$)" "$INSTANCES_DIR/$name/opentracker.conf.$m" \
            || { drop_instance "$name"; fail "create: the $m config does not name UDP port $udp after writing it — refusing to start an instance that would share the primary's port" 4; }
        grep -qE "^[[:space:]]*listen\.tcp[[:space:]].*:$tcp([[:space:]]|\$)" "$INSTANCES_DIR/$name/opentracker.conf.$m" \
            || { drop_instance "$name"; fail "create: the $m config does not name TCP port $tcp after writing it" 4; }
    done

    # In the mode of the first one from the start.
    local cur; cur="$(readlink -f "$TRACKER_HOME/opentracker" 2>/dev/null)"
    case "$cur" in *.white) cur=white ;; *) cur=black ;; esac
    [ -f "$INSTANCES_DIR/$name/opentracker.conf.$cur" ] || cur=$( [ -f "$INSTANCES_DIR/$name/opentracker.conf.white" ] && echo white || echo black )
    ln -sfn "opentracker.conf.$cur" "$INSTANCES_DIR/$name/opentracker.conf"
    chown -R "$TRACKER_USER":"$TRACKER_USER" "$(instance_dir "$name")" 2>/dev/null
    chown -h "$TRACKER_USER":"$TRACKER_USER" "$INSTANCES_DIR/$name/opentracker.conf" 2>/dev/null

    write_template || { drop_instance "$name"; fail "create: $TEMPLATE_UNIT could not be written" 4; }
    if [ -n "$affinity" ]; then
        mkdir -p "/etc/systemd/system/$(unit_of "$name").d" 2>/dev/null
        printf '# written by tracker-cluster.sh\n[Service]\nCPUAffinity=%s\n' "$affinity" \
            >"/etc/systemd/system/$(unit_of "$name").d/90-tracker-panel.conf"
    fi
    "$SYSTEMCTL_BIN" daemon-reload >/dev/null 2>&1
    "$SYSTEMCTL_BIN" enable --now "$(unit_of "$name")" >/dev/null 2>&1
    sleep 1
    local st; st="$(unit_state "$name")"
    if [ "$st" != "active" ]; then
        # Nothing half-made stays, the drop-in included: it would wait for the next instance of this name.
        "$SYSTEMCTL_BIN" disable --now "$(unit_of "$name")" >/dev/null 2>&1
        printf '{"ok":false,"error":%s,"journal":%s}\n' \
            "$(jstr "instance $name did not start; it has been removed again")" \
            "$(jstr "$("$SYSTEMCTL_BIN" status "$(unit_of "$name")" --no-pager -n 8 2>&1 | tail -8)")"
        drop_instance "$name"
        "$SYSTEMCTL_BIN" daemon-reload >/dev/null 2>&1
        exit 5
    fi
    # Running is not listening yet.
    local bound=0
    "$SS_BIN" -lnu 2>/dev/null | grep -qE "[:.]$udp[[:space:]]" && bound=1
    if [ "$bound" != 1 ]; then
        "$SYSTEMCTL_BIN" disable --now "$(unit_of "$name")" >/dev/null 2>&1
        drop_instance "$name"
        "$SYSTEMCTL_BIN" daemon-reload >/dev/null 2>&1
        fail "create: the instance started but is not listening on UDP $udp — it has been removed again" 5
    fi
    printf '{"ok":true,"created":true,"name":%s,"unit":%s,"mode":%s,"udp_port":%s,"tcp_port":%s,"bound":true}\n' \
        "$(jstr "$name")" "$(jstr "$(unit_of "$name")")" "$(jstr "$cur")" "$(num_or_zero "$udp")" "$(num_or_zero "$tcp")"
}

action_remove() {
    local name="$1"
    is_root || fail "remove: must run as root" 2
    valid_name "$name" || fail "remove: bad instance name" 2
    if ! units_writable; then printf '{"ok":true,"deferred":true,"name":%s}\n' "$(jstr "$name")"; return 0; fi
    have_systemctl && {
        "$SYSTEMCTL_BIN" disable --now "$(unit_of "$name")" >/dev/null 2>&1
    }
    drop_instance "$name"
    local left; left="$(instance_names | grep -c . | tr -d ' \n')"
    if [ "$left" = "0" ] && [ -f "$TEMPLATE_UNIT" ]; then rm -f "$TEMPLATE_UNIT"; fi
    have_systemctl && "$SYSTEMCTL_BIN" daemon-reload >/dev/null 2>&1
    printf '{"ok":true,"removed":true,"name":%s,"left":%s,"template_removed":%s}\n' \
        "$(jstr "$name")" "$left" "$([ "$left" = "0" ] && echo true || echo false)"
}

# `systemctl reload` ends when the signal is sent, so each one is asked afterwards whether it still runs.
action_reload() {
    local which="$1" n first=1 failed=0
    is_root || fail "reload: must run as root" 2
    printf '{"ok":true,"reloaded":['
    for n in $(instance_names); do
        if [ "$which" != "--all" ] && [ "$which" != "$n" ]; then continue; fi
        local rc=0 alive
        "$SYSTEMCTL_BIN" reload "$(unit_of "$n")" >/dev/null 2>&1 || rc=$?
        sleep 1
        alive="$(unit_state "$n")"
        [ "$rc" = 0 ] && [ "$alive" = "active" ] || failed=$(( failed + 1 ))
        [ "$first" = 1 ] || printf ','
        first=0
        printf '{"name":%s,"rc":%s,"state":%s,"ok":%s}' "$(jstr "$n")" "$rc" "$(jstr "$alive")" \
            "$(jbool "$([ "$rc" = 0 ] && [ "$alive" = active ] && echo 1 || echo 0)")"
    done
    printf '],"failed":%s}\n' "$failed"
    [ "$failed" = 0 ] || exit 6
}

action_restart() {
    local name="$1"
    is_root || fail "restart: must run as root" 2
    valid_name "$name" || fail "restart: bad instance name" 2
    "$SYSTEMCTL_BIN" reset-failed "$(unit_of "$name")" >/dev/null 2>&1   # a unit that has just failed several times is refused otherwise
    "$SYSTEMCTL_BIN" restart "$(unit_of "$name")" >/dev/null 2>&1
    sleep 1
    local st; st="$(unit_state "$name")"
    printf '{"ok":%s,"name":%s,"state":%s}\n' "$(jbool "$([ "$st" = active ] && echo 1 || echo 0)")" "$(jstr "$name")" "$(jstr "$st")"
    [ "$st" = active ] || exit 5
}

main() {
    local action="${1:-status}"; shift || true
    local reply rc=0
    case "$action" in
        status)  reply="$(action_status)" || rc=$? ;;
        check)   reply="$(action_check)" || rc=$? ;;
        plan)    reply="$(action_plan "${1:-}" "${2:-0}" "${3:-0}")" || rc=$? ;;
        create)  reply="$(action_create "${1:-}" "${2:-0}" "${3:-0}" "${4:-}" "${5:-0}")" || rc=$? ;;
        remove)  reply="$(action_remove "${1:-}")" || rc=$? ;;
        reload)  reply="$(action_reload "${1:---all}")" || rc=$? ;;
        restart) reply="$(action_restart "${1:-}")" || rc=$? ;;
        --version) printf 'tracker-cluster.sh %s\n' "$VERSION"; exit 0 ;;
        --help|-h|help) sed -n '2,22p' "$0"; exit 0 ;;
        *) reply="$(printf '{"ok":false,"error":%s}' "$(jstr "unknown action: $action")")"; rc=2 ;;
    esac
    printf '%s\n' "$reply"
    exit "$rc"
}

main "$@"
