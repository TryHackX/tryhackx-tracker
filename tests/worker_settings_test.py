#!/usr/bin/env python3
"""The bridge between the panel's `settings` table and what the metadata worker actually does."""
import collections, json, os, re, sys, tempfile, types

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..')
sys.path.insert(0, os.path.join(ROOT, 'worker'))

for name, attrs in (('libtorrent', {'__version__': '0.0-stub'}), ('pymysql', {})):
    if name not in sys.modules:
        mod = types.ModuleType(name)
        for k, v in attrs.items():
            setattr(mod, k, v)
        if name == 'libtorrent':
            mod.options_t = types.SimpleNamespace(delete_files=0)
        if name == 'pymysql':
            mod.cursors = types.SimpleNamespace(DictCursor=object)
            mod.err = types.SimpleNamespace(OperationalError=Exception, InterfaceError=Exception)
        sys.modules[name] = mod

import queue_order as Q  # noqa: E402
import worker as W  # noqa: E402

fails = 0
n = 0


def check(name, ok, info=''):
    global fails, n
    n += 1
    print(('PASS ' if ok else 'FAIL ') + name + ('' if ok or info == '' else '  -> ' + str(info)))
    if not ok:
        fails += 1


class FakeDb:
    """Answers the settings query from a dict; counts how many round trips were made."""

    def __init__(self, rows=None, raises=False):
        self.rows = dict(rows or {})
        self.raises = raises
        self.queries = []
        self.time_zone = None

    def query(self, sql, args=None, fetch=False):
        self.queries.append(sql)
        if self.raises:
            raise RuntimeError('settings table unreadable')
        return []

    def settings(self, keys):
        self.queries.append(keys)
        if self.raises:
            raise RuntimeError('settings table unreadable')
        return {k: v for k, v in self.rows.items() if k in keys}

    def adopt_time_zone(self, tz):
        return False


def cfg(**kw):
    base = dict(concurrency=4, max_files=5000, index_table='index_hashes', index_keep_files=True,
                heartbeat='', tmp_dir='')
    base.update(kw)
    return types.SimpleNamespace(**base)


def conc_worker(db, c=cfg()):
    ns = types.SimpleNamespace(db=db, cfg=c, _conc_override=None, _conc_checked_at=0.0)
    ns.effective_concurrency = W.Worker.effective_concurrency.__get__(ns)
    return ns


def order_worker(db, c=cfg(), usable=None):
    """A worker stub wired for effective_order(), which is where meta_max_files is read."""
    ns = types.SimpleNamespace(
        db=db, cfg=c,
        _order_mode='oldest', _order_shares=dict(Q.ORDER_MIX_DEFAULT),
        _order_plan=['oldest'] * Q.ORDER_ROTATION, _order_checked_at=0.0, _order_seq=0,
        _max_files_override=None)
    ns.usable_selectors = usable or (lambda: {s: True for s in Q.ORDER_SELECTORS})
    ns.adopt_max_files = W.Worker.adopt_max_files.__get__(ns)
    ns.effective_order = W.Worker.effective_order.__get__(ns)
    ns.effective_max_files = W.Worker.effective_max_files.__get__(ns)
    return ns


def refresh(ns):
    """Force the next call past the 60 s cache."""
    ns._order_checked_at = 0.0
    ns.effective_order()


w = conc_worker(FakeDb({'meta_worker_concurrency': '12'}))
check('concurrency: the panel value wins over the config file',
      w.effective_concurrency() == 12, w.effective_concurrency())

w = conc_worker(FakeDb({'meta_worker_concurrency': '999'}))
got = w.effective_concurrency()
check('concurrency: above the build ceiling is CLAMPED, not discarded',
      got == W.CONCURRENCY_MAX, got)
check('… and clamping is the whole point: it must never fall back to the config value',
      got != 4, got)

w = conc_worker(FakeDb({'meta_worker_concurrency': ''}))
check('concurrency: empty means "use the config file"', w.effective_concurrency() == 4)

