"""
The stability probe (tools/tuner.py): what it may try, what it takes for harm, what it suggests, and that the machine ends on
the limit it began with.  python tests/run.py tuner_rules
"""
import os
import signal
import sys
import tempfile
import time
import types

from _lib import ROOT, check, finish

HERE = tempfile.mkdtemp(prefix="tuner_")
os.environ["TRACKER_TUNER_STATE"] = os.path.join(HERE, "state.json")
os.environ["TRACKER_NET_STATE"] = os.path.join(HERE, "net.json")
sys.path.insert(0, os.path.join(ROOT, "tools"))
import tuner
from tuner import (apply_limit, build_plan, harm_detail, loss_limits, loss_targets, parse_ping_loss, parse_snmp_tcp, rate,
                   read_ping_loss, read_tcp, restore, retrans_pct, set_args, state_begin, state_read, state_write, summarise, valid_target)

plan = build_plan(170000, 90000)
check('without a ceiling of the owner\'s no step goes past the limit in force', max(plan) == 90000 and len(plan) == 6, plan)
check('… and the first one is below it', plan[0] == 72000, plan)
plan = build_plan(170000, 95000, ceiling=110000)
check('with one, it is the top', plan[0] == 76000 and plan[-1] == 110000 and plan == sorted(plan), plan)
check('… also where the limit in force is higher', max(build_plan(170000, 150000, ceiling=100000)) == 100000)
plan = build_plan(200000, 0)
check('with no limit loaded the plan is made of what arrives', plan[0] == 120000 and plan[-1] == 270000, plan)
check('a quiet machine is not tried far above what arrives', max(build_plan(20000, 95000)) == 27000)
check('no reading of what arrives still gives a plan, under the limit in force', max(build_plan(None, 50000, steps=4)) == 50000 and len(build_plan(None, 50000, steps=4)) == 4)
check('one step is the highest one', build_plan(100000, 0, steps=1) == [135000])

harm = lambda base, now, cfg: harm_detail(base, now, cfg)[1]
base = {'sockets': {'6969': 100, '2302': 5}, 'softnet': {'dropped': 0}, 'load': {'per_core': 0.3}}
cfg = {'_tracker_port': '6969'}
quiet = {'sockets': {'6969': 900, '2302': 5}, 'softnet': {'dropped': 0}, 'load': {'per_core': 0.4}}
check('the tracker dropping its own packets is not harm — that is the limit working',
      harm(base, quiet, cfg) == '', harm(base, quiet, cfg))
collateral = {'sockets': {'6969': 900, '2302': 400}, 'softnet': {'dropped': 0}, 'load': {'per_core': 0.4}}
check('another service dropping IS harm', 'port 2302' in harm(base, collateral, cfg))
warm_base = dict(base); warm_base['load'] = {'per_core': 0.8}
hot = {'sockets': {'6969': 100, '2302': 5}, 'softnet': {'dropped': 0}, 'load': {'per_core': 1.4}}
check('a big RISE in load is harm', 'load rose' in harm(warm_base, hot, cfg),
      harm(warm_base, hot, cfg))
busy = {'sockets': {'6969': 100, '2302': 5}, 'softnet': {'dropped': 0}, 'load': {'per_core': 0.95}}
check('a machine that was ALREADY busy is not harmed by a step that adds little',
      harm(warm_base, busy, cfg) == '', harm(warm_base, busy, cfg))
check('…and the same reading IS harm when the machine started idle',
      'load rose' in harm(base, busy, cfg), harm(base, busy, cfg))
huge = {'sockets': {'6969': 100, '2302': 5}, 'softnet': {'dropped': 0}, 'load': {'per_core': 3.0}}
check('the hard stop still fires whatever the baseline was',
      'hard stop' in harm(warm_base, huge, cfg), harm(warm_base, huge, cfg))
