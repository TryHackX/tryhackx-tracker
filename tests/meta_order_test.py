#!/usr/bin/env python3
"""The metadata worker's fetch order — the rotation, the queue split, and the SQL each mode runs."""
import os, re, sys, types

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'worker'))

for name, attrs in (('libtorrent', {'__version__': '0.0-stub'}), ('pymysql', {})):
    if name not in sys.modules:
        mod = types.ModuleType(name)
        for k, v in attrs.items():
            setattr(mod, k, v)
        if name == 'pymysql':
            mod.cursors = types.SimpleNamespace(DictCursor=object)
            mod.err = types.SimpleNamespace(OperationalError=Exception, InterfaceError=Exception)
        sys.modules[name] = mod

import queue_order as Q  # noqa: E402
import worker as W  # noqa: E402

import _lib

fails = 0
n = 0


def check(name, ok, info=''):
    global fails, n
    n += 1
    print(('PASS ' if ok else 'FAIL ') + name + ('' if ok or info == '' else '  -> ' + str(info)))
    if not ok:
        fails += 1


plan = Q.order_rotation({'seeders': 70, 'newest': 15, 'random': 15, 'oldest': 0})
check('rotation is exactly 100 claims long', len(plan) == 100, len(plan))
counts = {s: plan.count(s) for s in set(plan)}
check('70/15/15 gives 70/15/15 slots', counts == {'seeders': 70, 'newest': 15, 'random': 15}, counts)
check('a zero share never appears', 'oldest' not in plan)

worst = max(''.join('S' if p == 'seeders' else '.' for p in plan).split('.'), key=len)
check('the biggest run of one selector is short, so a wave is never one kind', len(worst) <= 6, len(worst))
for size in (8, 16, 32):
    windows = [plan[i:i + size] for i in range(0, 100 - size + 1)]
    check('every window of %d claims mixes at least two selectors' % size,
          all(len(set(w)) > 1 for w in windows))

tiny = Q.order_rotation({'seeders': 99, 'random': 1})
check('a 1 % share still gets exactly one slot', tiny.count('random') == 1, tiny.count('random'))

check('the same shares always produce the same plan',
      Q.order_rotation({'seeders': 70, 'newest': 15, 'random': 15}) ==
      Q.order_rotation({'seeders': 70, 'newest': 15, 'random': 15}))

odd = Q.order_rotation({'seeders': 2, 'newest': 1})
check('shares that do not total 100 still fill the rotation',
      len(odd) == 100 and 0 < odd.count('newest') < 50, odd.count('newest'))
check('every share at zero falls back to a usable plan, not an empty one',
      Q.order_rotation({}) == ['oldest'] * 100)

wlplan = Q.order_rotation({'whitelist': 25, 'seeders': 75})
check('the whitelist can hold a share of the rotation', wlplan.count('whitelist') == 25, wlplan.count('whitelist'))
check('…and it is spread through it, not bunched at the front',
      max(len(r) for r in ''.join('W' if p == 'whitelist' else '.' for p in wlplan).split('.')) <= 2)

full = dict(Q.ORDER_MIX_DEFAULT)
mode, sh = Q.order_normalise('mix', {k: str(v) for k, v in full.items()})
check('a valid mix survives untouched', mode == 'mix' and sh == full, (mode, sh))
check('an unknown mode becomes the default, not a crash', Q.order_normalise('sideways', {})[0] == 'oldest')
check('an empty mode becomes the default', Q.order_normalise('', {})[0] == 'oldest')
check('nonsense in a share reads as zero, not as an exception',
      Q.order_normalise('mix', {'seeders': 'lots', 'newest': '10'})[1]['seeders'] == 0)
check('a share is clamped to 0..100', Q.order_normalise('mix', {'seeders': '900'})[1]['seeders'] == 100)
check('a negative share is clamped to zero',
      Q.order_normalise('mix', {'seeders': '-5', 'newest': '10'})[1]['seeders'] == 0)