w = conc_worker(FakeDb({'meta_worker_concurrency': 'lots'}))
check('concurrency: a non-numeric value is ignored, not a crash', w.effective_concurrency() == 4)

w = conc_worker(FakeDb({}, raises=True))
check('concurrency: an unreadable settings table falls back to the config value',
      w.effective_concurrency() == 4)

w = conc_worker(FakeDb({'meta_worker_concurrency': '12'}))
w.effective_concurrency()
w.effective_concurrency()
check('concurrency: re-read is rate limited, not once per claim', len(w.db.queries) == 1,
      len(w.db.queries))


w = order_worker(FakeDb({'meta_max_files': '20000'}))
w.effective_order()
check('max files: the panel value wins over the config file',
      w.effective_max_files() == 20000, w.effective_max_files())

w = order_worker(FakeDb({'meta_max_files': '90000'}))
w.effective_order()
got = w.effective_max_files()
check('max files: above the build ceiling is CLAMPED to it', got == W.MAX_FILES_MAX, got)
check('… and never quietly back to the config file, which would store LESS than before asking',
      got != 5000, got)

w = order_worker(FakeDb({'meta_max_files': ''}))
w.effective_order()
check('max files: empty means "use the worker\'s own config file"', w.effective_max_files() == 5000)

w = order_worker(FakeDb({'meta_max_files': 'lots'}))
w.effective_order()
check('max files: a non-numeric value is ignored, not a crash', w.effective_max_files() == 5000)

w = order_worker(FakeDb({'meta_max_files': '0'}))
w.effective_order()
check('max files: 0 clamps to 1 — "store no files" is what index_keep_files is for',
      w.effective_max_files() == 1, w.effective_max_files())

w = order_worker(FakeDb({'meta_max_files': '20000'}))
w.effective_order()
w.db = FakeDb({}, raises=True)
refresh(w)
check('max files: a database blip leaves the LAST KNOWN cap standing, not the config value',
      w.effective_max_files() == 20000, w.effective_max_files())

w = order_worker(FakeDb({'meta_max_files': '20000', 'meta_order_mode': 'newest'}))
w.effective_order()
check('max files: read inside the EXISTING settings query, no extra round trip',
      len(w.db.queries) == 1, w.db.queries)
check('… and that query really does ask for the key',
      'meta_max_files' in w.db.queries[0], w.db.queries[0])

def boom():
    raise RuntimeError('information_schema unreadable')


w = order_worker(FakeDb({'meta_max_files': '20000', 'meta_order_mode': 'seeders'}), usable=boom)
w.effective_order()
check('max files: adopted even when a later step in the same block throws',
      w.effective_max_files() == 20000, w.effective_max_files())

w = order_worker(FakeDb({'meta_max_files': '20000'}))
w.effective_order()
w.db.rows['meta_max_files'] = ''
refresh(w)
check('max files: clearing the field returns to the config value',
      w.effective_max_files() == 5000, w.effective_max_files())

w = order_worker(FakeDb({}))
check('max files: adopt_max_files reports whether the effective value moved',
      w.adopt_max_files('20000') is True and w.adopt_max_files('20000') is False)


class FakeCursor:
    def __init__(self, log):
        self.log = log
        self.rowcount = 1

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def execute(self, sql, args=None):
        self.log.append(('execute', sql, args))

    def executemany(self, sql, rows):
        self.log.append(('executemany', sql, list(rows)))


class FakeConn:
    def __init__(self):
        self.log = []
        self.committed = False

    def cursor(self, *a, **kw):
        return FakeCursor(self.log)

    def begin(self):
        self.log.append(('begin', None, None))

    def commit(self):
        self.committed = True

    def rollback(self):
        self.log.append(('rollback', None, None))


class FakeFiles:
    def __init__(self, count):
        self.count = count

    def num_files(self):
        return self.count

    def file_path(self, i):
        return 'dir/file%05d.bin' % i

    def file_size(self, i):
        return 1000 + i


class FakeTi:
    def __init__(self, count):
        self._files = FakeFiles(count)

    def name(self):
        return 'A big torrent'

    def total_size(self):
        return 42 * 1024 * 1024

    def piece_length(self):
        return 262144

    def files(self):
        return self._files