squeezed = {'sockets': {'6969': 100, '2302': 5}, 'softnet': {'dropped': 7}, 'load': {'per_core': 0.3}}
check('a per-CPU queue that overflowed is harm', 'queue overflowed' in harm(base, squeezed, cfg))
check('a socket that did not exist at baseline is not counted against the run',
      harm(base, {'sockets': {'9999': 500}, 'softnet': {}, 'load': {}}, cfg) == '')

snmp = ('Ip: Forwarding DefaultTTL InReceives\nIp: 1 64 123\n'
        'Tcp: RtoAlgorithm RtoMin RtoMax MaxConn ActiveOpens PassiveOpens AttemptFails EstabResets '
        'CurrEstab InSegs OutSegs RetransSegs InErrs OutRsts InCsumErrors\n'
        'Tcp: 1 200 120000 -1 100 200 3 4 5 900000 1000000 19000 0 10 0\n'
        'Udp: InDatagrams NoPorts\nUdp: 1 2\n')
check('the TCP counters are read by NAME out of /proc/net/snmp',
      parse_snmp_tcp(snmp) == {'out': 1000000, 'retrans': 19000}, parse_snmp_tcp(snmp))
check('… a file without them is no reading, never zeros', parse_snmp_tcp('Ip: a b\nIp: 1 2\n') is None and parse_snmp_tcp('') is None)
check('… and so is a file that is not there', read_tcp(os.path.join(tuner.ROOT, 'no-such-dir', 'snmp')) is None)
fd, fixture = tempfile.mkstemp(suffix='.snmp')
with os.fdopen(fd, 'w') as fh:
    fh.write(snmp)
env_was = os.environ.get('TRACKER_PROC_SNMP')
os.environ['TRACKER_PROC_SNMP'] = fixture
try:
    check('TRACKER_PROC_SNMP points the reading at another file (the tests\' way in, PHP\'s as well)',
          read_tcp() == {'out': 1000000, 'retrans': 19000}, read_tcp())
finally:
    if env_was is None:
        os.environ.pop('TRACKER_PROC_SNMP', None)
    else:
        os.environ['TRACKER_PROC_SNMP'] = env_was
    os.remove(fixture)
check('the resent share is over the interval: 1 560 of 10 000 segments is 15.6 %',
      abs((retrans_pct({'out': 100000, 'retrans': 1000}, {'out': 110000, 'retrans': 2560}) or 0) - 15.6) < 1e-9)
check('… fewer than %d segments say nothing' % tuner.RETRANS_MIN_SEGMENTS,
      retrans_pct({'out': 100, 'retrans': 1}, {'out': 399, 'retrans': 100}) is None)
check('… nor a counter that went backwards (a reboot), nor a missing reading',
      retrans_pct({'out': 5000, 'retrans': 50}, {'out': 9000, 'retrans': 10}) is None
      and retrans_pct(None, {'out': 9000, 'retrans': 10}) is None and retrans_pct({'out': 1}, {'out': 9000}) is None)
check('ping\'s summary is read: 20 % lost',
      parse_ping_loss('--- 1.1.1.1 ping statistics ---\n5 packets transmitted, 4 received, 20% packet loss, time 806ms\n') == 20.0)
check('… with errors, and as busybox says it',
      parse_ping_loss('5 packets transmitted, 0 received, +5 errors, 100% packet loss, time 820ms') == 100.0
      and parse_ping_loss('5 packets transmitted, 5 packets received, 0% packet loss') == 0.0)
check('… and a ping that said nothing of the kind is no reading', parse_ping_loss('ping: x: Name or service not known') is None)
check('the targets: addresses and host names', all(valid_target(t) for t in ['1.1.1.1', '2606:4700:4700::1111', 'one.one.one.one', 'dns9.quad9.net.']))
check('… never anything ping could read as an option, nor anything that is not a name',
      not any(valid_target(t) for t in ['-f', '--flood', '-i0', 'x$(id)', '', 'a..b', 'host-', 'a' * 64 + '.com']))
check('the default targets when the setting is not there at all, none when it is empty',
      loss_targets({}) == ['1.1.1.1', '9.9.9.9'] and loss_targets({'tuner_loss_targets': ''}) == [])
