#!/usr/bin/env python3
"""tracker-federation: fetches the names, sizes and file lists other trackers have already found out (v1/federation/export there).

    python3 federation.py /etc/tracker-metadata.conf              one pass, for the timer
    python3 federation.py /etc/tracker-metadata.conf --loop       a pass every fed_pull_minutes
    python3 federation.py /etc/tracker-metadata.conf --peer NAME  one peer only

A hash of the index without a name takes what the peer says. One never seen here is added only with `fed_import_new`, and stays
`fed_new_keep_days`. What this tracker found out itself, the whitelist and the banned hashes are never touched. The peers are in
`fed_peers`, the switches in `settings`: both belong to the panel. Needs python3-pymysql; the rights it needs are in README.md.
"""
import argparse, calendar, gzip, io, json, logging, re, signal, sys, time
import urllib.request
import urllib.error
from urllib.parse import urlsplit

try:
    from common import PAD_PATH, Db, clean_name, clean_text, database, read_config
except ImportError as e:
    sys.exit(f"every .py file of worker/ has to lie in the same folder: {e}")
import pymysql   # common.py has said so when it is missing

log = logging.getLogger("tracker-federation")

HASH_RE = re.compile(r"^[a-f0-9]{40}$")
BEARER_RE = re.compile(r"^[a-f0-9]{16}\.[a-f0-9]{64}$")
DT_RE = re.compile(r"^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$")
# Not the panel's `meta_max_files`: that one means "stop asking DHT for more of this torrent".
MAX_FILES_PER_ROW = 5000
MAX_PAGES_PER_RUN = 200   # the cursor goes on next time
HTTP_TIMEOUT = 60
MAX_COMPRESSED_BYTES = 64 * 1024 * 1024   # of one page, as sent
MAX_LINE_BYTES = 1 * 1024 * 1024   # FED_LINE_BYTES in includes/federation.php: nobody sends a longer row
MAX_EXPANDED_BYTES = 512 * 1024 * 1024   # of one page after gzip, whatever a peer packs
INDEX_ROWS_MAX = 10000000   # indexMaxRows() in includes/index/settings.php
SETTINGS = ("db_time_zone", "fed_enabled", "fed_import_new", "fed_import_mode", "fed_import_batch_rows", "fed_import_batch_bytes", "fed_import_max_seconds",
            "fed_export_max_batch", "fed_new_keep_days", "fed_review_max", "fed_worker_mem_mb", "fed_pull_minutes", "index_keep_files", "index_grace_days", "index_max_rows")
# The same number is in includes/federation.php.
FED_REVIEW_FILES_MAX = 2000


def nn_int(v, lo=0, hi=2**63 - 1):
    try:
        v = int(v)
    except (TypeError, ValueError, OverflowError):
        return None
    return v if lo <= v <= hi else None


def moment(v, now):
    """A date from a peer as seconds; None for one from the future or from before BitTorrent. Older peers send words, in a zone they do not name."""
    if isinstance(v, str) and DT_RE.match(v):
        try:
            v = calendar.timegm(time.strptime(v, "%Y-%m-%d %H:%M:%S"))
        except ValueError:
            return None
    return nn_int(v, 978307200, now) if isinstance(v, (int, float)) else None


def sanitize_path(p):
    """One relative, printable path, or None."""
    if not isinstance(p, str):
        return None
    p = clean_text(p).replace("\\", "/")
    p = "".join(ch for ch in p if ch >= " " and ch != "\x7f")
    p = p.lstrip("/")
    if re.match(r"^[A-Za-z]:", p):
        p = p[2:].lstrip("/")
    parts = [seg for seg in p.split("/") if seg not in ("", ".")]
    if not parts or any(seg == ".." for seg in parts):
        return None
    out = "/".join(parts)[:1000]
    return out or None


