#!/usr/bin/env bash
# tracker-sysctl.sh: eight network settings of the kernel, for the panel. A change is on trial first and undoes itself.
#
#   sudo -n /usr/local/sbin/tracker-sysctl.sh status [port]
#   sudo -n /usr/local/sbin/tracker-sysctl.sh check
#   sudo -n /usr/local/sbin/tracker-sysctl.sh preview  <key=value>...
#   sudo -n /usr/local/sbin/tracker-sysctl.sh arm      <seconds> <nonce> <key=value>...
#   sudo -n /usr/local/sbin/tracker-sysctl.sh confirm  <nonce>
#   sudo -n /usr/local/sbin/tracker-sysctl.sh cancel               undo the change on trial, and only that one
#   sudo -n /usr/local/sbin/tracker-sysctl.sh revert               undo everything the panel ever changed
#
# Install:
#   sudo install -m 0755 tracker-sysctl.sh /usr/local/sbin/tracker-sysctl.sh
#   echo 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/tracker-sysctl.sh' | sudo tee /etc/sudoers.d/tracker-sysctl
#   sudo chmod 0440 /etc/sudoers.d/tracker-sysctl && sudo visudo -c -f /etc/sudoers.d/tracker-sysctl
#
# Undo by hand when this script is gone:
#   sudo rm /etc/sysctl.d/99-tracker-panel.conf && sudo reboot
#
# These settings belong to the whole machine and the sudo rule takes any arguments, so what may be written is decided here alone. Nothing
# goes to /etc before somebody has confirmed it, and the way back is scheduled in systemd before anything changes. Values are in the
# kernel's own units: bytes, packets for the backlog, pages for udp_mem.
set -u

VERSION=2

SYSCTL_D_DIR="${SYSCTL_D_DIR:-/etc/sysctl.d}"
CONF_FILE="${CONF_FILE:-$SYSCTL_D_DIR/99-tracker-panel.conf}"
STATE_DIR="${STATE_DIR:-/var/lib/tracker-panel}"
BASELINE_FILE="${BASELINE_FILE:-$STATE_DIR/sysctl-baseline.json}"
ARM_FILE="${ARM_FILE:-$STATE_DIR/sysctl-armed.json}"
PROC_SYS="${PROC_SYS:-/proc/sys}"
PROC_DIR="${PROC_DIR:-/proc}"
SYSTEMD_RUN="${SYSTEMD_RUN:-systemd-run}"
SYSTEMCTL_BIN="${SYSTEMCTL_BIN:-systemctl}"
SS_BIN="${SS_BIN:-ss}"
SELF="${SELF:-$0}"
REVERT_UNIT_PREFIX="tracker-sysctl-revert"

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

# Whole or not at all: a full disk must not leave half a record of the way back.
put() {  # put <file> <mode> <text>
    local new="$1.new"
    ( umask 077; printf '%s\n' "$3" >"$new" ) 2>/dev/null && [ "$(cat "$new" 2>/dev/null)" = "$3" ] \
        && chmod "$2" "$new" 2>/dev/null && mv -f "$new" "$1" 2>/dev/null && return 0
    rm -f "$new" 2>/dev/null
    return 1
}

is_root() { [ "$(id -u 2>/dev/null || echo 1)" = "0" ]; }

dir_writable() {
    local d="${1:-$SYSCTL_D_DIR}" probe
    [ -d "$d" ] || return 1
    probe="$d/.tracker-panel-probe.$$"
    # In a subshell whose stderr is shut already, or the shell's own message would land inside the JSON.
    if ( : >"$probe" ) 2>/dev/null; then rm -f "$probe" 2>/dev/null; return 0; fi
    return 1
}

# Every path is written out: none is made of what the caller has sent.
key_path() {
    case "${1-}" in
        rmem_max)            printf '%s' "$PROC_SYS/net/core/rmem_max" ;;
        wmem_max)            printf '%s' "$PROC_SYS/net/core/wmem_max" ;;
        rmem_default)        printf '%s' "$PROC_SYS/net/core/rmem_default" ;;
        wmem_default)        printf '%s' "$PROC_SYS/net/core/wmem_default" ;;
        netdev_max_backlog)  printf '%s' "$PROC_SYS/net/core/netdev_max_backlog" ;;
        udp_mem)             printf '%s' "$PROC_SYS/net/ipv4/udp_mem" ;;
        udp_rmem_min)        printf '%s' "$PROC_SYS/net/ipv4/udp_rmem_min" ;;
        udp_wmem_min)        printf '%s' "$PROC_SYS/net/ipv4/udp_wmem_min" ;;
        *) return 1 ;;
    esac
}
key_sysctl_name() {
    case "${1-}" in
        rmem_max|wmem_max|rmem_default|wmem_default|netdev_max_backlog) printf 'net.core.%s' "$1" ;;
        udp_mem|udp_rmem_min|udp_wmem_min) printf 'net.ipv4.%s' "$1" ;;
        *) return 1 ;;
    esac
}
ALL_KEYS="rmem_max wmem_max rmem_default wmem_default netdev_max_backlog udp_mem udp_rmem_min udp_wmem_min"

