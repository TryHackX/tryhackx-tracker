#!/bin/bash
# tracker-netlimit.sh: a limit on the packets that come in to the tracker's UDP port, for the panel.
#
# Everything is in a table of its own, `inet ottrack_in`, and in one file in /etc/nftables.d. Other rules are never changed. Every action
# prints one JSON object and exits with 0 when it worked; otherwise the object has "ok":false and "error".
#
#   tracker-netlimit.sh status [--brief]            what is loaded; --brief leaves out the limits found in other tables
#   tracker-netlimit.sh check                       whether this machine can do it at all
#   tracker-netlimit.sh monitor [port] [--dry-run]  counts the packets and drops none
#   tracker-netlimit.sh set <pps> [burst] [port] [--trusted=a,b] [--blocked=a,b] [--sets=<file>] [--dry-run]
#                                                   --sets: the panel's file of "allow|block|soft <cidr>" lines; without it the lists stay
#   tracker-netlimit.sh persist                     writes what is loaded to the file, for the next start of the machine
#   tracker-netlimit.sh off [--dry-run]             takes the table and the file away
#   tracker-netlimit.sh egress <pps> [--dry-run]    the rate of the budget for answers (`inet ottrack`), where that is loaded
#   tracker-netlimit.sh probe-start <tools/tuner.py> [--python P] --run|--dry-run [--steps N] [--dwell S] [--what W]
#   tracker-netlimit.sh janitor-heavy-start <tools/janitor.php>
#                                                   these two start a unit of its own, as the user who asks
#
# The web server's user may run it with any arguments, so nothing here trusts them:
#   www-data ALL=(root) NOPASSWD: /usr/local/sbin/tracker-netlimit.sh
# Root can set a rate that nothing from the panel goes over: a line max_pps=110000 in /etc/tracker-netlimit.conf.
#
# Stand-ins for the tests: NFT_BIN, NFT_DIR, NFT_CONF, NETLIMIT_CONF, NETLIMIT_SPOOL, SYSTEMD_RUN, SYSTEMCTL_BIN.
set -u
LC_ALL=C
export LC_ALL

VERSION=3

NFT="${NFT_BIN:-}"
[ -n "$NFT" ] || NFT="$(command -v nft 2>/dev/null || true)"
[ -n "$NFT" ] || for c in /usr/sbin/nft /sbin/nft /usr/bin/nft; do [ -x "$c" ] && NFT="$c" && break; done

NFT_DIR="${NFT_DIR:-/etc/nftables.d}"
NFT_CONF="${NFT_CONF:-/etc/nftables.conf}"
RULES_FILE="$NFT_DIR/ottrack-in.nft"
EGRESS_FILE="$NFT_DIR/ottrack.nft"
TABLE="ottrack_in"

PPS_MIN=1000
PPS_MAX=1000000
BURST_MIN=1
BURST_MAX=65535
tmp=""   # global: the trap needs it after the function has ended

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

is_uint() { case "${1-}" in ''|*[!0-9]*) return 1 ;; *) return 0 ;; esac; }
want_range() {  # want_range <value> <min> <max> <label>
    is_uint "$1" || fail "$4 must be a whole number (got '$1')"
    [ "$1" -ge "$2" ] && [ "$1" -le "$3" ] || fail "$4 must be between $2 and $3 (got $1)"
}

have_nft() { [ -n "$NFT" ] && [ -x "$NFT" ]; }
is_root()  { [ "$(id -u 2>/dev/null || echo 1)" = "0" ]; }

CONF_FILE="${NETLIMIT_CONF:-/etc/tracker-netlimit.conf}"
PPS_CAP="$( [ -f "$CONF_FILE" ] && sed -n 's/^[[:space:]]*max_pps[[:space:]]*=[[:space:]]*\([0-9]\{4,7\}\)[[:space:]]*$/\1/p' "$CONF_FILE" 2>/dev/null | tail -1 )"
[ -n "$PPS_CAP" ] && [ "$PPS_CAP" -ge "$PPS_MIN" ] && [ "$PPS_CAP" -le "$PPS_MAX" ] || PPS_CAP=0
under_cap() { [ "$PPS_CAP" = 0 ] || [ "$1" -le "$PPS_CAP" ] || fail "$1 packets/second is over $PPS_CAP, the most root allows in $CONF_FILE" 1; }

# One change at a time: the panel and the janitor may ask in the same second, and the later one has to win whole.
take_turn() {
    command -v flock >/dev/null 2>&1 && mkdir -p "$SETS_SPOOL_DIR" 2>/dev/null || return 0
    { exec 9>"$SETS_SPOOL_DIR/lock"; } 2>/dev/null || return 0
    flock -w 20 9 || fail "another change of the firewall is still being loaded; try again in a moment" 5
}

# `status` is asked every few seconds: one copy of what the readers below need, instead of nft for each of them. A change takes none, so
# it always sees what is loaded now.
ONE_COPY=no; COPY_TABLES=""; COPY_INPUT=""; COPY_OUTPUT=""
take_copy() {
    have_nft || return 0
    COPY_TABLES="$("$NFT" list tables 2>/dev/null)"
    ONE_COPY=yes
    if table_exists "$TABLE"; then COPY_INPUT="$("$NFT" list chain inet "$TABLE" input 2>/dev/null)"; fi
    if table_exists ottrack; then COPY_OUTPUT="$("$NFT" -a list chain inet ottrack output 2>/dev/null)"; fi
}
nft_tables() { if [ "$ONE_COPY" = yes ]; then printf '%s\n' "$COPY_TABLES"; else "$NFT" list tables 2>/dev/null; fi; }
nft_input()  { if [ "$ONE_COPY" = yes ]; then printf '%s\n' "$COPY_INPUT"; else "$NFT" list chain inet "$TABLE" input 2>/dev/null; fi; }
nft_output() { if [ "$ONE_COPY" = yes ]; then printf '%s\n' "$COPY_OUTPUT"; else "$NFT" -a list chain inet ottrack output 2>/dev/null; fi; }