check('…and the valid share beside it survives',
      Q.order_normalise('mix', {'seeders': '-5', 'newest': '10'})[1]['newest'] == 10)
check('mix with every share empty falls back to the default mix',
      Q.order_normalise('mix', {})[1] == Q.ORDER_MIX_DEFAULT)
check('normalise returns every mix key, including whitelist',
      set(Q.order_normalise('mix', {})[1]) == set(Q.ORDER_MIX_KEYS))

IDX = {'table': 'index_hashes', 'select': 'info_hash', 'gate': ' AND meta_requested_at <= NOW()',
       'key_col': 'info_hash', 'orderable': True}
WL = {'table': 'whitelist', 'select': 'id, info_hash, magnet_link', 'gate': '', 'key_col': 'id'}
q = W.Worker.claim_query.__get__(types.SimpleNamespace())

COLUMN = {'oldest': 'meta_requested_at ASC', 'newest': 'meta_requested_at DESC',
          'seeders': 'last_seeders DESC', 'seen': 'seen_count DESC', 'completed': 'last_completed DESC'}
for sel, frag in COLUMN.items():
    sql, params = q(IDX, sel, 'bulk')
    check('bulk lane: %s sorts by %s' % (sel, frag), sql.endswith('ORDER BY ' + frag + ' LIMIT 1'), sql)
    check('bulk lane: %s passes no parameters' % sel, params == (), params)
    order = sql[sql.index('ORDER BY'):]
    check('bulk lane: %s does NOT order by meta_priority' % sel, 'meta_priority' not in order, order)
    check('bulk lane: %s pins meta_priority to one value' % sel,
          'meta_priority = %d' % Q.META_PRIORITY_BULK in sql, sql)

for sel in Q.ORDER_SELECTORS:
    sql, params = q(IDX, sel, 'priority', 5)
    check('priority lane ignores the "%s" selector and pins one priority, so the index gives the order' % sel,
          sql.endswith('AND meta_priority = 5 ORDER BY meta_requested_at ASC LIMIT 1'), sql)
    check('priority lane takes no parameters (%s)' % sel, params == (), params)

queue = [{'info_hash': 'a', 'p': 0, 'at': 1}, {'info_hash': 'b', 'p': 5, 'at': 9}, {'info_hash': 'c', 'p': 5, 'at': 3}, {'info_hash': 'd', 'p': 10, 'at': 50},
         {'info_hash': 'e', 'p': -1, 'at': 0}, {'info_hash': 'f', 'p': 0, 'at': 2}]


def ask(sql, args=None, fetch=False, now=10):
    if sql.startswith('SELECT meta_priority'):
        below = int(sql.split('meta_priority < ')[1].split()[0]) if 'meta_priority < ' in sql else 99
        found = sorted({r['p'] for r in queue if -1 < r['p'] < below}, reverse=True)
        return [{'p': found[0]}] if found else []
    p = int(sql.split('meta_priority = ')[1].split()[0])
    return sorted((r for r in queue if r['p'] == p and r['at'] <= now), key=lambda r: r['at'])[:1]


worker = types.SimpleNamespace(db=types.SimpleNamespace(query=ask), claim_query=q)
taken = []
while True:
    row = W.Worker.asked_for(worker, IDX, 'oldest')
    if not row:
        break
    taken.append(row[0]['info_hash'])
    queue.remove(row[0])
check('what somebody asked for: the highest priority first, the longest waiting of it, and one whose turn has not come hides nothing below it',
      taken == ['c', 'b', 'a', 'f'], taken)

for sel in Q.ORDER_SELECTORS:
    sql, _ = q(IDX, sel, 'any')
    check('the "any" lane constrains no priority at all (%s)' % sel, 'meta_priority >' not in sql
          and 'meta_priority =' not in sql, sql)
check('the lanes are tried asked-for first, then bulk, then the net',
      Q.CLAIM_LANES == ('priority', 'bulk', 'any'), Q.CLAIM_LANES)