check('… split, de-duplicated, the bad ones dropped, at most %d' % tuner.LOSS_TARGETS_MAX,
      loss_targets({'tuner_loss_targets': '8.8.8.8, -f 8.8.8.8;a b c d e'}) == ['8.8.8.8', 'a', 'b', 'c'],
      loss_targets({'tuner_loss_targets': '8.8.8.8, -f 8.8.8.8;a b c d e'}))
check('no targets, or not Linux: no pings at all (None, never 0 %)', read_ping_loss([]) is None
      and (tuner.IS_LINUX or read_ping_loss(['1.1.1.1']) is None))
check('the thresholds: 5.0 % and 10 % by default, a typed value read, garbage the default',
      loss_limits({}) == (5.0, 10.0) and loss_limits({'tuner_retrans_max': '7,5', 'tuner_ping_loss_max': '25'}) == (7.5, 25.0)
      and loss_limits({'tuner_retrans_max': 'x', 'tuner_ping_loss_max': None}) == (5.0, 10.0))

st0 = {'tcp': {'out': 100000, 'retrans': 1000}, 'ping': {'1.1.1.1': 0.0, '9.9.9.9': 0.0}}
def at(out, retrans, p1, p2):
    return {'sockets': {'6969': 100, '2302': 5}, 'softnet': {'dropped': 0}, 'load': {'per_core': 0.3},
            'tcp': {'out': out, 'retrans': retrans}, 'ping': {'1.1.1.1': p1, '9.9.9.9': p2}}
resent = at(110000, 2560, 0.0, 0.0)
kind, why = harm_detail(base, resent, cfg, step_start=st0, step_samples=[st0, resent])
check('a step that resends more than tuner_retrans_max of its TCP segments is harm — outside the machine',
      kind == 'outside' and '15.6 %' in why and 'provider' in why and 'the stop is 5 %' in why, (kind, why))
pingy = at(110000, 1100, 60.0, 40.0)
kind, why = harm_detail(base, pingy, cfg, step_start=st0, step_samples=[st0, pingy])
check('a step whose pings are lost above tuner_ping_loss_max is harm too, and the reason names both numbers',
      kind == 'outside' and '25 %' in why and '1 %' in why, (kind, why))
calm = at(110000, 1200, 0.0, 20.0)
check('under both thresholds is not harm',
      harm_detail(base, calm, cfg, step_start=st0, step_samples=[st0, calm]) == ('', ''),
      harm_detail(base, calm, cfg, step_start=st0, step_samples=[st0, calm]))
blind = {'sockets': {'6969': 100, '2302': 5}, 'softnet': {'dropped': 0}, 'load': {'per_core': 0.3}, 'tcp': None, 'ping': None}
check('missing readings are not harm (no /proc/net/snmp, no ping)',
      harm_detail(base, blind, cfg, step_start={'tcp': None, 'ping': None},
                  step_samples=[{'tcp': None, 'ping': None}, blind]) == ('', ''))
quiet = at(100200, 1100, 0.0, 0.0)
check('fewer than %d segments over the step are not judged' % tuner.RETRANS_MIN_SEGMENTS,
      harm_detail(base, quiet, cfg, step_start=st0, step_samples=[st0, quiet]) == ('', ''))
one = {'tcp': None, 'ping': {'1.1.1.1': 100.0}}
check('nor fewer than %d ping readings' % tuner.PING_MIN_READINGS,
      harm_detail(base, dict(blind, ping={'1.1.1.1': 100.0}), cfg, step_start=one, step_samples=[one]) == ('', ''))
check('the threshold is the setting: 15.6 % is not harm under tuner_retrans_max = 20',
      harm_detail(base, resent, dict(cfg, tuner_retrans_max='20'), step_start=st0, step_samples=[st0, resent]) == ('', ''))
check('without a step start the outside rule is not asked (and the old callers see what they always saw)',
      harm(base, resent, cfg) == '')