# A line for each counter: name packets bytes.
read_counters() {
    have_nft || return 0
    [ "$ONE_COPY" = no ] || table_exists "$1" || return 0
    "$NFT" list counters table inet "$1" 2>/dev/null | awk '
        /^[[:space:]]*counter [A-Za-z0-9_]+ [{]/ { name = $2; next }
        name != "" && /packets/ { for (i = 1; i < NF; i++) { if ($i == "packets") p = $(i+1); if ($i == "bytes") b = $(i+1) }
                                  print name, p+0, b+0; name = "" }'
}

# One number out of the rules in force: of the first rule with <this> and without <that>, what stands after <the words>.
rule_number() {  # rule_number input|output <this> <that> <the words>
    have_nft || return 0
    "nft_$1" | awk -v yes="$2" -v no="$3" -v words="$4 " '
        index($0, yes) && (no == "" || !index($0, no)) && (at = index($0, words)) { split(substr($0, at + length(words)), a, "[ /]"); print a[1]; exit }'
}
# The budgets of the `soft` lists are limits as well, and match an address. The limit of everybody is the one without.
read_limit()        { rule_number input 'limit rate over' saddr 'rate over'; }
read_burst()        { rule_number input 'limit rate over' saddr burst; }
read_port()         { rule_number input 'udp dport != ' '' 'dport !='; }
read_egress_limit() { rule_number output 'limit rate over' '' 'rate over'; }

read_egress_handles() {
    have_nft || return 0
    nft_output | awk '
        /limit rate over/ { for (i = 1; i < NF; i++) if ($i == "handle") print $(i+1) }'
}

# The three rules that hold a rate, each replaced by its handle and all at once: the counters and the lists stay. Fails when the chain is
# not the one written here.
rate_swap() {  # rate_swap <pps> <burst> <soft_pps>
    "$NFT" -a list chain inet "$TABLE" input 2>/dev/null | awk -v t="$TABLE" -v pps="$1" -v burst="$2" -v soft="$3" '
        /limit rate over/ {
            h = ""; for (i = 1; i < NF; i++) if ($i == "handle") h = $(i+1)
            who = ""; rate = pps; to = "in_capped"
            if (/@soft4/) { who = "ip saddr @soft4 "; n4++ } else if (/@soft6/) { who = "ip6 saddr @soft6 "; n6++ } else n++
            if (who != "") { rate = soft; to = "in_softcap" }
            if (h == "") bad = 1
            line[++all] = "replace rule inet " t " input handle " h " " who "limit rate over " rate "/second burst " burst " packets counter name " to " drop"
        }
        END { if (bad || n != 1 || n4 != 1 || n6 != 1) exit 1; for (i = 1; i <= all; i++) print line[i] }'
}
# By the names alone: `nft list table` prints every address of the lists, seconds of work. -x: `ottrack` is the beginning of `ottrack_in`.
table_exists() {
    have_nft || return 1
    nft_tables | grep -qx "table inet $1"
}

# What was asked for last, from the first lines of the file: nft does not print a burst of 5, its default.
read_header() {  # read_header pps|burst|port|mode|cfg [file]
    local file="${2:-$RULES_FILE}"
    [ -r "$file" ] || return 0
    awk -v k="$1=" '/^# tracker-netlimit:/ { for (i = 1; i <= NF; i++) if (index($i, k) == 1) { print substr($i, length(k) + 1); exit } }' "$file"
}

# What was loaded besides the rate (config_fingerprint). It is the comment of the counting rule, so it tells of the firewall and not of the file.
read_fingerprint() {
    have_nft || return 0
    nft_input | sed -n 's/.*in_total"\{0,1\} comment "cfg:\([0-9a-z]*\)".*/\1/p' | head -1
}

# What the file says, not what is loaded.
read_egress_file_limit() {
    [ -r "$EGRESS_FILE" ] || return 0
    sed -n 's/.*limit rate over \([0-9]\{1,\}\)\/second.*/\1/p' "$EGRESS_FILE" | head -1
}

# Limits on this port in other tables, only to be shown. It prints the whole firewall, hence --brief.
read_manual_rules() {
    have_nft || return 0
    local port="$1" t
    for t in $(nft_tables | awk '{print $2 " " $3}' | tr ' ' '/' | grep -v "/$TABLE\$" | grep -v '/ottrack$'); do
        local fam="${t%%/*}" name="${t##*/}"
        "$NFT" -a list table "$fam" "$name" 2>/dev/null | awk -v fam="$fam" -v nm="$name" -v port="$port" '
            /^[[:space:]]*chain [A-Za-z0-9_.-]+ [{]/ { ch = $2 }
            /limit rate over/ && /dport/ && $0 ~ ("dport " port) {
                h = ""; for (i = 1; i < NF; i++) if ($i == "handle") h = $(i+1)
                line = $0; sub(/^[[:space:]]+/, "", line); sub(/[[:space:]]*#.*$/, "", line)
                print fam "\t" nm "\t" ch "\t" h "\t" line }'
    done
}

include_ok() {
    [ -r "$NFT_CONF" ] || return 1
    grep -Eq '^[[:space:]]*include[[:space:]]+"?'"$(printf '%s' "$NFT_DIR" | sed 's/[.[\*^$]/\\&/g')"'/' "$NFT_CONF"
}

# php-fpm runs with a read-only /etc, and so does everything it starts, root included. The janitor does not.
dir_writable() {
    [ -d "$NFT_DIR" ] || return 1
    local probe="$NFT_DIR/.wtest.$$"
    # In a subshell whose stderr is shut already, or the shell's own message would land inside the JSON.
    if ( : >"$probe" ) 2>/dev/null; then rm -f "$probe" 2>/dev/null; return 0; fi
    return 1
}

# Whether the file says what is loaded: only then does the limit survive a restart of the machine.
file_matches() {  # file_matches [file]
    local file="${1:-$RULES_FILE}"
    [ -f "$file" ] || return 1
    local live; live="$(read_mode)"
    [ "$live" = none ] && return 1
    local fmode; fmode="$(read_header mode "$file")"; [ -n "$fmode" ] || fmode=limit
    [ "$fmode" = "$live" ] || return 1
    local fport lport; fport="$(read_header port "$file")"; lport="$(read_port)"
    [ -n "$lport" ] && [ "$fport" = "$lport" ] || return 1
    [ "$(read_header cfg "$file")" = "$(read_fingerprint)" ] || return 1
    [ "$live" = count ] && return 0
    local fburst lburst
    [ "$(read_header pps "$file")" = "$(read_limit)" ] || return 1
    fburst="$(read_header burst "$file")"; lburst="$(read_burst)"; [ -n "$lburst" ] || lburst=5
    [ "$fburst" = "$lburst" ]
}

# All files of $NFT_DIR are loaded in one go, so half of one would leave the machine without a firewall: the new one is checked under another
# name first. 0: saved, 1: read-only here, the janitor does it, 2: failed.
put_file() {  # put_file <source> <target>
    local new="$2.new"
    if ! install -m 0644 "$1" "$new" 2>/dev/null; then
        rm -f "$new" 2>/dev/null
        dir_writable && return 2
        return 1
    fi
    if "$NFT" -c -f "$new" >/dev/null 2>&1 && mv -f "$new" "$2" 2>/dev/null; then return 0; fi
    rm -f "$new"
    return 2
}
PERSIST_HINT="this process cannot write $NFT_DIR (systemd ProtectSystem); the janitor saves it within a minute"

read_mode() {
    table_exists "$TABLE" || { printf 'none'; return 0; }
    if [ -n "$(read_limit)" ]; then printf 'limit'; else printf 'count'; fi
}

# TRUSTED is never limited. BLOCKED is always dropped: after the trusted ones, before every list.
TRUSTED4=""
TRUSTED6=""
BLOCKED4=""
BLOCKED6=""
TRUSTED_MAX=256

valid_v4() {  # a.b.c.d or a.b.c.d/0..32
    case "$1" in
        *[!0-9./]*) return 1 ;;
    esac
    local addr="${1%%/*}" bits="" o1 o2 o3 o4 rest
    case "$1" in */*) bits="${1##*/}" ;; esac
    if [ -n "$bits" ]; then
        case "$bits" in ''|*[!0-9]*) return 1 ;; esac
        [ "$bits" -le 32 ] || return 1
    fi
    IFS=. read -r o1 o2 o3 o4 rest <<EOF2
$addr
EOF2
    [ -z "$rest" ] || return 1
    for o in "$o1" "$o2" "$o3" "$o4"; do
        case "$o" in ''|*[!0-9]*) return 1 ;; esac
        [ "$o" -le 255 ] || return 1
    done
    return 0
}