def valid_row(r):
    """One row of an export, checked and in our own shape, or None."""
    if not isinstance(r, dict):
        return None
    h = str(r.get("h", "")).lower()
    name = clean_name(r.get("n"))
    # Without a name the row would count as resolved, and this tracker would never ask for the name itself.
    if not HASH_RE.match(h) or name is None:
        return None
    now = int(time.time())
    size = nn_int(r.get("s"))
    fc = nn_int(r.get("fc"), 0, 50_000_000)
    pl = nn_int(r.get("pl"), 0, 2**31 - 1)
    seen = r.get("seen") if isinstance(r.get("seen"), dict) else {}
    first, last = moment(seen.get("f"), now), moment(seen.get("l"), now)
    files = []
    sent = r.get("files")
    # `ft`: the peer had to cut the list, and a search must not answer from a part of a torrent.
    for f in (sent if isinstance(sent, list) and not r.get("ft") else [])[:MAX_FILES_PER_ROW]:
        if not (isinstance(f, list) and len(f) >= 2):
            continue
        p = sanitize_path(f[0])
        s = nn_int(f[1])
        if p is not None and PAD_PATH.search(p):
            size = max(0, size - (s or 0)) if size is not None else None
            fc = max(0, fc - 1) if fc is not None else None
        elif p is not None and s is not None:
            files.append((p, s))
    # `mf` moves the cursor, `mo` is when anybody first found this out; not from the future, or a wrong clock would win for ever.
    mf = nn_int(r.get("mf"), 0, 2**31 - 1) or 0
    mo = min(now, nn_int(r.get("mo"), 0, 2**31 - 1) or mf)
    return {"h": h, "name": name, "size": size, "fc": fc, "pl": pl, "first": first, "last": last, "files": files, "mf": mf, "mo": mo}


def parse_cursor(raw):
    """fed_peers.last_pull_cursor, '<since>:<40 hex>', as (since, hash)."""
    raw = (raw or "").strip()
    m = re.match(r"^(\d{1,12}):([a-f0-9]{40})$", raw)
    if m:
        return int(m.group(1)), m.group(2)
    m = re.match(r"^(\d{1,12}):?$", raw)
    if m:
        return int(m.group(1)), ""
    return 0, ""


def load_settings(db):
    return db.settings(SETTINGS)


def setting_int(cfg, key, default, lo, hi):
    v = nn_int(cfg.get(key, default), -(2**63))
    if v is None:
        v = default
    return max(lo, min(hi, v))


class TimeUp(Exception):
    """The pass has used up its time in the middle of something."""


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """The key goes to the address the owner has typed, and nowhere else: a 3xx is an error."""
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


OPENER = urllib.request.build_opener(NoRedirect)


def safe_url(url):
    """https, or this very machine: the key must not travel in the open."""
    u = urlsplit(url)
    return u.scheme == "https" or (u.scheme == "http" and u.hostname in ("127.0.0.1", "::1", "localhost"))


def ask(peer, since, after, limit, want_files, **more):
    """One request for a page of the peer's export."""
    req = urllib.request.Request(peer["base_url"].rstrip("/") + "/api.php?endpoint=v1/federation/export", method="POST",
                                 data=json.dumps({"since": since, "after": after, "limit": limit, "files": bool(want_files), "gzip": True, **more}).encode(),
                                 headers={"Authorization": "Bearer " + peer["bearer"], "Content-Type": "application/json",
                                          "Accept": "application/x-ndjson, application/json", "User-Agent": "tryhackx-tracker federation.py"})
    return OPENER.open(req, timeout=HTTP_TIMEOUT)


def fetch_page(peer, since, after, limit, want_files):
    """A whole page at once, for a peer that does not know NDJSON yet."""
    with ask(peer, since, after, limit, want_files) as res:
        raw = res.read(MAX_COMPRESSED_BYTES + 1)
        if len(raw) > MAX_COMPRESSED_BYTES:
            raise RuntimeError("peer response exceeds %d compressed bytes" % MAX_COMPRESSED_BYTES)
        if (res.headers.get("Content-Encoding") or "").lower() == "gzip":
            gz = gzip.GzipFile(fileobj=io.BytesIO(raw))
            out = bytearray()
            while True:
                chunk = gz.read(1 << 20)
                if not chunk:
                    break
                out += chunk
                if len(out) > MAX_EXPANDED_BYTES:
                    raise RuntimeError("peer response exceeds %d bytes after decompression" % MAX_EXPANDED_BYTES)
            raw = bytes(out)
    data = json.loads(raw.decode("utf-8", "replace"))
    if not isinstance(data, dict) or not data.get("ok"):
        raise RuntimeError("peer error: %s" % (data.get("error") if isinstance(data, dict) else "not json"))
    return data