IDXQ = {'table': 'index_hashes', 'files': 'index_files', 'key_col': 'info_hash',
        'files_fk': 'info_hash', 'select': 'info_hash'}


def run_finish(stored_cap, real_files=18000, keep_files=True, q=IDXQ):
    conn = FakeConn()
    c = cfg(index_keep_files=keep_files)
    db = types.SimpleNamespace(_connect=lambda: conn, query=lambda *a, **k: 1)
    row = {'_q': q, 'info_hash': 'a' * 40, 'id': 7}
    ns = W.Worker.__new__(W.Worker)
    ns.__dict__.update(
        cfg=c, db=db, active={'tok': {'row': row, 'handle': object(), 'started': 0}},
        ses=types.SimpleNamespace(remove_torrent=lambda *a: None),
        _meta_source_ok=True,
        _outcomes=collections.deque(maxlen=Q.ADAPT_WINDOW), _ended=[0, 0],
        effective_max_files=lambda: stored_cap)
    ns.finish('tok', True, ti=FakeTi(real_files))
    return conn


conn = run_finish(5000)
inserts = [e for e in conn.log if e[0] == 'executemany']
updates = [e for e in conn.log if e[0] == 'execute' and e[1].startswith('UPDATE index_hashes SET name')]
check('finish: exactly the effective cap of file rows is written',
      len(inserts) == 1 and len(inserts[0][2]) == 5000, [len(i[2]) for i in inserts])
check("finish: the row still records the torrent's REAL file count, unclipped",
      len(updates) == 1 and updates[0][2][2] == 18000, updates and updates[0][2])
check('finish: the whole thing is one transaction that commits', conn.committed)
check('finish: the stored list is the FIRST n paths, in order',
      inserts[0][2][0][1] == 'dir/file00000.bin' and inserts[0][2][-1][1] == 'dir/file04999.bin',
      (inserts[0][2][0], inserts[0][2][-1]))

conn = run_finish(20000)
inserts = [e for e in conn.log if e[0] == 'executemany']
check('finish: raising the cap really does store more of the same torrent',
      len(inserts[0][2]) == 18000, len(inserts[0][2]))

conn = run_finish(5000, keep_files=False)
check('finish: with file lists off, no file rows are written at all',
      not [e for e in conn.log if e[0] == 'executemany'])
updates = [e for e in conn.log if e[0] == 'execute' and e[1].startswith('UPDATE index_hashes SET name')]
check('… but files_count is still recorded, so the count/list gap stays visible',
      updates[0][2][2] == 18000, updates[0][2])

WLQ = {'table': 'whitelist', 'files': 'whitelist_files', 'key_col': 'id', 'files_fk': 'info_hash',
       'select': 'id, info_hash, magnet_link'}
conn = run_finish(5000, keep_files=False, q=WLQ)
inserts = [e for e in conn.log if e[0] == 'executemany']
check('finish: the whitelist keeps its file list whatever index_keep_files says',
      len(inserts) == 1 and len(inserts[0][2]) == 5000, [len(i[2]) for i in inserts])
check('… and it lands in whitelist_files, under the same cap',
      'whitelist_files' in inserts[0][1], inserts[0][1])


hbdir = tempfile.mkdtemp()
hbfile = os.path.join(hbdir, 'heartbeat')
hbdb = FakeDb({'meta_worker_concurrency': '8'})
ns = types.SimpleNamespace(cfg=cfg(heartbeat=hbfile), db=hbdb, active={},
                           _conc_override=None, _conc_checked_at=0.0, _max_files_override=20000,
                           _order_mode='seeders', _order_shares={'seeders': 100},
                           _outcomes=collections.deque(maxlen=Q.ADAPT_WINDOW), _working=None)
