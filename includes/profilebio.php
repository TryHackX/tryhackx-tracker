<?php
require_once __DIR__ . '/richtext.php';
require_once __DIR__ . '/antispam.php';
require_once __DIR__ . '/people.php';

const PROFILE_BIO_MAX_MIN     = 20;
const PROFILE_BIO_MAX_MAX     = 1000;
const PROFILE_BIO_MAX_DEFAULT = 300;
const PROFILE_BIO_SOURCE_FACTOR = 4;
const PROFILE_BIO_SOURCE_CHARS  = 4000;
const PROFILE_BIO_SOURCE_BYTES  = 8192;
const PROFILE_BIO_RAW_BYTES     = 65536;
const PROFILE_BIO_MAX_LINES   = 8;
const PROFILE_BIO_MAX_LINKS   = 3;
const PROFILE_BIO_MAX_DEPTH   = 8;
const PROFILE_BIO_RATE        = 20;

function profileBioEnabled(array $cfg): bool
{
    return usersEnabled($cfg)
        && (profilesEnabled($cfg))
        && (($cfg['profile_bio_enabled'] ?? '1') === '1');
}

function profileBioMax(array $cfg): int
{
    $v = (int)($cfg['profile_bio_max'] ?? PROFILE_BIO_MAX_DEFAULT);
    return max(PROFILE_BIO_MAX_MIN, min(PROFILE_BIO_MAX_MAX, $v ?: PROFILE_BIO_MAX_DEFAULT));
}

function profileBioSourceCap(array $cfg): int
{
    return min(profileBioMax($cfg) * PROFILE_BIO_SOURCE_FACTOR, PROFILE_BIO_SOURCE_CHARS);
}

function profileBioClean(string $raw): string
{
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
    $s = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $raw);
    $s = str_replace("\t", ' ', $s);
    $s = (string)preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{180E}\x{200B}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{FFF9}-\x{FFFB}]/u', '', $s);
    $s = (string)preg_replace('/ {2,}/', ' ', $s);
    $s = (string)preg_replace('/ *\n */', "\n", $s);
    $s = (string)preg_replace('/\n{3,}/', "\n\n", $s);
    return trim($s, " \n");
}

function profileBioLines(string $clean): int
{
    return $clean === '' ? 0 : substr_count($clean, "\n") + 1;
}

function profileBioUrl(string $raw): ?string
{
    $u = trim($raw);
    if (strlen($u) >= 2 && ($u[0] === '"' || $u[0] === "'") && substr($u, -1) === $u[0]) $u = trim(substr($u, 1, -1));
    if ($u === '' || preg_match('/[\s\x00-\x1F\x7F]/u', $u)) return null;
    return richtextSafeUrl($u);
}

