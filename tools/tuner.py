#!/usr/bin/env python3
"""The stability probe: tries one limit after another, watches what it does to the rest of the machine, puts the old one back and reports.

The way back is written down before anything moves (`restore` in the state file), so the janitor can do it when this process is gone. Harm
ends the run; what comes out of it is applied by the owner alone, in the panel. The janitor starts it (--run); see --help.
"""

import argparse
import json
import os
import platform
import re
import shutil
import signal
import subprocess
import sys
import time

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
# The two variables are for tests; includes/tuner.php knows the first one too.
STATE_PATH = os.environ.get('TRACKER_TUNER_STATE') or os.path.join(ROOT, 'config', 'tuner_state.json')
NET_STATE_PATH = os.environ.get('TRACKER_NET_STATE') or os.path.join(ROOT, 'config', 'net_state.json')
IS_LINUX = platform.system() == 'Linux'

DEFAULT_DWELL_S = 180
SAMPLE_EVERY_S = 10
HARD_DEADLINE_S = 6 * 3600   # then the run ends, wherever it is

# Buffers are not tried out: a socket keeps the size it was made with, so each step would restart the tracker.
WHAT_INBOUND = 'inbound'
WHAT_OUTBOUND = 'outbound'
WHAT_BOTH = 'both'
OUTBOUND_HEADROOM = 1.35   # how far above the receiving limit the answers are kept

SNMP_PATH = '/proc/net/snmp'   # TRACKER_PROC_SNMP overrides it, for tests
RETRANS_MIN_SEGMENTS = 300   # NET_LOSS_MIN_SEGMENTS in includes/netlimit_stats.php
PING_COUNT = 5
PING_MIN_READINGS = 4   # a mean of fewer runs says nothing
LOSS_TARGETS_DEFAULT = '1.1.1.1 9.9.9.9'
LOSS_TARGETS_MAX = 4   # TUNER_TARGETS_MAX in includes/tuner.php
RETRANS_MAX_DEFAULT = 5.0   # per cent, tuner_retrans_max
PING_LOSS_MAX_DEFAULT = 10.0   # per cent, tuner_ping_loss_max


def state_read() -> dict:
    try:
        with open(STATE_PATH, 'r', encoding='utf-8') as fh:
            return json.load(fh)
    except Exception:
        return {}


def state_write(data: dict) -> None:
    """The panel reads this file all the time and must never see half of it."""
    os.makedirs(os.path.dirname(STATE_PATH), exist_ok=True)
    tmp = STATE_PATH + '.tmp'
    with open(tmp, 'w', encoding='utf-8') as fh:
        json.dump(data, fh, ensure_ascii=False)
        fh.flush()
        os.fsync(fh.fileno())
    os.replace(tmp, STATE_PATH)


def state_update(**kw) -> dict:
    st = state_read()
    st.update(kw)
    st['updated_at'] = int(time.time())
    state_write(st)
    return st


def state_begin(**kw) -> dict:
    """The first write of a run. What the last one left would be taken for its own: an old `cancel` would stop it at once."""
    st = state_read()
    for k in ('cancel', 'restore_result', 'restored_at', 'finished_at', 'error', 'error_part', 'note', 'report'):
        st.pop(k, None)
    st.update(kw)
    st['updated_at'] = int(time.time())
    state_write(st)
    return st


def emergency_window() -> bool:
    """Is "Throttle hard" in force? It has put its own limit in and takes it off itself (includes/netlimit.php)."""
    try:
        with open(NET_STATE_PATH, 'r', encoding='utf-8') as fh:
            return int((json.load(fh).get('panic') or {}).get('until') or 0) > 0
    except Exception:
        return False


def _on_stop_signal(signum, frame):
    """`systemctl stop` leaves by the way of Ctrl-C, which puts the limit back."""
    raise KeyboardInterrupt('signal %d' % signum)


def install_stop_signals() -> None:
    for name in ('SIGTERM', 'SIGHUP'):
        if hasattr(signal, name):
            try:
                signal.signal(getattr(signal, name), _on_stop_signal)
            except (ValueError, OSError):
                pass


def helper_cmd(cfg: dict) -> list:
    given = os.environ.get('TRACKER_NET_LIMIT_CMD') if os.environ.get('TRACKER_TUNER_STATE') else ''
    raw = (given or cfg.get('net_limit_cmd') or 'sudo -n /usr/local/sbin/tracker-netlimit.sh').strip()
    # The rule of the panel: with nothing for a shell in it, the command needs none.
    if not re.fullmatch(r'[A-Za-z0-9 _./-]{1,255}', raw):
        raise RuntimeError('net_limit_cmd contains characters this will not execute: ' + raw)
    return raw.split()


