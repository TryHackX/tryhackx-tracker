#!/bin/bash
S="${STUB_STATE:?}"
# On request, write a line to stderr on every call. The helper is invoked with 2>&1, so this is how
# a stray shell/kernel message reaches the panel -- and it must never end up INSIDE the JSON.
[ -n "${STUB_NOISE:-}" ] && printf 'nft: warning: something on stderr\n' >&2
case "$1" in
  -c) shift; [ "$1" = "-f" ] && shift
      grep -q 'SYNTAX_ERROR' "$1" && { echo "syntax error" >&2; exit 1; }; exit 0 ;;
  -f) shift
      # A transaction from the pipe: each line replaces the rule with that handle, or the whole of it is refused.
      if [ "$1" = "-" ]; then
        cat >"$S/asked"
        [ ! -e "$S/refuse_replace" ] || { echo "Error: Could not process rule: No such file or directory" >&2; exit 1; }
        while read -r _ _ _ _ _ _ handle rule; do
          case "$handle" in 9) sel='!/saddr/' ;; 21) sel='/@soft4/' ;; 22) sel='/@soft6/' ;; *) exit 1 ;; esac
          awk -v rule="        $rule" "/limit rate over/ && $sel { print rule; next } { print }" "$S/loaded" >"$S/loaded.new" && mv "$S/loaded.new" "$S/loaded"
        done <"$S/asked"
        touch "$S/replaced"; exit 0
      fi
      grep -q 'SYNTAX_ERROR' "$1" && { echo "load error" >&2; exit 1; }
      cp "$1" "$S/loaded"; touch "$S/t_in" "$S/reloaded"; exit 0 ;;
  -a) shift
      if [ "$1$2" = "listchain" ] && [ "$4" = "ottrack" ]; then
        [ -f "$S/t_out" ] || exit 1
        printf '\t\tlimit rate over %s/second counter name capped drop # handle 12\n' "$(cat "$S/epps" 2>/dev/null || echo 50000)"
        [ ! -f "$S/egress_twice" ] || printf '\t\tlimit rate over 50000/second counter name capped drop # handle 19\n'
        exit 0; fi
      if [ "$1$2" = "listchain" ] && [ "$4" = "ottrack_in" ]; then
        [ -f "$S/t_in" ] || exit 1
        sed -n '/chain input/,/^}/p' "$S/loaded" | awk '/limit rate over/ { h = /@soft4/ ? 21 : /@soft6/ ? 22 : 9; print $0 " # handle " h; next } { print }'; exit 0; fi
      if [ "$1$2" = "listtable" ] && [ "$3/$4" = "inet/filter" ] && [ -f "$S/manual" ]; then
        printf 'table inet filter {\n\tchain input {\n\t\tudp dport 6969 limit rate over 30000/second burst 5 packets counter packets 4360134031 bytes 248000000000 drop # handle 7\n\t}\n}\n'; exit 0; fi
      exit 0 ;;
  list)
      case "$2" in
        tables) [ -f "$S/t_in" ] && echo "table inet ottrack_in"
                [ -f "$S/t_out" ] && echo "table inet ottrack"
                [ -f "$S/manual" ] && echo "table inet filter"; exit 0 ;;
        counters)
                if [ "$5" = "ottrack_in" ]; then [ -f "$S/t_in" ] || exit 1
                  [ ! -f "$S/counters" ] || { cat "$S/counters"; exit 0; }
                  printf 'table inet ottrack_in {\n\tcounter in_total {\n\t\tpackets 1000 bytes 64000\n\t}\n\tcounter in_passed {\n\t\tpackets 900 bytes 57600\n\t}\n\tcounter in_capped {\n\t\tpackets 100 bytes 6400\n\t}\n}\n'; exit 0; fi
                if [ "$5" = "ottrack" ]; then [ -f "$S/t_out" ] || exit 1
                  printf 'table inet ottrack {\n\tcounter announce_ok {\n\t\tpackets 20 bytes 1\n\t}\n\tcounter passed_good {\n\t\tpackets 30 bytes 2\n\t}\n\tcounter capped {\n\t\tpackets 40 bytes 3\n\t}\n}\n'; exit 0; fi
                exit 1 ;;
        chain)  if [ "$4" = "ottrack_in" ]; then [ -f "$S/t_in" ] || exit 1; sed -n '/chain input/,/^}/p' "$S/loaded"; exit 0; fi
                if [ "$4" = "ottrack" ]; then [ -f "$S/t_out" ] || exit 1
                  printf '\t\tlimit rate over %s/second counter name capped drop\n' "$(cat "$S/epps" 2>/dev/null || echo 50000)"; exit 0; fi
                exit 1 ;;
        table)  touch "$S/dumped_$4"
                case "$4" in ottrack_in) [ -f "$S/t_in" ] && exit 0 || exit 1 ;;
                             ottrack) [ -f "$S/t_out" ] && exit 0 || exit 1 ;;
                             filter) [ -f "$S/manual" ] && exit 0 || exit 1 ;; esac; exit 1 ;;
      esac; exit 1 ;;
  delete) [ "$2" = "table" ] && [ "$4" = "ottrack_in" ] && { rm -f "$S/t_in"; exit 0; }; exit 1 ;;
  replace)
      p=""; for a in "$@"; do case "$a" in */second) p="${a%/second}" ;; esac; done
      [ "$4" != "ottrack_in" ] || exit 1
      echo "$p" >"$S/epps"; exit 0 ;;
esac
exit 1