def stream_page(peer, since, after, limit, want_files, deadline=None):
    """One page, a line at a time: a page may be hundreds of megabytes, and only one row is held. What comes out is in parse_ndjson()."""
    with ask(peer, since, after, limit, want_files, format="ndjson") as res:
        ctype = (res.headers.get("Content-Type") or "").lower()
        if "ndjson" not in ctype:
            raise NdjsonUnsupported(ctype or "no content-type")
        stream = res
        if (res.headers.get("Content-Encoding") or "").lower() == "gzip":
            stream = gzip.GzipFile(fileobj=res)
        for item in parse_ndjson(stream, deadline):
            yield item


def parse_ndjson(stream, deadline=None):
    """("head" | "row" | "long" | "end", dict) from any binary stream; "long" is a row over MAX_LINE_BYTES, passed over without being held.
    A stream that ends without its trailer is an error: taken for the end of the data, the cursor would step over what never arrived."""
    total = 0
    first = True
    trailer = None
    def take(size):
        nonlocal total
        if deadline and time.monotonic() > deadline:
            raise TimeUp()
        raw = stream.readline(size)
        total += len(raw)
        if total > MAX_EXPANDED_BYTES:
            raise RuntimeError("peer response exceeds %d bytes" % MAX_EXPANDED_BYTES)
        return raw
    while True:
        raw = take(MAX_LINE_BYTES + 1)
        if not raw:
            break
        if len(raw) > MAX_LINE_BYTES and not raw.endswith(b"\n"):
            while raw and not raw.endswith(b"\n"):
                raw = take(1 << 16)
            yield ("long", {})
            continue
        line = raw.strip()
        if not line:
            continue
        try:
            obj = json.loads(line.decode("utf-8", "replace"))
        except ValueError:
            raise RuntimeError("peer sent a line that is not JSON")
        if not isinstance(obj, dict):
            continue
        if first:
            first = False
            if not obj.get("ok"):
                raise RuntimeError("peer error: %s" % obj.get("error", "unknown"))
            yield ("head", obj)
            continue
        if obj.get("end"):
            trailer = obj
            continue
        yield ("row", obj)
    if first:
        raise RuntimeError("peer sent an empty response")
    if trailer is None:
        raise RuntimeError("peer response ended without a trailer — transfer truncated")
    yield ("end", trailer)


class NdjsonUnsupported(Exception):
    """The peer answered with something else: its export is older than the format."""


class ReviewFull(Exception):
    """More rows from this peer wait for a decision than the owner wants to have waiting."""