valid_v6() {  # hex groups, ::, optional /0..128 -- deliberately permissive on shape, strict on charset
    case "$1" in
        *:*) : ;;
        *) return 1 ;;
    esac
    case "$1" in
        *[!0-9A-Fa-f:/]*) return 1 ;;
    esac
    local bits=""
    case "$1" in */*) bits="${1##*/}" ;; esac
    if [ -n "$bits" ]; then
        case "$bits" in ''|*[!0-9]*) return 1 ;; esac
        [ "$bits" -le 128 ] || return 1
    fi
    return 0
}

parse_blocked() {  # parse_blocked <comma-separated>
    local keep4="$TRUSTED4" keep6="$TRUSTED6"
    parse_trusted "$1"
    BLOCKED4="$TRUSTED4"; BLOCKED6="$TRUSTED6"
    TRUSTED4="$keep4"; TRUSTED6="$keep6"
}

# What is no address is left out with a word on stderr: one typing error must not leave the tracker without its limit.
parse_trusted() {  # parse_trusted <comma-separated>
    local raw="$1" item n=0
    TRUSTED4=""; TRUSTED6=""
    [ -n "$raw" ] || return 0
    local oldifs="$IFS"
    set -f
    IFS=','
    for item in $raw; do
        IFS="$oldifs"
        item="$(printf '%s' "$item" | tr -d '[:space:]')"
        [ -n "$item" ] || { IFS=','; continue; }
        n=$((n + 1))
        if [ "$n" -gt "$TRUSTED_MAX" ]; then
            echo "tracker-netlimit: more than $TRUSTED_MAX trusted addresses, ignoring the rest" >&2
            break
        fi
        if valid_v4 "$item"; then
            TRUSTED4="${TRUSTED4:+$TRUSTED4, }$item"
        elif valid_v6 "$item"; then
            TRUSTED6="${TRUSTED6:+$TRUSTED6, }$item"
        else
            echo "tracker-netlimit: ignoring trusted entry that is not an address: $item" >&2
        fi
        IFS=','
    done
    IFS="$oldifs"
    set +f
    return 0
}

# `persist` writes the rules from what is loaded, so the addresses have to come back from there.
read_trusted_live() {
    TRUSTED4=""; TRUSTED6=""; BLOCKED4=""; BLOCKED6=""
    have_nft || return 0
    local setname els
    for setname in trusted4 trusted6 denied4 denied6; do
        els="$("$NFT" list set inet "$TABLE" "$setname" 2>/dev/null | tr -d '\n' \
               | sed -n 's/.*elements[[:space:]]*=[[:space:]]*{\([^}]*\)}.*/\1/p' | tr -d ' ')"
        [ -n "$els" ] || continue
        els="$(printf '%s' "$els" | sed 's/,/, /g')"
        case "$setname" in
            trusted4) TRUSTED4="$els" ;;
            trusted6) TRUSTED6="$els" ;;
            denied4)  BLOCKED4="$els" ;;
            denied6)  BLOCKED6="$els" ;;
        esac
    done
}

# The lists are too long for arguments, so they come as a file. `persist` needs them again and reads the copy kept here, not nft.
SETS_SPOOL_DIR="${NETLIMIT_SPOOL:-/var/lib/tracker-netlimit}"
SETS_SPOOL="$SETS_SPOOL_DIR/sets.txt"
RULES_SPOOL="$SETS_SPOOL_DIR/ottrack-in.nft"   # the rules as they were loaded last
LIST_MAX=300000   # addresses in all the lists together
setdir=""   # the lists as nft wants them, one file each

# In one run of awk: a shell function for each of the thousands of lines would take minutes.
parse_sets() {  # parse_sets <file>
    local src="${1:-}" f
    setdir="$(mktemp -d "${TMPDIR:-/tmp}/otnl-sets.XXXXXX")" || fail "cannot create a temporary directory"
    for f in allow4 allow6 block4 block6 soft4 soft6 accepted; do : > "$setdir/$f"; done
    [ -n "$src" ] && [ -f "$src" ] || return 0
    awk -v dir="$setdir" -v max="$LIST_MAX" '
        function ok4(a,   p, i, bits, n) {
            if (a !~ /^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+(\/[0-9]+)?$/) return 0
            if (index(a, "/")) {
                bits = substr(a, index(a, "/") + 1) + 0
                if (bits > 32) return 0
                a = substr(a, 1, index(a, "/") - 1)
            }
            n = split(a, p, ".")
            if (n != 4) return 0
            for (i = 1; i <= 4; i++) { if (p[i] == "" || p[i] + 0 > 255) return 0 }
            return 1
        }
        function ok6(a,   bits) {
            if (a !~ /:/) return 0
            if (a ~ /[^0-9A-Fa-f:\/]/) return 0
            if (index(a, "/")) { bits = substr(a, index(a, "/") + 1) + 0; if (bits > 128) return 0 }
            return 1
        }
        function put(name, item) {
            f = dir "/" name
            printf "%s%s", (c[name]++ ? ", " : ""), item >> f
            print kind " " item >> (dir "/accepted")
        }
        { sub(/\r$/, "") }
        NF < 2 { next }
        {
            if (total++ >= max) { over = 1; exit }
            kind = $1; item = $2
            if      (ok4(item)) fam = "4"
            else if (ok6(item)) fam = "6"
            else { bad++; next }
            if      (kind == "allow") put("allow" fam, item)
            else if (kind == "block") put("block" fam, item)
            else if (kind == "soft")  put("soft"  fam, item)
            else bad++
        }
        END {
            if (bad)  printf "tracker-netlimit: dropped %d list entries that were not addresses\n", bad > "/dev/stderr"
            if (over) printf "tracker-netlimit: more than %d list entries, ignoring the rest\n", max > "/dev/stderr"
        }
    ' "$src"
    return 0
}

# The panel's own file and nothing else: root reads it, and what it reads can be seen by whoever asked.
own_sets_file() {  # own_sets_file <file>
    local real
    [ -f "$1" ] && [ ! -L "$1" ] || return 1
    real="$(realpath -e -- "$1" 2>/dev/null)" || return 1
    case "$real" in */config/net_sets.txt) ;; *) return 1 ;; esac
    [ -z "${SUDO_UID:-}" ] || [ "$(stat -c %u -- "$real" 2>/dev/null)" = "$SUDO_UID" ]
}

count_set() { [ -s "$setdir/$1" ] && awk -v RS=", " 'END { print NR }' "$setdir/$1" || echo 0; }   # nft would print every element

emit_set() {  # emit_set <name> <nft type> <file>
    printf "    set %s { type %s; flags interval; auto-merge;" "$1" "$2"
    if [ -s "$3" ]; then printf " elements = { "; cat "$3"; printf " };"; fi
    printf " }\n"
}

render_list_sets() {
    emit_set allow4 ipv4_addr "$setdir/allow4"
    emit_set allow6 ipv6_addr "$setdir/allow6"
    emit_set block4 ipv4_addr "$setdir/block4"
    emit_set block6 ipv6_addr "$setdir/block6"
    emit_set soft4  ipv4_addr "$setdir/soft4"
    emit_set soft6  ipv6_addr "$setdir/soft6"
}