check('the bulk value is the one the panel writes for auto-queued rows', Q.META_PRIORITY_BULK == -1)

sql_rand, p_rand = q(IDX, 'random', 'bulk')
check('random seeks on the primary key instead of sorting the table',
      'info_hash >= %s' in sql_rand and 'ORDER BY info_hash' in sql_rand and 'RAND()' not in sql_rand, sql_rand)
check('…and it passes a full-width random hash',
      len(p_rand) == 1 and re.fullmatch(r'[0-9a-f]{40}', p_rand[0]) is not None, p_rand)
check('two random claims do not ask for the same point',
      q(IDX, 'random', 'bulk')[1] != q(IDX, 'random', 'bulk')[1])

for sel in Q.ORDER_SELECTORS:
    for lane in Q.CLAIM_LANES:
        sql, _ = q(IDX, sel, lane)
        check('%s/%s never sorts by an unindexed column' % (sel, lane),
              'RAND()' not in sql and 'ORDER BY name' not in sql and 'total_size' not in sql, sql)
        check('%s/%s still claims only ONE row' % (sel, lane), sql.rstrip().endswith('LIMIT 1'), sql)
        check('%s/%s keeps the pending filter and the queue gate' % (sel, lane),
              "meta_status='pending'" in sql and 'meta_requested_at <= NOW()' in sql, sql)
    check('%s names an index this project actually creates' % sel,
          Q.ORDER_INDEX[sel] is None or Q.ORDER_INDEX[sel].startswith('idx_index_'), Q.ORDER_INDEX[sel])

for sel in Q.ORDER_SELECTORS:
    for lane in Q.CLAIM_LANES:
        sql, params = q(WL, sel, lane)
        check('the whitelist ignores "%s" in the %s lane' % (sel, lane),
              'last_seeders' not in sql and 'seen_count' not in sql and 'info_hash >=' not in sql
              and 'meta_requested_at' in sql, sql)
        check('…and takes no parameters (%s/%s)' % (sel, lane), params == (), params)

def targets(mode, shares, seq=0):
    w = types.SimpleNamespace(
        queues=[WL, IDX],
        _order_seq=seq,
        effective_order=lambda: (mode, shares,
                                 Q.order_rotation(shares) if mode == 'mix' else [mode] * Q.ORDER_ROTATION),
    )
    return W.Worker.claim_targets(w)


for m in Q.ORDER_SELECTORS:
    t = targets(m, dict(Q.ORDER_MIX_DEFAULT))
    check('mode %s: the whitelist is tried FIRST' % m, t[0][0] is WL, [x[0]['table'] for x in t])
    check('mode %s: the index is tried with that ordering' % m, t[1] == (IDX, m), t[1][1])
    check('mode %s: the whitelist is claimed in queue order, never reordered' % m, t[0][1] == 'oldest')

mixNoWl = {'whitelist': 0, 'seeders': 70, 'newest': 15, 'random': 15, 'oldest': 0, 'seen': 0, 'completed': 0}
t = targets('mix', mixNoWl)
check('mix with whitelist 0: the whitelist still drains first', t[0][0] is WL and t[0][1] == 'oldest',
      [(x[0]['table'], x[1]) for x in t])
check('mix with whitelist 0: no slot is ever labelled whitelist',
      'whitelist' not in Q.order_rotation(mixNoWl))

mixWl = {'whitelist': 50, 'seeders': 50, 'newest': 0, 'random': 0, 'oldest': 0, 'seen': 0, 'completed': 0}
plan50 = Q.order_rotation(mixWl)
wl_slot = plan50.index('whitelist')
idx_slot = plan50.index('seeders')
t = targets('mix', mixWl, seq=wl_slot)
check('a whitelist slot goes to the whitelist first', t[0][0] is WL, [x[0]['table'] for x in t])
check('…but still falls through to the index if the whitelist is empty', t[1][0] is IDX, len(t))
t = targets('mix', mixWl, seq=idx_slot)
check('an index slot goes to the index FIRST when the whitelist has its own share',
      t[0][0] is IDX and t[0][1] == 'seeders', [(x[0]['table'], x[1]) for x in t])