mem_total_kb() { num_or_zero "$(awk '/^MemTotal:/{print $2; exit}' /proc/meminfo 2>/dev/null)"; }
page_size()    { local p; p="$(getconf PAGESIZE 2>/dev/null)"; is_uint "$p" && printf %s "$p" || printf 4096; }
cpu_count()    { local n; n="$(nproc 2>/dev/null)"; is_uint "$n" && printf %s "$n" || printf 1; }

VERR=""
valid_value() {
    local k="$1" v="$2" ps mt lo hi a b c
    VERR=""
    ps="$(page_size)"; mt="$(mem_total_kb)"
    case "$k" in
        rmem_max|wmem_max|rmem_default|wmem_default|udp_rmem_min|udp_wmem_min)
            is_uint "$v" || { VERR="$k: not a whole number of bytes"; return 1; }
            lo=4096; hi=268435456
            [ "$v" -ge "$lo" ] || { VERR="$k: below $lo bytes"; return 1; }
            [ "$v" -le "$hi" ] || { VERR="$k: above $hi bytes (256 MiB) — that is not a buffer, that is a leak"; return 1; }
            if [ "$mt" -gt 0 ] && [ "$v" -gt $(( mt * 1024 / 8 )) ]; then
                VERR="$k: more than an eighth of this machine's RAM in one socket buffer — did you mean KiB?"; return 1
            fi
            ;;
        netdev_max_backlog)
            is_uint "$v" || { VERR="$k: not a whole number of packets"; return 1; }
            [ "$v" -ge 100 ] || { VERR="netdev_max_backlog: below 100 packets"; return 1; }
            [ "$v" -le 32768 ] || { VERR="netdev_max_backlog: above 32768 — this is PER CPU, so on $(cpu_count) cores that is $(( 32768 * $(cpu_count) )) packets queued ahead of the firewall"; return 1; }
            ;;
        udp_mem)
            set -- $v
            [ "$#" = "3" ] || { VERR="udp_mem: needs exactly three values (min pressure max), in pages"; return 1; }
            a="$1"; b="$2"; c="$3"
            is_uint "$a" && is_uint "$b" && is_uint "$c" || { VERR="udp_mem: values must be whole page counts"; return 1; }
            [ "$a" -lt "$b" ] && [ "$b" -lt "$c" ] || { VERR="udp_mem: must be strictly increasing (min < pressure < max)"; return 1; }
            if [ "$mt" -gt 0 ]; then
                local pages_total=$(( mt * 1024 / ps ))
                local cur ra rb rc
                cur="$(read_key udp_mem 2>/dev/null)"
                ra=0; rb=0; rc=0
                set -- $cur
                if [ "$#" = "3" ]; then ra="$1"; rb="$2"; rc="$3"; fi
                is_uint "$ra" || ra=0; is_uint "$rb" || rb=0; is_uint "$rc" || rc=0
                set -- $v
                a="$1"; b="$2"; c="$3"
                # Twice what is in force or this part of the memory, whichever is more: the kernel's own values are above any flat part of it.
                local capa=$(( pages_total / 100 )) capb=$(( pages_total / 10 )) capc=$(( pages_total / 4 ))
                [ $(( ra * 2 )) -gt "$capa" ] && capa=$(( ra * 2 ))
                [ $(( rb * 2 )) -gt "$capb" ] && capb=$(( rb * 2 ))
                [ $(( rc * 2 )) -gt "$capc" ] && capc=$(( rc * 2 ))
                [ "$a" -le "$capa" ] || { VERR="udp_mem: min too high for this machine (max $capa pages) — below min the kernel never reclaims UDP memory, so this is memory promised away, not a limit"; return 1; }
                [ "$b" -le "$capb" ] || { VERR="udp_mem: pressure too high for this machine (max $capb pages)"; return 1; }
                [ "$c" -le "$capc" ] || { VERR="udp_mem: max too high for this machine (max $capc pages) — under a flood the kernel really will take it"; return 1; }
            fi
            ;;
        *) VERR="unknown key: $k"; return 1 ;;
    esac
    return 0
}