def address_box(raw: str, cap: int = 256) -> list:
    """The addresses typed in the panel, taken apart as includes/netlimit.php does it. They were checked when they were saved."""
    out = []
    for item in re.split(r'[\s,;]+', (raw or '').strip()):
        if not item or len(out) >= cap:
            continue
        if item not in out:
            out.append(item)
    return out


def set_args(cfg: dict, pps, burst, port) -> list:
    """Everything a `set` needs. The helper builds the table anew from it: without --trusted= and --blocked= those lists would be emptied, for good."""
    args = ['set', str(pps), str(burst), str(port)]
    trusted = address_box(cfg.get('net_limit_trusted', ''))
    if trusted:
        args.append('--trusted=' + ','.join(trusted))
    blocked = address_box(cfg.get('net_limit_blocked', ''))
    if blocked:
        args.append('--blocked=' + ','.join(blocked))
    # Given also when it is empty: that is how the lists are switched off.
    sets_file = os.path.join(ROOT, 'config', 'net_sets.txt')
    if os.path.isfile(sets_file):
        args.append('--sets=' + sets_file)
    return args


def run_helper(cfg: dict, args: list, timeout: int = 30) -> dict:
    """{'ok', 'json', 'out', 'rc'}; never raises for a non-zero exit."""
    if not IS_LINUX and not os.environ.get('TRACKER_NET_LIMIT_CMD'):
        return {'ok': False, 'json': None, 'out': 'not linux', 'rc': -1}
    try:
        p = subprocess.run(helper_cmd(cfg) + args, capture_output=True, text=True, timeout=timeout)
    except Exception as e:
        return {'ok': False, 'json': None, 'out': str(e), 'rc': -1}
    out = (p.stdout or '').strip()
    parsed = None
    try:
        parsed = json.loads(out)
    except Exception:
        pass
    return {'ok': p.returncode == 0, 'json': parsed, 'out': out or (p.stderr or '').strip(), 'rc': p.returncode}


def read_settings():
    """The panel's settings; None when they cannot be read."""
    php = os.environ.get('TRACKER_PHP') or shutil.which('php')
    if not php:
        return None
    code = (
        'require "%s/config/app.php"; require "%s/config/database.php";'
        'require "%s/includes/settings.php"; $db = getDb();'
        'echo json_encode(getSettings($db));' % (ROOT, ROOT, ROOT)
    )
    try:
        p = subprocess.run([php, '-r', code], capture_output=True, text=True, timeout=30)
        got = json.loads(p.stdout)
    except Exception:
        return None
    return got if isinstance(got, dict) and got else None


def read_socket_drops() -> dict:
    """What every UDP socket of the machine has dropped, by its port: the others tell whether the tracker's limit hurts them."""
    if not IS_LINUX or not shutil.which('ss'):
        return {}
    try:
        p = subprocess.run(['ss', '-ulnm'], capture_output=True, text=True, timeout=10)
    except Exception:
        return {}
    out = {}
    local = None
    for line in (p.stdout or '').splitlines():
        m = re.search(r'(\S+):(\d+)\s+\S+:\*', line)
        if m:
            local = m.group(2)
            continue
        d = re.search(r'\bd(\d+)\b', line)
        if d and local:
            out[local] = out.get(local, 0) + int(d.group(1))
            local = None
    return out


def read_softnet() -> dict:
    """What the packet queues of all CPUs have dropped since the start of the machine."""
    try:
        with open('/proc/net/softnet_stat', 'r', encoding='utf-8') as fh:
            rows = [ln.split() for ln in fh.read().strip().splitlines()]
    except Exception:
        return {}
    return {'dropped': sum(int(r[1], 16) for r in rows if r)}


def read_load() -> dict:
    try:
        one, five, fifteen = os.getloadavg()
        cpus = os.cpu_count() or 1
        return {'load1': one, 'per_core': one / cpus, 'cpus': cpus}
    except Exception:
        return {}


def parse_snmp_tcp(text: str):
    """{'out': OutSegs, 'retrans': RetransSegs} from the text of /proc/net/snmp, or None. The order of the fields differs between kernels."""
    header = None
    for line in (text or '').splitlines():
        if not line.startswith('Tcp:'):
            continue
        fields = line.split()[1:]
        if header is None:
            header = fields
            continue
        row = dict(zip(header, fields))
        try:
            return {'out': int(row['OutSegs']), 'retrans': int(row['RetransSegs'])}
        except (KeyError, ValueError):
            return None
    return None


