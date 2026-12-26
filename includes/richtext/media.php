<?php

function richtextYoutubeId(string $v): ?string {
    $v = trim(html_entity_decode(richtextUnescape($v), ENT_QUOTES, 'UTF-8'));
    if (preg_match('/^[A-Za-z0-9_-]{11}$/D', $v)) return $v;
    return preg_match('~^(?:https?://)?(?:www\.|m\.|music\.)?(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:\S*?&)?v=|embed/|shorts/|live/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])~i', $v, $m) ? $m[1] : null;
}

function richtextYoutubeStart(string $v): int {
    $v = html_entity_decode($v, ENT_QUOTES, 'UTF-8');
    if (!preg_match('/[?&#](?:t|start)=([0-9hms]{1,12})(?![0-9a-z])/i', $v, $m)) return 0;
    $t = strtolower($m[1]);
    if (ctype_digit($t)) return min(86400, (int)$t);
    if (!preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $t, $p)) return 0;
    return min(86400, (int)($p[1] ?? 0) * 3600 + (int)($p[2] ?? 0) * 60 + (int)($p[3] ?? 0));
}

function richtextYoutubeData(string $id, int $start, array $cfg): string {
    if (($cfg['rt_video_player'] ?? '') !== '1' || !in_array((string)($cfg['rt_youtube'] ?? 'link'), ['click', 'thumb'], true)
        || !preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) return '';
    return ' data-yt="' . $id . '"' . ($start > 0 ? ' data-yt-start="' . $start . '"' : '')
         . (($cfg['rt_youtube'] ?? '') === 'thumb' ? ' data-yt-thumb="1"' : '');
}

function richtextVideoCfg(array $cfg): array {
    return in_array((string)($cfg['rt_youtube'] ?? 'link'), ['click', 'thumb'], true) || ($cfg['rt_video_files'] ?? '0') === '1'
        ? ['rt_video_player' => '1'] + $cfg : $cfg;
}

function richtextMediaLink(string $raw, array $cfg): ?string {
    $url = html_entity_decode($raw, ENT_QUOTES, 'UTF-8');
    $a = richtextLinkAttrs($url, $cfg);
    if ($a === '') return null;
    $e = static fn(string $v): string => htmlspecialchars((string)preg_replace('/[\x00-\x1F\x7F]+/', '', $v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (preg_match('#^https://[^/?\#\s]+/(?:[^?\#\s]*/)?([^/?\#\s]+\.(?:mp4|webm|ogv))(?:[?\#]\S*)?$#i', $url, $m)) {
        $play = ($cfg['rt_video_player'] ?? '') === '1' && ($cfg['rt_video_files'] ?? '0') === '1';
        return '<a class="rt-video rt-vfile"' . $a . ($play ? ' data-vfile="1"' : '') . '><i class="bi bi-film" aria-hidden="true"></i> '
             . $e(mb_strimwidth(rawurldecode($m[1]), 0, 80, '…')) . '</a>';
    }
    if (!preg_match('#^https?://(?:www\.|m\.|player\.)?(vimeo\.com|twitch\.tv|soundcloud\.com)/([^?\#\s]+)#i', $url, $m)) return null;
    $site = ['vimeo.com' => ['bi-vimeo', 'Vimeo'], 'twitch.tv' => ['bi-twitch', 'Twitch'], 'soundcloud.com' => ['bi-soundwave', 'SoundCloud']][strtolower($m[1])];
    $path = trim(rawurldecode($m[2]), '/');
    if ($path === '') return null;
    return '<a class="rt-video rt-media"' . $a . '><i class="bi ' . $site[0] . '" aria-hidden="true"></i> ' . $site[1] . ': '
         . $e(mb_strimwidth($path, 0, 60, '…')) . '</a>';
}

const RICHTEXT_IMG_MAX_H = 520;

function richtextOwnImages(string $html, array $cfg): string {
    $base = rtrim(trim((string)($cfg['site_url'] ?? '')), '/');
    if ($base === '' || !str_contains($html, '/i/')) return $html;
    $q = preg_quote(htmlspecialchars($base . '/i/', ENT_QUOTES, 'UTF-8'), '#');
    return preg_replace_callback('#<img class="(rt-img(?: [a-z-]+)*)"([^>]*?) src="(' . $q . '\d+-(\d+)x(\d+)\.(?:webp|gif))">#',
        function ($m) {
            if (str_contains($m[2], ' data-full=')) return $m[0];
            $w = max(1, (int)$m[4]);
            $h = max(1, (int)$m[5]);
            if ($h > RICHTEXT_IMG_MAX_H) {
                $w = max(1, (int)round($w * RICHTEXT_IMG_MAX_H / $h));
                $h = RICHTEXT_IMG_MAX_H;
            }
            return '<img class="' . $m[1] . '"' . $m[2] . ' width="' . $w . '" height="' . $h . '" data-full="' . $m[3] . '?full=1" src="' . $m[3] . '">';
        },
        $html) ?? $html;
}

function richtextAlt(string $raw): string {
    $raw = (string)preg_replace('/[\x00-\x02\x04-\x06][A-Z]*\d+[\x00-\x02\x04-\x06]/', '', $raw);
    $raw = richtextUnescape(html_entity_decode(strip_tags($raw), ENT_QUOTES, 'UTF-8'));
    return richtextAttr((string)preg_replace('/[\x00-\x1F\x7F]/', '', $raw));
}

function richtextImgTag(string $url, string $alt, array $cfg): string {
    $u = richtextSafeUrl(richtextAddress($url));
    if ($u === null) return richtextLost($cfg);
    $home = imagesBase($cfg);
    $own = imagesOwn($cfg, preg_replace('~(/i/\d+-\d+x\d+\.(?:webp|gif))[?#].*$~', '$1', $u) ?? $u);
    if ($own !== null) {
        $u = imagesUrl($cfg, $own['id'], $own['w'], $own['h'], $own['ext']);
    } elseif ($home !== '' && richtextHost($u) === richtextHost($home)) {
        if (!preg_match('~^https?://[^/?#]+/[^?#]*\.(?:png|jpe?g|gif|webp|avif|svg|ico|bmp)$~i', $u) || preg_match('~\.php(?:/|$)~i', $u)) {
            $a = richtextLinkAttrs($u, $cfg);
            return $a === '' ? richtextAttr($u) : '<a' . $a . '>' . richtextAttr($u) . '</a>';
        }
    }
    return '<img class="rt-img" loading="lazy" referrerpolicy="no-referrer" alt="' . richtextAlt($alt) . '" src="' . richtextAttr($u) . '">';
}

function richtextFlarumMedia(string $raw, array $cfg): ?string {
    $url = html_entity_decode($raw, ENT_QUOTES, 'UTF-8');
    if (preg_match('#^https?://[^?\#\s]+\.(?:jpe?g|png|gif|webp|avif)(?:[?\#]\S*)?$#i', $url)) {
        $img = richtextImgTag($raw, '', $cfg);
        return $img === '' ? null : $img;
    }
    $id = richtextYoutubeId($raw);
    if ($id === null) return null;
    $a = richtextLinkAttrs('https://www.youtube.com/watch?v=' . $id, $cfg);
    return $a === '' ? null : '<a class="rt-video"' . $a . richtextYoutubeData($id, richtextYoutubeStart($url), $cfg)
                            . '><i class="bi bi-youtube" aria-hidden="true"></i> YouTube: ' . $id . '</a>';
}
