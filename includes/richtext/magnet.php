<?php

function richtextMagnetClicksPrune(PDO $db, array $cfg): int {
    $n = (int)$db->exec("DELETE FROM magnet_click_log WHERE day < UTC_DATE() - INTERVAL 2 DAY");
    if (($cfg['magnet_clicks_swept'] ?? '') === date('Y-m-d')) return $n;
    $gone = $db->query("SELECT c.info_hash FROM magnet_clicks c LEFT JOIN index_hashes i ON i.info_hash = c.info_hash LEFT JOIN whitelist w ON w.info_hash = c.info_hash
                         WHERE c.last_at < NOW() - INTERVAL 30 DAY AND i.info_hash IS NULL AND w.info_hash IS NULL LIMIT 1000")->fetchAll(PDO::FETCH_COLUMN);
    if ($gone) $db->prepare("DELETE FROM magnet_clicks WHERE info_hash IN (" . implode(',', array_fill(0, count($gone), '?')) . ")")->execute($gone);
    if (count($gone) < 1000) setSettings($db, ['magnet_clicks_swept' => date('Y-m-d')]);
    return $n + count($gone);
}

function richtextBytes(int $n): string {
    $u = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
    $v = (float)max(0, $n);
    $i = 0;
    while ($v >= 1024 && $i < count($u) - 1) { $v /= 1024; $i++; }
    $d = $i === 0 ? 0 : ($v >= 100 ? 0 : ($v >= 10 ? 1 : 2));
    $dot = langCurrent() !== 'en' ? ',' : '.';
    return number_format($v, $d, $dot, '') . ' ' . $u[$i];
}

function richtextMagnetParse(string $raw): ?array {
    $u = trim((string)preg_replace('/[\r\n\t]+/', '', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $u = str_replace(' ', '%20', $u);
    if (strlen($u) > 12000 || !preg_match('/^magnet:\?([^\s<>"\'`]+)$/i', $u, $q)) return null;
    $hash = null;
    $dn = '';
    $xl = 0;
    $tr = [];
    foreach (explode('&', $q[1]) as $pair) {
        $eq = strpos($pair, '=');
        if ($eq === false) continue;
        $k = strtolower(substr($pair, 0, $eq));
        $v = substr($pair, $eq + 1);
        if ($k === 'xt' && $hash === null && preg_match('/^urn:btih:([0-9a-f]{40}|[a-z2-7]{32})$/iD', rawurldecode($v), $m)) {
            $hash = strlen($m[1]) === 40 ? strtolower($m[1]) : strtolower((string)base32ToHex($m[1]));
        } elseif ($k === 'dn' && $dn === '') {
            $dn = mb_substr((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub(rawurldecode(str_replace('+', ' ', $v)), 'UTF-8')), 0, 500);
        } elseif ($k === 'xl' && $xl === 0 && preg_match('/^\d{1,16}$/', $v)) {
            $xl = (int)$v;
        } elseif ($k === 'tr' && count($tr) < 30) {
            $t = rawurldecode($v);
            if (preg_match('#^(?:https?|udp)://[^\s<>"\'`\\\\]{1,500}$#i', $t)) $tr[$t] = true;
        }
    }
    if ($hash === null || !preg_match('/^[0-9a-f]{40}$/', $hash)) return null;
    $dn = trim($dn);
    $uri = 'magnet:?xt=urn:btih:' . $hash . ($dn !== '' ? '&dn=' . rawurlencode($dn) : '') . ($xl > 0 ? '&xl=' . $xl : '');
    foreach (array_keys($tr) as $t) $uri .= '&tr=' . rawurlencode((string)$t);
    return ['hash' => $hash, 'dn' => $dn, 'size' => $xl, 'uri' => $uri];
}

function richtextMagnetName(string $raw, bool $fromDn): string {
    $n = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($raw, 'UTF-8'));
    if ($fromDn) $n = (string)preg_replace('/[_.]+/', ' ', $n);
    $n = trim((string)preg_replace('/\s+/u', ' ', $n));
    return mb_strlen($n) > 300 ? mb_substr($n, 0, 299) . '…' : $n;
}

function richtextMagnetCan(array $cfg): bool {
    if (isset($cfg['rt_magnet_uri'])) return (string)$cfg['rt_magnet_uri'] === '1';
    if (!function_exists('getDb')) return false;
    try {
        return userCan(getDb(), $cfg, 'index.magnet');
    } catch (\Throwable $e) {
        return false;
    }
}

function richtextMagnetCard(array $m, array $cfg, string $label = ''): string {
    $self = strtolower(trim((string)($cfg['rt_magnet_self'] ?? '')));
    if ($self !== '' && $self === $m['hash'] && ($cfg['rt_magnet_self_show'] ?? '0') !== '1') return '';
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $can = richtextMagnetCan($cfg);
    $link = $can && ($cfg['rt_links_text'] ?? '') !== '1';
    $name = richtextMagnetName($label !== '' ? $label : (string)$m['dn'], $label === '');
    if ($name === '') $name = $can ? substr($m['hash'], 0, 16) . '…' : richtextSay('js.comments.tb_magnet', 'Magnet link');
    $size = (int)$m['size'] > 0 ? richtextBytes((int)$m['size']) : '';
    $uri = $e((string)$m['uri']);
    $ic = '<i class="bi bi-magnet rt-magnet-ic" aria-hidden="true"></i>';
    $open = $e(richtextSay('rt.magnet.open', 'Open in your torrent client'));
    $copyT = $e(richtextSay('rt.magnet.copy', 'Copy the magnet link'));
    $note = $e(richtextSay('rt.magnet.locked', 'The link itself is shown to members who may see magnet links.'));
    $copy = $can ? '<button type="button" class="rt-magnet-copy" data-h="' . $m['hash'] . '" data-magnet="' . $uri . '" title="' . $copyT . '" aria-label="' . $copyT
                 . '"><i class="bi bi-clipboard" aria-hidden="true"></i></button>' : '';
    if (($cfg['rt_magnet_compact'] ?? '') === '1') {
        return '<span class="rt-magnet rt-magnet-sm' . ($can ? '' : ' rt-magnet-locked') . '">' . $ic
             . '<span class="rt-magnet-name" title="' . $e($name) . '">' . $e($name) . '</span>'
             . ($size !== '' ? '<span class="rt-magnet-size">' . $size . '</span>' : '')
             . ($link ? '<a class="rt-magnet-open" data-h="' . $m['hash'] . '" href="' . $uri . '" rel="nofollow noopener" title="' . $open . '" aria-label="' . $open
                      . '"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>' : '')
             . ($can ? $copy : '<i class="bi bi-lock rt-magnet-lock" title="' . $note . '" aria-label="' . $note . '"></i>')
             . '</span>';
    }
    $info = $e(richtextSay('rt.magnet.info', 'Details on this tracker'));
    return '<div class="rt-magnet' . ($can ? '' : ' rt-magnet-locked') . '"' . ($can ? ' data-mh="' . $m['hash'] . '"' : '') . '>' . $ic
         . '<div class="rt-magnet-main">'
         . ($link ? '<a class="rt-magnet-name" href="' . $uri . '" rel="nofollow noopener" title="' . $open . '">' . $e($name) . '</a>'
                  : '<span class="rt-magnet-name">' . $e($name) . '</span>')
         . '<div class="rt-magnet-meta">'
         . ($size !== '' ? '<span class="rt-magnet-size"><i class="bi bi-hdd" aria-hidden="true"></i> ' . $size . '</span>' : '')
         . ($can ? '<span class="rt-magnet-sl" hidden></span><span class="rt-magnet-clicks" hidden></span>'
                 . '<span class="rt-magnet-hash" title="' . $m['hash'] . '">' . $m['hash'] . '</span>'
                 : '<span class="rt-magnet-note"><i class="bi bi-lock" aria-hidden="true"></i> ' . $note . '</span>')
         . '</div></div>'
         . ($can ? '<div class="rt-magnet-acts">' . $copy . '<button type="button" class="rt-magnet-info" hidden title="' . $info . '" aria-label="' . $info
                 . '"><i class="bi bi-info-circle" aria-hidden="true"></i></button></div>' : '')
         . '</div>';
}

function richtextMagnets(string $s, array $cfg, callable $keep): string {
    return richtextUpToLast($s, '[/magnet]', fn($h) => preg_replace_callback('/\[magnet(?:=([^\]\n\x00]{1,300}))?\]([^\[\]]{1,12000}?)\[\/magnet\]/i',
        function ($m) use ($cfg, $keep) {
            $p = richtextMagnetParse($m[2]);
            if ($p === null) return $m[0];
            $label = trim(html_entity_decode((string)($m[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (strlen($label) >= 2 && ($label[0] === '"' || $label[0] === "'") && substr($label, -1) === $label[0]) $label = trim(substr($label, 1, -1));
            $html = richtextMagnetCard($p, $cfg, $label);
            return $html === '' ? '' : $keep($html, $m[0]);
        }, $h) ?? $h);
}