# Rules know nothing of each other, so "only under pressure" is a budget of its own, a fifth of the main one: the `soft` sources reach
# theirs first.
render_list_rules() {  # render_list_rules <soft_pps> <burst>
    printf "        ip  saddr @allow4 counter name in_passed accept\n"
    printf "        ip6 saddr @allow6 counter name in_passed accept\n"
    printf "        ip  saddr @block4 counter name in_blocked drop\n"
    printf "        ip6 saddr @block6 counter name in_blocked drop\n"
    printf "        ip  saddr @soft4 limit rate over %s/second burst %s packets counter name in_softcap drop\n" "$1" "$2"
    printf "        ip6 saddr @soft6 limit rate over %s/second burst %s packets counter name in_softcap drop\n" "$1" "$2"
}

# Everything but the rate, each list under its own name, so that an address moved from one to another is a change.
config_fingerprint() {
    local f
    {
        for f in allow4 allow6 block4 block6 soft4 soft6; do printf '%s:' "$f"; cat "$setdir/$f" 2>/dev/null; echo; done
        printf 'rules:%s\ntrusted:%s\nblocked:%s\n' "$VERSION" "$(in_order "$TRUSTED4,$TRUSTED6")" "$(in_order "$BLOCKED4,$BLOCKED6")"
    } | sha256sum | cut -c1-16
}
in_order() { printf '%s' "$1" | tr ',' '\n' | tr -d ' ' | grep . | sort -u | tr '\n' ','; }

render_trusted_sets() {
    printf '    set trusted4 { type ipv4_addr; flags interval; auto-merge;%s }\n' \
        "$([ -n "$TRUSTED4" ] && printf ' elements = { %s };' "$TRUSTED4")"
    printf '    set trusted6 { type ipv6_addr; flags interval; auto-merge;%s }\n' \
        "$([ -n "$TRUSTED6" ] && printf ' elements = { %s };' "$TRUSTED6")"
    printf '    set denied4 { type ipv4_addr; flags interval; auto-merge;%s }\n' \
        "$([ -n "$BLOCKED4" ] && printf ' elements = { %s };' "$BLOCKED4")"
    printf '    set denied6 { type ipv6_addr; flags interval; auto-merge;%s }\n' \
        "$([ -n "$BLOCKED6" ] && printf ' elements = { %s };' "$BLOCKED6")"
}

render_trusted_rules() {
    # After the counter of what arrives, so that they are in the numbers.
    printf '        ip  saddr @trusted4 counter name in_passed accept\n'
    printf '        ip6 saddr @trusted6 counter name in_passed accept\n'
    printf '        ip  saddr @denied4 counter name in_blocked drop\n'
    printf '        ip6 saddr @denied6 counter name in_blocked drop\n'
}

# One transaction, like the one below: made if missing, deleted, made again. The port is never without its rules.
render_monitor() {  # render_monitor <port>
    cat <<EOF
#!/usr/sbin/nft -f
# $RULES_FILE — generated by tracker-netlimit.sh, do not edit by hand.
# COUNTING ONLY: this ruleset contains no drop rule and cannot discard a packet. It exists so the
# panel can measure the arrival rate on the tracker's UDP port before anyone picks a limit.
# tracker-netlimit: pps=0 burst=0 port=$1 mode=count cfg=count generated=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
# Undo: tracker-netlimit.sh off   (or: nft delete table inet $TABLE && rm $RULES_FILE)
table inet $TABLE {}
delete table inet $TABLE
table inet $TABLE {
    counter in_total  {}
    counter in_passed {}
    counter in_capped {}
    chain input {
        type filter hook input priority filter - 5; policy accept;
        meta l4proto != udp accept
        udp dport != $1 accept
        # What this machine asks its own tracker (the panel's check that it answers) is neither limited nor counted.
        iifname "lo" accept
        counter name in_total comment "cfg:count"
        counter name in_passed
    }
}
EOF
}

render() {  # render <pps> <burst> <port> <soft_pps> <fingerprint>
    cat <<EOF
#!/usr/sbin/nft -f
# $RULES_FILE — generated by tracker-netlimit.sh, do not edit by hand.
# Inbound rate limit for the tracker's UDP port: packets over the budget are dropped BEFORE
# opentracker sees them. Own table, own file — nothing else in the ruleset is touched.
# tracker-netlimit: pps=$1 burst=$2 port=$3 soft=$4 cfg=$5 generated=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
# Undo: tracker-netlimit.sh off   (or: nft delete table inet $TABLE && rm $RULES_FILE)
table inet $TABLE {}
delete table inet $TABLE
table inet $TABLE {
    counter in_total   {}
    counter in_passed  {}
    counter in_capped  {}
    counter in_blocked {}
    counter in_softcap {}
$(render_trusted_sets)
$(render_list_sets)
    chain input {
        type filter hook input priority filter - 5; policy accept;
        # Only the tracker's UDP port is in scope. Both guards are required: on a non-UDP packet the
        # \`udp dport\` match simply fails, so without the l4proto line TCP would fall through to the
        # budget below and get dropped.
        meta l4proto != udp accept
        udp dport != $3 accept
        # What this machine asks its own tracker (the panel's check that it answers) is neither limited nor counted.
        iifname "lo" accept
        counter name in_total comment "cfg:$5"
$(render_trusted_rules)
$(render_list_rules "$4" "$2")
        limit rate over $1/second burst $2 packets counter name in_capped drop
        counter name in_passed
    }
}
EOF
}

