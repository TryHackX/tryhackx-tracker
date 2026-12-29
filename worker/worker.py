#!/usr/bin/env python3
"""tracker-metadata: asks DHT and the trackers for the names, sizes and file lists of the hashes that wait in the site's database.

    python3 worker.py /etc/tracker-metadata.conf

It takes a row of `whitelist` or of the index, fetches the metadata alone (upload_mode, never the content), writes it down and touches a
heartbeat file the panel looks at. Needs python3-libtorrent (2.x) and python3-pymysql; see README.md.
"""
import collections, json, logging, os, secrets, signal, sys, time

try:
    import libtorrent as lt
except Exception as e:
    sys.exit(f"python3-libtorrent is required: {e}")
try:
    from common import DB_DOWN, PAD_PATH, Db, clean_name, clean_text, database, read_config
    from netguard import filter_magnet_trackers, public_peers
    from queue_order import (ADAPT_MAX_AGE, ADAPT_WINDOW, CLAIM_LANES, META_PRIORITY_BULK, ORDER_INDEX, ORDER_MIX_DEFAULT, ORDER_MIX_KEYS,
                             ORDER_ROTATION, adaptive_concurrency, order_normalise, order_rotation)
except ImportError as e:
    sys.exit(f"every .py file of worker/ has to lie in the same folder: {e}")

CONCURRENCY_MAX = 64   # the panel reads it from the heartbeat
# META_MAX_FILES_MAX in includes/index/settings.php is the same number.
MAX_FILES_MAX = 50000
WORKER_VERSION = 7
ANY_LANE_EVERY = 60   # seconds; it sorts the whole queue, and claim() asks twice a second
NO_PEERS_SECONDS = 60   # then the slot of a hash of the index goes to the next one

log = logging.getLogger("tracker-metadata")


def gave_up_without_peers(started, now, list_peers, num_peers):
    """Nobody is connected and nobody is known after NO_PEERS_SECONDS."""
    return (now - started) >= NO_PEERS_SECONDS and int(list_peers or 0) == 0 and int(num_peers or 0) == 0


def panel_number(raw, ceiling):
    """(the number the panel asks for, why), None for the config's. One above what this build takes is cut to it, not ignored."""
    raw = str(raw or "").strip()
    if raw == "":
        return None, "empty (use the config file)"
    if not raw.isdigit():
        return None, "not a number: %r" % raw[:20]
    asked = int(raw)
    val = max(1, min(ceiling, asked))
    return val, "as asked" if val == asked else "asked %d, this build tops out at %d" % (asked, ceiling)


def is_padding(fs, i, path):
    flag = getattr(getattr(lt, "file_flags_t", None), "flag_pad_file", None)
    try:
        if flag is not None and int(fs.file_flags(i)) & int(flag):
            return True
    except Exception:
        pass
    return PAD_PATH.search(path) is not None


class Config:
    def __init__(self, path):
        cp = read_config(path)
        w = cp["worker"] if cp.has_section("worker") else {}
        self.db = database(cp, 30)
        self.concurrency = max(1, min(CONCURRENCY_MAX, int(w.get("concurrency", 3))))
        self.timeout = max(20, min(600, int(w.get("timeout_seconds", 90))))
        self.index_table = (w.get("index_table", "") or "").strip()
        self.index_files_table = (w.get("index_files_table", "index_files") or "index_files").strip()
        self.index_keep_files = str(w.get("index_keep_files", "1")).strip() not in ("0", "false", "no", "")
        self.poll = max(1, min(60, int(w.get("poll_interval", 3))))
        self.stale_minutes = max(2, int(w.get("stale_claim_minutes", 10)))
        self.heartbeat = w.get("heartbeat_file", "/home/tracker/metadata_worker/heartbeat")
        self.listen_port = int(w.get("listen_port", 6881))
        self.trackers = [t.strip() for t in w.get("trackers", "").split(",") if t.strip()]
        self.max_files = max(1, min(MAX_FILES_MAX, int(w.get("max_files", 5000))))
        self.tmp_dir = w.get("tmp_dir", "/home/tracker/metadata_worker/tmp")
        self.log_level = w.get("log_level", "INFO").upper()
        self.dht_routers = [r.strip() for r in w.get("dht_routers", "router.bittorrent.com:6881,router.utorrent.com:6881,dht.transmissionbt.com:6881,dht.aelitis.com:6881,dht.libtorrent.org:25401").split(",") if r.strip()]
        self.download_rate = int(w.get("download_rate_limit", 262144))
        self.connections = int(w.get("connections_limit", 200))