def read_tcp(path: str = None):
    """parse_snmp_tcp() of this machine; None when there is no such file, never zeros."""
    p = path or os.environ.get('TRACKER_PROC_SNMP') or SNMP_PATH
    try:
        with open(p, 'r', encoding='utf-8', errors='replace') as fh:
            return parse_snmp_tcp(fh.read())
    except Exception:
        return None


def retrans_pct(a, b, min_segments: int = RETRANS_MIN_SEGMENTS):
    """The share of TCP segments sent again between two readings, in per cent. None when one is missing, a counter went back or too few were sent."""
    if not a or not b:
        return None
    try:
        d_out = int(b['out']) - int(a['out'])
        d_re = int(b['retrans']) - int(a['retrans'])
    except (KeyError, TypeError, ValueError):
        return None
    if d_out < max(1, min_segments) or d_re < 0:
        return None
    return 100.0 * d_re / d_out


_HOST_LABEL = re.compile(r'(?!-)[A-Za-z0-9-]{1,63}(?<!-)$')


def valid_target(t: str) -> bool:
    """An address or a host name for `ping`, and nothing it could take for an option. The rule of tunerValidTarget() in includes/tuner.php."""
    t = (t or '').strip()
    if not t or len(t) > 253 or t.startswith('-'):
        return False
    try:
        import ipaddress
        ipaddress.ip_address(t)
        return True
    except ValueError:
        pass
    return all(_HOST_LABEL.match(part) for part in t.rstrip('.').split('.'))


def loss_targets(cfg: dict) -> list:
    """The addresses to ping: the default ones when the setting is missing, none when it is empty."""
    raw = cfg.get('tuner_loss_targets')
    if raw is None:
        raw = LOSS_TARGETS_DEFAULT
    out = []
    for item in re.split(r'[\s,;]+', str(raw).strip()):
        if item and valid_target(item) and item not in out and len(out) < LOSS_TARGETS_MAX:
            out.append(item)
    return out


def parse_ping_loss(text: str):
    """The per cent in what `ping -q` says at the end, or None."""
    m = re.search(r'(\d+(?:\.\d+)?)%\s+packet loss', text or '')
    return float(m.group(1)) if m else None


