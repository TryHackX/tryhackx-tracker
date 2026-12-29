#!/bin/bash
# Everything but opentracker's UDP answers (port 6969) leaves the machine first; ottrack.nft limits how many of those there are.
#   sudo ./tracker-egress-prio.sh [iface]
#   sudo tc qdisc replace dev <iface> root fq_codel      takes it back
set -e
DEV=${1:-$(ip -o -4 route show to default | awk '{print $5; exit}')}
TC=$(command -v tc || echo /usr/sbin/tc)
# Two bands: the tracker's answers go to the second, with a short queue.
$TC qdisc replace dev "$DEV" root handle 1: prio bands 2 priomap 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0
$TC qdisc replace dev "$DEV" parent 1:1 handle 10: fq_codel
$TC qdisc replace dev "$DEV" parent 1:2 handle 20: pfifo limit 2000
$TC filter del dev "$DEV" parent 1: 2>/dev/null || true
$TC filter add dev "$DEV" parent 1: protocol ip   prio 1 u32 match ip  protocol 17 0xff match ip  sport 6969 0xffff flowid 1:2
$TC filter add dev "$DEV" parent 1: protocol ipv6 prio 2 u32 match ip6 protocol 17 0xff match ip6 sport 6969 0xffff flowid 1:2
echo "tracker egress prio applied on $DEV"