class Run:
    """What one pass shares between the peers: the settings, the room left for hashes never seen here, and when it has to stop."""
    def __init__(self, db, cfg, seconds):
        self.db = db
        self.cfg = cfg
        self.until = time.monotonic() + seconds
        self.new = str(cfg.get("fed_import_new", "0")) == "1"
        self.review = str(cfg.get("fed_import_mode", "fill")) == "review"
        self.keep_files = str(cfg.get("index_keep_files", "1")) == "1"
        self._room = None

    def room(self, taken=0):
        """Peers fill the index to nine tenths of its limit: what they give is protected, and the rest is for what this tracker sees itself. Counted once."""
        if self._room is None:
            rows = int(self.db.query("SELECT COUNT(*) AS c FROM index_hashes", fetch=True)[0]["c"])
            self._room = max(0, setting_int(self.cfg, "index_max_rows", 200000, 10, INDEX_ROWS_MAX) * 9 // 10 - rows)
        self._room -= taken
        return self._room


def source_of(peer_id):
    """fedSource() in includes/federation.php: whose description a row has."""
    return "fed:#%d" % peer_id


def empty_counters():
    return {"filled": 0, "inserted": 0, "skipped": 0, "full": 0, "queued": 0, "files": 0}


def classify(cur, rows, source, run, counters):
    """(rows for hashes without a name here, rows for hashes never seen here, hashes this very peer has described before)."""
    hashes = [r["h"] for r in rows]
    marks = ",".join(["%s"] * len(hashes))
    cur.execute("SELECT info_hash, meta_status, meta_source, UNIX_TIMESTAMP(meta_origin_at) AS mo"
                " FROM index_hashes WHERE info_hash IN (%s)" % marks, hashes)
    known = {r["info_hash"]: r for r in cur.fetchall()}
    cur.execute(
        "SELECT info_hash FROM whitelist WHERE info_hash IN (%s)"
        " UNION SELECT info_hash FROM banned_hashes WHERE info_hash IN (%s)" % (marks, marks),
        hashes + hashes)
    protected = {r["info_hash"] for r in cur.fetchall()}

    fill, add, again = [], [], []
    for r in rows:
        h = r["h"]
        if h in protected:
            counters["skipped"] += 1
        elif h in known:
            if known[h]["meta_status"] in ("done", "fetching"):
                counters["skipped"] += 1
                if known[h]["meta_source"] == source:
                    again.append(h)
                continue
            # The same description may come round by other peers: its origin tells, not when it arrived.
            mine = known[h]["mo"]
            if mine is not None and r["mo"] and int(mine) >= r["mo"]:
                counters["skipped"] += 1
                continue
            fill.append(r)
        elif not run.new:
            counters["skipped"] += 1
        elif run.room() > len(add):
            add.append(r)
        else:
            counters["full"] += 1
    return fill, add, again


def queue_review(cur, rows, peer, run, counters):
    """Puts the rows where an admin decides about them. What waits is not doubled, and what was rejected is not offered again (IGNORE)."""
    cur.execute("SELECT COUNT(*) AS c FROM fed_review WHERE peer_name = %s AND state = 'pending'", (peer["name"],))
    if int(cur.fetchone()["c"]) >= setting_int(run.cfg, "fed_review_max", 50000, 100, 5000000):
        raise ReviewFull()
    args = []
    for r in rows:
        keep = r["files"][:FED_REVIEW_FILES_MAX]
        args.append((r["h"], peer["id"], peer["name"][:64], r["name"], r["size"], r["fc"], r["pl"], r["mo"] or None,
                     json.dumps(keep, separators=(",", ":")) if keep else None, 1 if len(r["files"]) > FED_REVIEW_FILES_MAX else 0))
    cur.executemany(
        "INSERT IGNORE INTO fed_review"
        " (info_hash, peer_id, peer_name, name, total_size, files_count, piece_length,"
        "  origin_at, files_json, files_truncated)"
        " VALUES (%s, %s, %s, %s, %s, %s, %s, FROM_UNIXTIME(%s), %s, %s)", args)
    counters["queued"] += cur.rowcount


def write_rows(cur, rows, source, keep_days, run, counters):
    """The rows and their files into the index, a hash it has not seen included.

    The worker may have resolved one since classify() asked, and then its result stays. MariaDB sets the columns from left to right, so
    meta_status comes last: every IF() before it reads what it was."""
    cols = ("info_hash, name, first_seen, last_seen, seen_count, last_seeders, last_leechers,"
            " grace_until, protected_until, meta_status, meta_fetched_at, meta_origin_at, meta_source,"
            " total_size, files_count, piece_length")
    tpl = ("(%s, %s, COALESCE(FROM_UNIXTIME(%s), NOW()), COALESCE(FROM_UNIXTIME(%s), NOW()), 1, 0, 0,"
           " NULL, NOW() + INTERVAL %s DAY, 'done', NOW(), COALESCE(FROM_UNIXTIME(%s), NOW()), %s, %s, %s, %s)")
    args = []
    for r in rows:
        args += [r["h"], r["name"], r["first"], r["last"], keep_days, (r["mo"] or None), source, r["size"], r["fc"], r["pl"]]
    ours = "meta_status IN ('done','fetching')"
    sql = ("INSERT INTO index_hashes (" + cols + ") VALUES " + ",".join([tpl] * len(rows)) + " ON DUPLICATE KEY UPDATE"
           + ",".join(" %s = IF(%s, %s, VALUES(%s))" % (c, ours, c, c) for c in
                      ("name", "total_size", "files_count", "piece_length", "meta_source", "meta_fetched_at", "meta_origin_at", "grace_until"))
           + ", meta_error = IF(" + ours + ", meta_error, NULL), meta_claim = IF(" + ours + ", meta_claim, NULL),"
             " meta_status = IF(" + ours + ", meta_status, 'done')")
    cur.execute(sql, args)

    # All of a torrent's files or none: a search would answer from half of it.
    with_files = [r for r in rows if r["files"]] if run.keep_files else []
    if with_files:
        fh = [r["h"] for r in with_files]
        cur.execute("DELETE FROM index_files WHERE info_hash IN (%s)" % ",".join(["%s"] * len(fh)), fh)
        flat = [(r["h"], p, s) for r in with_files for p, s in r["files"]]
        cur.executemany("INSERT INTO index_files (info_hash, path, size) VALUES (%s, %s, %s)", flat)
        counters["files"] += len(flat)


def merge_batch(db, rows, peer, run, counters, cursor=None):
    """Stores some rows and the cursor in one transaction: an interrupted pass loses one batch at the most, and never skips one."""
    if not rows:
        return
    source = source_of(peer["id"])
    keep_days = setting_int(run.cfg, "fed_new_keep_days", 180, 1, 3650)
    conn = db._connect()
    conn.begin()
    try:
        with conn.cursor(pymysql.cursors.DictCursor) as cur:
            fill, add, again = classify(cur, rows, source, run, counters)
            # No poll of this tracker prolongs what only a peer has seen.
            if again:
                cur.execute("UPDATE index_hashes SET protected_until = GREATEST(COALESCE(protected_until, NOW()), NOW() + INTERVAL %s DAY)"
                            " WHERE meta_status = 'done' AND info_hash IN (" + ",".join(["%s"] * len(again)) + ")", [keep_days] + again)
            if run.review and (fill or add):
                queue_review(cur, fill + add, peer, run, counters)
            elif fill or add:
                write_rows(cur, fill + add, source, keep_days, run, counters)
                counters["filled"] += len(fill)
                counters["inserted"] += len(add)
            if cursor is not None:
                cur.execute("UPDATE fed_peers SET last_pull_cursor=%s WHERE id=%s", (cursor, peer["id"]))
        conn.commit()
        if add and not run.review:
            run.room(len(add))
    except BaseException:
        try:
            conn.rollback()
        except Exception:
            pass
        raise


def alarm(seconds):
    """After so many seconds whatever this process waits for ends with TimeUp; 0 puts the alarm out. Windows has no such signal."""
    if hasattr(signal, "setitimer"):
        def ring(*_):
            raise TimeUp()
        signal.signal(signal.SIGALRM, ring)
        signal.setitimer(signal.ITIMER_REAL, max(0.0, seconds))


def sync_peer(db, peer, run, until):
    """Pulls from one peer until it has no more, its share of the time is over or MAX_PAGES_PER_RUN are done. Never raises: one peer must not stop the others."""
    since, after = parse_cursor(peer.get("last_pull_cursor"))
    want_files = int(peer.get("pull_files") or 0) == 1 and run.keep_files
    page_rows = setting_int(run.cfg, "fed_export_max_batch", 2000, 100, 20000)
    batch_rows = setting_int(run.cfg, "fed_import_batch_rows", 500, 25, 5000)
    batch_bytes = setting_int(run.cfg, "fed_import_batch_bytes", 33554432, 1048576, 268435456)
    counters = empty_counters()
    pages = 0
    code, why = "ok", ""
    pending, held = [], 0

    def merge():
        """Stores what is held, and with it how far the pull has got. The alarm waits: a write is not cut in half."""
        nonlocal since, after, pending, held
        alarm(0)
        if pending:
            at = (pending[-1]["mf"] or since, pending[-1]["h"])
            merge_batch(db, pending, peer, run, counters, "%d:%s" % at)
            since, after = at
        pending, held = [], 0

    def hold(obj):
        nonlocal held
        row = valid_row(obj)
        if row is None:
            counters["skipped"] += 1
            return
        pending.append(row)
        held += 200 + 80 * len(row["files"])
        if len(pending) >= batch_rows or held >= batch_bytes:
            merge()
            alarm(until - time.monotonic() + 30)

    try:
        if not safe_url(peer["base_url"]):
            raise RuntimeError("the address does not begin with https://")
        while True:
            if pages >= MAX_PAGES_PER_RUN or time.monotonic() > until:
                code = "more"
                break
            trailer = {}
            alarm(until - time.monotonic() + 30)
            try:
                for kind, obj in stream_page(peer, since, after, page_rows, want_files, until):
                    if kind == "row":
                        hold(obj)
                    elif kind == "long":
                        counters["skipped"] += 1
                    elif kind == "end":
                        trailer = obj
            except NdjsonUnsupported as e:
                # An older peer: only our memory is worse off.
                log.info("[%s] peer has no NDJSON export (%s) — falling back to whole-page JSON", peer["name"], e)
                trailer = fetch_page(peer, since, after, page_rows, want_files)
                for obj in trailer.get("rows") or []:
                    hold(obj)
            merge()
            pages += 1

            nxt = trailer.get("next")
            if isinstance(nxt, dict) and HASH_RE.match(str(nxt.get("after", ""))):
                since, after = nn_int(nxt.get("since"), 0, 2**31 - 1) or since, str(nxt["after"])
            if not trailer.get("has_more"):
                break
    except TimeUp:
        code = "more"
        try:
            merge()
        except Exception as e:
            code, why = "error", str(e)
    except ReviewFull:
        code = "review_full"
    except urllib.error.HTTPError as e:
        code, why = ("slow", e.headers.get("Retry-After") or "") if e.code == 429 else ("redirect", "") if 300 <= e.code < 400 else ("http", str(e.code))
    except Exception as e:
        code, why = "error", str(e)
    finally:
        alarm(0)

    # The panel puts this into words, in the language of whoever reads it.
    said = json.dumps({"s": code, "why": clean_text(why)[:80], "pages": pages, **{k: v for k, v in counters.items() if v}}, separators=(",", ":"))
    log.info("[%s] %s", peer["name"], said)
    db.query("UPDATE fed_peers SET last_pull_at=NOW(), last_pull_cursor=%s, last_status=%s, rows_imported=rows_imported+%s WHERE id=%s",
             ("%d:%s" % (since, after), said if len(said) <= 255 else json.dumps({"s": code}), counters["filled"] + counters["inserted"] + counters["queued"], peer["id"]))
    return counters["filled"] + counters["inserted"] + counters["queued"]


def run_once(db, only_peer=None, force=False, max_seconds=None):
    cfg = load_settings(db)
    db.adopt_time_zone(cfg.get("db_time_zone", ""))
    if str(cfg.get("fed_enabled", "0")) != "1" and not force:
        log.info("federation disabled (fed_enabled=0) — nothing to do")
        return 0
    run = Run(db, cfg, max_seconds if max_seconds is not None else setting_int(cfg, "fed_import_max_seconds", 600, 30, 21600))
    peers = []
    for p in db.query("SELECT id, name, base_url, bearer, pull_enabled, pull_files, last_pull_cursor FROM fed_peers ORDER BY last_pull_at, id", fetch=True):
        if only_peer and p["name"] != only_peer or not force and int(p.get("pull_enabled") or 0) != 1:
            continue
        p["bearer"] = (p.get("bearer") or "").strip().lower()   # older rows may have it in capitals
        if not BEARER_RE.match(p["bearer"]):
            log.info("[%s] skipped: no outbound bearer configured", p["name"])
            continue
        peers.append(p)
    total = 0
    for i, p in enumerate(peers):
        # The one asked longest ago goes first, and each gets an equal part of the time that is left.
        total += sync_peer(db, p, run, time.monotonic() + max(0, run.until - time.monotonic()) / (len(peers) - i))
    return total


def cap_memory(mb):
    """A ceiling on this process's memory: whatever slips past the other limits ends this process and not the machine. None where there is no such thing."""
    if mb <= 0:
        return None
    try:
        import resource
    except ImportError:
        return None
    try:
        soft, hard = resource.getrlimit(resource.RLIMIT_AS)
        want = mb * 1024 * 1024
        if hard != resource.RLIM_INFINITY and want > hard:
            want = hard
        resource.setrlimit(resource.RLIMIT_AS, (want, hard))
        return want
    except (ValueError, OSError):
        return None


def purge_peer(db, peer, dry_run=False, batch=500, step=20000):
    """Takes back everything one peer has ever given; `peer` is its name, or "#<id>" of one that has been deleted. The rows stay, without their description.
    Once over the table by its key, `step` rows at a time: there is no index on the source. `batch` rows are changed in one transaction."""
    if re.match(r"^#\d+$", peer):
        peer_id = int(peer[1:])
    else:
        found = db.query("SELECT id FROM fed_peers WHERE name = %s", (peer,), fetch=True)
        if not found:
            log.info("purge: there is no peer called %s", peer)
            return 0
        peer_id = int(found[0]["id"])
    source = source_of(peer_id)
    grace = setting_int(load_settings(db), "index_grace_days", 3, 1, 90)
    done, after = 0, ""
    conn = db._connect()
    while True:
        with conn.cursor(pymysql.cursors.DictCursor) as cur:
            cur.execute("SELECT info_hash, meta_source FROM index_hashes WHERE info_hash > %s ORDER BY info_hash LIMIT %s", (after, step))
            rows = cur.fetchall()
        if not rows:
            break
        after = rows[-1]["info_hash"]
        theirs = [r["info_hash"] for r in rows if r["meta_source"] == source]
        for at in range(0, 0 if dry_run else len(theirs), batch):
            hashes = theirs[at:at + batch]
            marks = ",".join(["%s"] * len(hashes))
            conn.begin()
            try:
                with conn.cursor() as cur:
                    cur.execute("DELETE FROM index_files WHERE info_hash IN (%s)" % marks, hashes)
                    cur.execute(
                        "UPDATE index_hashes SET name=NULL, total_size=NULL, files_count=NULL,"
                        " piece_length=NULL, meta_status='none', meta_source=NULL, meta_fetched_at=NULL,"
                        " meta_origin_at=NULL, meta_error=NULL, meta_claim=NULL, meta_priority=-1,"
                        " meta_requested_at=NULL, meta_claimed_at=NULL, protected_until=NULL,"
                        " grace_until=NOW() + INTERVAL %%s DAY"
                        " WHERE meta_source=%%s AND info_hash IN (%s)" % marks, [grace, source] + hashes)
                conn.commit()
            except Exception:
                try:
                    conn.rollback()
                except Exception:
                    pass
                raise
            try:
                with conn.cursor() as cur:
                    cur.execute("DELETE FROM index_catalog WHERE info_hash IN (%s)" % marks, hashes)
                conn.commit()
            except Exception as e:
                try:
                    conn.rollback()
                except Exception:
                    pass
                if done == 0 and at == 0:
                    log.info("purge %s: index_catalog not updated (%s) — the janitor's walk will catch up", peer, e)
        if theirs:
            done += len(theirs)
            log.info("purge %s: %d row(s), %d%% of the index", peer, done, int(after[:4], 16) * 100 // 65536)
    if dry_run:
        log.info("dry run — nothing written")
        return done
    # What has been taken back can only come again from the beginning.
    db.query("DELETE FROM fed_review WHERE peer_id=%s OR peer_name=%s", (peer_id, peer))
    db.query("UPDATE fed_peers SET last_pull_cursor='', rows_imported=0 WHERE id=%s", (peer_id,))
    log.info("purge %s: done, %d row(s) returned to unresolved", peer, done)
    return done


def main():
    ap = argparse.ArgumentParser(description="Federation metadata importer")
    ap.add_argument("conf", help="path to tracker-metadata.conf (its [db] section is used)")
    ap.add_argument("--loop", action="store_true", help="run forever, sleeping fed_pull_minutes between passes")
    ap.add_argument("--peer", help="sync only the peer with this name")
    ap.add_argument("--force", action="store_true", help="ignore fed_enabled / pull_enabled flags")
    ap.add_argument("--purge", metavar="PEER",
                    help="undo everything imported from PEER (its name, or '#<id>' of one that has been deleted): its rows go "
                         "back to unresolved (the hashes and their local history stay). Combine with --dry-run to only count.")
    ap.add_argument("--dry-run", action="store_true", help="with --purge: count, change nothing")
    ap.add_argument("--max-seconds", type=int, default=None,
                    help="time budget for one pass (default: the fed_import_max_seconds setting)")
    ap.add_argument("--mem-mb", type=int, default=None,
                    help="hard address-space ceiling in MB (default: the fed_worker_mem_mb setting, 256)")
    args = ap.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    db = Db(database(read_config(args.conf), 120))
    mem_mb = args.mem_mb
    if mem_mb is None:
        try:
            mem_mb = setting_int(load_settings(db), "fed_worker_mem_mb", 256, 64, 4096)
        except Exception:
            mem_mb = 256
    capped = cap_memory(mem_mb)
    if capped:
        log.info("address space capped at %d MB", capped // (1024 * 1024))

    if args.purge:
        db.adopt_time_zone(load_settings(db).get("db_time_zone", ""))
        purge_peer(db, args.purge, args.dry_run)
        return
    if not args.loop:
        run_once(db, args.peer, args.force, args.max_seconds)
        return
    while True:
        try:
            run_once(db, args.peer, args.force, args.max_seconds)
        except Exception as e:
            log.warning("pass failed: %s", e)
        cfg = {}
        try:
            cfg = load_settings(db)
        except Exception:
            pass
        time.sleep(setting_int(cfg, "fed_pull_minutes", 60, 5, 1440) * 60)


if __name__ == "__main__":
    main()