class Worker:
    def __init__(self, cfg):
        self.cfg = cfg
        self.db = Db(cfg.db)
        self.active = {}   # claim -> row, handle, deadline
        self._conc_override = None   # None: the config's
        self._conc_checked_at = 0.0
        self._max_files_override = None   # None: the config's
        self._order_mode = "oldest"
        self._order_shares = dict(ORDER_MIX_DEFAULT)
        self._order_plan = ["oldest"] * ORDER_ROTATION
        self._order_checked_at = 0.0
        self._order_seq = 0
        self._order_indexes = None
        self._order_indexes_at = 0.0
        self._ended = [0, 0]
        self._outcomes = collections.deque(maxlen=ADAPT_WINDOW)   # (when, whether it brought metadata)
        self._working = None
        self._any_empty_at = {}   # table -> when its last lane came back empty
        self._meta_source_ok = True
        self.running = True
        os.makedirs(cfg.tmp_dir, exist_ok=True)
        os.makedirs(os.path.dirname(cfg.heartbeat), exist_ok=True)
        settings = {
            "listen_interfaces": f"0.0.0.0:{cfg.listen_port},[::]:{cfg.listen_port}",
            "listen_queue_size": 1024,
            "enable_dht": True, "enable_lsd": False, "enable_upnp": False, "enable_natpmp": False,
            "download_rate_limit": cfg.download_rate, "connections_limit": cfg.connections,
            "user_agent": "tracker-metadata/1.0 libtorrent/" + lt.__version__,
            "alert_mask": lt.alert.category_t.status_notification | lt.alert.category_t.error_notification,
            "announce_to_all_trackers": True, "announce_to_all_tiers": True,
            "dht_bootstrap_nodes": ",".join(cfg.dht_routers),
        }
        self.ses = lt.session(settings)
        # On its own: an older libtorrent that does not know it refuses the whole pack.
        for key, value in (("ssrf_mitigation", True),):
            try:
                self.ses.apply_settings({key: value})
            except Exception as e:
                log.info("libtorrent setting %s not available in this build (%s)", key, e)
        # key_col: what finish() finds the row by; files_fk: the column of the files that points at it; gate: more for the WHERE.
        self.queues = [
            {"table": "whitelist", "files": "whitelist_files", "key_col": "id", "files_fk": "whitelist_id",
             "select": "id, info_hash, magnet_link", "gate": ""},
        ]
        if cfg.index_table:
            self.queues.append({"table": cfg.index_table, "files": cfg.index_files_table, "key_col": "info_hash",
                                "files_fk": "info_hash", "select": "info_hash", "gate": " AND meta_requested_at <= NOW()",
                                "orderable": True})
        log.info("session started (libtorrent %s), listen %s, concurrency %d, timeout %ds, queues %s",
                 lt.__version__, cfg.listen_port, cfg.concurrency, cfg.timeout, ",".join(q["table"] for q in self.queues))

    def effective_concurrency(self):
        """The config's number, or the panel's `meta_worker_concurrency`."""
        now = time.time()
        if now - self._conc_checked_at >= 60:
            self._conc_checked_at = now
            try:
                val, why = panel_number(self.db.settings(["meta_worker_concurrency"]).get("meta_worker_concurrency"), CONCURRENCY_MAX)
            except Exception as e:
                val, why = None, "settings unreadable (%s)" % e
            if val != self._conc_override:
                log.info("concurrency override from settings: %s (%s; config %d)",
                         val if val is not None else "none", why, self.cfg.concurrency)
                self._conc_override = val
        return self._conc_override or self.cfg.concurrency

    def working_concurrency(self, now=None):
        """What runs now: effective_concurrency() after the yield of the last fetches."""
        now = time.time() if now is None else now
        base = self.effective_concurrency()
        n = adaptive_concurrency(base, self._outcomes, now)
        if n != self._working:
            recent = [ok for at, ok in self._outcomes if now - at <= ADAPT_MAX_AGE]
            log.info("working concurrency %d of %d (yield %s over the last %d fetches)", n, base,
                     ("%.1f%%" % (100.0 * sum(1 for ok in recent if ok) / len(recent))) if recent else "n/a", len(recent))
            self._working = n
        return n

    def yield_pct(self, now=None):
        """The share of the recent fetches that brought metadata, in per cent; None before there are any."""
        now = time.time() if now is None else now
        recent = [ok for at, ok in self._outcomes if now - at <= ADAPT_MAX_AGE]
        return round(100.0 * sum(1 for ok in recent if ok) / len(recent), 1) if recent else None

    def adopt_max_files(self, raw):
        """Takes the panel's `meta_max_files`; True when the number in force has changed."""
        val, why = panel_number(raw, MAX_FILES_MAX)
        if val == self._max_files_override:
            return False
        log.info("stored files per torrent from settings: %s (%s; config %d)",
                 val if val is not None else "none", why, self.cfg.max_files)
        self._max_files_override = val
        return True

    def effective_max_files(self):
        """How many paths of one torrent are stored. A list from a federation peer has its own limit (MAX_FILES_PER_ROW in federation.py)."""
        return self._max_files_override or self.cfg.max_files

    def usable_selectors(self):
        """Which orders this database has an index for. All of them when it cannot be asked."""
        now = time.time()
        if self._order_indexes is not None and now - self._order_indexes_at < 600:
            return self._order_indexes
        self._order_indexes_at = now
        have = set()
        ok = True
        if self.cfg.index_table:
            try:
                rows = self.db.query(
                    "SELECT DISTINCT INDEX_NAME n FROM information_schema.STATISTICS "
                    "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s", (self.cfg.index_table,),
                    fetch=True)
                have = {str(r["n"]) for r in (rows or [])}
            except Exception as e:
                log.warning("usable_selectors: %s", e)
                ok = False
        usable = {}
        for sel, idx in ORDER_INDEX.items():
            usable[sel] = True if (not ok or idx is None or not self.cfg.index_table) else (idx in have)
        self._order_indexes = usable
        return usable

    def effective_order(self):
        """(mode, shares, plan), read at most every 60 s. A database that does not answer leaves the last known ones."""
        now = time.time()
        if now - self._order_checked_at >= 60:
            self._order_checked_at = now
            try:
                got = self.db.settings(["meta_order_mode", "db_time_zone", "meta_max_files"] + ["meta_order_mix_" + n for n in ORDER_MIX_KEYS])
                # First, because what comes after may throw.
                self.adopt_max_files(got.get("meta_max_files", ""))
                self.db.adopt_time_zone(got.get("db_time_zone", ""))
                mode, shares = order_normalise(
                    got.get("meta_order_mode", ""),
                    {n: got.get("meta_order_mix_" + n, "") for n in ORDER_MIX_KEYS})

                usable = self.usable_selectors()
                if not usable.get(mode, True):
                    log.warning("fetch order %r needs index %s, which does not exist yet -- "
                                "using queue order until it does", mode, ORDER_INDEX.get(mode))
                    mode = "oldest"
                for n in list(shares):
                    if shares[n] and not usable.get(n, True):
                        log.warning("mix share %r (%d%%) needs index %s, which does not exist yet -- "
                                    "folding it into queue order", n, shares[n], ORDER_INDEX.get(n))
                        shares["oldest"] = shares.get("oldest", 0) + shares[n]
                        shares[n] = 0

                if mode != self._order_mode or shares != self._order_shares:
                    log.info("fetch order: %s%s", mode,
                             "" if mode != "mix" else " (" + ", ".join(
                                 "%s %d%%" % (n, shares[n]) for n in ORDER_MIX_KEYS if shares[n]) + ")")
                    self._order_mode, self._order_shares = mode, shares
                    self._order_plan = (order_rotation(shares) if mode == "mix"
                                        else [mode] * ORDER_ROTATION)
                    self._order_seq = 0
            except Exception as e:
                log.warning("effective_order: %s", e)
        return self._order_mode, self._order_shares, self._order_plan

    def claim_targets(self):
        """[(queue, selector)] to try for this claim: the whitelist first, or by its share of the mix. A slot whose queue is empty falls to the other one."""
        mode, shares, plan = self.effective_order()
        slot = plan[self._order_seq % len(plan)]
        self._order_seq += 1
        wl = [q for q in self.queues if not q.get("orderable")]
        idx = [q for q in self.queues if q.get("orderable")]
        if slot == "whitelist":
            return [(q, "oldest") for q in wl] + [(q, "oldest") for q in idx]
        if mode == "mix" and int(shares.get("whitelist", 0) or 0) > 0:
            return [(q, slot) for q in idx] + [(q, "oldest") for q in wl]
        return [(q, "oldest") for q in wl] + [(q, slot) for q in idx]

    def asked_for(self, q, selector):
        """The longest waiting row of the highest priority that has one due. One priority at a time: asked about all at once, the database sorts every request there is."""
        below = ""
        while True:
            rows = self.db.query("SELECT meta_priority AS p FROM %s WHERE meta_status='pending' AND meta_priority > %d%s "
                                 "ORDER BY meta_priority DESC LIMIT 1" % (q["table"], META_PRIORITY_BULK, below), None, fetch=True)
            if not rows:
                return []
            priority = int(rows[0]["p"])
            rows = self.db.query(self.claim_query(q, selector, "priority", priority)[0], None, fetch=True)
            if rows:
                return rows
            below = " AND meta_priority < %d" % priority

    def claim_query(self, q, selector, lane="bulk", priority=0):
        """(sql, params) for one candidate. In the bulk lane meta_priority is fixed, so that the next column of the index is the order."""
        gate = q["gate"]
        if lane == "priority":
            return ("SELECT %s FROM %s WHERE meta_status='pending'%s AND meta_priority = %d "
                    "ORDER BY meta_requested_at ASC LIMIT 1" % (q["select"], q["table"], gate, priority), ())

        if lane == "any":
            return ("SELECT %s FROM %s WHERE meta_status='pending'%s "
                    "ORDER BY meta_priority DESC, meta_requested_at ASC LIMIT 1"
                    % (q["select"], q["table"], gate), ())

        bulk = " AND meta_priority = %d" % META_PRIORITY_BULK
        if not q.get("orderable") or selector == "oldest":
            return ("SELECT %s FROM %s WHERE meta_status='pending'%s%s "
                    "ORDER BY meta_requested_at ASC LIMIT 1"
                    % (q["select"], q["table"], gate, bulk), ())
        if selector == "newest":
            return ("SELECT %s FROM %s WHERE meta_status='pending'%s%s "
                    "ORDER BY meta_requested_at DESC LIMIT 1"
                    % (q["select"], q["table"], gate, bulk), ())
        if selector in ("seeders", "seen", "completed"):
            col = {"seeders": "last_seeders", "seen": "seen_count", "completed": "last_completed"}[selector]
            return ("SELECT %s FROM %s WHERE meta_status='pending'%s%s ORDER BY %s DESC LIMIT 1"
                    % (q["select"], q["table"], gate, bulk, col), ())
        return ("SELECT %s FROM %s WHERE meta_status='pending'%s%s AND info_hash >= %%s "
                "ORDER BY info_hash LIMIT 1" % (q["select"], q["table"], gate, bulk),
                (secrets.token_hex(20),))

    def heartbeat(self):
        """One JSON line in the file the panel watches: what this worker does, not what it was told to."""
        try:
            payload = {
                "at": int(time.time()),
                "pid": os.getpid(),
                "version": WORKER_VERSION,
                "concurrency": self.effective_concurrency(),
                "concurrency_config": self.cfg.concurrency,
                "concurrency_max": CONCURRENCY_MAX,
                "max_files": self.effective_max_files(),
                "max_files_config": self.cfg.max_files,
                "max_files_max": MAX_FILES_MAX,
                "active": len(self.active),
                "concurrency_now": self.working_concurrency(),
                "yield_pct": self.yield_pct(),
                "outcomes": len(self._outcomes),
                "order": self._order_mode,
                "order_shares": dict(self._order_shares),
            }
            tmp = self.cfg.heartbeat + ".tmp"
            with open(tmp, "w", encoding="utf-8") as fh:
                fh.write(json.dumps(payload))
            os.replace(tmp, self.cfg.heartbeat)
        except Exception as e:
            log.warning("heartbeat: %s", e)

    def reset_stale(self):
        for q in self.queues:
            try:
                n = self.db.query("UPDATE %s SET meta_status='pending', meta_claim=NULL WHERE meta_status='fetching' AND meta_claimed_at < NOW() - INTERVAL %%s MINUTE" % q["table"], (self.cfg.stale_minutes,))
                if n:
                    log.info("reset %d stale claims in %s", n, q["table"])
            except Exception as e:
                log.warning("reset_stale(%s): %s", q["table"], e)

    def claim(self):
        """One row taken from the queue, or None. A plain SELECT finds it and an UPDATE by its key takes it; one UPDATE with ORDER BY would lock the whole queue."""
        for q, selector in self.claim_targets():
            for lane in CLAIM_LANES:
                if lane == "any" and not self.any_lane_due(q):
                    continue
                row = self.claim_from(q, selector, lane)
                if lane == "any":
                    self._any_empty_at[q["table"]] = 0.0 if row is not None else time.time()
                if row is not None:
                    return row
        return None

    def any_lane_due(self, q, now=None):
        """Not within ANY_LANE_EVERY of coming back empty."""
        now = time.time() if now is None else now
        return now - self._any_empty_at.get(q["table"], 0.0) >= ANY_LANE_EVERY

    def claim_from(self, q, selector, lane):
        """One queue, selector and lane. None: nothing here."""
        for _attempt in range(3):
            token = secrets.token_hex(8)
            try:
                if lane == "priority":
                    rows = self.asked_for(q, selector)
                else:
                    sql, params = self.claim_query(q, selector, lane)
                    rows = self.db.query(sql, params or None, fetch=True)
                if not rows and selector == "random" and lane == "bulk":
                    sql, params = self.claim_query(q, "oldest", lane)
                    rows = self.db.query(sql, params or None, fetch=True)
                if not rows:
                    return None
                row = rows[0]
                n = self.db.query(
                    "UPDATE %s SET meta_status='fetching', meta_claim=%%s, meta_claimed_at=NOW() "
                    "WHERE %s=%%s AND meta_status='pending'" % (q["table"], q["key_col"]),
                    (token, row[q["key_col"]]))
                if not n:
                    continue
            except Exception as e:
                log.warning("claim(%s/%s): %s", q["table"], lane, e)
                return None
            row["token"] = token
            row["_q"] = q
            return row
        return None

    def start(self, row):
        magnet = row.get("magnet_link") or ""
        if not magnet.startswith("magnet:?"):
            magnet = "magnet:?xt=urn:btih:" + row["info_hash"]
        try:
            params = lt.parse_magnet_uri(magnet)
        except Exception:
            params = lt.parse_magnet_uri("magnet:?xt=urn:btih:" + row["info_hash"])
        params.save_path = self.cfg.tmp_dir
        params.flags |= lt.torrent_flags.upload_mode
        # Off the queue manager's hands, and then nobody else would take `paused` away: it would never connect.
        params.flags &= ~(lt.torrent_flags.auto_managed | lt.torrent_flags.paused)
        try:
            magnet_trackers = list(params.trackers)
        except Exception:
            magnet_trackers = []
        kept, dropped = filter_magnet_trackers(magnet_trackers, self.cfg.trackers)
        for t, why in dropped:
            log.warning("tracker from the magnet of %s refused: %s (%s)", row["info_hash"], t[:200], why)
        try:
            params.trackers = list(dict.fromkeys(kept + self.cfg.trackers))
        except Exception:
            pass
        try:
            params.url_seeds = []
        except Exception:
            pass
        try:
            peers = list(params.peers)
            if peers:
                params.peers = public_peers(peers)
        except Exception:
            pass
        h = self.ses.add_torrent(params)
        self.active[row["token"]] = {"row": row, "handle": h, "deadline": time.time() + self.cfg.timeout, "started": time.time()}
        log.debug("fetch %s:%s %s (%d active)", row["_q"]["table"], row.get("id", row["info_hash"]), row["info_hash"], len(self.active))

    def torrent_facts(self, ti):
        """(name, size, number of files, length of a piece, files to store) without the padding. The number is the torrent's, however many are stored."""
        def text(s):
            return s.decode("utf-8", "replace") if isinstance(s, bytes) else s
        fs = ti.files()
        total, count, files, cap = int(ti.total_size()), 0, [], self.effective_max_files()
        for i in range(int(fs.num_files())):
            path, size = text(fs.file_path(i)), int(fs.file_size(i))
            if is_padding(fs, i, path):
                total -= size
                continue
            count += 1
            if len(files) < cap:
                files.append((clean_text(path)[:1000], size))
        return clean_name(text(ti.name())) or "", total, count, int(ti.piece_length()), files

    def store(self, q, row, token, facts):
        """False when the row is not ours any more: files written for it would have no torrent. One transaction, with the claim released last."""
        name, total, count, piece, files = facts
        kc, kv = q["key_col"], row[q["key_col"]]
        index = q["table"] == self.cfg.index_table
        fk = row["info_hash"] if q["files_fk"] == "info_hash" else kv
        # The whitelist has no such column.
        src = ", meta_source='dht'" if index and self._meta_source_ok else ""
        sql = "UPDATE %s SET name=%%s, total_size=%%s, files_count=%%s, piece_length=%%s, meta_status='done', meta_fetched_at=NOW(), meta_error=NULL%s WHERE %s=%%s AND meta_claim=%%s"
        args = (name, total, count, piece, kv, token)
        conn = self.db._connect()
        conn.begin()
        try:
            with conn.cursor() as cur:
                try:
                    cur.execute(sql % (q["table"], src, kc), args)
                except Exception as e:
                    if not src or (e.args[0] if e.args else None) not in (1054, 1143):   # 1054: no such column yet, 1143: not ours to write
                        raise
                    log.warning("meta_source column unavailable (%s) — storing without it from now on", e)
                    self._meta_source_ok = False
                    cur.execute(sql % (q["table"], "", kc), args)
                if not cur.rowcount:
                    conn.rollback()
                    return False
                cur.execute("DELETE FROM %s WHERE %s=%%s" % (q["files"], q["files_fk"]), (fk,))
                if files and (self.cfg.index_keep_files or not index):
                    cur.executemany("INSERT INTO %s (%s, path, size) VALUES (%%s, %%s, %%s)" % (q["files"], q["files_fk"]), [(fk, p, s) for p, s in files])
                cur.execute("UPDATE %s SET meta_claim=NULL WHERE %s=%%s AND meta_claim=%%s" % (q["table"], kc), (kv, token))
            conn.commit()
            return True
        except Exception:
            try:
                conn.rollback()
            except Exception:
                pass
            raise

    def store_or_queue(self, q, row, token, facts):
        """store(), three times when the database is what failed. After that the row goes back to the queue, never to `failed`, and the answer is None."""
        kc, kv = q["key_col"], row[q["key_col"]]
        for attempt in (1, 2, 3):
            try:
                return self.store(q, row, token, facts)
            except DB_DOWN as e:
                log.warning("store %s:%s, attempt %d: %s", q["table"], kv, attempt, e)
                self.db.drop()
                time.sleep(attempt)
        try:
            self.db.query("UPDATE %s SET meta_status='pending', meta_claim=NULL WHERE %s=%%s AND meta_claim=%%s" % (q["table"], kc), (kv, token))
        except Exception as e:
            log.warning("give back %s:%s: %s", q["table"], kv, e)   # reset_stale() does it later
        return None

    def finish(self, token, ok, ti=None, error=None):
        item = self.active.pop(token, None)
        if not item:
            return
        row = item["row"]
        try:
            self.ses.remove_torrent(item["handle"], lt.options_t.delete_files)
        except Exception:
            try:
                self.ses.remove_torrent(item["handle"])
            except Exception:
                pass
        q = row["_q"]
        kc = q["key_col"]
        kv = row[kc]
        if ok and ti is not None:
            try:
                facts = self.torrent_facts(ti)
                mine = self.store_or_queue(q, row, token, facts)
                if mine is False:
                    log.info("%s:%s %s is not ours any more, nothing stored", q["table"], kv, row["info_hash"])
                elif mine:
                    log.debug("done %s:%s %s name=%r size=%d files=%d in %ds", q["table"], kv, row["info_hash"], facts[0], facts[1], facts[2], time.time() - item["started"])
                # Metadata that came is a success for the yield, whatever the database says.
                self._outcomes.append((time.time(), True))
                self._ended[True] += 1
                return
            except Exception as e:
                error = f"store failed: {e}"
                log.warning("store %s:%s: %s", q["table"], kv, e)
        err = (error or "unknown error")[:255]
        try:
            self.db.query("UPDATE %s SET meta_status='failed', meta_error=%%s, meta_fetched_at=NOW(), meta_claim=NULL WHERE %s=%%s AND meta_claim=%%s" % (q["table"], kc), (err, kv, token))
        except Exception as e:
            log.warning("mark failed %s:%s: %s", q["table"], kv, e)
        log.debug("failed %s:%s %s: %s", q["table"], kv, row["info_hash"], err)
        self._outcomes.append((time.time(), False))
        self._ended[False] += 1

    def say_ended(self):
        lost, found = self._ended
        self._ended = [0, 0]
        log.info("the last hour: %d brought metadata, %d did not, %d under way", found, lost, len(self.active))

    def run(self):
        last_hb = 0
        last_stale = 0
        last_said = time.time()
        while self.running:
            now = time.time()
            if now - last_hb >= self.cfg.poll:
                self.heartbeat()
                last_hb = now
            if now - last_stale >= 60:
                self.reset_stale()
                last_stale = now
            if now - last_said >= 3600:
                self.say_ended()
                last_said = now
            try:
                for a in self.ses.pop_alerts():
                    if isinstance(a, lt.metadata_received_alert):
                        h = a.handle
                        for token, item in list(self.active.items()):
                            if item["handle"] == h:
                                try:
                                    ti = h.torrent_file()
                                except Exception:
                                    ti = None
                                if ti is not None:
                                    self.finish(token, True, ti)
                                break
                    elif isinstance(a, lt.torrent_error_alert):
                        for token, item in list(self.active.items()):
                            if item["handle"] == a.handle:
                                log.debug("torrent error #%s: %s", item["row"].get("id", item["row"]["info_hash"]), a.message())
                                break
            except Exception as e:
                log.warning("alert processing: %s", e)
            for token, item in list(self.active.items()):
                try:
                    st = item["handle"].status()
                    if st.has_metadata:
                        ti = item["handle"].torrent_file()
                        if ti is not None:
                            self.finish(token, True, ti)
                            continue
                    if item["row"]["_q"].get("orderable") and gave_up_without_peers(item["started"], time.time(), getattr(st, "list_peers", 0), getattr(st, "num_peers", 0)):
                        self.finish(token, False, None, f"no peers within {NO_PEERS_SECONDS} s")
                        continue
                except Exception:
                    pass
                if time.time() > item["deadline"]:
                    self.finish(token, False, None, f"timeout (no metadata within {self.cfg.timeout} s)")
            try:
                while len(self.active) < self.working_concurrency():
                    row = self.claim()
                    if not row:
                        break
                    self.start(row)
            except Exception as e:
                log.warning("claim/start: %s", e)
                time.sleep(2)
            time.sleep(0.5)
        for token, item in list(self.active.items()):
            try:
                q = item["row"]["_q"]
                self.db.query("UPDATE %s SET meta_status='pending', meta_claim=NULL WHERE %s=%%s AND meta_claim=%%s" % (q["table"], q["key_col"]), (item["row"][q["key_col"]], token))
                self.ses.remove_torrent(item["handle"], lt.options_t.delete_files)
            except Exception:
                pass
        log.info("stopped")


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return 2
    cfg = Config(sys.argv[1])
    logging.basicConfig(level=getattr(logging, cfg.log_level, logging.INFO), format="%(asctime)s %(levelname)s %(message)s", stream=sys.stdout)
    w = Worker(cfg)

    def stop(signum, frame):
        log.info("signal %s, stopping", signum)
        w.running = False
    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    w.run()
    return 0


if __name__ == "__main__":
    sys.exit(main())