emit_status() {
    local brief="${1-}"
    local port limit burst tbl
    take_copy
    tbl=no; table_exists "$TABLE" && tbl=yes
    limit="$(read_limit)"; burst="$(read_burst)"; port="$(read_port)"
    [ -n "$limit" ] || limit="$(read_header pps)"
    [ -n "$burst" ] || burst="$(read_header burst)"
    [ -n "$port" ]  || port="$(read_header port)"
    # Printed as numbers, and the file may have been edited by hand.
    is_uint "$limit" || limit=0
    is_uint "$burst" || burst=0
    is_uint "$port"  || port=6969

    printf '{"ok":true'
    printf ',"nft":%s' "$(have_nft && echo true || echo false)"
    printf ',"nft_path":%s' "$(jstr "$NFT")"
    printf ',"root":%s' "$(is_root && echo true || echo false)"
    printf ',"table":%s' "$([ "$tbl" = yes ] && echo true || echo false)"
    printf ',"file":%s' "$([ -f "$RULES_FILE" ] && echo true || echo false)"
    printf ',"file_path":%s' "$(jstr "$RULES_FILE")"
    printf ',"persistent":%s' "$([ -f "$RULES_FILE" ] && include_ok && file_matches && echo true || echo false)"
    printf ',"file_present":%s' "$([ -f "$RULES_FILE" ] && echo true || echo false)"
    printf ',"file_matches":%s' "$(file_matches && echo true || echo false)"
    printf ',"file_mode":%s' "$(jstr "$(fm="$(read_header mode)"; [ -f "$RULES_FILE" ] && { [ -n "$fm" ] && printf '%s' "$fm" || printf 'limit'; })")"
    printf ',"file_pps":%s' "$(fp="$(read_header pps)"; is_uint "$fp" && printf '%s' "$fp" || printf '0')"
    printf ',"dir_writable":%s' "$(dir_writable && echo true || echo false)"
    printf ',"include_ok":%s' "$(include_ok && echo true || echo false)"
    printf ',"mode":%s' "$(jstr "$(read_mode)")"
    printf ',"pps":%s' "$limit"
    printf ',"burst":%s' "$burst"
    printf ',"port":%s' "$port"
    printf ',"version":%s,"cfg":%s,"cap":%s' "$VERSION" "$(jstr "$(read_fingerprint)")" "$PPS_CAP"

    printf ',"counters":{'
    local first=1
    while read -r n p b; do
        [ -n "$n" ] || continue
        [ $first -eq 1 ] || printf ','
        first=0
        printf '%s:{"packets":%s,"bytes":%s}' "$(jstr "$n")" "$p" "$b"
    done <<EOF
$(read_counters "$TABLE")
EOF
    printf '}'

    local elimit erules; elimit="$(read_egress_limit)"; is_uint "$elimit" || elimit=0
    erules="$(read_egress_handles | grep -c .)"
    local egfile; egfile="$(read_egress_file_limit)"; is_uint "$egfile" || egfile=0
    printf ',"egress":{"rules":%s,"table":%s,"pps":%s,"file":%s,"file_pps":%s,"file_matches":%s,"counters":{' "$erules" \
        "$(table_exists ottrack && echo true || echo false)" \
        "$elimit" \
        "$([ -f "$EGRESS_FILE" ] && echo true || echo false)" \
        "$egfile" \
        "$([ "$egfile" = "$elimit" ] && [ "$elimit" != 0 ] && echo true || echo false)"
    first=1
    while read -r n p b; do
        [ -n "$n" ] || continue
        [ $first -eq 1 ] || printf ','
        first=0
        printf '%s:{"packets":%s,"bytes":%s}' "$(jstr "$n")" "$p" "$b"
    done <<EOF
$(read_counters ottrack)
EOF
    printf '}}'

    if [ "$brief" = "--brief" ]; then
        printf ',"brief":true'
    else
        printf ',"brief":false,"manual_rules":['
        first=1
        while IFS="$(printf '\t')" read -r fam nm ch h line; do
            [ -n "${fam:-}" ] || continue
            [ $first -eq 1 ] || printf ','
            first=0
            printf '{"family":%s,"table":%s,"chain":%s,"handle":%s,"rule":%s,"undo":%s}' \
                "$(jstr "$fam")" "$(jstr "$nm")" "$(jstr "$ch")" "$(jstr "$h")" "$(jstr "$line")" \
                "$(jstr "nft delete rule $fam $nm $ch handle $h")"
        done <<EOF
$(read_manual_rules "$port")
EOF
        printf ']'
    fi
    printf ',"ts":%s}\n' "$(date +%s)"
}

emit_check() {
    local errs="" hints=""
    have_nft || { errs="nftables (nft) was not found on this machine."; hints="Install it: sudo apt install nftables"; }
    if have_nft && ! is_root; then
        errs="${errs:+$errs | }This helper must run as root (nft needs it)."
        hints="${hints:+$hints | }Call it through sudo: sudo -n $0 status"
    fi
    if have_nft && is_root; then
        [ -d "$NFT_DIR" ] || { errs="${errs:+$errs | }$NFT_DIR does not exist."; hints="${hints:+$hints | }sudo install -d -m 0755 $NFT_DIR"; }
        include_ok || { errs="${errs:+$errs | }$NFT_CONF does not include $NFT_DIR — the limit would be lost on reboot."
                        hints="${hints:+$hints | }Append one line to $NFT_CONF:  include \"$NFT_DIR/*.nft\""; }
        dir_writable || hints="${hints:+$hints | }$NFT_DIR is read-only for this process (systemd ProtectSystem), so rules applied from the panel are written by the janitor instead, within a minute. To make it immediate: sudo systemctl edit php-fpm, add ReadWritePaths=-$NFT_DIR"
    fi
    printf '{"ok":%s,"nft":%s,"nft_path":%s,"root":%s,"dir":%s,"dir_writable":%s,"include_ok":%s,"conf":%s,"error":%s,"hint":%s}\n' \
        "$([ -z "$errs" ] && echo true || echo false)" \
        "$(have_nft && echo true || echo false)" "$(jstr "$NFT")" \
        "$(is_root && echo true || echo false)" \
        "$([ -d "$NFT_DIR" ] && echo true || echo false)" \
        "$(dir_writable && echo true || echo false)" \
        "$(include_ok && echo true || echo false)" "$(jstr "$NFT_CONF")" \
        "$(jstr "$errs")" "$(jstr "$hints")"
    [ -z "$errs" ]
}

keep_copy() {  # keep_copy <file> <spool>
    mkdir -p "$SETS_SPOOL_DIR" 2>/dev/null || return 0
    ( umask 077; cat "$1" > "$2.new" ) 2>/dev/null && mv -f "$2.new" "$2" 2>/dev/null || true
}