check('the rules inside the machine keep their kinds', harm_detail(base, collateral, cfg)[0] == 'collateral'
      and harm_detail(warm_base, huge, cfg)[0] == 'load' and harm_detail(base, squeezed, cfg)[0] == 'softnet')

check('a rate needs two readings', rate(None, {'at': 2, 'arrived': 5}, 'arrived') is None)
check('a counter that went backwards yields nothing, not a negative rate',
      rate({'at': 1, 'arrived': 90}, {'at': 2, 'arrived': 10}, 'arrived') is None)
check('a missing reading yields nothing rather than zero',
      rate({'at': 1, 'arrived': None}, {'at': 2, 'arrived': 10}, 'arrived') is None)
check('and an ordinary pair yields the rate',
      rate({'at': 0, 'arrived': 0}, {'at': 10, 'arrived': 1000}, 'arrived') == 100.0)

empty = summarise([], None, 80000, '')
check('with no steps there is no suggestion',
      empty['suggested_safe'] is None and empty['suggested_minimum'] is None, empty)
check('and it says so in words', 'nothing to suggest' in empty['summary'], empty['summary'])

steps = [
    {'limit_pps': 60000, 'ok': True, 'dropped_pps': 900, 'harm': ''},
    {'limit_pps': 120000, 'ok': True, 'dropped_pps': 0, 'harm': ''},
    {'limit_pps': 180000, 'ok': False, 'dropped_pps': 0, 'harm': 'another service on port 2302'},
]
rep = summarise(steps, 150000, 80000, 'stopped at 180000')
check('the safe value is the highest step that hurt nothing', rep['suggested_safe'] == 120000, rep)
check('the minimum is the lowest step that refused nothing', rep['suggested_minimum'] == 120000, rep)
check('the harmful step is named in the summary', '180,000' in rep['summary'], rep['summary'])
check('every suggestion is a value that was actually held',
      rep['suggested_safe'] in [s['limit_pps'] for s in steps])

flat_steps = [
    {'limit_pps': 130000, 'ok': True, 'served_pps': 81864, 'dropped_pps': 127855, 'harm': ''},
    {'limit_pps': 163000, 'ok': True, 'served_pps': 81273, 'dropped_pps': 127077, 'harm': ''},
    {'limit_pps': 196000, 'ok': True, 'served_pps': 81369, 'dropped_pps': 128031, 'harm': ''},
    {'limit_pps': 228000, 'ok': True, 'served_pps': 80493, 'dropped_pps': 128116, 'harm': ''},
    {'limit_pps': 261000, 'ok': True, 'served_pps': 81259, 'dropped_pps': 127824, 'harm': ''},
    {'limit_pps': 293000, 'ok': True, 'served_pps': 80533, 'dropped_pps': 126516, 'harm': ''},
]
flat = summarise(flat_steps, 217334, 90000, '')
check('a run whose limits changed nothing is called inconclusive', bool(flat['inconclusive']), flat)
check('… and it withholds the suggestion instead of recommending the largest step',
      flat['suggested_safe'] is None and flat['suggested_minimum'] is None, flat)
check('… and the summary says why', 'inconclusive' in flat['summary'], flat['summary'])

real_steps = [dict(x) for x in flat_steps]
for i, x in enumerate(real_steps):
    x['served_pps'] = 60000 + i * 25000
    x['dropped_pps'] = max(0, 217334 - x['served_pps'])
real = summarise(real_steps, 217334, 90000, '')
check('a run where the limits DID move the numbers still suggests one',
      not real['inconclusive'] and real['suggested_safe'] == 293000, real)

above = [{'limit_pps': 130000 + i * 33000, 'ok': True, 'served_pps': 217000.0,
          'dropped_pps': 0.0, 'harm': ''} for i in range(6)]
ab = summarise(above, 217334, 90000, '')
check('a run whose every step refused nothing is NOT called inconclusive',
      not ab['inconclusive'] and ab['suggested_safe'] == 130000 + 5 * 33000, ab)

check('the report states the share being refused right now',
      'is being refused by the limit right now' in flat['summary'], flat['summary'])