function profileBioParse(string $s, array $cfg): array
{
    static $el = ['b' => 'strong', 'i' => 'em', 'u' => 'u', 's' => 's', 'url' => 'a'];
    $asText = ($cfg['rt_links_text'] ?? '') === '1';
    $out = '';
    $chars = 0;
    $links = 0;
    $bad = 0;
    $images = 0;
    $stack = [];
    $text = function (string $t) use (&$out, &$chars): void {
        if ($t === '') return;
        $chars += mb_strlen($t, 'UTF-8');
        $out .= str_replace("\n", '<br>', htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    };
    $open = function (string $tag, string $attrs = '') use (&$out, &$stack, &$chars, $el): void {
        $stack[] = ['tag' => $tag, 'mark' => $chars];
        $out .= '<' . $el[$tag] . $attrs . '>';
    };
    $close = function (array $frame) use (&$out, &$chars, $text, $el, $asText): void {
        if ($frame['tag'] === 'url' && $chars === $frame['mark']) $text((string)$frame['url']);
        if ($frame['tag'] === 'url' && $asText) return;
        $out .= '</' . $el[$frame['tag']] . '>';
    };
    $inLink = function () use (&$stack): bool {
        foreach ($stack as $f) if ($f['tag'] === 'url') return true;
        return false;
    };

    $re = '~\[(?:(b|i|u|s)|/(b|i|u|s|url)|url(?:(=)([^\]\n]*))?|(img))\]~i';
    $pos = 0;
    $nextCloser = -1;
    while (preg_match($re, $s, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $pos)) {
        $tok = $m[0][0];
        $at = $m[0][1];
        $text(substr($s, $pos, $at - $pos));
        $pos = $at + strlen($tok);

        if ($m[1][0] !== null) {
            if (count($stack) >= PROFILE_BIO_MAX_DEPTH) { $text($tok); continue; }
            $open(strtolower($m[1][0]));
            continue;
        }
        if ($m[2][0] !== null) {
            $name = strtolower($m[2][0]);
            $idx = null;
            for ($k = count($stack) - 1; $k >= 0; $k--) {
                if ($stack[$k]['tag'] === $name) { $idx = $k; break; }
            }
            if ($idx === null) { $text($tok); continue; }
            $reopen = [];
            while (count($stack) - 1 > $idx) {
                $frame = array_pop($stack);
                $close($frame);
                if ($frame['tag'] !== 'url') array_unshift($reopen, $frame['tag']);
            }
            $close(array_pop($stack));
            foreach ($reopen as $t) $open($t);
            continue;
        }
        if ($m[5][0] !== null) {
            $url = null;
            if (!$inLink() && preg_match('~\[/img\]~i', $s, $im, PREG_OFFSET_CAPTURE, $pos)) {
                $url = profileBioUrl(substr($s, $pos, (int)$im[0][1] - $pos));
                $own = $url === null ? null : imagesOwn($cfg, $url);
                $url = $own === null ? null : imagesUrl($cfg, $own['id'], $own['w'], $own['h'], $own['ext']);
            }
            if ($url === null) { $text($tok); continue; }
            $pos = (int)$im[0][1] + strlen($im[0][0]);
            $images++;
            $out .= '<img class="rt-img" loading="lazy" referrerpolicy="no-referrer" alt="" src="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
            continue;
        }

        if ($inLink() || count($stack) >= PROFILE_BIO_MAX_DEPTH) { $text($tok); continue; }
        if ($m[3][0] !== null) {
            $url = profileBioUrl((string)$m[4][0]);
            if ($url === null) { $bad++; $text($tok); continue; }
            if (++$links > PROFILE_BIO_MAX_LINKS) { $text($tok); continue; }
            $stack[] = ['tag' => 'url', 'mark' => $chars, 'url' => $url];
            if (!$asText) $out .= '<a' . richtextLinkAttrs($url, $cfg) . '>';
            continue;
        }
        if ($nextCloser < $pos) {
            $nextCloser = preg_match('~\[/url\]~i', $s, $cm, PREG_OFFSET_CAPTURE, $pos) ? (int)$cm[0][1] : PHP_INT_MAX;
        }
        if ($nextCloser === PHP_INT_MAX) { $text($tok); continue; }
        $url = profileBioUrl(substr($s, $pos, $nextCloser - $pos));
        if ($url === null) { $bad++; $text($tok); continue; }
        if (++$links > PROFILE_BIO_MAX_LINKS) { $text($tok); continue; }
        if (!$asText) $out .= '<a' . richtextLinkAttrs($url, $cfg) . '>';
        $text($url);
        if (!$asText) $out .= '</a>';
        $pos = $nextCloser + strlen('[/url]');
    }
    $text(substr($s, $pos));
    while ($stack) $close(array_pop($stack));
    return ['html' => $out, 'chars' => $chars, 'links' => $links, 'bad_links' => $bad, 'images' => $images, 'lines' => profileBioLines($s)];
}

function profileBioRender(?string $source, array $cfg, ?PDO $db = null, bool $linksText = false): string
{
    $c = profileBioClean((string)$source);
    if ($c === '') return '';
    if (strlen($c) > PROFILE_BIO_SOURCE_BYTES) $c = rtrim(mb_strcut($c, 0, PROFILE_BIO_SOURCE_BYTES, 'UTF-8'));
    $lines = explode("\n", $c);
    if (count($lines) > PROFILE_BIO_MAX_LINES) {
        $c = implode("\n", array_slice($lines, 0, PROFILE_BIO_MAX_LINES - 1)) . "\n"
           . implode(' ', array_filter(array_slice($lines, PROFILE_BIO_MAX_LINES - 1), fn($l) => $l !== ''));
    }
    $html = profileBioParse($c, $linksText ? ['rt_links_text' => '1'] + $cfg : $cfg)['html'];
    $left = imagesPlaceMax($cfg, 'bio');
    $html = (string)preg_replace_callback('~<img class="rt-img"[^>]*>~', static function (array $m) use (&$left): string { return $left-- > 0 ? $m[0] : ''; }, $html);
    return profileBioTokens($html, $cfg, $db);
}

function profileBioTokens(string $html, array $cfg, ?PDO $db = null): string
{
    if ($html === '' || !str_contains($html, ':')) return $html;
    $html = emojiFaRenderHtml($html, $cfg);
    if ($db !== null) {
        $html = emoteRenderHtml($html, emoteMapFor($db, $cfg, 'bio'));
    }
    return $html;
}

function profileBioProblem(string $clean, array $cfg): ?array
{
    $cap = profileBioSourceCap($cfg);
    if (mb_strlen($clean, 'UTF-8') > $cap || strlen($clean) > PROFILE_BIO_SOURCE_BYTES) {
        return ['code' => 'too_long_source', 'vars' => ['max' => $cap]];
    }
    if (profileBioLines($clean) > PROFILE_BIO_MAX_LINES) {
        return ['code' => 'too_many_lines', 'vars' => ['max' => PROFILE_BIO_MAX_LINES]];
    }
    $p = profileBioParse($clean, $cfg);
    $max = profileBioMax($cfg);
    if ($p['chars'] > $max) return ['code' => 'too_long', 'vars' => ['n' => $p['chars'], 'max' => $max]];
    if ($p['bad_links'] > 0) return ['code' => 'bad_link', 'vars' => []];
    if ($p['links'] > PROFILE_BIO_MAX_LINKS) return ['code' => 'too_many_links', 'vars' => ['max' => PROFILE_BIO_MAX_LINKS]];
    return null;
}

function profileBioMayWrite(PDO $db, array $cfg, ?array $user): bool
{
    $uid = (int)($user['id'] ?? 0);
    return $uid > 0 && profileBioEnabled($cfg) && userIdHasPermission($db, $cfg, $uid, 'profile.bio');
}

function profileBioFor(PDO $db, array $cfg, array $owner): string
{
    if (!profileBioEnabled($cfg)) return '';
    $src = (string)($owner['bio'] ?? '');
    if (trim($src) === '') return '';
    $uid = (int)($owner['id'] ?? 0);
    if ($uid <= 0 || !userIdHasPermission($db, $cfg, $uid, 'profile.bio')) return '';
    $linksText = antispamWrittenNew($db, $cfg, $uid, antispamAgeAt($owner['created_at'] ?? null, $owner['bio_updated_at'] ?? null));
    return profileBioRender($src, $cfg, $db, $linksText);
}

function profileBioStore(PDO $db, int $userId, string $clean): void
{
    $db->prepare("UPDATE users SET bio = ?, bio_updated_at = NOW() WHERE id = ?")
       ->execute([$clean === '' ? null : $clean, $userId]);
}

function profileBioClear(PDO $db, int $userId): bool
{
    $st = $db->prepare("UPDATE users SET bio = NULL, bio_updated_at = NOW() WHERE id = ? AND bio IS NOT NULL");
    $st->execute([$userId]);
    return $st->rowCount() > 0;
}

function profileBioSaveRequest(PDO $db, array $cfg, ?array $me, array $input, string $ip = ''): array
{
    $fail = static function (int $status, string $code, array $vars = []): array {
        return ['status' => $status, 'body' => ['success' => false, 'error' => $code, 'message' => __('api.bio.' . $code, $vars)]];
    };
    if (!verifyCsrfToken($input['csrf_token'] ?? null)) return ['status' => 403, 'body' => csrfRefusal()];
    $uid = (int)($me['id'] ?? 0);
    if ($uid <= 0) return $fail(401, 'login_required');
    $raw = $input['bio'] ?? '';
    if (!is_string($raw)) return $fail(400, 'invalid');
    if (strlen($raw) > PROFILE_BIO_RAW_BYTES) return $fail(413, 'too_long_source', ['max' => profileBioSourceCap($cfg)]);
    if (!mb_check_encoding($raw, 'UTF-8')) return $fail(400, 'bad_encoding');
    $clean = profileBioClean($raw);
    $clearing = $clean === '';
    if (!$clearing) {
        if (!profileBioEnabled($cfg)) return $fail(403, 'disabled');
        if (!userIdHasPermission($db, $cfg, $uid, 'profile.bio')) return $fail(403, 'no_permission');
        if (($no = mutedRefusal($me, $cfg)) !== null) return ['status' => 403, 'body' => $no];
    }
    $ticket = null;
    if (!$clearing) {
        $t = antispamCheck($db, $cfg, 'bio', antispamSubject($me, $ip), null, ['input' => $input]);
        if (!$t['ok']) return ['status' => (int)$t['status'], 'body' => $t['body']];
        $ticket = $t['ticket'];
    }
    if (!rateLimitAllow('profile_bio', 'u' . $uid, PROFILE_BIO_RATE, 3600)) {
        antispamRelease($db, $ticket);
        $r = $fail(429, 'rate_limit');
        $r['body']['retry_after'] = 3600;
        return $r;
    }
    if (!$clearing) {
        $bad = profileBioProblem($clean, $cfg);
        if ($bad === null && str_contains($clean, '/i/')) {
            $wst = $db->prepare("SELECT bio FROM users WHERE id = ?");
            $wst->execute([$uid]);
            $keep = imagesRefsParse($cfg, (string)($wst->fetchColumn() ?: ''), [])['own'];
            $why = imagesPlaceProblem($db, $cfg, 'bio', profileBioParse($clean, $cfg)['html'], $me, $keep, $clean);
            if ($why !== null) $bad = ['code' => 'images', 'vars' => ['why' => $why]];
        }
        if ($bad !== null) {
            antispamRelease($db, $ticket);
            return $fail(400, $bad['code'], $bad['vars']);
        }
    }
    profileBioStore($db, $uid, $clean);
    imagesRefsTouch($db, $cfg, 'bio', (string)$uid);
    $p = $clearing ? ['html' => '', 'chars' => 0] : profileBioParse($clean, $cfg);
    return ['status' => 200, 'body' => [
        'success' => true,
        'html'    => $clearing ? '' : profileBioRender($clean, $cfg, $db, antispamLinksTextNow($db, $cfg, $me)),
        'text'    => $clean,
        'chars'   => (int)$p['chars'],
        'max'     => profileBioMax($cfg),
        'message' => __($clearing ? 'api.bio.cleared' : 'api.common.saved'),
    ]];
}
