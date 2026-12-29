#!/bin/bash
# tracker-livesync.sh: two opentrackers telling each other who is in which swarm, through a tunnel.
#
#   sudo -n /usr/local/sbin/tracker-livesync.sh status
#   sudo -n /usr/local/sbin/tracker-livesync.sh check  [<bind_ip> <port> <peer_ip> <group>]
#   sudo -n /usr/local/sbin/tracker-livesync.sh plan   <bind_ip> <port> <peer_ip> <group>
#   sudo -n /usr/local/sbin/tracker-livesync.sh apply  <bind_ip> <port> <peer_ip> <group>    restarts opentracker
#   sudo -n /usr/local/sbin/tracker-livesync.sh revert                                       restarts opentracker
#
# Install:
#   sudo install -m 0755 tracker-livesync.sh /usr/local/sbin/tracker-livesync.sh
#   echo 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/tracker-livesync.sh' | sudo tee /etc/sudoers.d/tracker-livesync
#   sudo chmod 0440 /etc/sudoers.d/tracker-livesync && sudo visudo -c -f /etc/sudoers.d/tracker-livesync
#
# opentracker takes the synchronisation from its configuration. This program keeps one marked block in
# opentracker.conf.white and opentracker.conf.black and changes nothing else in them. The protocol has no password and
# no encryption, so an address outside a tunnel is refused, and there is no switch to override that.
set -u
LC_ALL=C
export LC_ALL

VERSION=2

UNIT="${OT_UNIT:-opentracker}"
TRACKER_HOME="${TRACKER_HOME:-/home/tracker}"
SYSTEMCTL_BIN="${SYSTEMCTL_BIN:-systemctl}"
IP_BIN="${IP_BIN:-ip}"
SS_BIN="${SS_BIN:-ss}"
WG_BIN="${WG_BIN:-wg}"
LOCK_FILE="${LOCK_FILE:-/run/lock/tracker-livesync.lock}"
START_WAIT="${START_WAIT:-10}"

OPEN='# >>> tracker-livesync (written by the tracker panel; its button removes this block)'
CLOSE='# <<< tracker-livesync'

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
yes_no() { if "$@"; then printf true; else printf false; fi; }
fail() { printf '{"ok":false,"code":%s,"detail":%s,"error":%s}\n' "$(jstr "$1")" "$(jstr "${3-}")" "$(jstr "$2")"; exit 1; }
is_root() { [ "$(id -u 2>/dev/null || echo 1)" = 0 ]; }

# ── what may be asked for ────────────────────────────────────────────────────

valid_ipv4() {
    case "${1-}" in *[!0-9.]*|''|*.) return 1 ;; esac
    local IFS=. part count=0
    for part in $1; do
        count=$((count + 1))
        case "$part" in ''|0?*|????*) return 1 ;; esac
        [ "$part" -le 255 ] || return 1
    done
    [ "$count" = 4 ]
}

is_private_v4() {
    case "$1" in
        10.*|192.168.*) return 0 ;;
        172.*|100.*)
            local second="${1#*.}"; second="${second%%.*}"
            case "$1" in
                172.*) [ "$second" -ge 16 ] && [ "$second" -le 31 ] ;;
                *) [ "$second" -ge 64 ] && [ "$second" -le 127 ] ;;
            esac ;;
        *) return 1 ;;
    esac
}

# 224.0.0.0/24 belongs to routers and services such as mDNS.
valid_group() {
    valid_ipv4 "$1" || return 1
    [ "${1%%.*}" -ge 224 ] && [ "${1%%.*}" -le 239 ] || return 1
    case "$1" in 224.0.0.*) return 1 ;; esac
}

iface_for_ip() {
    "$IP_BIN" -o -4 addr show 2>/dev/null | awk -v want="$1" '{ split($4, a, "/"); if (a[1] == want) { print $2; exit } }'
}
wg_ifaces() { "$IP_BIN" -o link show type wireguard 2>/dev/null | awk -F': ' '{ sub(/@.*/, "", $2); print $2 }'; }
is_wireguard() { wg_ifaces | grep -qxF -- "$1"; }
is_tunnel() {
    [ -n "${1-}" ] || return 1
    is_wireguard "$1" && return 0
    "$IP_BIN" -o link show "$1" 2>/dev/null | grep -q 'POINTOPOINT' && return 0
    case "$1" in tun*|tap*) return 0 ;; esac
    return 1
}