check('…and still falls through to the whitelist if the index is empty', t[1][0] is WL, len(t))
check('every claim offers both queues, so no slot is ever wasted',
      all(len(targets('mix', mixWl, seq=i)) == 2 for i in range(100)))

w = types.SimpleNamespace(queues=[WL, IDX], _order_seq=0,
                          effective_order=lambda: ('mix', mixWl, plan50))
seen_slots = [W.Worker.claim_targets(w)[0][0]['table'] for _ in range(100)]
check('a hundred claims use the rotation, not slot zero a hundred times',
      len(set(seen_slots)) == 2 and 40 <= seen_slots.count('whitelist') <= 60, seen_slots.count('whitelist'))

root = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..')
schema = ''.join(open(os.path.join(root, 'includes', 'schema', part), encoding='utf-8').read() for part in ('tables.php', 'alters.php'))
php = open(os.path.join(root, 'includes', 'meta_order.php'), encoding='utf-8').read()


def php_list(fn):
    m = re.search(r"function %s\(\): array \{\s*return \[(.*?)\];" % fn, php, re.S)
    return tuple(re.findall(r"'(\w+)'", m.group(1))) if m else ()


def php_map(fn):
    m = re.search(r"function %s\(\): array \{\s*return \[(.*?)\];" % fn, php, re.S)
    return tuple(re.findall(r"'(\w+)'\s*=>", m.group(1))) if m else ()


check('the panel and the worker define the same selectors, in the same order',
      php_list('metaOrderSelectors') == Q.ORDER_SELECTORS,
      (php_list('metaOrderSelectors'), Q.ORDER_SELECTORS))
check('every mode the worker runs has a label in the form',
      set(php_map('metaOrderModeLabels')) == set(Q.ORDER_MODES),
      (php_map('metaOrderModeLabels'), Q.ORDER_MODES))
check('every mix key has a share field label',
      set(php_map('metaOrderShareLabels')) == set(Q.ORDER_MIX_KEYS), php_map('metaOrderShareLabels'))
check('the panel and the worker distribute over the same mix keys',
      set(php_map('metaOrderDefaultMix')) == set(Q.ORDER_MIX_KEYS), php_map('metaOrderDefaultMix'))

m = re.search(r"function metaOrderDefaultMix\(\): array \{\s*return \[(.*?)\];", php, re.S)
php_mix = {k: int(v) for k, v in re.findall(r"'(\w+)'\s*=> (\d+)", m.group(1))} if m else {}
check('the panel and the worker ship the SAME default mix', php_mix == Q.ORDER_MIX_DEFAULT,
      (php_mix, Q.ORDER_MIX_DEFAULT))
check('the default mix adds up to 100', sum(Q.ORDER_MIX_DEFAULT.values()) == 100)
check('the shipped default keeps the whitelist on absolute priority',
      Q.ORDER_MIX_DEFAULT['whitelist'] == 0)

m = re.search(r"function metaOrderIndexes\(\): array \{\s*return \[(.*?)\];", php, re.S)
php_idx = {}
if m:
    for k, v in re.findall(r"'(\w+)'\s*=> '?(\w+)'?", m.group(1)):
        php_idx[k] = None if v == 'null' else v
check('the panel and the worker agree on which index each ordering rides',
      php_idx == Q.ORDER_INDEX, (php_idx, Q.ORDER_INDEX))

for sel, idx in Q.ORDER_INDEX.items():
    if idx:
        check('the schema creates %s (needed by "%s")' % (idx, sel), '`%s`' % idx in schema)


print(chr(10) + '%d checks, %d failed' % (n, fails))
sys.exit(1 if fails else 0)