read_key() {
    local p; p="$(key_path "$1")" || return 1
    [ -r "$p" ] || return 1
    tr -s ' \t' ' ' <"$p" 2>/dev/null | tr -d '\n' | sed 's/^ *//; s/ *$//'
}

write_key() {
    local k="$1" v="$2" p
    p="$(key_path "$k")" || return 1
    printf '%s\n' "$v" >"$p" 2>/dev/null
}

# These settings belong to a network namespace: written inside a private one they read back well, and the machine never sees them.
netns_self() { readlink /proc/self/ns/net 2>/dev/null || printf ''; }
netns_init() { readlink /proc/1/ns/net 2>/dev/null || printf ''; }
netns_ok() {
    local a b
    a="$(netns_self)"; b="$(netns_init)"
    [ -z "$a" ] || [ -z "$b" ] || [ "$a" = "$b" ]
}

# In the line: `rb` the buffer the kernel gave, `d` what this socket has dropped, `r` what waits in it.
socket_line() {
    local port="${1:-6969}"
    "$SS_BIN" -ulnpm 2>/dev/null | grep -A1 ":$port" | tr '\n' ' '
}
socket_field() { # $1 = line, $2 = prefix (rb, d, r)
    printf '%s' "$1" | grep -oE "[,(]$2[0-9]+" | head -1 | sed "s/^[,(]$2//"
}
socket_sum() {
    printf '%s' "$1" | grep -oE "[,(]$2[0-9]+" | sed "s/^[,(]$2//" | awk '{s += $1} END {print s+0}'
}
socket_most() {
    printf '%s' "$1" | grep -oE "[,(]$2[0-9]+" | sed "s/^[,(]$2//" | sort -n | tail -1
}
# Threads of the tracker that stand still because the send buffer is full. While they wait they do not read either.
waiting_to_send() { # $1 = line
    local pid n=0 f
    pid="$(printf '%s' "$1" | grep -oE 'pid=[0-9]+' | head -1 | cut -d= -f2)"
    is_uint "$pid" || { printf 0; return; }
    for f in "$PROC_DIR/$pid/task"/*/wchan; do
        case "$(cat "$f" 2>/dev/null)" in sock_alloc_send_pskb|sock_wait_for_wmem) n=$(( n + 1 )) ;; esac
    done
    printf %s "$n"
}
# The second column is what was dropped, in hexadecimal. Nothing readable is null, never a zero.
softnet_dropped() {
    local sum=0 a b rest seen=0
    [ -r "$PROC_DIR/net/softnet_stat" ] || { printf null; return; }
    while read -r a b rest; do
        case "$b" in ''|*[!0-9a-fA-F]*) continue ;; esac
        sum=$(( sum + 16#$b )); seen=1
    done <"$PROC_DIR/net/softnet_stat"
    [ "$seen" = 1 ] && printf %s "$sum" || printf null
}
udp_mem_pages_in_use() {
    [ -r /proc/net/sockstat ] || { printf 0; return; }
    num_or_zero "$(awk '/^UDP:/ { for (i = 1; i < NF; i++) if ($i == "mem") { print $(i+1); exit } }' /proc/net/sockstat 2>/dev/null)"
}

render_conf() {
    local args="$*" k v
    printf '# %s — written by tracker-sysctl.sh, do not edit by hand.\n' "$CONF_FILE"
    printf '#\n'
    printf '# The panel writes ONLY this file. /etc/sysctl.conf and anything else in %s belongs to\n' "$SYSCTL_D_DIR"
    printf '# whoever put it there and is never touched. Undo everything the panel ever changed here:\n'
    printf '#     sudo %s revert\n' "$SELF"
    printf '# or, if this script is gone, delete this file and reboot.\n'
    printf '#\n'
    printf '# Keys the panel is NOT managing are absent on purpose: a form with eight boxes that\n'
    printf '# writes all eight is exactly how the expensive one gets raised by accident.\n'
    printf '#\n'
    printf '# page size at write time: %s bytes\n' "$(page_size)"
    printf '\n'
    for kv in $args; do
        k="${kv%%=*}"; v="${kv#*=}"
        v="$(printf '%s' "$v" | tr '_' ' ')"     # udp_mem arrives as a=1_2_3
        key_sysctl_name "$k" >/dev/null || continue
        printf '%s = %s\n' "$(key_sysctl_name "$k")" "$v"
    done
}

conf_value() {
    local name
    name="$(key_sysctl_name "${1-}")" || return 1
    [ -r "$CONF_FILE" ] || return 1
    sed -n "s/^${name//./\\.} = //p" "$CONF_FILE" 2>/dev/null | head -1
}

merged_pairs() {
    local k v kv seen=" " out=""
    for kv in "$@"; do seen="$seen${kv%%=*} "; done
    for k in $ALL_KEYS; do
        case "$seen" in *" $k "*) continue ;; esac
        v="$(conf_value "$k")" || continue
        [ -n "$v" ] || continue
        valid_value "$k" "$v" || continue
        out="$out $k=$(printf '%s' "$v" | tr ' ' '_')"
    done
    printf '%s' "${out# }${out:+ }$*"
}

# The baseline: what the machine had before the panel's first change, kept until all of them are undone.
baseline_ok() {
    local k
    [ -r "$BASELINE_FILE" ] || return 1
    case "$(cat "$BASELINE_FILE" 2>/dev/null)" in '{"captured_at":'*'}}') ;; *) return 1 ;; esac
    for k in $ALL_KEYS; do
        [ -z "$(read_key "$k")" ] || [ -n "$(baseline_value "$k")" ] || return 1
    done
}
capture_baseline() {
    baseline_ok && return 0
    # A damaged record can be made again only while the machine still is as it was.
    [ ! -f "$BASELINE_FILE" ] || [ ! -f "$CONF_FILE" ] || return 2
    mkdir -p "$STATE_DIR" 2>/dev/null || return 1
    chmod 0700 "$STATE_DIR" 2>/dev/null
    chown root:root "$STATE_DIR" 2>/dev/null
    put "$BASELINE_FILE" 0600 "{\"captured_at\":$(date +%s),\"page_size\":$(page_size),\"values\":$(emit_values)}" && baseline_ok
}

baseline_value() { # $1 = key
    [ -r "$BASELINE_FILE" ] || return 1
    sed -n 's/.*"'"$1"'":"\([^"]*\)".*/\1/p' "$BASELINE_FILE" 2>/dev/null | head -1
}