ns.effective_concurrency = W.Worker.effective_concurrency.__get__(ns)
ns.effective_max_files = W.Worker.effective_max_files.__get__(ns)
ns.working_concurrency = W.Worker.working_concurrency.__get__(ns)
ns.yield_pct = W.Worker.yield_pct.__get__(ns)
W.Worker.heartbeat.__get__(ns)()
hb = json.loads(open(hbfile, encoding='utf-8').read())
check('heartbeat: says what the worker is RUNNING', hb.get('max_files') == 20000, hb.get('max_files'))
check('heartbeat: says what the config file alone would give',
      hb.get('max_files_config') == 5000, hb.get('max_files_config'))
check('heartbeat: says what this build accepts, so "asked 90 000, tops out at N" is a fact',
      hb.get('max_files_max') == W.MAX_FILES_MAX, hb.get('max_files_max'))
os.unlink(hbfile)
os.rmdir(hbdir)


def read(rel):
    with open(os.path.join(ROOT, rel), encoding='utf-8') as fh:
        return fh.read()


worker_src, index_src = read('worker/worker.py'), read('includes/index/settings.php')
m = re.search(r'^MAX_FILES_MAX\s*=\s*(\d+)', worker_src, re.M)
p = re.search(r"const META_MAX_FILES_MAX\s*=\s*(\d+)", index_src)
check('the worker states a stored-files ceiling as a named constant', m is not None)
check('the panel states one too, in exactly one PHP place', p is not None)
if m and p:
    check('and the two agree — a panel offering more than the worker stores is the old 32-becomes-4 bug',
          int(m.group(1)) == int(p.group(1)), (m.group(1), p.group(1)))
import _lib  # noqa: E402
kept = _lib.php("require_once 'includes/index.php'; require_once 'includes/settings_registry.php'; echo json_encode([settingLimits('meta_max_files')[1], settingsTyped(['meta_max_files' => ''])['meta_max_files']]);")
check('a save keeps no more than that, and leaves an empty field empty: it means the config file of the worker', m is not None and json.loads(kept) == [int(m.group(1)), ''], kept)

fed_py, fed_php = read('worker/federation.py'), read('includes/federation.php')
check('federation import bounds a peer row by its own constant, not by meta_max_files',
      re.search(r'^MAX_FILES_PER_ROW\s*=\s*\d+', fed_py, re.M) is not None
      and 'meta_max_files' not in fed_py.replace('`meta_max_files`', ''))
check('the review-approval path does not reach for it either',
      'meta_max_files' not in re.sub(r'//[^\n]*', '', fed_php))

import configparser  # noqa: E402

with tempfile.TemporaryDirectory() as td:
    conf = os.path.join(td, 'bare.conf')
    with open(conf, 'w', encoding='utf-8') as fh:
        fh.write('[db]\nhost = localhost\nname = tracker\nuser = x\npassword = y\n\n[worker]\n')
    bare = W.Config(conf).concurrency
check('QUAL-3: the worker runs 3 parallel fetches when its config has no concurrency line', bare == 3, bare)
ex = configparser.ConfigParser()
ex.read(os.path.join(ROOT, 'worker', 'tracker-metadata.conf.example'), encoding='utf-8')
ex_conc = ex.getint('worker', 'concurrency', fallback=-1)
check('… the example config says the same number (it said 4)', ex_conc == bare, ex_conc)
readme_m = re.search(r'`concurrency` \[(\d+)\]', read('worker/README.md'))
check('… so does worker/README.md\'s table of defaults', readme_m is not None and int(readme_m.group(1)) == bare,
      readme_m.group(1) if readme_m else 'no row')
php_m = re.search(r'const WL_PROBE_WORKER_DEFAULT_CONCURRENCY\s*=\s*(\d+);', read('includes/wlprobe.php'))
check('… and the panel\'s fallback for the probe limit (includes/wlprobe.php; it was `?? 8`)',
      php_m is not None and int(php_m.group(1)) == bare and '?? 8) ?: 8' not in read('includes/wlprobe.php'),
      php_m.group(1) if php_m else 'no constant')
check('the heartbeat still publishes `concurrency`, the number the panel reads before falling back',
      '"concurrency": self.effective_concurrency()' in read('worker/worker.py'))

print(chr(10) + '%d checks, %d failed' % (n, fails))
sys.exit(1 if fails else 0)