# A packet for the group leaves through WireGuard only when the peer's AllowedIPs hold the group.
wg_lets_group() {
    command -v "$WG_BIN" >/dev/null 2>&1 || return 0
    "$WG_BIN" show "$1" allowed-ips 2>/dev/null | tr '\t' ' ' | tr ' ' '\n' | grep -qxE "($(printf '%s' "$2" | sed 's/\./\\./g')/32|22[4-9]\.0\.0\.0/4|0\.0\.0\.0/0)"
}

validate() {
    local bind="$1" port="$2" peer="$3" group="$4" iface
    valid_ipv4 "$bind" || fail bind "the bind address is not an IPv4 address"
    case "$port" in ''|*[!0-9]*) fail port "the port is not a number" ;; esac
    [ "$port" -ge 1024 ] && [ "$port" -le 65535 ] || fail port "the port must be between 1024 and 65535"
    valid_ipv4 "$peer" || fail peer "the peer address is not an IPv4 address"
    valid_group "$group" || fail group "the group must be a multicast address (224.0.1.0 to 239.255.255.255)"
    is_private_v4 "$bind" || fail bind_public "refusing: $bind is a public address, and the protocol has no authentication" "$bind"
    is_private_v4 "$peer" || fail peer_public "refusing: the peer $peer is a public address; it has to be reached through the tunnel" "$peer"
    [ "$bind" != "$peer" ] || fail same "the peer address is this machine's own tunnel address"
    iface="$(iface_for_ip "$bind")"
    [ -n "$iface" ] || fail no_interface "no interface of this machine has the address $bind: bring the tunnel up first" "$bind"
    is_tunnel "$iface" || fail no_tunnel "refusing: $bind belongs to $iface, which is not a tunnel" "$iface"
}

# ── the configuration files ──────────────────────────────────────────────────

configs() {
    local m
    for m in white black; do [ -f "$TRACKER_HOME/opentracker.conf.$m" ] && printf '%s\n' "$TRACKER_HOME/opentracker.conf.$m"; done
}
conf_in_use() {
    local f; f="$(readlink -f "$TRACKER_HOME/opentracker.conf" 2>/dev/null)"
    [ -n "$f" ] && [ -f "$f" ] && printf '%s' "$f" || configs | head -1
}
block_of() { [ -f "${1-}" ] && awk '/^# >>> tracker-livesync/ { on = 1; next } /^# <<< tracker-livesync/ { on = 0 } on' "$1"; }
without_block() { awk '/^# >>> tracker-livesync/ { on = 1 } !on; /^# <<< tracker-livesync/ { on = 0 }' "$1"; }
value_of() { block_of "$1" | awk -v key="$2" '$1 == key { print $2; exit }'; }
by_hand() {
    local f
    configs | while IFS= read -r f; do without_block "$f" | grep -qE '^[[:space:]]*livesync\.' && printf '%s\n' "$f"; done
}
lines_for() {
    printf 'livesync.cluster.listen %s:%s\nlivesync.cluster.group %s\nlivesync.cluster.node_ip %s\n' "$1" "$2" "$4" "$3"
}

# Beside the file and then over it, with its owner and mode: opentracker reads it at its next start.
put_conf() {
    local f="$1" new="$1.livesync-new"
    cat > "$new" && chown --reference="$f" "$new" && chmod --reference="$f" "$new" && mv -f "$new" "$f" && return 0
    rm -f "$new"
    return 1
}

# ── the program and its service ──────────────────────────────────────────────

unit_value() { "$SYSTEMCTL_BIN" show "$UNIT" -p "$1" --value 2>/dev/null; }
unit_exists() { "$SYSTEMCTL_BIN" cat "$UNIT" >/dev/null 2>&1; }
is_active() { [ "$("$SYSTEMCTL_BIN" is-active "$UNIT" 2>/dev/null)" = active ]; }
program() {
    local bin; bin="$(unit_value ExecStart | sed -n 's/.*argv\[\]=\([^ ;]*\).*/\1/p' | head -1)"
    printf '%s' "${bin:-$TRACKER_HOME/opentracker}"
}