action_set() {
    local pps="${1-}" burst="${2-100}" port="${3-6969}" dry="" trusted="" blocked="" sets="" sets_given=0
    local a
    for a in "${4-}" "${5-}" "${6-}" "${7-}"; do
        case "$a" in
            --dry-run)   dry="--dry-run" ;;
            --trusted=*) trusted="${a#--trusted=}" ;;
            --blocked=*) blocked="${a#--blocked=}" ;;
            --sets=*)    sets="${a#--sets=}"; sets_given=1 ;;
            "")          : ;;
            *) fail "unknown option '$a' — use --dry-run, --trusted=, --blocked= and/or --sets=<file>" 1 ;;
        esac
    done
    want_range "$pps"   "$PPS_MIN"   "$PPS_MAX"   "Rate (packets/second)"
    want_range "$burst" "$BURST_MIN" "$BURST_MAX" "Burst (packets)"
    want_range "$port"  1            65535        "Port"
    under_cap "$pps"
    have_nft || fail "nftables (nft) is not installed — cannot apply a rate limit."
    [ "$dry" = "--dry-run" ] || take_turn
    parse_trusted "$trusted"
    parse_blocked "$blocked"
    # A change of the rate alone must not drop the lists. An empty file clears them.
    [ "$sets_given" = 1 ] || sets="$SETS_SPOOL"
    [ "$sets_given" != 1 ] || own_sets_file "$sets" || fail "--sets takes only the panel's own config/net_sets.txt, a plain file that belongs to the user who asks" 1
    parse_sets "$sets"
    local soft_pps=$((pps / 5)); [ "$soft_pps" -lt 100 ] && soft_pps=100

    tmp="$(mktemp "${TMPDIR:-/tmp}/ottrack-in.XXXXXX")" || fail "cannot create a temporary file"
    trap 'rm -f "${tmp:-}" ; [ -n "${setdir:-}" ] && rm -rf "$setdir"' EXIT
    local cfg; cfg="$(config_fingerprint)"
    render "$pps" "$burst" "$port" "$soft_pps" "$cfg" >"$tmp"

    local chk; chk="$("$NFT" -c -f "$tmp" 2>&1)" || fail "nft rejected the generated ruleset: $chk" 3

    if [ "$dry" = "--dry-run" ]; then
        printf '{"ok":true,"dry_run":true,"pps":%s,"burst":%s,"port":%s,"soft_pps":%s,"trusted":%s,"blocked":%s,"lists":{"allow4":%s,"allow6":%s,"block4":%s,"block6":%s,"soft4":%s,"soft6":%s},"file":%s,"ruleset":%s}\n' \
            "$pps" "$burst" "$port" "$soft_pps" \
            "$(jstr "$TRUSTED4$([ -n "$TRUSTED4" ] && [ -n "$TRUSTED6" ] && printf ', ')$TRUSTED6")" \
            "$(jstr "$BLOCKED4$([ -n "$BLOCKED4" ] && [ -n "$BLOCKED6" ] && printf ', ')$BLOCKED6")" \
            "$(count_set allow4)" "$(count_set allow6)" "$(count_set block4)" \
            "$(count_set block6)" "$(count_set soft4)" "$(count_set soft6)" \
            "$(jstr "$RULES_FILE")" "$(jstr "$(cat "$tmp")")"
        return 0
    fi

    is_root || fail "must run as root to change the firewall"
    [ -d "$NFT_DIR" ] || mkdir -p "$NFT_DIR" || fail "cannot create $NFT_DIR"

    # Only the rate changes: made anew, the table would count from zero and leave a hole in the chart.
    local mode=reload out swap
    if [ "$(read_fingerprint)" = "$cfg" ] && [ "$(read_mode)" = limit ] && [ "$(read_port)" = "$port" ] && swap="$(rate_swap "$pps" "$burst" "$soft_pps")"; then
        ! printf '%s\n' "$swap" | "$NFT" -f - >/dev/null 2>&1 || mode=replace
    fi
    if [ "$mode" = reload ]; then
        out="$("$NFT" -f "$tmp" 2>&1)" || fail "nft failed to load the ruleset: $out" 3
    fi
    # After the load: what nft has refused must not come back at the next start.
    [ "$sets_given" != 1 ] || keep_copy "$setdir/accepted" "$SETS_SPOOL"
    keep_copy "$tmp" "$RULES_SPOOL"

    local rc=0; put_file "$tmp" "$RULES_FILE" || rc=$?
    [ "$rc" = 2 ] && fail "ruleset is live but could not be saved to $RULES_FILE (it will be lost on reboot)" 4

    printf '{"ok":true,"applied":true,"mode":%s,"pps":%s,"burst":%s,"port":%s,"lists":{"allow4":%s,"allow6":%s,"block4":%s,"block6":%s,"soft4":%s,"soft6":%s},"file":%s,"saved":%s,"persist_deferred":%s,"persist_hint":%s,"persistent":%s}\n' \
        "$(jstr "$mode")" "$pps" "$burst" "$port" \
        "$(count_set allow4)" "$(count_set allow6)" "$(count_set block4)" \
        "$(count_set block6)" "$(count_set soft4)" "$(count_set soft6)" "$(jstr "$RULES_FILE")" \
        "$([ "$rc" = 0 ] && echo true || echo false)" "$([ "$rc" = 1 ] && echo true || echo false)" \
        "$(jstr "$([ "$rc" = 1 ] && printf '%s' "$PERSIST_HINT")")" \
        "$([ "$rc" = 0 ] && include_ok && echo true || echo false)"
}

action_monitor() {
    local port="${1-6969}" dry="${2-}"
    [ "$port" = "--dry-run" ] && { dry=--dry-run; port=6969; }
    want_range "$port" 1 65535 "Port"
    have_nft || fail "nftables (nft) is not installed — cannot count packets."
    [ "$dry" = "--dry-run" ] || take_turn

    tmp="$(mktemp "${TMPDIR:-/tmp}/ottrack-in.XXXXXX")" || fail "cannot create a temporary file"
    trap 'rm -f "${tmp:-}"' EXIT
    render_monitor "$port" >"$tmp"
    local chk; chk="$("$NFT" -c -f "$tmp" 2>&1)" || fail "nft rejected the generated ruleset: $chk" 3

    if [ "$dry" = "--dry-run" ]; then
        printf '{"ok":true,"dry_run":true,"mode":"count","port":%s,"file":%s,"ruleset":%s}\n' \
            "$port" "$(jstr "$RULES_FILE")" "$(jstr "$(cat "$tmp")")"
        return 0
    fi
    is_root || fail "must run as root to change the firewall"
    [ -d "$NFT_DIR" ] || mkdir -p "$NFT_DIR" || fail "cannot create $NFT_DIR"
    local out; out="$("$NFT" -f "$tmp" 2>&1)" || fail "nft failed to load the ruleset: $out" 3
    keep_copy "$tmp" "$RULES_SPOOL"
    local rc=0; put_file "$tmp" "$RULES_FILE" || rc=$?
    [ "$rc" = 2 ] && fail "ruleset is live but could not be saved to $RULES_FILE (it will be lost on reboot)" 4

    printf '{"ok":true,"applied":true,"mode":"count","port":%s,"file":%s,"saved":%s,"persist_deferred":%s,"persist_hint":%s,"persistent":%s}\n' \
        "$port" "$(jstr "$RULES_FILE")" \
        "$([ "$rc" = 0 ] && echo true || echo false)" "$([ "$rc" = 1 ] && echo true || echo false)" \
        "$(jstr "$([ "$rc" = 1 ] && printf '%s' "$PERSIST_HINT")")" \
        "$([ "$rc" = 0 ] && include_ok && echo true || echo false)"
}

# 0: saved, 1: read-only here, 2: failed or nothing to edit.
save_egress_file() {  # save_egress_file <pps>
    [ -f "$EGRESS_FILE" ] || return 2
    local tmpf
    tmpf="$(mktemp "${TMPDIR:-/tmp}/ottrack-eg.XXXXXX")" || return 2
    sed -E "s#(limit rate over )[0-9]+(/second)#\\1$1\\2#" "$EGRESS_FILE" >"$tmpf" || { rm -f "$tmpf"; return 2; }
    local rc=0; put_file "$tmpf" "$EGRESS_FILE" || rc=$?
    rm -f "$tmpf"
    return $rc
}