def read_ping_loss(targets: list):
    """{target: per cent lost or None}, or None where nothing can ping. All at once, so that a sample takes two seconds."""
    if not IS_LINUX or not targets:
        return None
    exe = shutil.which('ping')
    if not exe:
        return None
    procs = {}
    for t in targets:
        try:
            # No shell, and valid_target() has seen it.
            procs[t] = subprocess.Popen([exe, '-n', '-q', '-c', str(PING_COUNT), '-i', '0.2', '-W', '1', t],
                                        stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        except Exception:
            procs[t] = None
    out = {}
    for t, p in procs.items():
        if p is None:
            out[t] = None
            continue
        try:
            so, _ = p.communicate(timeout=10)
        except Exception:
            p.kill()
            p.communicate()
            out[t] = None
            continue
        out[t] = parse_ping_loss(so)
    return out


def ping_mean(samples: list):
    """(mean loss in per cent, how many readings) of every target of every sample; (None, 0) without a reading."""
    vals = []
    for s in samples or []:
        for v in ((s or {}).get('ping') or {}).values():
            if v is not None:
                vals.append(float(v))
    return (sum(vals) / len(vals), len(vals)) if vals else (None, 0)


def loss_limits(cfg: dict) -> tuple:
    """(tuner_retrans_max, tuner_ping_loss_max), the defaults for what is missing or no number."""
    def num(key, default, lo, hi):
        try:
            v = float(str(cfg.get(key)).replace(',', '.'))
        except (TypeError, ValueError):
            return default
        return max(lo, min(hi, v)) if v == v else default   # NaN is no limit
    return num('tuner_retrans_max', RETRANS_MAX_DEFAULT, 0.5, 50.0), num('tuner_ping_loss_max', PING_LOSS_MAX_DEFAULT, 1.0, 100.0)


def sample(cfg: dict) -> dict:
    """One reading of everything. What could not be read is absent, never zero."""
    s = {'at': int(time.time())}
    st = run_helper(cfg, ['status', '--brief'], timeout=20)
    if st['json']:
        j = st['json']
        counters = j.get('counters') or {}

        def pkt(name):
            c = counters.get(name)
            return int(c.get('packets', 0)) if isinstance(c, dict) else None

        s['limit_pps'] = j.get('pps')
        # `pps` may come from the saved file, `mode` only from the rules in force.
        s['mode'] = j.get('mode')
        s['arrived'] = pkt('in_total')
        s['served'] = pkt('in_passed')
        s['dropped'] = pkt('in_capped')
        eg = j.get('egress') or {}
        s['egress_pps'] = eg.get('pps')
        egc = eg.get('counters') or {}
        ec = egc.get('capped')
        s['egress_capped'] = int(ec.get('packets', 0)) if isinstance(ec, dict) else None
    s['sockets'] = read_socket_drops()
    s['softnet'] = read_softnet()
    s['load'] = read_load()
    s['tcp'] = read_tcp()
    s['ping'] = read_ping_loss(loss_targets(cfg))
    return s


def rate(a: dict, b: dict, key: str):
    """Packets per second between two samples; None when a reading is missing."""
    if not a or not b:
        return None
    va, vb = a.get(key), b.get(key)
    dt = (b.get('at') or 0) - (a.get('at') or 0)
    if va is None or vb is None or dt <= 0 or vb < va:
        return None
    return (vb - va) / dt


def build_plan(baseline_pps, current_limit, steps=6, ceiling=0, low_factor=0.6, high_factor=1.35):
    """The limits to try, from below the one in force up to a third over what arrives, never past `ceiling` or, without one, past the limit in force.
    tunerBounds() in includes/tuner.php tells the owner the same two ends beforehand."""
    base = baseline_pps if baseline_pps and baseline_pps > 0 else (current_limit or 50000)
    cap = ceiling or current_limit
    top = min(base * high_factor, cap) if cap else base * high_factor
    low = min(base * low_factor, top * 0.8)
    if current_limit:
        low = min(low, current_limit * 0.8)
    top = max(1000, int(top / 1000) * 1000)
    low = min(top, max(1000, int(low / 1000) * 1000))
    if steps < 2:
        return [top]
    stride = (top - low) / (steps - 1)
    return list(dict.fromkeys(int((low + stride * i) / 1000) * 1000 for i in range(steps - 1))) + ([top] if top > low else [])


class Said(str):
    """A sentence in English, for the log; `part` is its key in the site's dictionary (js.tuner.say_*) and what goes into it."""
    part = None


# tests/tuner_words_test.py holds these and the dictionary to one text.
SAY = {
    'settings_unread': 'the settings could not be read, so nothing was changed: a limit set without them would lose the trusted and blocked addresses',
    'throttled': '"Throttle hard" is in force, so nothing was changed',
    'not_back_yet': 'the limit from before the last run has not been put back yet, so nothing was changed',
    'no_firewall': 'the firewall did not say what is in force, so there would be nothing to put back: :out',
    'deadline': 'the run hit its deadline',
    'cancelled': 'stopped from the panel',
    'cancelled_before': 'stopped from the panel before :pps pps',
    'cancelled_at': 'stopped from the panel at :pps pps',
    'stopped_at': 'stopped at :pps pps: :why',
    'not_set': 'could not set :pps pps: :out',
    'not_read_back': 'could not read the limit back after setting :pps pps, so nothing measured from here would mean anything',
    'not_taken': 'asked the firewall for :want pps and it reports :got: the change did not take, so every measurement after it would be about a machine that was never altered',
    'wrong_mode': 'the firewall is in ":mode" mode, which has no rate rule at all: the number read back came from the saved file, not from the kernel',
    'harm_outside': 'the provider is dropping this machine\'s packets outside it: :resent of TCP segments were sent again (the stop is :rmax %) and :lost of pings were lost (the stop is :pmax %)',
    'harm_hard': 'load reached :load per core, over the hard stop of :hard',
    'harm_load': 'load rose from :from to :to per core, more than the :add this run is allowed to add',
    'harm_port': 'another service on port :port discarded :n packets during the run',
    'harm_softnet': 'the per-CPU packet queue overflowed :n times during the run',
    'pct': ':n %',
    'no_reading': 'no reading',
    'unknown_share': 'an unknown share',
    'flat': 'The limits in this run differ up to :times times and the served rate moved by less than :pct % across all of them. That is not what a limit that is taking effect looks like: treat this run as inconclusive and check the firewall before trusting it.',
    'arriving': 'About :n packets a second were arriving while this ran.',
    'outside_first': 'Even at :n pps this machine loses packets outside it: your provider\'s limit is lower; lower the limit further.',
    'outside_first_dry': 'This test run moved nothing, and at the limit already in force (:n pps) this machine loses packets outside it: your provider\'s limit is lower; lower the limit.',
    'outside_first_none': 'This test run moved nothing, and with no limit in force this machine loses packets outside it: your provider\'s limit is lower than what it sends now; set a limit.',
    'before': 'Before the first step :resent of TCP segments were being sent again and :lost of pings were lost.',
    'refused_now': 'Of everything arriving, :pct % is being refused by the limit right now (:n of :all packets a second). "No harm" at a step means only that it did not make that worse.',
    'safe': 'The highest limit that hurt nothing was :n pps.',
    'minimum': 'At :n pps nothing that arrived was being refused.',
    'harmed': 'At :n pps: :why',
    'ended': 'The run ended early: :why.',
    'no_step': 'No step completed, so there is nothing to suggest.',
}


def say(key: str, **values) -> Said:
    show = lambda v: v if isinstance(v, str) else f'{v:,}' if isinstance(v, int) else '%g' % v
    said = Said(re.sub(':([a-z]+)', lambda m: show(values[m[1]]) if m[1] in values else m[0], SAY[key]))
    said.part = {'key': key, 'vars': {k: getattr(v, 'part', None) or v for k, v in values.items()}}
    return said


def share(v, none: str) -> Said:
    return say(none) if v is None else say('pct', n=round(v, 1))


def outside_figures(step_start: dict, now: dict, step_samples: list) -> tuple:
    """(TCP segments sent again, pings lost, how many of them were read) over the step so far, in per cent or None."""
    pl, n = ping_mean(step_samples if step_samples is not None else [now])
    return retrans_pct((step_start or {}).get('tcp'), (now or {}).get('tcp')), pl, n


def harm_detail(baseline: dict, now: dict, cfg: dict, step_start: dict = None, step_samples: list = None) -> tuple:
    """(kind, reason) when this step hurts something, ('', '') when not; the kind is load, collateral, softnet or outside.
    Inside the machine only what got worse since `baseline` counts. A loss outside it counts as it is: it belongs to the limit being held."""
    reason = _harm_inside(baseline, now, cfg)
    if reason:
        return reason
    if step_start is not None:
        rmax, pmax = loss_limits(cfg)
        rp, pl, n = outside_figures(step_start, now, step_samples)
        over_r = rp is not None and rp > rmax
        over_p = pl is not None and n >= PING_MIN_READINGS and pl > pmax
        if over_r or over_p:
            return ('outside', say('harm_outside', resent=share(rp, 'no_reading'), rmax=rmax, lost=share(pl, 'no_reading'), pmax=pmax))
    return ('', '')


def _harm_inside(baseline: dict, now: dict, cfg: dict) -> tuple:
    """(kind, reason) of what the machine itself shows, or None."""
    headroom = float(cfg.get('tuner_load_headroom') or 0.35)
    hard = float(cfg.get('tuner_load_hard') or 2.0)
    load = (now.get('load') or {}).get('per_core')
    base_load = (baseline.get('load') or {}).get('per_core')
    if load is not None:
        if load > hard:
            return ('load', say('harm_hard', load=round(load, 2), hard=hard))
        if base_load is not None and load > base_load + headroom:
            return ('load', say('harm_load', **{'from': round(base_load, 2), 'to': round(load, 2), 'add': headroom}))

    tracker_port = str(cfg.get('_tracker_port') or 6969)
    base_socks = baseline.get('sockets') or {}
    now_socks = now.get('sockets') or {}
    for port, d in now_socks.items():
        if port == tracker_port:
            continue
        before = base_socks.get(port)
        if before is None:
            continue
        if d - before > int(cfg.get('tuner_collateral_tolerance') or 50):
            return ('collateral', say('harm_port', port=str(port), n=d - before))

    sn_now = (now.get('softnet') or {}).get('dropped')
    sn_base = (baseline.get('softnet') or {}).get('dropped')
    if sn_now is not None and sn_base is not None and sn_now - sn_base > 0:
        return ('softnet', say('harm_softnet', n=sn_now - sn_base))
    return None


def apply_limit(cfg: dict, pps: int, burst: int, port: int, dry: bool, what: str = WHAT_INBOUND) -> dict:
    """Moves the limit this run is about; with `both` the answers follow what comes in."""
    if dry:
        return {'ok': True, 'json': None, 'out': 'dry-run', 'rc': 0}
    if what in (WHAT_INBOUND, WHAT_BOTH):
        r = run_helper(cfg, set_args(cfg, pps, burst, port), timeout=60)
        if not r['ok']:
            return r
    if what in (WHAT_OUTBOUND, WHAT_BOTH):
        out_pps = pps if what == WHAT_OUTBOUND else int(pps * OUTBOUND_HEADROOM)
        r = run_helper(cfg, ['egress', str(out_pps)], timeout=60)
        if not r['ok']:
            return r
    return {'ok': True, 'json': None, 'out': '', 'rc': 0}


def restore(cfg, dry: bool = False) -> dict:
    """Puts back what the marker says and does nothing without one. The marker stays until the firewall has taken it, so the janitor tries again."""
    st = state_read()
    rec = st.get('restore')
    if not rec:
        return {'ok': True, 'restored': False, 'why': 'nothing was recorded'}
    if dry:
        # The marker goes here too: tunerReap() would take it for a limit to put back.
        return _restored(st, True, 'dry-run: nothing was changed, marker cleared')

    # Without the settings the marker's own copy of the lists is used.
    known = cfg if cfg else {k: rec.get(k, '') for k in ('net_limit_trusted', 'net_limit_blocked', 'net_limit_cmd')}
    port = rec.get('port') or 6969
    if emergency_window():
        r = {'ok': True, 'out': 'an emergency window is in force; it puts the limit back itself'}
    elif rec.get('mode') == 'off':
        r = run_helper(known, ['off'], timeout=60)
    elif rec.get('mode') == 'count' or not rec.get('pps'):
        r = run_helper(known, ['monitor', str(port)], timeout=60)
    else:
        r = run_helper(known, set_args(known, rec.get('pps'), rec.get('burst'), port), timeout=60)
    ok, out = r['ok'], r['out']
    # Also when this run did not move it: it may have ended between the two.
    if rec.get('egress_pps'):
        e = run_helper(known, ['egress', str(rec['egress_pps'])], timeout=60)
        if not e['ok']:
            ok, out = False, (out + ' / ' if not r['ok'] else '') + e['out']
    return _restored(state_read(), ok, out[:400])


def _restored(st: dict, ok: bool, out: str) -> dict:
    result = {'ok': ok, 'restored': ok and not out.startswith('dry-run'), 'out': out, 'at': int(time.time())}
    if ok:
        st.pop('restore', None)
        st['restored_at'] = result['at']
    st['restore_result'] = result
    state_write(st)
    return result


def give_up(why: Said, args) -> int:
    """Nothing was changed and nothing will be; the card says why."""
    state_begin(running=False, phase='failed', finished_at=int(time.time()), dry_run=bool(args.dry_run), steps=[], error=why, error_part=why.part)
    print('tuner: ' + why, file=sys.stderr)
    return 1


def run(args) -> int:
    cfg = read_settings()
    if cfg is None:
        return give_up(say('settings_unread'), args)
    if emergency_window():
        return give_up(say('throttled'), args)
    if state_read().get('restore'):
        return give_up(say('not_back_yet'), args)
    port = int(cfg.get('net_limit_port') or 6969)
    cfg['_tracker_port'] = port
    dry = args.dry_run or not IS_LINUX

    st0 = run_helper(cfg, ['status', '--brief'], timeout=20)
    live = st0['json'] or {}
    if not dry and (not st0['ok'] or not live.get('mode')):
        return give_up(say('no_firewall', out=st0['out'][:200]), args)
    current_limit = int(live.get('pps') or 0)
    current_burst = int(live.get('burst') or 100)
    egress_pps = int((live.get('egress') or {}).get('pps') or 0)
    ceiling = int(cfg.get('net_limit_ceiling') or 0)

    install_stop_signals()
    state_begin(
        running=True, started_at=int(time.time()), dry_run=dry, phase='baseline', pid=os.getpid(),
        restore={'mode': live.get('mode') if live.get('mode') in ('limit', 'count') else 'off', 'pps': current_limit,
                 'burst': current_burst, 'port': port, 'egress_pps': egress_pps,
                 'net_limit_trusted': cfg.get('net_limit_trusted', ''), 'net_limit_blocked': cfg.get('net_limit_blocked', ''),
                 'net_limit_cmd': cfg.get('net_limit_cmd', '')},
        steps=[], report=None, error=None, note='',
    )

    try:
        first = sample(cfg)
        time.sleep(min(30, SAMPLE_EVERY_S * 2))
        baseline = sample(cfg)
        arriving = rate(first, baseline, 'arrived')
        b_retrans, b_ping, _ = outside_figures(first, baseline, [first, baseline])
        baseline_outside = {'retrans_pct': b_retrans, 'ping_loss_pct': b_ping}
        state_update(phase='planning', baseline={'arriving_pps': arriving, 'at': baseline['at'],
                                                 'load': baseline.get('load'), 'softnet': baseline.get('softnet'),
                                                 'outside': baseline_outside})

        anchor = arriving
        if args.what == WHAT_OUTBOUND:
            anchor = egress_pps or arriving
        plan = build_plan(anchor, current_limit if args.what != WHAT_OUTBOUND else egress_pps,
                          steps=int(args.steps), ceiling=ceiling)
        dwell = max(30, int(args.dwell))
        state_update(phase='running', plan=plan, dwell_s=dwell, what=args.what,
                     eta_s=len(plan) * dwell + 60)

        deadline = time.time() + min(HARD_DEADLINE_S, len(plan) * dwell + 600)
        steps = []
        stopped = ''

        for pps in plan:
            if time.time() > deadline:
                stopped = say('deadline')
                break
            if emergency_window() or state_read().get('cancel'):
                stopped = say('cancelled_before', pps=pps)
                break
            r = apply_limit(cfg, pps, current_burst, port, dry, args.what)
            if not r['ok'] and not dry:
                stopped = say('not_set', pps=pps, out=r['out'][:160])
                break

            step_start = sample(cfg)

            # Has the firewall taken it? Otherwise the rest would measure a machine nobody has touched.
            if not dry:
                # `both` moves the receiving limit to exactly `pps`, so that side is enough.
                got = step_start.get('egress_pps') if args.what == WHAT_OUTBOUND else step_start.get('limit_pps')
                want = pps
                if got is None:
                    stopped = say('not_read_back', pps=pps)
                    break
                if int(got) != int(want):
                    stopped = say('not_taken', want=int(want), got=int(got))
                    break
                if args.what != WHAT_OUTBOUND and step_start.get('mode') not in (None, 'limit'):
                    stopped = say('wrong_mode', mode=str(step_start.get('mode')))
                    break

            samples = []
            t_end = time.time() + dwell
            reason = ''
            kind = ''
            while time.time() < t_end:
                time.sleep(min(SAMPLE_EVERY_S, max(1, t_end - time.time())))
                if state_read().get('cancel') or emergency_window():
                    reason = say('cancelled')
                    kind = 'cancel'
                    break
                s = sample(cfg)
                samples.append(s)
                # For every sample: the janitor takes a run whose file has not moved for TUNER_STALE_S for dead.
                state_update(phase='running')
                kind, reason = harm_detail(baseline, s, cfg, step_start=step_start, step_samples=[step_start] + samples)
                if reason:
                    break

            last = samples[-1] if samples else step_start
            out_r, out_p, _ = outside_figures(step_start, last, [step_start] + samples)
            step = {
                'limit_pps': pps,
                'arrived_pps': rate(step_start, last, 'arrived'),
                'served_pps': rate(step_start, last, 'served'),
                'dropped_pps': rate(step_start, last, 'dropped'),
                'load_per_core': (last.get('load') or {}).get('per_core'),
                'retrans_pct': out_r,
                'ping_loss_pct': out_p,
                'samples': len(samples),
                'harm': reason,
                'harm_part': getattr(reason, 'part', None),
                'harm_kind': kind,
                'outside': kind == 'outside',
                'ok': reason == '',
            }
            steps.append(step)
            state_update(steps=steps, phase='running')
            if reason:
                stopped = say('cancelled_at', pps=pps) if kind == 'cancel' else say('stopped_at', pps=pps, why=reason)
                break

        report = summarise(steps, arriving, current_limit, stopped, dry=dry, cfg=cfg, baseline_outside=baseline_outside)
        state_update(phase='restoring', report=report)
        restore(cfg, dry)
        state_update(running=False, phase='done', finished_at=int(time.time()), report=report)
        print(json.dumps(report, indent=2))
        return 0

    except KeyboardInterrupt:
        state_update(note='interrupted; restoring')
        restore(cfg, dry)
        state_update(running=False, phase='aborted', finished_at=int(time.time()))
        return 130
    except Exception as e:                                    # noqa: BLE001 - a run must always restore
        state_update(error=str(e)[:400], note='failed; restoring')
        restore(cfg, dry)
        state_update(running=False, phase='failed', finished_at=int(time.time()))
        print('tuner failed: %s' % e, file=sys.stderr)
        return 1


def summarise(steps, arriving, current_limit, stopped, dry=False, cfg=None, baseline_outside=None) -> dict:
    """What the run has learned. `safe`: the highest step that hurt nothing; `minimum`: the lowest that refused nothing; None when it is not known."""
    ok_steps = [s for s in steps if s['ok']]
    safe = max((s['limit_pps'] for s in ok_steps), default=None)
    rmax, pmax = loss_limits(cfg or {})
    outside_first = None
    if steps and steps[0].get('outside'):
        # A dry run has moved nothing: what it saw is the limit in force.
        outside_first = (int(current_limit) if current_limit else None) if dry else int(steps[0]['limit_pps'])

    flat = ''
    served = [x.get('served_pps') for x in steps if x.get('served_pps')]
    limits = [x['limit_pps'] for x in steps]
    # Limits far apart and the same number served: they were not in force. Only steps that refuse something can tell.
    dropping = [x.get('dropped_pps') for x in steps]
    all_dropping = len(dropping) == len(steps) and all(d is not None and d > 0 for d in dropping)
    if all_dropping and len(served) >= 3 and len(limits) >= 3 and min(limits) > 0:
        spread = max(limits) / min(limits)
        wobble = (max(served) - min(served)) / max(served) if max(served) else 0
        if spread >= 1.5 and wobble < 0.05:
            flat = say('flat', times=round(spread, 1), pct=int(wobble * 100) + 1)
    minimum = None
    for s in sorted(steps, key=lambda x: x['limit_pps']):
        d = s.get('dropped_pps')
        if d is not None and d < 1 and s['ok']:
            minimum = s['limit_pps']
            break
    harmed = next((s for s in steps if not s['ok']), None)
    if steps and steps[0].get('outside'):
        # The lowest step has lost packets already, so nothing above it is offered.
        lowest = min(s['limit_pps'] for s in steps)
        safe = safe if (safe is not None and safe < lowest) else None
        minimum = minimum if (minimum is not None and minimum < lowest) else None

    lines = []
    if arriving:
        lines.append(say('arriving', n=int(arriving)))
    if steps and steps[0].get('outside'):
        if not dry:
            lines.append(say('outside_first', n=int(steps[0]['limit_pps'])))
        elif current_limit:
            lines.append(say('outside_first_dry', n=int(current_limit)))
        else:
            lines.append(say('outside_first_none'))
    bo = baseline_outside or {}
    if bo.get('retrans_pct') is not None or bo.get('ping_loss_pct') is not None:
        lines.append(say('before', resent=share(bo.get('retrans_pct'), 'unknown_share'), lost=share(bo.get('ping_loss_pct'), 'unknown_share')))

    # "No harm" is about the change alone; how much is refused anyway has to be said too.
    ref = next((x for x in steps if x.get('served_pps') and x.get('dropped_pps') is not None), None)
    if ref:
        tot = (ref['served_pps'] or 0) + (ref['dropped_pps'] or 0)
        if tot > 0 and ref['dropped_pps'] > 0:
            refused = 100.0 * ref['dropped_pps'] / tot
            if refused >= 1:
                lines.append(say('refused_now', pct=round(refused), n=int(ref['dropped_pps']), all=int(tot)))
    if safe is not None:
        lines.append(say('safe', n=int(safe)))
    if minimum is not None:
        lines.append(say('minimum', n=int(minimum)))
    at = (getattr(stopped, 'part', None) or {}).get('key')
    if harmed and at != 'stopped_at':
        lines.append(say('harmed', n=int(harmed['limit_pps']), why=harmed['harm']))
    if stopped:
        lines.append(say('ended', why=stopped))
    if flat:
        lines.append(flat)
    if not steps:
        lines.append(say('no_step'))

    return {
        'at': int(time.time()),
        'arriving_pps': arriving,
        'was': current_limit,
        # Nothing to apply from a run that could not tell its limits apart.
        'suggested_safe': None if flat else safe,
        'suggested_minimum': None if flat else minimum,
        'inconclusive': flat,
        'inconclusive_part': getattr(flat, 'part', None),
        'stopped_because': stopped,
        'outside_first': outside_first if (steps and steps[0].get('outside')) else None,
        'outside_dry': bool(dry and steps and steps[0].get('outside')),
        'retrans_max': rmax,
        'ping_loss_max': pmax,
        'baseline_outside': baseline_outside,
        'steps': steps,
        'summary': ' '.join(lines),
        'summary_parts': [getattr(line, 'part', None) or {'text': line} for line in lines],
    }


def main() -> int:
    ap = argparse.ArgumentParser(description='Find this machine\'s real limits by moving them and watching.')
    ap.add_argument('--run', action='store_true', help='walk the plan (this is what the janitor starts)')
    ap.add_argument('--dry-run', action='store_true', help='walk the plan without changing anything')
    ap.add_argument('--restore', action='store_true', help='put the recorded settings back and clear the marker')
    ap.add_argument('--status', action='store_true', help='print the state file')
    ap.add_argument('--steps', default=6, type=int, help='how many limits to try (default 6)')
    ap.add_argument('--dwell', default=DEFAULT_DWELL_S, type=int, help='seconds to hold each step (default 180)')
    ap.add_argument('--what', default=WHAT_INBOUND, choices=[WHAT_INBOUND, WHAT_OUTBOUND, WHAT_BOTH],
                    help='which limit to move (default inbound)')
    a = ap.parse_args()

    if a.status:
        print(json.dumps(state_read(), indent=2))
        return 0
    if a.restore:
        r = restore(read_settings(), a.dry_run)
        print(json.dumps(r, indent=2))
        return 0 if r['ok'] else 1
    if a.run or a.dry_run:
        return run(a)
    ap.print_help()
    return 2


if __name__ == '__main__':
    sys.exit(main())