schedule_revert() {
    local secs="$1" nonce="$2"
    command -v "$SYSTEMD_RUN" >/dev/null 2>&1 || return 1
    cancel_reverts
    # --watchdog: without it the revert would first stop every unit of this name, itself too, and put nothing back.
    "$SYSTEMD_RUN" --quiet --collect \
        --unit="$REVERT_UNIT_PREFIX-$nonce" \
        --on-active="${secs}s" --timer-property=AccuracySec=1s \
        --description="Undo the tracker panel's kernel buffer change unless it is confirmed" \
        "$SELF" revert --watchdog >/dev/null 2>&1
}
cancel_reverts() {
    local u
    command -v "$SYSTEMCTL_BIN" >/dev/null 2>&1 || return 0
    for u in $("$SYSTEMCTL_BIN" list-units --all --no-legend "$REVERT_UNIT_PREFIX*" 2>/dev/null | awk '{print $1}'); do
        "$SYSTEMCTL_BIN" stop "$u" >/dev/null 2>&1
        "$SYSTEMCTL_BIN" reset-failed "$u" >/dev/null 2>&1
    done
    for u in $("$SYSTEMCTL_BIN" list-timers --all --no-legend "$REVERT_UNIT_PREFIX*" 2>/dev/null | awk '{print $NF}'); do
        "$SYSTEMCTL_BIN" stop "$u" >/dev/null 2>&1
    done
    return 0
}
revert_units_present() {
    command -v "$SYSTEMCTL_BIN" >/dev/null 2>&1 || { printf 0; return; }
    "$SYSTEMCTL_BIN" list-units --all --no-legend "$REVERT_UNIT_PREFIX*" 2>/dev/null | grep -c . | tr -d ' \n'
}

emit_values() {
    local k v first=1
    printf '{'
    for k in $ALL_KEYS; do
        v="$(read_key "$k")" || continue
        [ "$first" = 1 ] || printf ','
        first=0
        printf '%s:%s' "$(jstr "$k")" "$(jstr "$v")"
    done
    printf '}'
}