calm = summarise([{'limit_pps': 300000, 'ok': True, 'served_pps': 200000, 'dropped_pps': 0, 'harm': ''}],
                 200000, 90000, '')
check('… and says nothing of the sort when nothing is being refused',
      'refused by the limit right now' not in calm['summary'], calm['summary'])

out_why = 'the provider is dropping this machine\'s packets outside it: 15.6 % of TCP segments were sent again'
first_out = [{'limit_pps': 102000, 'ok': False, 'outside': True, 'harm': out_why, 'served_pps': 100000,
              'dropped_pps': 70000, 'retrans_pct': 15.6, 'ping_loss_pct': 70.0}]
fo = summarise(first_out, 170000, 175000, 'stopped at 102000 pps: ' + out_why)
check('a run whose FIRST step already lost packets outside says so plainly',
      'Even at 102,000 pps this machine loses packets outside it' in fo['summary'] and 'lower the limit further' in fo['summary']
      and fo['outside_first'] == 102000 and fo['outside_dry'] is False, fo['summary'])
check('… and offers nothing: no value higher than the lowest step, and that one lost packets',
      fo['suggested_safe'] is None and fo['suggested_minimum'] is None, fo)
fd_ = summarise(first_out, 170000, 175000, '', dry=True)
check('a test run says it of the limit already in force, not of a step it never applied',
      'at the limit already in force (175,000 pps)' in fd_['summary'] and 'Even at 102,000' not in fd_['summary']
      and fd_['outside_first'] == 175000 and fd_['outside_dry'] is True, fd_['summary'])
later = [
    {'limit_pps': 60000, 'ok': True, 'harm': '', 'dropped_pps': 50000, 'retrans_pct': 1.2, 'ping_loss_pct': 0.0},
    {'limit_pps': 80000, 'ok': True, 'harm': '', 'dropped_pps': 30000, 'retrans_pct': 3.1, 'ping_loss_pct': 5.0},
    {'limit_pps': 100000, 'ok': False, 'outside': True, 'harm': out_why, 'dropped_pps': 10000, 'retrans_pct': 15.6, 'ping_loss_pct': 70.0},
]
lt = summarise(later, 110000, 175000, 'stopped at 100000 pps: ' + out_why,
               cfg={'tuner_retrans_max': '5', 'tuner_ping_loss_max': '10'}, baseline_outside={'retrans_pct': 15.6, 'ping_loss_pct': 85.0})
check('the suggestion is the highest step that passed EVERY rule, the loss outside included',
      lt['suggested_safe'] == 80000 and lt['outside_first'] is None and 'Even at' not in lt['summary'], lt)
check('… the step that lost packets outside is named, with its reason', '100,000 pps' in lt['summary'] and 'provider' in lt['summary'], lt['summary'])
check('… what was lost before anything moved is said too', 'Before the first step 15.6 % of TCP segments' in lt['summary'] and '85 %' in lt['summary'], lt['summary'])
check('… and the report carries the thresholds it was judged by', lt['retrans_max'] == 5.0 and lt['ping_loss_max'] == 10.0, lt)


calls = []

def fake_helper(cfg, args, timeout=30):
    calls.append(list(args))
    return {'ok': True, 'json': None, 'out': '', 'rc': 0}

