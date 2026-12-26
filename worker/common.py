"""What worker.py and federation.py share: the configuration, the connection to the site's database, and what a name may look like."""
import configparser, logging, re, sys, time

try:
    import pymysql
except ImportError as e:
    sys.exit(f"python3-pymysql is required: {e}")

log = logging.getLogger("tracker-db")

DB_DOWN = (pymysql.err.OperationalError, pymysql.err.InterfaceError)

# Empty files some programs put between the real ones, so that each begins at a piece of its own (BEP 47).
PAD_PATH = re.compile(r"(?:^|/)(?:\.pad/\d|_____padding_file_)")

# withoutHiddenMarks() in includes/http.php
HIDDEN_MARKS = dict.fromkeys([0x061C, 0x180E, 0x200B, 0x200E, 0x200F, 0xFEFF, *range(0x202A, 0x202F), *range(0x2060, 0x2065),
                              *range(0x2066, 0x206A), *range(0xFFF9, 0xFFFC)])


def clean_text(s):
    """What the database can hold and nobody can hide in: half of a character would fail the whole write, a hidden mark turns the letters round."""
    return s.encode("utf-8", "ignore").decode("utf-8").translate(HIDDEN_MARKS)


def clean_name(v):
    """cleanTorrentName() in includes/magnet.php; None for no name."""
    if not isinstance(v, str):
        return None
    return re.sub(r"\s+", " ", clean_text(re.sub(r"[\x00-\x1f\x7f]", " ", v))).strip()[:255] or None


def read_config(path):
    cp = configparser.ConfigParser(interpolation=None)   # a password may have a % in it
    if not cp.read(path):
        sys.exit(f"cannot read config {path}")
    return cp


def database(cp, seconds):
    """What [db] says, for Db; `seconds`: the longest a single question may take."""
    db = cp["db"]
    return dict(host=db.get("host", "localhost"), user=db.get("user"), password=db.get("password"), database=db.get("name", "tracker"),
                charset="utf8mb4", autocommit=True, connect_timeout=10, read_timeout=seconds, write_timeout=seconds)


class Db:
    # It goes into a SET statement, and comes from a table the panel writes.
    TZ_RE = re.compile(r"^(?:[+-](?:[01]\d|2[0-3]):[0-5]\d|[A-Za-z][A-Za-z0-9_+-]*(?:/[A-Za-z0-9_+-]+){0,2})$")

    def __init__(self, params):
        self.params = params
        self.conn = None
        self.time_zone = None   # None: the server's own
        self.settings_from = None

    def _connect(self):
        if self.conn is None:
            self.conn = pymysql.connect(**self.params)
            self._apply_time_zone(self.conn)
        return self.conn

    def _apply_time_zone(self, conn):
        """The clock of the panel's own session, on every new connection: with the server's, a time written here is hours off there."""
        if not self.time_zone:
            return
        try:
            with conn.cursor() as cur:
                cur.execute("SET time_zone = %s", (self.time_zone,))
        except Exception as e:
            log.warning("could not adopt the panel's time zone %r: %s", self.time_zone, e)

    def adopt_time_zone(self, tz):
        """Takes the zone the panel has published; True when it changed."""
        tz = (tz or "").strip()
        if tz and not self.TZ_RE.match(tz):
            log.warning("db_time_zone %r does not look like a time zone -- ignoring it", tz[:40])
            return False
        if tz == (self.time_zone or ""):
            return False
        self.time_zone = tz or None
        if self.conn is not None:
            self._apply_time_zone(self.conn)
        log.info("database session clock: %s (published by the panel)", tz or "server default")
        return True

    def drop(self):
        """Forgets this connection; the next question opens another."""
        try:
            if self.conn:
                self.conn.close()
        except Exception:
            pass
        self.conn = None

    def query(self, sql, args=None, fetch=False):
        for attempt in (1, 2):
            try:
                conn = self._connect()
                with conn.cursor(pymysql.cursors.DictCursor) as cur:
                    cur.execute(sql, args or ())
                    if fetch:
                        return cur.fetchall()
                    return cur.rowcount
            except DB_DOWN as e:
                log.warning("db error (%s), reconnecting", e)
                self.drop()
                if attempt == 2:
                    raise
                time.sleep(1)

    def settings(self, keys):
        """The panel's settings, through the view `settings_worker` where root has made one: it has none of the site's secrets."""
        try:
            if self.settings_from is None:
                self.settings_from = "settings_worker" if self.query(
                    "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings_worker'",
                    fetch=True) else "settings"
            rows = self.query("SELECT `key`, `value` FROM %s WHERE `key` IN (%s)" % (self.settings_from, ",".join(["%s"] * len(keys))),
                              list(keys), fetch=True)
            return {str(r["key"]): str(r["value"] or "") for r in rows or []}
        except Exception:
            self.settings_from = None
            raise