# Asked as the account that runs it anyway, never as root: the file belongs to that account.
features() {
    local bin="$1" user
    user="$(unit_value User)"
    case "$user" in ''|root|0) user=nobody ;; esac
    if is_root && command -v setpriv >/dev/null 2>&1; then
        setpriv --reuid="$user" --regid="$(id -g "$user" 2>/dev/null || echo 65534)" --clear-groups timeout 3 "$bin" -v 2>&1
    elif ! is_root; then
        timeout 3 "$bin" -v 2>&1
    fi | grep -i '^features'
}
can_sync() { features "$(program)" | grep -qw WANT_SYNC_LIVE; }

# UDP sockets as `ss` prints them: the fourth column is the address of this machine.
listening_on() { "$SS_BIN" -lnu 2>/dev/null | awk -v want="$1" '$4 == want { found = 1 } END { exit !found }'; }

# systemd refuses a unit that has just failed several times, also with a good configuration: hence reset-failed.
restart_and_prove() {
    local want="${1-}" i
    "$SYSTEMCTL_BIN" reset-failed "$UNIT" >/dev/null 2>&1
    "$SYSTEMCTL_BIN" restart "$UNIT" >/dev/null 2>&1 || return 1
    for ((i = 0; i < START_WAIT; i++)); do
        sleep 1
        if is_active && { [ -z "$want" ] || listening_on "$want"; }; then return 0; fi
    done
    return 1
}

take_turn() {
    exec 9>"$LOCK_FILE" 2>/dev/null || return 0
    command -v flock >/dev/null 2>&1 || return 0
    flock -w 20 9 || fail busy "another change of the synchronisation is still running"
}

# ── actions ──────────────────────────────────────────────────────────────────

action_status() {
    local conf listen bind='' port='' iface='' where='' first=1 i
    conf="$(conf_in_use)"
    listen="$(value_of "$conf" livesync.cluster.listen)"
    if [ -n "$listen" ]; then
        bind="${listen%:*}"; port="${listen##*:}"
        iface="$(iface_for_ip "$bind")"
        listening_on "$listen" && where="$listen"
    fi
    printf '{"ok":true,"version":%s,"unit":%s,"conf":%s' "$VERSION" "$(jstr "$UNIT")" "$(jstr "$conf")"
    printf ',"armed":%s' "$(yes_no [ -n "$listen" ])"
    printf ',"bind_ip":%s,"port":%s' "$(jstr "$bind")" "$(jstr "$port")"
    printf ',"peer":%s' "$(jstr "$(value_of "$conf" livesync.cluster.node_ip)")"
    printf ',"group":%s' "$(jstr "$(value_of "$conf" livesync.cluster.group)")"
    printf ',"iface":%s,"iface_is_tunnel":%s' "$(jstr "$iface")" "$(yes_no is_tunnel "$iface")"
    printf ',"service_active":%s,"listening":%s' "$(yes_no is_active)" "$(jstr "$where")"
    printf ',"by_hand":%s' "$(jstr "$(by_hand | head -1)")"
    printf ',"wg_ifaces":['
    for i in $(wg_ifaces); do [ "$first" = 1 ] || printf ','; printf '%s' "$(jstr "$i")"; first=0; done
    printf ']}\n'
}

one_check() { printf '%s{"id":%s,"ok":%s,"detail":%s}' "$SEP" "$(jstr "$1")" "$2" "$(jstr "${3-}")"; SEP=','; [ "$2" = true ] || ALL=false; }
conf_writable() { [ -n "$(configs)" ] && [ -w "$TRACKER_HOME" ]; }

action_check() {
    local bind="${1-}" group="${4-}" iface hand
    SEP=''; ALL=true
    printf '{"ok":true,"version":%s,"checks":[' "$VERSION"
    one_check root "$(yes_no is_root)"
    one_check service "$(yes_no unit_exists)" "$UNIT"
    one_check config "$(yes_no conf_writable)" "$(configs | tr '\n' ' ' | sed 's/ $//')"
    hand="$(by_hand | head -1)"
    one_check by_hand "$(yes_no [ -z "$hand" ])" "$hand"
    one_check build "$(yes_no can_sync)" "$(program)"
    if [ -n "$bind" ]; then iface="$(iface_for_ip "$bind")"; else iface="$(wg_ifaces | head -1)"; fi
    one_check tunnel "$(yes_no is_tunnel "$iface")" "$iface"
    if [ -n "$group" ] && [ -n "$iface" ] && is_wireguard "$iface"; then
        one_check group "$(yes_no wg_lets_group "$iface" "$group")" "$group/32"
    fi
    printf '],"ok_all":%s}\n' "$ALL"
}