# For a change made where /etc is read-only. Does nothing when the files match.
action_persist() {
    have_nft || fail "nftables (nft) is not installed."
    take_turn
    local egl egf egfixed=false
    egl="$(read_egress_limit)"; egf="$(read_egress_file_limit)"
    if is_uint "$egl" && [ "$egl" != "$egf" ] && is_root; then
        save_egress_file "$egl" && egfixed=true
    fi
    table_exists "$TABLE" || { printf '{"ok":true,"saved":%s,"egress_saved":%s,"reason":"no table is loaded"}\n' "$egfixed" "$egfixed"; return 0; }
    if file_matches; then printf '{"ok":true,"saved":%s,"egress_saved":%s,"in_sync":true}\n' "$egfixed" "$egfixed"; return 0; fi
    is_root || fail "must run as root to save the ruleset"
    [ -d "$NFT_DIR" ] || mkdir -p "$NFT_DIR" || fail "cannot create $NFT_DIR"

    local m port from="$RULES_SPOOL"; m="$(read_mode)"; port="$(read_port)"; is_uint "$port" || port=6969
    # The copy kept at the load is the very text; without it the rules are written from what can be read back.
    if ! file_matches "$RULES_SPOOL"; then
        tmp="$(mktemp "${TMPDIR:-/tmp}/ottrack-in.XXXXXX")" || fail "cannot create a temporary file"
        trap 'rm -f "${tmp:-}" ; [ -n "${setdir:-}" ] && rm -rf "$setdir"' EXIT
        from="$tmp"
        if [ "$m" = count ]; then
            render_monitor "$port" >"$tmp"
        else
            local pps burst; pps="$(read_limit)"; burst="$(read_burst)"; [ -n "$burst" ] || burst=5
            is_uint "$pps" || fail "cannot read the live limit back from the ruleset"
            read_trusted_live
            parse_sets "$SETS_SPOOL"
            local soft_pps=$((pps / 5)); [ "$soft_pps" -lt 100 ] && soft_pps=100
            render "$pps" "$burst" "$port" "$soft_pps" "$(read_fingerprint)" >"$tmp"
        fi
    fi
    local eglive egfile
    eglive="$(read_egress_limit)"; egfile="$(read_egress_file_limit)"
    if is_uint "$eglive" && [ "$eglive" != "$egfile" ]; then save_egress_file "$eglive" || true; fi

    local rc=0; put_file "$from" "$RULES_FILE" || rc=$?
    [ "$rc" = 0 ] || fail "could not save $RULES_FILE — $([ "$rc" = 1 ] && printf '%s' "$PERSIST_HINT" || printf 'the write failed')" 4

    printf '{"ok":true,"saved":true,"mode":%s,"file":%s,"persistent":%s}\n' \
        "$(jstr "$m")" "$(jstr "$RULES_FILE")" "$(include_ok && echo true || echo false)"
}

action_off() {
    local dry="${1-}"
    have_nft || fail "nftables (nft) is not installed."
    if [ "$dry" = "--dry-run" ]; then
        printf '{"ok":true,"dry_run":true,"would_delete_table":%s,"would_delete_file":%s}\n' \
            "$(table_exists "$TABLE" && echo true || echo false)" \
            "$([ -f "$RULES_FILE" ] && echo true || echo false)"
        return 0
    fi
    is_root || fail "must run as root to change the firewall"
    take_turn
    rm -f "$RULES_SPOOL" 2>/dev/null || true
    local removed=false deleted=false
    if table_exists "$TABLE"; then
        "$NFT" delete table inet "$TABLE" 2>/dev/null && deleted=true || fail "could not delete table inet $TABLE" 3
    fi
    # The limit is off by now: what can still fail is keeping it off after a restart.
    local unpersist_deferred=false
    if [ -f "$RULES_FILE" ]; then
        if rm -f "$RULES_FILE" 2>/dev/null; then
            removed=true
        elif dir_writable; then
            fail "the table was deleted but $RULES_FILE could not be removed — the limit will come back at the next reboot" 4
        else
            unpersist_deferred=true
        fi
    fi
    printf '{"ok":true,"table_deleted":%s,"file_removed":%s,"unpersist_deferred":%s}\n' \
        "$deleted" "$removed" "$unpersist_deferred"
}

# By the handle of the rule: loaded again, the file would forget every client the budget knows.
action_egress() {
    local pps="${1-}" dry="${2-}"
    want_range "$pps" "$PPS_MIN" "$PPS_MAX" "Egress rate (packets/second)"
    have_nft || fail "nftables (nft) is not installed."
    table_exists ottrack || fail "the egress budget (table inet ottrack) is not loaded — install tools/opentracker/egress-budget/ottrack.nft first"

    [ "$dry" = "--dry-run" ] || take_turn
    local handle
    handle="$(read_egress_handles)"
    case "$handle" in
        '') fail "could not find the rate-limit rule in table inet ottrack, chain output" ;;
        *[!0-9]*) fail "the outbound budget is loaded more than once, so the lower rate counts whatever is set here. Load it afresh as root: sudo nft delete table inet ottrack && sudo nft -f $EGRESS_FILE" 4 ;;
    esac

    if [ "$dry" = "--dry-run" ]; then
        printf '{"ok":true,"dry_run":true,"pps":%s,"handle":%s}\n' "$pps" "$handle"
        return 0
    fi
    is_root || fail "must run as root to change the firewall"
    local out
    out="$("$NFT" replace rule inet ottrack output handle "$handle" limit rate over "$pps"/second counter name capped drop 2>&1)" \
        || fail "nft replace failed: $out" 3
    local rc=0
    save_egress_file "$pps" || rc=$?
    printf '{"ok":true,"applied":true,"pps":%s,"handle":%s,"file_updated":%s,"persist_deferred":%s,"persist_hint":%s}\n' \
        "$pps" "$handle" "$([ "$rc" = 0 ] && echo true || echo false)" \
        "$([ "$rc" = 1 ] && echo true || echo false)" \
        "$(jstr "$([ "$rc" = 1 ] && printf '%s' "$PERSIST_HINT")")"
}

# The janitor is a oneshot unit: whatever it starts itself, systemd ends together with it. A unit of its own lives on. It runs as the one who
# asks, never as root.
PROBE_UNIT="tracker-probe"
HEAVY_UNIT="tracker-janitor-heavy"
SYSTEMD_RUN="${SYSTEMD_RUN:-systemd-run}"
SYSTEMCTL_BIN="${SYSTEMCTL_BIN:-systemctl}"

# Started outside the web server's sandbox, so it has to be code the caller could not have written.
not_the_callers() {  # not_the_callers <file>...
    local f
    [ -n "${SUDO_UID:-}" ] && [ "$SUDO_UID" != 0 ] || return 0
    for f in "$@"; do
        f="$(realpath -e -- "$f" 2>/dev/null)" || return 1
        [ "$(stat -c %u -- "$f" 2>/dev/null)" != "$SUDO_UID" ] && [ "$(stat -c %u -- "$(dirname -- "$f")" 2>/dev/null)" != "$SUDO_UID" ] || return 1
    done
}
NOT_YOURS="belongs to the user who asks for it, so it is not started outside the web server's limits. Give the site's code to another account: sudo chown -R root:root tools"