real = tuner.run_helper
tuner.run_helper = fake_helper
try:
    calls.clear()
    apply_limit({}, 100000, 100, 6969, False, tuner.WHAT_INBOUND)
    check('an inbound run touches only the receive limit',
          [c[0] for c in calls] == ['set'], calls)

    calls.clear()
    apply_limit({}, 100000, 100, 6969, False, tuner.WHAT_OUTBOUND)
    check('an outbound run touches only the reply budget',
          [c[0] for c in calls] == ['egress'], calls)

    calls.clear()
    apply_limit({}, 100000, 100, 6969, False, tuner.WHAT_BOTH)
    check('a both run moves each of them once', [c[0] for c in calls] == ['set', 'egress'], calls)
    check('and gives the reply budget headroom over the receive limit',
          int(calls[1][1]) == int(100000 * tuner.OUTBOUND_HEADROOM), calls[1])

    calls.clear()
    apply_limit({}, 100000, 100, 6969, True, tuner.WHAT_BOTH)
    check('a dry run touches NOTHING, whatever it was asked to move', calls == [], calls)

    calls.clear()
    state_write({'restore': {'mode': 'limit', 'pps': 80000, 'burst': 100, 'port': 6969,
                             'egress_pps': 110000}})
    r = restore({})
    check('restoring puts back both the limit and the reply budget',
          [c[0] for c in calls] == ['set', 'egress'] and r['restored'] is True, calls)
    check('and clears the marker, so it cannot be restored twice',
          'restore' not in state_read())
    calls.clear()
    check('a second restore is a no-op', restore({})['restored'] is False and calls == [])

    calls.clear()
    state_write({'restore': {'mode': 'off', 'pps': 0, 'burst': 100, 'port': 6969, 'egress_pps': 0}})
    restore({})
    check('a machine that had no limit before the run gets none after it',
          [c[0] for c in calls] == ['off'], calls)
finally:
    tuner.run_helper = real
    state_write({})

for arriving, current, most in [(0, 0, 0), (1, 0, 0), (10 ** 9, 10 ** 9, 0), (170000, 95000, 1000), (170000, 2000, 0)]:
    pl = build_plan(arriving, current, steps=6, ceiling=most)
    check('a plan is always ascending, positive and inside its bound (%s/%s/%s)' % (arriving, current, most),
          0 < len(pl) <= 6 and all(x > 0 for x in pl) and pl == sorted(set(pl)) and (not most or pl[-1] <= most), pl)

check('restore with nothing recorded does nothing and says so',
      restore({}, dry=True)['restored'] is False)

cfgx = {'net_limit_trusted': '10.0.0.1, 10.0.0.2 10.0.0.1', 'net_limit_blocked': '203.0.113.7'}
a = set_args(cfgx, 30000, 100, 6969)
check('a set carries the trusted addresses', '--trusted=10.0.0.1,10.0.0.2' in a, a)
check('… de-duplicated, in the order they were typed', a.count('--trusted=10.0.0.1,10.0.0.2') == 1, a)
check('a set carries the blocked addresses', '--blocked=203.0.113.7' in a, a)
check('an empty box adds no argument at all',
      not [x for x in set_args({}, 30000, 100, 6969) if x.startswith('--trusted=')],
      set_args({}, 30000, 100, 6969))
check('the positional arguments still come first',
      set_args(cfgx, 30000, 100, 6969)[:4] == ['set', '30000', '100', '6969'], a)

calls = []
tuner.run_helper = fake_helper
try:
    calls.clear()
    apply_limit(cfgx, 30000, 100, 6969, dry=False, what=tuner.WHAT_INBOUND)
    check('a probe step does not wipe the trusted set',
          any(x.startswith('--trusted=') for x in calls[0]), calls)
    calls.clear()
    state_write({'restore': {'mode': 'on', 'pps': 40000, 'burst': 100, 'port': 6969, 'egress_pps': 0}})
    restore(cfgx)
    check('and neither does the restore at the end of the run',
          any(x.startswith('--trusted=') for x in calls[0]), calls)
finally:
    tuner.run_helper = real
    state_write({})

try:
    state_write({'cancel': 1700000000, 'launch': {'via': 'unit'}, 'restore_result': {'ok': True},
                 'finished_at': 1700000001, 'error': 'old', 'report': {'summary': 'old'}})
    st = state_begin(running=True, phase='baseline', pid=1)
    check('a new run drops the Stop flag the last run left behind',
          'cancel' not in st and 'cancel' not in state_read(), st)
    check('… and the last run\'s outcome', not any(k in st for k in ('restore_result', 'finished_at', 'error', 'report')), st)
    check('… but keeps how it was launched (that is about this process)', st.get('launch') == {'via': 'unit'}, st)
    check('… and stamps a fresh heartbeat', int(st.get('updated_at', 0)) >= int(time.time()) - 5, st)
