"""What a magnet names is somebody else's word: for it this server goes only to addresses of the public internet."""
import ipaddress, socket, time
from concurrent.futures import ThreadPoolExecutor
from urllib.parse import urlsplit, urlunsplit

TRACKER_SCHEMES = ("http", "https", "udp")
TRACKER_DNS_TIMEOUT = 3.0
TRACKER_DNS_TTL = 600
TRACKER_DNS_FAIL_TTL = 60
_dns_pool = None
_dns_cache = {}


def address_is_public(addr):
    """Not loopback, private, link-local, shared, multicast, reserved or unspecified. An IPv4 address inside IPv6 is judged as itself."""
    try:
        ip = ipaddress.ip_address(str(addr).split('%', 1)[0].strip('[]'))
    except ValueError:
        return False
    if ip.version == 6:
        if ip.ipv4_mapped is not None:
            ip = ip.ipv4_mapped
        elif ip.sixtofour is not None and not ip.sixtofour.is_global:
            return False
        elif ip.teredo is not None and not ip.teredo[1].is_global:
            return False
    return bool(ip.is_global) and not ip.is_multicast and not ip.is_reserved


def resolve_host(host, port, timeout=TRACKER_DNS_TIMEOUT):
    """Every address of `host`, or [] when there is none within `timeout` seconds; remembered for TRACKER_DNS_TTL."""
    global _dns_pool
    key = (str(host).lower(), int(port))
    now = time.time()
    hit = _dns_cache.get(key)
    if hit and hit[0] > now:
        return list(hit[1])
    if _dns_pool is None:
        _dns_pool = ThreadPoolExecutor(max_workers=4, thread_name_prefix="dns")
    fut = _dns_pool.submit(socket.getaddrinfo, host, port, 0, socket.SOCK_STREAM)
    try:
        addrs = sorted({ai[4][0] for ai in fut.result(timeout=timeout)})
    except Exception:
        addrs = []
    _dns_cache[key] = (now + (TRACKER_DNS_TTL if addrs else TRACKER_DNS_FAIL_TTL), addrs)
    if len(_dns_cache) > 5000:
        for k in [k for k, v in _dns_cache.items() if v[0] <= now]:
            _dns_cache.pop(k, None)
    return addrs


def tracker_allowed(url, resolve=resolve_host):
    """(True, the URL to use) or (False, why). A UDP tracker is pinned to the address that was checked: the next lookup may be answered differently."""
    try:
        parts = urlsplit(str(url or "").strip())
        scheme = parts.scheme.lower()
        host = parts.hostname
        port = parts.port
    except ValueError:
        return False, "not an address"
    if scheme not in TRACKER_SCHEMES:
        return False, "scheme %r" % scheme
    if not host:
        return False, "no host"
    if parts.username is not None or parts.password is not None:
        return False, "credentials in the address"
    if port is None:
        port = {"http": 80, "https": 443}.get(scheme)
    if not port:
        return False, "no port"
    try:
        literal = ipaddress.ip_address(host)
    except ValueError:
        literal = None
    addrs = [str(literal)] if literal is not None else resolve(host, port)
    if not addrs:
        return False, "does not resolve"
    bad = [a for a in addrs if not address_is_public(a)]
    if bad:
        return False, "resolves to a non-public address (%s)" % bad[0]
    if scheme == "udp" and literal is None:
        a = addrs[0]
        netloc = ("[%s]" % a if ":" in a else a) + ":%d" % port
        return True, urlunsplit((parts.scheme, netloc, parts.path, parts.query, parts.fragment))
    return True, str(url).strip()


def filter_magnet_trackers(trackers, own=(), resolve=resolve_host):
    """(kept, [(url, why)]) of a magnet's trackers. `own`, the operator's, are in neither: the caller adds them as written."""
    kept, dropped, own = [], [], set(own or ())
    for t in trackers or ():
        t = str(t or "").strip()
        if not t or t in own:
            continue
        ok, val = tracker_allowed(t, resolve)
        if ok:
            kept.append(val)
        else:
            dropped.append((t, val))
    return list(dict.fromkeys(kept)), dropped


def public_peers(peers):
    """A magnet's direct peers (x.pe=) on the public internet."""
    out = []
    for p in peers or ():
        try:
            if address_is_public(p[0]):
                out.append(p)
        except Exception:
            continue
    return out