action_probe_start() {
    local script="${1-}"; shift || true
    [ -n "$script" ] || fail "probe-start needs the path of tools/tuner.py"
    case "$script" in
        /*/tools/tuner.py) ;;
        *) fail "probe-start only starts an absolute path ending in /tools/tuner.py (got '$script')" ;;
    esac
    [ -f "$script" ] || fail "the probe script does not exist: $script"
    local python="python3" mode="" steps="" dwell="" what="" a
    while [ $# -gt 0 ]; do
        a="$1"; shift
        case "$a" in
            --python)  python="${1-}"; shift || true ;;
            --run|--dry-run) [ -z "$mode" ] || fail "probe-start: --run or --dry-run, not both"; mode="$a" ;;
            --steps)   want_range "${1-}" 2 12 "steps"; steps="$1"; shift ;;
            --dwell)   want_range "${1-}" 30 1800 "dwell"; dwell="$1"; shift ;;
            --what)    case "${1-}" in inbound|outbound|both) what="$1" ;;
                           *) fail "probe-start: --what must be inbound, outbound or both" ;; esac; shift ;;
            *) fail "probe-start: unknown argument '$a'" ;;
        esac
    done
    [ -n "$mode" ] || fail "probe-start needs --run or --dry-run"
    case "$python" in ''|*[!A-Za-z0-9_./-]*) fail "probe-start: the interpreter path contains characters this will not execute" ;; esac
    local pybin
    pybin="$(command -v "$python" 2>/dev/null || true)"
    [ -n "$pybin" ] || fail "probe-start: interpreter not found: $python"
    not_the_callers "$script" "$pybin" || fail "probe-start: $script or $pybin $NOT_YOURS"

    # Never root: a state file of root's is one the panel cannot write any more.
    local uid="${SUDO_UID:-0}" gid="${SUDO_GID:-0}" cfgdir
    cfgdir="$(dirname "$(dirname "$script")")/config"
    if [ "$uid" = "0" ]; then
        uid="$(stat -c %u "$cfgdir" 2>/dev/null || echo 0)"
        gid="$(stat -c %g "$cfgdir" 2>/dev/null || echo 0)"
    fi
    is_uint "$uid" && is_uint "$gid" || fail "probe-start: could not work out which user to run the probe as"
    [ "$uid" != "0" ] || fail "probe-start: refusing to run the probe as root — its state file belongs to the web user"

    if ! command -v "$SYSTEMD_RUN" >/dev/null 2>&1; then
        printf '{"ok":false,"no_systemd":true,"error":%s}\n' \
            "$(jstr "systemd-run is not available here, so the probe cannot be started as its own unit")"
        exit 6
    fi
    local st
    st="$("$SYSTEMCTL_BIN" is-active "$PROBE_UNIT.service" 2>/dev/null || true)"
    case "$st" in
        active|activating|deactivating|reloading)
            fail "a probe is already running as $PROBE_UNIT.service — stop it from the panel, or: systemctl stop $PROBE_UNIT" 5 ;;
    esac
    # For a systemd too old for --collect.
    "$SYSTEMCTL_BIN" reset-failed "$PROBE_UNIT.service" >/dev/null 2>&1 || true

    local -a args
    args=("$pybin" "$script" "$mode")
    [ -z "$steps" ] || args+=(--steps "$steps")
    [ -z "$dwell" ] || args+=(--dwell "$dwell")
    [ -z "$what" ]  || args+=(--what "$what")
    local out
    out="$("$SYSTEMD_RUN" --quiet --collect --unit="$PROBE_UNIT" \
            --description="Tracker stability probe (started by the panel's janitor)" \
            --uid="$uid" --gid="$gid" --property=Nice=10 \
            -- "${args[@]}" 2>&1)" \
        || fail "systemd-run refused to start the probe: $out" 3
    printf '{"ok":true,"started":true,"via":"unit","unit":%s,"uid":%s,"gid":%s}\n' \
        "$(jstr "$PROBE_UNIT.service")" "$uid" "$gid"
}

# The janitor's slow half, so that the minute's tick never waits for a scrape.
action_janitor_heavy_start() {
    local script="${1-}"; shift || true
    [ -n "$script" ] || fail "janitor-heavy-start needs the path of tools/janitor.php"
    [ $# -eq 0 ] || fail "janitor-heavy-start takes the script path and nothing else"
    case "$script" in
        /*/tools/janitor.php) ;;
        *) fail "janitor-heavy-start only starts an absolute path ending in /tools/janitor.php (got '$script')" ;;
    esac
    [ -f "$script" ] || fail "the janitor script does not exist: $script"
    local phpbin
    phpbin="$(command -v php 2>/dev/null || true)"
    [ -n "$phpbin" ] || fail "janitor-heavy-start: php is not on the path"
    not_the_callers "$script" "$phpbin" || fail "janitor-heavy-start: $script $NOT_YOURS"
    local uid="${SUDO_UID:-0}" gid="${SUDO_GID:-0}" cfgdir
    cfgdir="$(dirname "$(dirname "$script")")/config"
    if [ "$uid" = "0" ]; then
        uid="$(stat -c %u "$cfgdir" 2>/dev/null || echo 0)"
        gid="$(stat -c %g "$cfgdir" 2>/dev/null || echo 0)"
    fi
    is_uint "$uid" && is_uint "$gid" || fail "janitor-heavy-start: could not work out which user to run it as"
    [ "$uid" != "0" ] || fail "janitor-heavy-start: refusing to run the janitor as root"
    if ! command -v "$SYSTEMD_RUN" >/dev/null 2>&1; then
        printf '{"ok":false,"no_systemd":true,"error":%s}\n' \
            "$(jstr "systemd-run is not available here, so the slow half runs inline")"
        exit 6
    fi
    local st
    st="$("$SYSTEMCTL_BIN" is-active "$HEAVY_UNIT.service" 2>/dev/null || true)"
    case "$st" in
        active|activating|deactivating|reloading)
            printf '{"ok":false,"active":true,"error":%s}\n' "$(jstr "the previous run is still going as $HEAVY_UNIT.service")"
            exit 5 ;;
    esac
    "$SYSTEMCTL_BIN" reset-failed "$HEAVY_UNIT.service" >/dev/null 2>&1 || true
    local out
    out="$("$SYSTEMD_RUN" --quiet --collect --unit="$HEAVY_UNIT" \
            --description="Tracker janitor, the slow half (index poll, whitelist upkeep)" \
            --uid="$uid" --gid="$gid" --property=Nice=10 \
            -- "$phpbin" "$script" --heavy 2>&1)" \
        || fail "systemd-run refused to start the slow half: $out" 3
    printf '{"ok":true,"started":true,"via":"unit","unit":%s,"uid":%s,"gid":%s}\n' \
        "$(jstr "$HEAVY_UNIT.service")" "$uid" "$gid"
}

# Caught first and printed once: a message of some command must not land inside the JSON.
case "${1:-status}" in
    status)  shift || true; _out="$(emit_status "${1-}")"; printf '%s
' "$_out" ;;
    check)   _out="$(emit_check)"; _rc=$?; printf '%s
' "$_out"; exit "$_rc" ;;
    --version) printf 'tracker-netlimit.sh %s\n' "$VERSION" ;;
    set)     shift; action_set "${1-}" "${2-100}" "${3-6969}" "${4-}" "${5-}" "${6-}" "${7-}" ;;
    monitor) shift || true; action_monitor "${1-6969}" "${2-}" ;;
    off)     shift; action_off "${1-}" ;;
    persist) action_persist ;;
    egress)  shift; action_egress "${1-}" "${2-}" ;;
    probe-start) shift; action_probe_start "$@" ;;
    janitor-heavy-start) shift; action_janitor_heavy_start "$@" ;;
    -h|--help|help)
        sed -n '2,23p' "$0" | sed 's/^# \{0,1\}//' ; exit 0 ;;
    *) fail "unknown action '${1:-}' — use: status | check | monitor [port] | set <pps> [burst] [port] [--trusted=a,b] [--blocked=a,b] [--sets=file] [--dry-run] | persist | off | egress <pps> | probe-start <tools/tuner.py> --run|--dry-run [...]" 1 ;;
esac
