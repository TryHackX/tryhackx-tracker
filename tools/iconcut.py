#!/usr/bin/env python3
"""Cut the characters the site draws out of an icon font.

Reads one JSON object from standard input:
  {"fonts": [{"src": "whole.woff2", "dst": "small.woff2", "codes": [61452, ...]}, ...]}
writes every "dst" and prints {"fonts": [{"bytes": N, "codes": [...]}, ...]}. A font that cannot be cut has {"error": "..."}
in its place; {"error": "brotli"} alone says that the module is missing.
Needs python3-brotli (Debian) and nothing else.
"""
import json
import os
import struct
import sys

TAGS = ('cmap head hhea hmtx maxp name OS/2 post cvt_ fpgm glyf loca prep CFF_ VORG EBDT EBLC gasp hdmx kern LTSH PCLT VDMX vhea vmtx '
        'BASE GDEF GPOS GSUB EBSC JSTF MATH CBDT CBLC COLR CPAL SVG_ sbix acnt avar bdat bloc bsln cvar fdsc feat fmtx fvar gvar hsty '
        'just lcar mort morx opbd prop trak Zapf Silf Glat Gloc Feat Sill').replace('_', ' ')
TAGS = [TAGS[i:i + 4] for i in range(0, len(TAGS), 5)]
KEPT = ('OS/2', 'name', 'cvt ', 'fpgm', 'prep', 'gasp')
OUTLINES = {0x00010000: 'glyf', 0x4F54544F: 'CFF '}


class Unfit(Exception):
    pass


def u16(b, p):
    return struct.unpack_from('>H', b, p)[0]


def u32(b, p):
    return struct.unpack_from('>I', b, p)[0]


def number(b, p):
    v = 0
    for _ in range(5):
        c = b[p]
        p += 1
        v = v << 7 | c & 127
        if c < 128:
            return v, p
    raise Unfit('a damaged table list')


def as_number(v):
    out = bytes([v & 127])
    while v > 127:
        v >>= 7
        out = bytes([v & 127 | 128]) + out
    return out


def read_font(data):
    if data[:4] != b'wOF2':
        raise Unfit('not a WOFF2 file')
    flavor, count, packed = u32(data, 4), u16(data, 12), u32(data, 20)
    if flavor not in OUTLINES:
        raise Unfit('an unknown kind of outlines')
    p, sizes = 48, []
    for _ in range(count):
        flags = data[p]
        p += 1
        if flags & 63 == 63:
            tag = data[p:p + 4].decode('latin-1')
            p += 4
        else:
            tag = TAGS[flags & 63]
        size, p = number(data, p)
        if flags >> 6 != (3 if tag in ('glyf', 'loca') else 0):
            raise Unfit('packed outlines')
        sizes.append((tag, size))
    body = brotli.decompress(data[p:p + packed])
    if len(body) != sum(s for _, s in sizes):
        raise Unfit('a damaged font')
    tables, p = {}, 0
    for tag, size in sizes:
        tables[tag] = body[p:p + size]
        p += size
    return flavor, tables


def write_font(flavor, tables):
    rows, body, size = b'', b'', 12 + 16 * len(tables)
    order = sorted(t for t in tables if t != 'loca')
    if 'glyf' in tables:
        order.insert(order.index('glyf') + 1, 'loca')
    for tag in order:
        t = tables[tag]
        rows += bytes([TAGS.index(tag) | (192 if tag in ('glyf', 'loca') else 0)]) + as_number(len(t))
        body += t
        size += len(t) + 3 & ~3
    packed = brotli.compress(body, mode=brotli.MODE_FONT, quality=11)
    pad = -(48 + len(rows) + len(packed)) % 4
    head = struct.pack('>4sIIHHIIHHIIIII', b'wOF2', flavor, 48 + len(rows) + len(packed) + pad, len(order), 0, size, len(packed), 1, 0, 0, 0, 0, 0, 0)
    return head + rows + packed + b'\0' * pad


def read_cmap(b):
    out = {}
    for i in range(u16(b, 2)):
        platform, o = u16(b, 4 + 8 * i), u32(b, 8 + 8 * i)
        kind = u16(b, o)
        if platform not in (0, 3):
            continue
        if kind == 4:
            n = u16(b, o + 6) // 2
            for s in range(n):
                end, start = u16(b, o + 14 + 2 * s), u16(b, o + 16 + 2 * (n + s))
                delta, at = u16(b, o + 16 + 2 * (2 * n + s)), o + 16 + 2 * (3 * n + s)
                shift = u16(b, at)
                for c in range(start, end + 1):
                    if c == 0xFFFF:
                        continue
                    g = c if not shift else u16(b, at + shift + 2 * (c - start))
                    g = g + delta & 0xFFFF if g or not shift else 0
                    if g:
                        out.setdefault(c, g)
        elif kind == 12:
            for g in range(u32(b, o + 12)):
                first, last, glyph = struct.unpack_from('>III', b, o + 16 + 12 * g)
                if last - first > 0x10FFFF:
                    raise Unfit('a damaged character list')
                for c in range(first, last + 1):
                    out.setdefault(c, glyph + c - first)
    return out