emit_baseline() { if baseline_ok; then cat "$BASELINE_FILE"; else printf 'null'; fi; }

# What the panel holds for good: the keys in its file.
emit_managed() {
    local k v first=1
    printf '{'
    for k in $ALL_KEYS; do
        v="$(conf_value "$k")" || continue
        [ -n "$v" ] || continue
        [ "$first" = 1 ] || printf ','
        first=0
        printf '%s:%s' "$(jstr "$k")" "$(jstr "$v")"
    done
    printf '}'
}

armed_field() { sed -n 's/.*"'"$1"'":"\{0,1\}\([^",}]*\).*/\1/p' "$ARM_FILE" 2>/dev/null | head -1; }
emit_armed() {
    case "$(cat "$ARM_FILE" 2>/dev/null)" in '{"nonce":'*'}') cat "$ARM_FILE" ;; *) printf 'null' ;; esac
}

# Other files with one of these keys. One that sorts after ours wins at the next start of the machine.
emit_conflicts() {
    local d f first=1 pat
    pat='net\.(core|ipv4)\.(rmem_max|wmem_max|rmem_default|wmem_default|netdev_max_backlog|udp_mem|udp_rmem_min|udp_wmem_min)'
    printf '['
    for d in /usr/lib/sysctl.d /run/sysctl.d "$SYSCTL_D_DIR"; do
        [ -d "$d" ] || continue
        for f in "$d"/*.conf; do
            [ -f "$f" ] || continue
            [ "$f" = "$CONF_FILE" ] && continue
            grep -qE "^[[:space:]]*$pat" "$f" 2>/dev/null || continue
            [ "$first" = 1 ] || printf ','
            first=0
            printf '%s' "$(jstr "$f")"
        done
    done
    if [ -f /etc/sysctl.conf ] && grep -qE "^[[:space:]]*$pat" /etc/sysctl.conf 2>/dev/null; then
        [ "$first" = 1 ] || printf ','
        first=0
        printf '%s' "$(jstr /etc/sysctl.conf)"
    fi
    printf ']'
}

action_status() {
    local port="${1:-6969}" line rb d r tb
    line="$(socket_line "$port")"
    rb="$(num_or_zero "$(socket_field "$line" rb)")"
    d="$(num_or_zero "$(socket_sum "$line" d)")"
    r="$(num_or_zero "$(socket_sum "$line" r)")"
    tb="$(num_or_zero "$(socket_most "$line" tb)")"

    printf '{"ok":true'
    printf ',"version":%s' "$VERSION"
    printf ',"values":%s' "$(emit_values)"
    printf ',"baseline":%s' "$(emit_baseline)"
    printf ',"managed":%s' "$(emit_managed)"
    printf ',"armed":%s' "$(emit_armed)"
    printf ',"file":%s' "$(jstr "$CONF_FILE")"
    printf ',"file_present":%s' "$([ -f "$CONF_FILE" ] && echo true || echo false)"
    printf ',"conflicts":%s' "$(emit_conflicts)"
    printf ',"page_size":%s' "$(page_size)"
    printf ',"mem_total_kb":%s' "$(mem_total_kb)"
    printf ',"cpus":%s' "$(cpu_count)"
    printf ',"netns_shared":%s' "$(netns_ok && echo true || echo false)"
    printf ',"proc_writable":%s' "$([ -w "$PROC_SYS/net/core/rmem_max" ] && echo true || echo false)"
    printf ',"dir_writable":%s' "$(dir_writable && echo true || echo false)"
    printf ',"systemd_run":%s' "$(command -v "$SYSTEMD_RUN" >/dev/null 2>&1 && echo true || echo false)"
    printf ',"revert_units":%s' "$(num_or_zero "$(revert_units_present)")"
    printf ',"socket":{"port":%s,"rb":%s,"tb":%s,"drops":%s,"queued":%s,"waiting":%s}' "$(num_or_zero "$port")" "$rb" "$tb" "$d" "$r" "$(waiting_to_send "$line")"
    printf ',"softnet_dropped":%s' "$(softnet_dropped)"
    printf ',"udp_pages_used":%s' "$(udp_mem_pages_in_use)"
    printf '}\n'
}

action_check() {
    local ok=1 notes=""
    is_root || { ok=0; notes="$notes must run as root (sudo);"; }
    [ -w "$PROC_SYS/net/core/rmem_max" ] || { ok=0; notes="$notes /proc/sys is read-only here — the caller is sandboxed (systemd ProtectKernelTunables), so the write has to happen from the janitor;"; }
    netns_ok || { ok=0; notes="$notes this process is in a private network namespace, so a write would be invisible to the rest of the machine;"; }
    dir_writable || notes="$notes ${SYSCTL_D_DIR} is read-only here — confirming will be deferred to the janitor;"
    command -v "$SYSTEMD_RUN" >/dev/null 2>&1 || notes="$notes systemd-run is missing, so the automatic revert would depend on the janitor timer alone;"
    printf '{"ok":%s' "$(jbool "$ok")"
    printf ',"version":%s' "$VERSION"
    printf ',"root":%s' "$(is_root && echo true || echo false)"
    printf ',"proc_writable":%s' "$([ -w "$PROC_SYS/net/core/rmem_max" ] && echo true || echo false)"
    printf ',"netns_shared":%s' "$(netns_ok && echo true || echo false)"
    printf ',"dir_writable":%s' "$(dir_writable && echo true || echo false)"
    printf ',"systemd_run":%s' "$(command -v "$SYSTEMD_RUN" >/dev/null 2>&1 && echo true || echo false)"
    printf ',"notes":%s' "$(jstr "$(printf '%s' "$notes" | sed 's/^ *//')")"
    printf '}\n'
    [ "$ok" = 1 ] || exit 1
}

