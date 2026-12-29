"""Which hash of the queue goes next, and how many are fetched at once."""

# One ORDER BY for each claim, and each served by an index: a sort the database makes itself reads millions of rows every time.
# For the same reason what people asked for (meta_priority above -1) and the rest (-1) are two questions.
#     oldest, newest   meta_requested_at   idx_index_meta
#     seeders          last_seeders        idx_index_meta_seed
#     seen             seen_count          idx_index_meta_seen
#     completed        last_completed      idx_index_meta_completed
#     random           info_hash from a random one on, hashes being spread evenly   PRIMARY
ORDER_SELECTORS = ("oldest", "newest", "seeders", "seen", "completed", "random")
ORDER_MODES = ORDER_SELECTORS + ("mix",)

# `whitelist` is a share of the mix and no mode: outside it the whitelist always goes first.
ORDER_MIX_KEYS = ("whitelist",) + ORDER_SELECTORS

# After an upgrade some of them may be missing for a while: the janitor builds them.
ORDER_INDEX = {
    "oldest": "idx_index_meta",
    "newest": "idx_index_meta",
    "seeders": "idx_index_meta_seed",
    "seen": "idx_index_meta_seen",
    "completed": "idx_index_meta_completed",
    "random": None,
    "whitelist": None,
}

ORDER_ROTATION = 100   # claims: one per cent is one of them

META_PRIORITY_BULK = -1   # what the daily budget queues; the panel writes the same

# `any` finds a priority below the bulk one, which neither of the other two would.
CLAIM_LANES = ("priority", "bulk", "any")
ORDER_MIX_DEFAULT = {"whitelist": 0, "oldest": 0, "newest": 15, "seeders": 70,   # whitelist 0: always first
                     "seen": 0, "completed": 0, "random": 15}

ADAPT_WINDOW = 200
ADAPT_MIN_OUTCOMES = 50
ADAPT_MAX_AGE = 3600
ADAPT_LOW = 0.10
ADAPT_VERY_LOW = 0.03


def order_rotation(shares, length=ORDER_ROTATION):
    """`shares` spread over `length` claims, each given to the selector furthest behind its share: a wave of parallel fetches is a mix as well."""
    live = [n for n in ORDER_MIX_KEYS if int(shares.get(n, 0) or 0) > 0]
    if not live:
        return ["oldest"] * length
    total = sum(int(shares[n]) for n in live)
    assigned = dict.fromkeys(live, 0)
    plan = []
    for i in range(1, length + 1):
        pick = max(live, key=lambda n: (int(shares[n]) * i / total - assigned[n], -ORDER_MIX_KEYS.index(n)))
        assigned[pick] += 1
        plan.append(pick)
    return plan


def order_normalise(mode, shares):
    """What stands in the settings as (mode, shares) this worker can act on. An unknown mode is queue order."""
    mode = (mode or "").strip().lower()
    if mode not in ORDER_MODES:
        mode = "oldest"
    clean = {}
    for n in ORDER_MIX_KEYS:
        try:
            v = int(shares.get(n, 0) or 0)
        except (TypeError, ValueError):
            v = 0
        clean[n] = max(0, min(100, v))
    if mode == "mix" and sum(clean.values()) <= 0:
        clean = dict(ORDER_MIX_DEFAULT)
    return mode, clean


def adaptive_concurrency(base, outcomes, now):
    """`base`, halved or quartered while few of the last fetches bring anything; `outcomes`: (when it ended, whether it did) of each."""
    base = max(1, int(base))
    recent = [ok for at, ok in outcomes if now - at <= ADAPT_MAX_AGE]
    if base <= 2 or len(recent) < ADAPT_MIN_OUTCOMES:
        return base
    rate = sum(1 for ok in recent if ok) / float(len(recent))
    if rate >= ADAPT_LOW:
        return base
    floor = min(base, 4)
    return max(floor, base // 2) if rate >= ADAPT_VERY_LOW else max(floor, base // 4)