def write_cmap(rows):
    low = [r for r in rows if r[0] < 0xFFFF]
    runs = []
    for c, g in low:
        if runs and c == runs[-1][1] + 1 and g - c == runs[-1][2]:
            runs[-1][1] = c
        else:
            runs.append([c, c, g - c])
    runs.append([0xFFFF, 0xFFFF, 1])
    n = len(runs)
    step = 1
    while step * 2 <= n:
        step *= 2
    short = struct.pack('>HHHH', 2 * n, 2 * step, step.bit_length() - 1, 2 * (n - step))
    short += b''.join(struct.pack('>H', r[1]) for r in runs) + b'\0\0'
    short += b''.join(struct.pack('>H', r[0]) for r in runs)
    short += b''.join(struct.pack('>H', r[2] & 0xFFFF) for r in runs) + b'\0\0' * n
    short = struct.pack('>HHH', 4, 6 + len(short), 0) + short
    parts = [(3, 1, short)]
    if len(low) != len(rows):
        parts.append((3, 10, struct.pack('>HHIII', 12, 0, 16 + 12 * len(rows), 0, len(rows)) + b''.join(struct.pack('>III', c, c, g) for c, g in rows)))
    out, at = struct.pack('>HH', 0, len(parts)), 4 + 8 * len(parts)
    for platform, coding, b in parts:
        out += struct.pack('>HHI', platform, coding, at)
        at += len(b)
    return out + b''.join(b for _, _, b in parts)


def read_index(b, p):
    n = u16(b, p)
    if not n:
        return [], p + 2
    size = b[p + 2]
    at = [int.from_bytes(b[p + 3 + i * size:p + 3 + (i + 1) * size], 'big') for i in range(n + 1)]
    base = p + 2 + (n + 1) * size
    return [b[base + at[i]:base + at[i + 1]] for i in range(n)], base + at[-1]


def write_index(items):
    if not items:
        return b'\0\0'
    at, ends = 1, [1]
    for i in items:
        at += len(i)
        ends.append(at)
    size = (at.bit_length() + 7) // 8
    return struct.pack('>HB', len(items), size) + b''.join(e.to_bytes(size, 'big') for e in ends) + b''.join(items)


def read_dict(b):
    out, p, start = [], 0, 0
    while p < len(b):
        c = b[p]
        p += 1
        if c <= 21:
            end = p - 1
            if c == 12:
                c = 1200 + b[p]
                p += 1
            out.append((c, b[start:end]))
            start = p
        elif c == 28:
            p += 2
        elif c == 29:
            p += 4
        elif c == 30:
            while b[p] & 15 != 15:
                p += 1
            p += 1
        elif 247 <= c <= 254:
            p += 1
    return out


def integers(b):
    out, p = [], 0
    while p < len(b):
        c = b[p]
        if c == 28:
            out.append(struct.unpack_from('>h', b, p + 1)[0])
            p += 3
        elif c == 29:
            out.append(struct.unpack_from('>i', b, p + 1)[0])
            p += 5
        elif 32 <= c <= 246:
            out.append(c - 139)
            p += 1
        elif 247 <= c <= 250:
            out.append((c - 247) * 256 + b[p + 1] + 108)
            p += 2
        elif 251 <= c <= 254:
            out.append((251 - c) * 256 - b[p + 1] - 108)
            p += 2
        else:
            raise Unfit('an unexpected number in the outlines')
    return out


def integer(v):
    return b'\x1d' + struct.pack('>i', v)