finally:
    state_write({})

try:
    tuner._on_stop_signal(15, None)
    check('SIGTERM is turned into the exit Ctrl-C takes, so the run restores on its way out', False)
except KeyboardInterrupt:
    check('SIGTERM is turned into the exit Ctrl-C takes, so the run restores on its way out', True)
tuner.install_stop_signals()
check('the handler is installed for SIGTERM', signal.getsignal(signal.SIGTERM) is tuner._on_stop_signal)

calls, refuse = [], set()


def firewall(cfg, args, timeout=30):
    calls.append(list(args))
    return {'ok': args[0] not in refuse, 'json': None, 'out': 'refused' if args[0] in refuse else '', 'rc': 0}


tuner.run_helper = firewall
MARK = {'mode': 'limit', 'pps': 90000, 'burst': 100, 'port': 7000, 'egress_pps': 50000, 'net_limit_trusted': '10.0.0.1', 'net_limit_blocked': '203.0.113.7'}


def back(mark, cfg, *no):
    refuse.clear(); refuse.update(no); calls.clear()
    state_write({'restore': dict(mark)})
    return restore(cfg)


r = back(MARK, {}, 'set')
check('a refused restore keeps the way back and says why', r['ok'] is False and state_read().get('restore') == MARK
      and state_read()['restore_result'] == {'ok': False, 'restored': False, 'out': 'refused', 'at': state_read()['restore_result']['at']}, state_read())
r = back(MARK, {}, 'egress')
check('… also when only the outbound budget was refused', r['ok'] is False and 'restore' in state_read(), r)
refuse.clear()
check('… and the next try finishes it', restore({})['ok'] is True and 'restore' not in state_read())
back(MARK, None)
check('without the settings the addresses and the port of the marker are used',
      calls[0][:4] == ['set', '90000', '100', '7000'] and '--trusted=10.0.0.1' in calls[0] and '--blocked=203.0.113.7' in calls[0], calls)
back(dict(MARK, mode='count', pps=0), {})
check('a machine that was only counting goes back to counting', calls[0] == ['monitor', '7000'], calls)


def window(until):
    with open(os.environ["TRACKER_NET_STATE"], 'w', encoding='utf-8') as fh:
        fh.write('{"panic":{"until":%d}}' % until)


window(1)
r = back(MARK, {})
check('"Throttle hard" in force keeps its limit: only the outbound budget is given back', [c[0] for c in calls] == ['egress'] and r['ok'] and 'restore' not in state_read(), calls)
window(0)

clock = [1000000.0]


class Machine:
    def __init__(self, mode='limit', pps=90000, arriving=170000):
        self.mode, self.pps, self.arriving, self.asked, self.at = mode, pps, arriving, [], clock[0]
        self.total = self.passed = 0
        self.egress = 50000
        self.each = lambda verb: None

    def __call__(self, cfg, args, timeout=30):
        self.asked.append(list(args))
        let = min(self.pps, self.arriving) if self.mode == 'limit' else self.arriving
        self.total += int((clock[0] - self.at) * self.arriving)
        self.passed += int((clock[0] - self.at) * let)
        self.at = clock[0]
        answer = None
        if args[0] == 'set':
            self.mode, self.pps = 'limit', int(args[1])
        elif args[0] == 'monitor':
            self.mode, self.pps = 'count', 0
        elif args[0] == 'off':
            self.mode, self.pps = 'none', 0
        elif args[0] == 'egress':
            self.egress = int(args[1])
        else:
            packets = {'in_total': self.total, 'in_passed': self.passed, 'in_capped': self.total - self.passed}
            answer = {'ok': True, 'mode': self.mode, 'pps': self.pps, 'burst': 2000, 'table': self.mode != 'none',
                      'counters': {k: {'packets': v} for k, v in packets.items()}, 'egress': {'pps': self.egress, 'counters': {}}}
        self.each(args[0])
        return {'ok': True, 'json': answer, 'out': '', 'rc': 0}

    def limits(self):
        return [int(a[1]) for a in self.asked if a[0] == 'set']


