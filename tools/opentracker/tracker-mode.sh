#!/bin/bash
# tracker-mode.sh: switches opentracker between its whitelist build (white) and its blacklist build (black), for the panel.
#
#   tracker-mode.sh [--all | --instance NAME] white|black|status
#   tracker-mode.sh --version
#
# The unit runs /home/tracker/opentracker with /home/tracker/opentracker.conf. Both are links to the .white or the .black file beside them.
#
# The last line of the answer is one bare word, the mode of the main tracker, and includes/schedule.php reads only that one. The lines above it
# say "name: white" for each instance, or "warn: ..."; an instance that cannot be switched is stopped, because it would go on accepting what
# the others refuse. `status` says what runs and not where the links point: "stopped" with exit 5 when nothing does. A build that does not
# start is not left in place: the tracker goes back to the one it ran, exit 6.
#
#   www-data ALL=(root) NOPASSWD: /usr/local/sbin/tracker-mode.sh
set -u
LC_ALL=C
export LC_ALL

VERSION=4

HOME_DIR="${TRACKER_HOME:-/home/tracker}"
UNIT="${PRIMARY_UNIT:-opentracker}"
BIN=$HOME_DIR/opentracker
CONF=$HOME_DIR/opentracker.conf
INSTANCES_DIR="${INSTANCES_DIR:-$HOME_DIR/instances}"
SYSTEMCTL="${SYSTEMCTL_BIN:-systemctl}"
PROC_DIR="${PROC_DIR:-/proc}"

mode_of_path() {
  case "${1% (deleted)}" in *.white) echo white ;; *.black) echo black ;; *) echo unknown ;; esac
}

current() { mode_of_path "$(readlink -f "$BIN" 2>/dev/null || true)"; }

# What the process runs: a switch broken off half-way leaves it and the link apart.
running_mode() {
  local unit="$1" pid
  pid="$("$SYSTEMCTL" show "$unit" -p MainPID --value 2>/dev/null)"
  case "$pid" in ''|*[!0-9]*) echo stopped; return ;; esac
  [ "$pid" -gt 0 ] || { echo stopped; return; }
  mode_of_path "$(readlink -f "$PROC_DIR/$pid/exe" 2>/dev/null)"
}

valid_name() {
  case "${1-}" in primary|''|-*|*[!a-z0-9-]*) return 1 ;; esac
  [ "${#1}" -le 16 ]
}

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

usage() { echo "usage: $0 [--all | --instance NAME] white|black|status" >&2; exit 1; }

SCOPE=primary
ONLY=""
while [ "$#" -gt 0 ]; do
  case "$1" in
    --all) SCOPE=all; shift ;;
    --instance) SCOPE=one; ONLY="${2:-}"; [ -n "$ONLY" ] || usage; shift 2 ;;
    --version) echo "tracker-mode.sh $VERSION"; exit 0 ;;
    --) shift; break ;;
    -*) usage ;;
    *) break ;;
  esac
done

ACTION="${1:-status}"

if [ "$ACTION" = "status" ]; then
  running="$(running_mode "$UNIT")"
  echo "primary: $(current) (running: $running)"
  [ "$SCOPE" != primary ] || ONLY=none
  if [ -z "$ONLY" ]; then
    for n in $(instance_names); do
      echo "$n: $(mode_of_path "$(readlink -f "$INSTANCES_DIR/$n/opentracker.conf" 2>/dev/null)") (running: $(running_mode "opentracker@$n.service"))"
    done
  fi
  # A program under another name says nothing about its build: then the link is all there is to go by.
  [ "$running" != unknown ] || running="$(current)"
  echo "$running"
  [ "$running" != stopped ] || exit 5
  exit 0
fi

case "$ACTION" in white|black) ;; *) usage ;; esac
want="$ACTION"

# Everything is looked for before anything changes: half a switch leaves the instances in two modes.
for f in "$HOME_DIR/opentracker.$want" "$HOME_DIR/opentracker.conf.$want"; do
  [ -e "$f" ] || { echo "missing $f" >&2; exit 2; }
done
targets=""
if [ "$SCOPE" = "all" ]; then
  targets="$(instance_names)"
elif [ "$SCOPE" = "one" ]; then
  valid_name "$ONLY" && instance_names | grep -qxF -- "$ONLY" || { echo "no such instance" >&2; exit 2; }
  targets="$ONLY"
fi
for n in $targets; do
  [ -f "$INSTANCES_DIR/$n/opentracker.conf.$want" ] || { echo "missing $INSTANCES_DIR/$n/opentracker.conf.$want" >&2; exit 2; }
done

if [ "$SCOPE" = "primary" ]; then
  if [ "$(running_mode "$UNIT")" = "$want" ] && "$SYSTEMCTL" is-active --quiet "$UNIT"; then echo "$want"; exit 0; fi
fi

before="$(current)"
point_at() {   # $1 = white|black
  ln -sfn "opentracker.$1" "$BIN"
  ln -sfn "opentracker.conf.$1" "$CONF"
  chown -h tracker:tracker "$BIN" "$CONF" 2>/dev/null || true
}
started() {   # the primary, on whatever the links point at now
  "$SYSTEMCTL" reset-failed "$UNIT" >/dev/null 2>&1   # a unit that has just failed several times is refused otherwise
  "$SYSTEMCTL" restart "$UNIT" || return 1
  sleep 1
  "$SYSTEMCTL" is-active --quiet "$UNIT"
}
switch_instance() {   # $1 = name, $2 = white|black
  ln -sfn "opentracker.conf.$2" "$INSTANCES_DIR/$1/opentracker.conf"
  chown -h tracker:tracker "$INSTANCES_DIR/$1/opentracker.conf" 2>/dev/null || true
  "$SYSTEMCTL" reset-failed "opentracker@$1.service" >/dev/null 2>&1
  "$SYSTEMCTL" restart "opentracker@$1.service" >/dev/null 2>&1 || return 1
  sleep 1
  [ "$(running_mode "opentracker@$1.service")" = "$2" ]
}
[ "$SCOPE" = "one" ] || point_at "$want"

# The main tracker last: every client uses its port, and by then the others have changed.
warned=0
for n in $targets; do
  if switch_instance "$n" "$want"; then echo "$n: $want"; continue; fi
  # It could not be switched, so it must not keep serving the old build.
  "$SYSTEMCTL" stop "opentracker@$n.service" >/dev/null 2>&1
  echo "warn: $n could not switch to $want and was stopped"
  warned=$(( warned + 1 ))
done

if [ "$SCOPE" != "one" ]; then
  if ! started; then
    echo "the $want build did not start" >&2
    "$SYSTEMCTL" status "$UNIT" -n 5 --no-pager >&2
    case "$before" in "$want"|unknown) exit 4 ;; esac
    point_at "$before"
    started || { echo "and neither did the $before one it ran before" >&2; exit 4; }
    for n in $targets; do switch_instance "$n" "$before" || true; done
    echo "the tracker is back in $before" >&2
    echo "$before"
    exit 6
  fi
  echo "primary: $(running_mode "$UNIT")"
fi

[ "$warned" = 0 ] || echo "warn: $warned instance(s) were stopped because they could not be switched"

# With --instance the main tracker was not touched, so this is what it runs.
current
exit 0