def cut_cff(b, glyphs):
    names, p = read_index(b, b[2])
    tops, p = read_index(b, p)
    strings, p = read_index(b, p)
    shared, p = read_index(b, p)
    if len(tops) != 1:
        raise Unfit('more than one font in the outlines')
    top = read_dict(tops[0])
    have = dict(top)
    if 1230 in have or 17 not in have or 18 not in have:
        raise Unfit('outlines written in an unexpected way')
    drawn, _ = read_index(b, integers(have[17])[0])
    size, at = integers(have[18])
    private, own = b[at:at + size], b''
    inner = read_dict(private)
    if 19 in dict(inner):
        own = write_index(read_index(b, at + integers(dict(inner)[19])[0])[0])
        private = b''.join(v + bytes([k] if k < 1200 else [12, k - 1200]) for k, v in inner if k != 19)
        private += integer(len(private) + 6) + b'\x13'
    kept, told = [], []
    for k, v in top:
        if k in (0, 1, 2, 3, 4, 1200, 1221, 1222):
            sid = integers(v)[0]
            if sid >= 391:
                if strings[sid - 391] not in told:
                    told.append(strings[sid - 391])
                v = integer(391 + told.index(strings[sid - 391]))
        if k not in (13, 14, 15, 16, 17, 18):
            kept.append((k, v))
    if len(glyphs) > 391:
        raise Unfit('too many characters for one small file')
    glyph_index = write_index([drawn[g] for g in glyphs])
    # The names of glyphs are read by nobody here: the first of the names every font knows are given in turn.
    charset = b'\2' + struct.pack('>HH', 1, len(glyphs) - 2) if len(glyphs) > 1 else b'\0'

    def head(starts):
        d = b''.join(v + bytes([k] if k < 1200 else [12, k - 1200]) for k, v in kept)
        d += integer(starts[0]) + b'\x0f' + integer(starts[1]) + b'\x11' + integer(len(private)) + integer(starts[2]) + b'\x12'
        return b[:b[2]] + write_index(names) + write_index([d]) + write_index(told) + write_index(shared)

    first = len(head((0, 0, 0)))
    out = head((first, first + len(charset), first + len(charset) + len(glyph_index)))
    return out + charset + glyph_index + private + own


def cut_glyf(tables, glyphs):
    long, b, loca = u16(tables['head'], 50), tables['glyf'], tables['loca']

    def outline(g):
        a, z = (u32(loca, 4 * g), u32(loca, 4 * g + 4)) if long else (2 * u16(loca, 2 * g), 2 * u16(loca, 2 * g + 2))
        return b[a:z]

    def parts(o):
        p, out = 10, []
        while True:
            flags = u16(o, p)
            out.append(p + 2)
            p += 4 + (4 if flags & 1 else 2) + (2 if flags & 8 else 4 if flags & 64 else 8 if flags & 128 else 0)
            if not flags & 32:
                return out

    glyphs = list(glyphs)
    i = 0
    while i < len(glyphs):
        o = outline(glyphs[i])
        if len(o) and o[0] & 128:
            glyphs += [g for g in dict.fromkeys(u16(o, p) for p in parts(o)) if g not in glyphs]
        i += 1
    out, ends = b'', [0]
    for g in glyphs:
        o = bytearray(outline(g))
        if len(o) and o[0] & 128:
            for p in parts(o):
                struct.pack_into('>H', o, p, glyphs.index(u16(o, p)))
        out += bytes(o) + b'\0' * (-len(o) % 4)
        ends.append(len(out))
    return out, b''.join(struct.pack('>I', e) for e in ends), glyphs


def read_cover(b, p):
    if u16(b, p) == 1:
        return [u16(b, p + 4 + 2 * i) for i in range(u16(b, p + 2))]
    return [g for i in range(u16(b, p + 2)) for g in range(u16(b, p + 4 + 6 * i), u16(b, p + 6 + 6 * i) + 1)]


def read_swaps(b, glyphs):
    """What the font draws in place of a glyph: [(feature, [(glyph, ..., drawn), ...]), ...]. The second layer of an icon is made so."""
    out, features, top = [], u16(b, 6), u16(b, 8)
    for n in range(u16(b, features)):
        at, rows = features + u16(b, features + 6 + 6 * n), []
        for i in range(u16(b, at + 2)):
            look = top + u16(b, top + 2 + 2 * u16(b, at + 4 + 2 * i))
            for s in range(u16(b, look + 4)):
                rows += read_swap(b, u16(b, look), look + u16(b, look + 6 + 2 * s), glyphs)
        if rows:
            out.append((b[features + 2 + 6 * n:features + 6 + 6 * n], rows))
    return out


def read_swap(b, kind, at, glyphs):
    if kind == 7:
        kind, at = u16(b, at + 2), at + u32(b, at + 4)
    if kind not in (1, 4):
        return []
    out = []
    for n, first in enumerate(read_cover(b, at + u16(b, at + 2))):
        if first not in glyphs:
            continue
        if kind == 1:
            out.append((first, first + u16(b, at + 4) & 0xFFFF if u16(b, at) == 1 else u16(b, at + 6 + 2 * n)))
            continue
        group = at + u16(b, at + 6 + 2 * n)
        for j in range(u16(b, group)):
            row = group + u16(b, group + 2 + 2 * j)
            rest = [u16(b, row + 4 + 2 * k) for k in range(u16(b, row + 2) - 1)]
            if all(g in glyphs for g in rest):
                out.append((first, *rest, u16(b, row)))
    return out


def words(*numbers):
    return struct.pack('>%dH' % len(numbers), *numbers)


def placed(items, at):
    out = b''
    for i in items:
        out += words(at)
        at += len(i)
    return out + b''.join(items)