action_plan() {
    validate "$@"
    local first=1 f
    [ -n "$(configs)" ] || fail no_conf "there is no opentracker.conf.white or .black in $TRACKER_HOME" "$TRACKER_HOME"
    printf '{"ok":true,"lines":%s,"restart_required":true,"files":[' "$(jstr "$(lines_for "$@")")"
    configs | while IFS= read -r f; do [ "$first" = 1 ] || printf ','; printf '%s' "$(jstr "$f")"; first=0; done
    printf ']}\n'
}

undo_files() {
    local f
    configs | while IFS= read -r f; do [ -f "$f.livesync-undo" ] && mv -f "$f.livesync-undo" "$f"; done
}

action_apply() {
    is_root || fail root "must run as root (via sudo)"
    validate "$@"
    take_turn
    local f hand lines changed=0
    [ -n "$(configs)" ] || fail no_conf "there is no opentracker.conf.white or .black in $TRACKER_HOME" "$TRACKER_HOME"
    hand="$(by_hand | head -1)"
    [ -z "$hand" ] || fail by_hand "$hand already has livesync lines written by hand: remove them first" "$hand"
    can_sync || fail build "this opentracker was built without the synchronisation (WANT_SYNC_LIVE), so nothing was changed" "$(program)"
    lines="$(lines_for "$@")"
    for f in $(configs); do [ "$(block_of "$f")" = "$lines" ] || changed=1; done
    if [ "$changed" = 0 ] && listening_on "$1:$2"; then
        printf '{"ok":true,"armed":true,"changed":false,"listening":%s}\n' "$(jstr "$1:$2")"
        return 0
    fi
    for f in $(configs); do
        cp -p "$f" "$f.livesync-undo" && { without_block "$f"; printf '%s\n%s\n%s\n' "$OPEN" "$lines" "$CLOSE"; } | put_conf "$f" \
            || { undo_files; fail write "$f could not be written" "$f"; }
    done
    if restart_and_prove "$1:$2"; then
        for f in $(configs); do rm -f "$f.livesync-undo"; done
        printf '{"ok":true,"armed":true,"changed":true,"listening":%s}\n' "$(jstr "$1:$2")"
        return 0
    fi
    undo_files
    if restart_and_prove ''; then fail not_opened "opentracker did not open UDP $1:$2, so the change has been undone and it runs as before" "$1:$2"; fi
    fail not_started "opentracker did not start again after the change was undone: look at journalctl -u $UNIT" "$UNIT"
}

action_revert() {
    is_root || fail root "must run as root (via sudo)"
    take_turn
    local f changed=0
    for f in $(configs); do
        grep -q '^# >>> tracker-livesync' "$f" || continue
        without_block "$f" | put_conf "$f" || fail write "$f could not be written" "$f"
        changed=1
    done
    if [ "$changed" = 0 ]; then printf '{"ok":true,"armed":false,"changed":false}\n'; return 0; fi
    restart_and_prove '' || fail not_started "the synchronisation is off, but opentracker did not start again: look at journalctl -u $UNIT" "$UNIT"
    printf '{"ok":true,"armed":false,"changed":true}\n'
}

main() {
    local action="${1:-status}" reply rc=0
    [ $# -eq 0 ] || shift
    case "$action" in
        status) reply="$(action_status)" || rc=$? ;;
        check)  reply="$(action_check "$@")" || rc=$? ;;
        plan|apply)
            [ $# -eq 4 ] || { reply="$(fail usage "usage: $action <bind_ip> <port> <peer_ip> <group>")"; printf '%s\n' "$reply"; exit 2; }
            reply="$("action_$action" "$@")" || rc=$? ;;
        revert) reply="$(action_revert)" || rc=$? ;;
        --version) reply="{\"ok\":true,\"version\":\"$VERSION\"}" ;;
        *) reply="$(fail usage "unknown action: $action (status|check|plan|apply|revert)")"; rc=2 ;;
    esac
    printf '%s\n' "$reply"
    exit "$rc"
}

main "$@"