action_preview() {
    local kv k v
    for kv in "$@"; do
        k="${kv%%=*}"; v="${kv#*=}"
        v="$(printf '%s' "$v" | tr '_' ' ')"
        key_path "$k" >/dev/null || fail "unknown key: $k" 2
        valid_value "$k" "$v" || fail "$VERR" 2
    done
    printf '{"ok":true,"file":%s,"content":%s}\n' "$(jstr "$CONF_FILE")" "$(jstr "$(render_conf $(merged_pairs "$@"))")"
}

action_arm() {
    local secs="$1" nonce="$2"; shift 2
    is_uint "$secs" || fail "arm: seconds must be a whole number" 2
    [ "$secs" -ge 30 ] && [ "$secs" -le 900 ] || fail "arm: the confirmation window must be 30-900 seconds" 2
    case "$nonce" in ''|*[!a-f0-9]*) fail "arm: bad nonce" 2 ;; esac
    [ "$#" -gt 0 ] || fail "arm: nothing to change" 2
    is_root || fail "arm: must run as root" 2
    netns_ok || fail "arm: this process is in a private network namespace — the change would be invisible to the rest of the machine, which is worse than not making it" 3
    [ -w "$PROC_SYS/net/core/rmem_max" ] || fail "arm: /proc/sys is read-only for this process (systemd ProtectKernelTunables) — run this from the janitor, not from a web request" 3

    local kv k v
    for kv in "$@"; do
        k="${kv%%=*}"; v="${kv#*=}"
        v="$(printf '%s' "$v" | tr '_' ' ')"
        key_path "$k" >/dev/null || fail "unknown key: $k" 2
        valid_value "$k" "$v" || fail "$VERR" 2
    done

    # One change on trial at a time: a second one would take the first one's way back with it.
    if [ -e "$ARM_FILE" ]; then
        [ "$(num_or_zero "$(armed_field deadline)")" -lt "$(date +%s)" ] || fail "arm: another change is still waiting to be kept or undone" 6
        action_revert --watchdog >/dev/null || fail "arm: the change before this one could not be undone" 6
    fi
    local rc=0; capture_baseline || rc=$?
    [ "$rc" != 2 ] || fail "arm: $BASELINE_FILE, the record of the values from before the panel, is damaged. Put it back from a backup, or delete it by hand; then the present values count as the ones from before" 4
    [ "$rc" = 0 ] || fail "arm: could not capture the baseline into $BASELINE_FILE — refusing to change anything without a recorded way back" 4

    # The way back first.
    local watchdog="none" landed_json="" first=1 all_landed=1 now
    now="$(date +%s)"
    if schedule_revert "$secs" "$nonce"; then watchdog="systemd"; fi
    put "$ARM_FILE" 0600 "{\"nonce\":$(jstr "$nonce"),\"armed_at\":$now,\"seconds\":$secs,\"deadline\":$(( now + secs )),\"watchdog\":$(jstr "$watchdog"),\"wanted\":$(jstr "$*")}" \
        || { cancel_reverts; fail "arm: could not record the change in $ARM_FILE, so nothing was changed" 4; }
    for kv in "$@"; do
        k="${kv%%=*}"; v="${kv#*=}"
        v="$(printf '%s' "$v" | tr '_' ' ')"
        write_key "$k" "$v"
        local got; got="$(read_key "$k")"
        local ok=0
        [ "$(printf '%s' "$got" | tr -s ' ')" = "$(printf '%s' "$v" | tr -s ' ')" ] && ok=1
        [ "$ok" = 1 ] || all_landed=0
        [ "$first" = 1 ] || landed_json="$landed_json,"
        first=0
        landed_json="$landed_json$(jstr "$k"):{\"wanted\":$(jstr "$v"),\"got\":$(jstr "$got"),\"landed\":$(jbool "$ok")}"
    done

    printf '{"ok":true,"armed":true,"nonce":%s,"deadline":%s,"watchdog":%s,"all_landed":%s,"keys":{%s}}\n' \
        "$(jstr "$nonce")" "$(( now + secs ))" "$(jstr "$watchdog")" "$(jbool "$all_landed")" "$landed_json"
}