def write_swaps(features):
    looks, listed = [], []
    for tag, rows in features:
        own = []
        for kind in (1, 4):
            some = sorted(r for r in rows if (len(r) == 2) == (kind == 1))
            firsts = sorted({r[0] for r in some})
            if not some:
                continue
            if kind == 1:
                body = words(len(some), *(r[1] for r in some))
            else:
                groups = [[words(r[-1], len(r) - 1, *r[1:-1]) for r in some if r[0] == f] for f in firsts]
                groups = [words(len(g)) + placed(g, 2 + 2 * len(g)) for g in groups]
                body = words(len(groups)) + placed(groups, 6 + 2 * len(groups))
            own.append(len(looks))
            looks.append(words(kind, 0, 1, 8) + words(1 if kind == 4 else 2, 4 + len(body)) + body + words(1, len(firsts), *firsts))
        listed.append((tag, words(0, len(own), *own)))
    scripts = words(1) + b'DFLT' + words(8, 4, 0, 0, 0xFFFF, len(listed), *range(len(listed)))
    at, heads = 2 + 6 * len(listed), b''
    for tag, body in listed:
        heads += tag + words(at)
        at += len(body)
    names = words(len(listed)) + heads + b''.join(body for _, body in listed)
    return words(1, 0, 10, 10 + len(scripts), 10 + len(scripts) + len(names)) + scripts + names + words(len(looks)) + placed(looks, 2 + 2 * len(looks))


def cut(data, codes):
    flavor, t = read_font(data)
    missing = [x for x in ('cmap', 'head', 'hhea', 'hmtx', 'maxp', 'post', OUTLINES[flavor]) if x not in t]
    if missing:
        raise Unfit('no table ' + missing[0].strip())
    count = u16(t['maxp'], 4)
    known = read_cmap(t['cmap'])
    codes = sorted(c for c in set(codes) if 0 < known.get(c, 0) < count)
    if not codes:
        raise Unfit('none of the characters is in the font')
    glyphs = [0] + list(dict.fromkeys(known[c] for c in codes))
    out = {k: t[k] for k in KEPT if k in t}
    swaps = read_swaps(t['GSUB'], set(glyphs)) if 'GSUB' in t else []
    glyphs += [g for g in dict.fromkeys(r[-1] for _, rows in swaps for r in rows) if g not in glyphs]
    if max(glyphs) >= count:
        raise Unfit('a damaged font')
    if OUTLINES[flavor] == 'CFF ':
        out['CFF '] = cut_cff(t['CFF '], glyphs)
    else:
        out['glyf'], out['loca'], glyphs = cut_glyf(t, glyphs)
    wide, metrics = u16(t['hhea'], 34), t['hmtx']
    out['hmtx'] = b''.join(metrics[4 * min(g, wide - 1):4 * min(g, wide - 1) + 2]
                           + (metrics[4 * g + 2:4 * g + 4] if g < wide else metrics[4 * wide + 2 * (g - wide):4 * wide + 2 * (g - wide) + 2]) for g in glyphs)
    size = struct.pack('>H', len(glyphs))
    out['hhea'] = t['hhea'][:34] + size
    out['maxp'] = t['maxp'][:4] + size + t['maxp'][6:]
    out['head'] = t['head'][:50] + (b'\0\1' if 'glyf' in out else t['head'][50:52]) + t['head'][52:]
    out['post'] = b'\0\3\0\0' + t['post'][4:32]
    out['cmap'] = write_cmap([(c, glyphs.index(known[c])) for c in codes])
    if swaps:
        out['GSUB'] = write_swaps([(tag, [tuple(glyphs.index(g) for g in r) for r in rows]) for tag, rows in swaps])
    return write_font(flavor, out), codes


def main():
    try:
        import resource
        resource.setrlimit(resource.RLIMIT_AS, (1 << 29, 1 << 29))
        resource.setrlimit(resource.RLIMIT_CPU, (60, 60))
    except (ImportError, ValueError, OSError):
        pass
    done = []
    for f in json.load(sys.stdin)['fonts']:
        try:
            with open(f['src'], 'rb') as h:
                small, codes = cut(h.read(), f['codes'])
            with open(f['dst'] + '.new', 'wb') as h:
                h.write(small)
            os.replace(f['dst'] + '.new', f['dst'])
            done.append({'bytes': len(small), 'codes': codes})
        except Unfit as e:
            done.append({'error': str(e)})
        except (IndexError, KeyError, ValueError, OSError, MemoryError, struct.error, brotli.error) as e:
            done.append({'error': 'a damaged font (%s)' % type(e).__name__})
    print(json.dumps({'fonts': done}))


if __name__ == '__main__':
    try:
        import brotli
    except ImportError:
        print(json.dumps({'error': 'brotli'}))
        sys.exit(1)
    main()