def pause(seconds):
    clock[0] += seconds


tuner.time = types.SimpleNamespace(time=lambda: clock[0], sleep=pause)
tuner.IS_LINUX = True
for reading in ('read_ping_loss', 'read_socket_drops', 'read_softnet', 'read_load'):
    setattr(tuner, reading, lambda *a: {})
SETTINGS = {'net_limit_port': '6969'}


def run(machine, settings=SETTINGS, **asked):
    tuner.run_helper = machine
    tuner.read_settings = lambda: settings
    tuner.print = lambda *a, **k: None
    state_write({})
    args = types.SimpleNamespace(**{'dry_run': False, 'what': 'inbound', 'steps': 4, 'dwell': 30, **asked})
    return tuner.run(args)


m = Machine()
code = run(m)
steps = [s['limit_pps'] for s in state_read()['steps']]
check('a run holds every limit of its plan and ends on the one it found', code == 0 and steps == [72000, 78000, 84000, 90000] and m.limits() == steps + [90000]
      and m.mode == 'limit' and m.pps == 90000 and state_read()['phase'] == 'done' and 'restore' not in state_read(), (steps, m.limits(), state_read().get('phase')))
m = Machine()
run(m, dict(SETTINGS, net_limit_ceiling='110000'))
check('… never past the ceiling of the settings', max(m.limits()) == 110000, m.limits())
m = Machine('count', 0)
run(m)
check('a run on a machine that only counts leaves it counting', m.mode == 'count' and state_read()['restore_result']['ok'] is True, (m.mode, state_read()['restore_result']))
m = Machine('none', 0)
run(m)
check('… and on one with no rules of ours leaves none', m.mode == 'none', m.mode)

m = Machine()
m.each = lambda verb: window(int(clock[0]) + 900) if len(m.limits()) == 2 and verb == 'set' else None
run(m)
check('"Throttle hard" pressed during a run stops it, and the run does not touch the limit any more', len(m.limits()) == 2 and 'restore' not in state_read()
      and 'stopped from the panel' in state_read()['report']['stopped_because'], (m.limits(), state_read()['report']['stopped_because']))
window(0)
m = Machine()
m.each = lambda verb: tuner.state_update(cancel=1) if len(m.limits()) == 2 and verb == 'set' else None
run(m)
check('Stop ends it after the step and the limit is back', m.limits()[2:] == [90000] and m.pps == 90000, m.limits())

for why, settings, before in [('the settings cannot be read', None, lambda: None), ('"Throttle hard" is in force', SETTINGS, lambda: window(int(clock[0]) + 900)),
                              ('the last run still owes the old limit', SETTINGS, None)]:
    m = Machine()
    tuner.run_helper, tuner.read_settings = m, (lambda s=settings: s)
    state_write({} if before else {'restore': dict(MARK)})
    if before:
        before()
    code = tuner.run(types.SimpleNamespace(dry_run=False, what='inbound', steps=4, dwell=30))
    window(0)
    check('no run while ' + why + ', and nothing is changed', code == 1 and not [a for a in m.asked if a[0] != 'status'] and state_read()['phase'] == 'failed' and state_read()['error'], (code, m.asked, state_read()))
m = Machine()
tuner.run_helper = lambda cfg, args, timeout=30: {'ok': False, 'json': None, 'out': 'no answer', 'rc': 1}
state_write({})
code = tuner.run(types.SimpleNamespace(dry_run=False, what='inbound', steps=4, dwell=30))
check('nor when the firewall does not say what is in force', code == 1 and 'restore' not in state_read(), state_read())

m = Machine()
run(m, dry_run=True)
check('a dry run asks the firewall for readings and nothing else', {a[0] for a in m.asked} == {'status'} and 'restore' not in state_read(), {a[0] for a in m.asked})

for f in os.listdir(HERE):
    os.remove(os.path.join(HERE, f))
os.rmdir(HERE)
finish()