action_confirm() {
    local nonce="$1" have
    [ -r "$ARM_FILE" ] || fail "confirm: nothing is armed" 2
    have="$(sed -n 's/.*"nonce":"\([^"]*\)".*/\1/p' "$ARM_FILE" | head -1)"
    [ "$have" = "$nonce" ] || fail "confirm: this is not the change that is armed" 2
    is_root || fail "confirm: must run as root" 2
    [ "$(armed_field kept)" = 1 ] || [ "$(num_or_zero "$(armed_field deadline)")" -ge "$(date +%s)" ] || fail "confirm: its time is over, the change is being undone" 7

    local wanted kv k v got
    wanted="$(sed -n 's/.*"wanted":"\([^"]*\)".*/\1/p' "$ARM_FILE" | head -1)"
    [ -n "$wanted" ] || fail "confirm: the armed record has no values" 4

    # What runs has to be what was tried: from here on it comes back with every start of the machine.
    for kv in $wanted; do
        k="${kv%%=*}"; v="$(printf '%s' "${kv#*=}" | tr '_' ' ')"
        got="$(read_key "$k")"
        [ "$(printf '%s' "$got" | tr -s ' ')" = "$(printf '%s' "$v" | tr -s ' ')" ] \
            || fail "confirm: $k is $got, not the $v that was armed — refusing to make that permanent" 5
    done

    if ! dir_writable; then
        # Kept from now on, whoever comes to undo it; only the file for the next start is still owed.
        put "$ARM_FILE" 0600 "$(sed 's/,"kept":1//; s/}$/,"kept":1}/' "$ARM_FILE")" || fail "confirm: could not record it in $ARM_FILE" 4
        cancel_reverts
        printf '{"ok":true,"confirmed":false,"deferred":true,"hint":%s}\n' \
            "$(jstr "$SYSCTL_D_DIR is read-only for this process; the janitor writes the file within a minute")"
        return 0
    fi
    put "$CONF_FILE" 0644 "$(render_conf $(merged_pairs $wanted))" || fail "confirm: could not write $CONF_FILE" 4

    cancel_reverts
    # Before this the scheduled revert was stopped: it would undo what has just been confirmed.
    local left; left="$(revert_units_present)"
    rm -f "$ARM_FILE" 2>/dev/null
    printf '{"ok":true,"confirmed":true,"file":%s,"revert_units_left":%s}\n' "$(jstr "$CONF_FILE")" "$(num_or_zero "$left")"
}

# Every value is checked again: root does not write whatever a file says, its own included.
RESTORED=0; EXPECTED=0; RESTORED_JSON=""
put_back() {  # put_back <key> <value>
    EXPECTED=$(( EXPECTED + 1 ))
    [ -n "$2" ] && valid_value "$1" "$2" && write_key "$1" "$2" || return 0
    [ "$(read_key "$1")" = "$(printf '%s' "$2" | tr -s ' ')" ] || return 0
    RESTORED=$(( RESTORED + 1 ))
    RESTORED_JSON="$RESTORED_JSON${RESTORED_JSON:+,}$(jstr "$1"):$(jstr "$2")"
}
undone() {  # undone <watchdog> <reverted> <file removed>
    local ok=1
    [ "$RESTORED" = "$EXPECTED" ] || ok=0
    printf '{"ok":%s' "$(jbool "$ok")"
    [ "$ok" = 1 ] || printf ',"error":%s' "$(jstr "only $RESTORED of $EXPECTED values could be put back")"
    printf ',"reverted":%s,"watchdog":%s,"restored":%s,"expected":%s,"file_removed":%s,"values":{%s}}\n' \
        "$(jbool "$2")" "$(jbool "$1")" "$RESTORED" "$EXPECTED" "$(jbool "$3")" "$RESTORED_JSON"
    [ "$ok" = 1 ]
}

# --watchdog undoes the change on trial and nothing else: a key goes back to what the panel keeps for good, or to what it
# was before the panel.
action_revert() {
    local k v kv
    is_root || fail "revert: must run as root" 2
    if [ "${1:-}" = "--watchdog" ]; then
        # This runs inside one of the scheduled units: stopping them here would end it half-way.
        if [ ! -r "$ARM_FILE" ] || [ "$(armed_field kept)" = 1 ]; then undone 1 0 0; return 0; fi
        for kv in $(armed_field wanted); do
            k="${kv%%=*}"
            key_path "$k" >/dev/null || continue
            v="$(conf_value "$k")" || v=""
            [ -n "$v" ] || v="$(baseline_value "$k")"
            put_back "$k" "$v"
        done
        [ "$RESTORED" != "$EXPECTED" ] || rm -f "$ARM_FILE" 2>/dev/null
        undone 1 1 0
        return
    fi
    cancel_reverts
    local touched=" " removed=0 deferred=0
    for k in $ALL_KEYS; do [ -z "$(conf_value "$k")" ] || touched="$touched$k "; done
    for kv in $(armed_field wanted); do touched="$touched${kv%%=*} "; done
    for k in $ALL_KEYS; do
        case "$touched" in *" $k "*) put_back "$k" "$(baseline_value "$k")" ;; esac
    done
    if [ "$RESTORED" = "$EXPECTED" ]; then
        if [ -f "$CONF_FILE" ]; then
            if rm -f "$CONF_FILE" 2>/dev/null && [ ! -f "$CONF_FILE" ]; then removed=1; else deferred=1; fi
        fi
        rm -f "$ARM_FILE" 2>/dev/null
        # The next change is made on the machine as it is then, not as it was months ago.
        [ "$deferred" = 1 ] || rm -f "$BASELINE_FILE" 2>/dev/null
    fi
    undone 0 1 "$removed"
}

# A web request cannot write /proc/sys, but the revert that was scheduled at the start runs outside of its sandbox, so that one is told to
# run at once.
action_cancel() {
    local nonce i
    is_root || fail "cancel: must run as root" 2
    [ -e "$ARM_FILE" ] || { printf '{"ok":true,"cancelled":false}\n'; return 0; }
    if [ -w "$PROC_SYS/net/core/rmem_max" ]; then
        action_revert --watchdog || return 1
        cancel_reverts
        return 0
    fi
    nonce="$(armed_field nonce)"
    case "$nonce" in ''|*[!a-f0-9]*) ;; *) "$SYSTEMCTL_BIN" start "$REVERT_UNIT_PREFIX-$nonce.service" >/dev/null 2>&1 ;; esac
    for i in 1 2 3 4 5 6 7 8; do [ -e "$ARM_FILE" ] || break; sleep 0.25; done
    [ ! -e "$ARM_FILE" ] || { printf '{"ok":true,"cancelled":false,"deferred":true}\n'; return 0; }
    cancel_reverts
    printf '{"ok":true,"cancelled":true}\n'
}

# Caught first and printed once: a message of some command must not land inside the JSON.
main() {
    local action="${1:-status}"; shift || true
    local reply rc=0
    case "$action" in
        status)  reply="$(action_status "${1:-6969}")" || rc=$? ;;
        check)   reply="$(action_check)" || rc=$? ;;
        preview) reply="$(action_preview "$@")" || rc=$? ;;
        arm)     reply="$(action_arm "$@")" || rc=$? ;;
        confirm) reply="$(action_confirm "${1:-}")" || rc=$? ;;
        cancel)  reply="$(action_cancel)" || rc=$? ;;
        revert)  reply="$(action_revert "${1:-}")" || rc=$? ;;
        --help|-h|help)
            sed -n '2,22p' "$0"; exit 0 ;;
        *)
            reply="$(printf '{"ok":false,"error":%s}' "$(jstr "unknown action: $action")")"; rc=2 ;;
    esac
    printf '%s\n' "$reply"
    exit "$rc"
}

main "$@"
