<?php
const HTMLSAFE_MAX_BYTES  = 60000;
const HTMLSAFE_MAX_DEPTH  = 64;
const HTMLSAFE_MAX_LEVELS = 256;
const HTMLSAFE_MAX_OUT    = 131072;
const HTMLSAFE_XHTML_NS   = 'http://www.w3.org/1999/xhtml';

const HTMLSAFE_IMPLIED_LEVEL = ['tbody' => true, 'thead' => true, 'tfoot' => true, 'tr' => true];

function htmlSafeKeep(): array
{
    static $keep = null;
    if ($keep !== null) return $keep;
    $text   = ['style', 'title'];
    $block  = ['style', 'title', 'align'];
    $cell   = ['width', 'height', 'align', 'valign', 'bgcolor', 'colspan', 'rowspan', 'style', 'title'];
    $row    = ['align', 'valign', 'bgcolor', 'style', 'title'];
    $keep = [
        'p' => $block, 'div' => $block, 'h1' => $block, 'h2' => $block, 'h3' => $block, 'h4' => $block,
        'center' => $text, 'span' => $text, 'pre' => $text,
        'strong' => $text, 'b' => $text, 'em' => $text, 'i' => $text, 'u' => $text, 's' => $text,
        'small' => $text, 'sup' => $text, 'sub' => $text,
        'br' => [],
        'a' => ['href', 'title', 'style'],
        'img' => ['src', 'alt', 'title', 'width', 'height', 'align', 'style'],
        'ul' => $text, 'ol' => $text, 'li' => $text, 'blockquote' => $text,
        'hr' => ['width', 'align', 'style'],
        'table' => ['width', 'align', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'style', 'title'],
        'thead' => $row, 'tbody' => $row, 'tfoot' => $row, 'tr' => $row,
        'td' => $cell, 'th' => $cell,
    ];
    return $keep;
}

function htmlSafeUnwrap(): array
{
    static $u = null;
    if ($u === null) {
        $u = array_fill_keys(['section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'figure', 'figcaption',
            'font', 'label', 'abbr', 'cite', 'code', 'del', 'ins', 'mark', 'big', 'tt', 'kbd', 'q',
            'dl', 'dt', 'dd', 'caption', 'colgroup', 'col', 'address'], true);
    }
    return $u;
}

function htmlSafeAvailable(): bool
{
    return class_exists('Dom\\HTMLDocument') || class_exists('DOMDocument');
}

function htmlSafeClean(string $html, string $for = 'mail', ?array &$report = null): string
{
    $for = $for === 'site' ? 'site' : 'mail';
    $report = ['flattened' => 0, 'cut' => false];
    if (trim($html) === '' || !htmlSafeAvailable()) return '';
    $html = mb_scrub($html, 'UTF-8');
    if (strlen($html) > HTMLSAFE_MAX_BYTES) $html = mb_strcut($html, 0, HTMLSAFE_MAX_BYTES, 'UTF-8');
    $html = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html) ?? '';
    if (trim($html) === '') return '';
    try {
        $body = htmlSafeParse($html);
        if ($body === null) return '';
        $st = ['left' => HTMLSAFE_MAX_OUT, 'flattened' => 0, 'cut' => false];
        $out = trim(htmlSafeChildren($body, 1, $for, $st));
        $report = ['flattened' => $st['flattened'], 'cut' => $st['cut']];
        return $out;
    } catch (\Throwable $e) {
        return '';
    }
}

function htmlSafeParse(string $html): ?object
{
    $legacy = (($GLOBALS['__htmlsafe_engine'] ?? '') === 'legacy') || !class_exists('Dom\\HTMLDocument');
    $prev = libxml_use_internal_errors(true);
    try {
        if (!$legacy) {
            $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>' . $html, LIBXML_NOERROR, 'UTF-8');
            $body = $doc->body;
            return ($body !== null && strtolower((string)$body->nodeName) === 'body') ? $body : null;
        }
        $src = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
        $doc = new \DOMDocument();
        if (!$doc->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $src,
                            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return null;
        $list = $doc->getElementsByTagName('body');
        return $list->length > 0 ? $list->item(0) : null;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
    }
}

function htmlSafeChildren(object $parent, int $depth, string $for, array &$st, int $level = 0): string
{
    $out = '';
    foreach ($parent->childNodes as $c) {
        if ($st['left'] <= 0) { $st['cut'] = true; break; }
        $type = $c->nodeType;
        if ($type === 3) {
            $out .= htmlSafeSpend($st, htmlSafeText((string)$c->nodeValue));
        } elseif ($type === 1) {
            $out .= htmlSafeElement($c, $depth, $for, $st, $level);
        }
    }
    return $out;
}

function htmlSafeSpend(array &$st, string $s): string
{
    $st['left'] -= strlen($s);
    return $s;
}

function htmlSafeFlatten(object $root, array &$st): string
{
    static $block = null;
    if ($block === null) {
        $block = array_fill_keys(['p', 'div', 'h1', 'h2', 'h3', 'h4', 'center', 'br', 'hr', 'ul', 'ol', 'li', 'blockquote', 'pre', 'table',
            'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'figure',
            'figcaption', 'dl', 'dt', 'dd', 'caption', 'address'], true);
    }
    $st['flattened']++;
    $keep = htmlSafeKeep();
    $unwrap = htmlSafeUnwrap();
    $out = '';
    $gap = static function () use (&$out): void {
        if ($out !== '' && substr($out, -1) !== ' ') $out .= ' ';
    };
    $n = $root->firstChild;
    while ($n !== null) {
        if ($st['left'] - strlen($out) <= 0) { $st['cut'] = true; break; }
        $descend = false;
        if ($n->nodeType === 3) {
            $out .= htmlSafeText((string)$n->nodeValue);
        } elseif ($n->nodeType === 1) {
            $ns = $n->namespaceURI;
            $tag = strtolower((string)$n->nodeName);
            if (($ns === null || $ns === '' || $ns === HTMLSAFE_XHTML_NS) && (isset($keep[$tag]) || isset($unwrap[$tag]))) {
                if (isset($block[$tag])) $gap();
                $descend = $n->firstChild !== null;
            }
        }
        if ($descend) { $n = $n->firstChild; continue; }
        while ($n !== null) {
            if ($n->nextSibling !== null) { $n = $n->nextSibling; break; }
            $n = $n->parentNode;
            if ($n === null || $n->isSameNode($root)) { $n = null; break; }
            if (isset($block[strtolower((string)$n->nodeName)])) $gap();
        }
    }
    return htmlSafeSpend($st, $out);
}

function htmlSafeText(string $s): string
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? '';
    $s = preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $s) ?? '';
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function htmlSafeElement(object $el, int $depth, string $for, array &$st, int $level = 0): string
{
    $ns = $el->namespaceURI;
    if ($ns !== null && $ns !== '' && $ns !== HTMLSAFE_XHTML_NS) return '';
    $tag = strtolower((string)$el->nodeName);
    $unwrap = htmlSafeUnwrap();
    $keep = htmlSafeKeep();
    if (!isset($unwrap[$tag]) && !isset($keep[$tag])) return '';
    if ($depth > HTMLSAFE_MAX_DEPTH || $level > HTMLSAFE_MAX_LEVELS) return htmlSafeFlatten($el, $st);
    $level++;
    $inner = isset(HTMLSAFE_IMPLIED_LEVEL[$tag]) ? $depth : $depth + 1;
    if (isset($unwrap[$tag])) return htmlSafeChildren($el, $inner, $for, $st, $level);

    $allowed = $keep[$tag];
    $vals = [];
    foreach ($el->attributes as $a) {
        $ans = $a->namespaceURI;
        if ($ans !== null && $ans !== '') continue;
        $name = (string)$a->nodeName;
        if (!in_array($name, $allowed, true)) continue;
        $v = htmlSafeAttrValue($name, (string)$a->nodeValue, $for);
        if ($v !== null) $vals[$name] = $v;
    }

    if ($tag === 'br') return htmlSafeSpend($st, '<br>');
    if ($tag === 'a') {
        if (!isset($vals['href'])) return htmlSafeChildren($el, $inner, $for, $st, $level);
        $attrs = ' href="' . htmlSafeAttr($vals['href']) . '"';
        if (isset($vals['title']) && $vals['title'] !== '') $attrs .= ' title="' . htmlSafeAttr($vals['title']) . '"';
        if (isset($vals['style'])) $attrs .= ' style="' . htmlSafeAttr($vals['style']) . '"';
        $attrs .= ' target="_blank" rel="nofollow noopener noreferrer"';
        htmlSafeSpend($st, '<a' . $attrs . '></a>');
        return '<a' . $attrs . '>' . htmlSafeChildren($el, $inner, $for, $st, $level) . '</a>';
    }
    if ($tag === 'img') {
        if (!isset($vals['src'])) return '';
        $attrs = ' src="' . htmlSafeAttr($vals['src']) . '" alt="' . htmlSafeAttr($vals['alt'] ?? '') . '"';
        foreach (['title', 'width', 'height', 'align', 'style'] as $n) {
            if (isset($vals[$n]) && $vals[$n] !== '') $attrs .= ' ' . $n . '="' . htmlSafeAttr($vals[$n]) . '"';
        }
        return htmlSafeSpend($st, '<img' . $attrs . '>');
    }
    $attrs = '';
    foreach ($allowed as $n) {
        if (isset($vals[$n]) && $vals[$n] !== '') $attrs .= ' ' . $n . '="' . htmlSafeAttr($vals[$n]) . '"';
    }
    if ($tag === 'hr') return htmlSafeSpend($st, '<hr' . $attrs . '>');
    htmlSafeSpend($st, '<' . $tag . $attrs . '></' . $tag . '>');
    $inside = htmlSafeChildren($el, $inner, $for, $st, $level);
    if ($tag === 'pre' && str_starts_with($inside, "\n")) $inside = "\n" . $inside;
    return '<' . $tag . $attrs . '>' . $inside . '</' . $tag . '>';
}

function htmlSafeAttr(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function htmlSafeAttrValue(string $name, string $v, string $for): ?string
{
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v) ?? '';
    switch ($name) {
        case 'href':  return htmlSafeUrl($v, false);
        case 'src':   return htmlSafeUrl($v, true);
        case 'alt':
        case 'title':
            $v = preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $v) ?? '';
            return mb_substr(trim($v), 0, 300, 'UTF-8');
        case 'width':
        case 'height':
            $v = trim($v);
            return preg_match('/^\d{1,4}%?$/', $v) ? $v : null;
        case 'align':
            $v = strtolower(trim($v));
            return in_array($v, ['left', 'right', 'center', 'justify'], true) ? $v : null;
        case 'valign':
            $v = strtolower(trim($v));
            return in_array($v, ['top', 'middle', 'bottom', 'baseline'], true) ? $v : null;
        case 'colspan':
        case 'rowspan':
            $v = trim($v);
            return (preg_match('/^\d{1,3}$/', $v) && (int)$v >= 1 && (int)$v <= 100) ? (string)(int)$v : null;
        case 'bgcolor':
            $v = strtolower(trim($v));
            if (preg_match('/^[0-9a-f]{6}$/', $v)) $v = '#' . $v;
            return htmlSafeCssColor($v);
        case 'cellpadding':
        case 'cellspacing':
        case 'border':
            $v = trim($v);
            return preg_match('/^\d{1,2}$/', $v) ? (string)(int)$v : null;
        case 'style':
            $s = htmlSafeStyle($v, $for);
            return $s === '' ? null : $s;
    }
    return null;
}

function htmlSafeUrl(string $raw, bool $httpsOnly): ?string
{
    if (strlen($raw) > 8192) return null;
    $u = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\t\n\r]/', '', $raw);
    if ($u !== null) $u = trim($u, ' ');
    if ($u !== null) $u = str_replace(' ', '%20', $u);
    if ($u !== null) $u = preg_replace_callback('/[\x{00A0}\x{1680}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]/u',
        static fn(array $m): string => rawurlencode($m[0]), $u);
    if ($u === null || $u === '' || strlen($u) > 2048 || str_contains($u, '\\')) return null;
    if (preg_match('#^mailto:#i', $u)) {
        if ($httpsOnly) return null;
        return preg_match('#^mailto:[^<>"]{3,}$#i', $u) ? $u : null;
    }
    if (!preg_match($httpsOnly ? '#^https://#i' : '#^https?://#i', $u)) return null;
    $parts = parse_url($u);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return null;
    if (!preg_match('/^[\p{L}\p{N}._\-\[\]:]+$/u', (string)$parts['host'])) return null;
    return $u;
}

function htmlSafeSiteFrame(string $fragment): string
{
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
         . '<meta name="color-scheme" content="dark">'
         . '<style>html,body{margin:0;padding:0;background:transparent}html{color-scheme:dark}'
         . 'body{padding:2px 1px;font:14px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#e0e0e0;overflow-wrap:anywhere}'
         . 'a{color:#6ea8ff}img{max-width:100%;height:auto}table{max-width:100%}*{box-sizing:border-box;max-width:100%}'
         . 'h1,h2,h3,h4{line-height:1.25;margin:.6em 0 .3em}p{margin:.5em 0}hr{border:0;border-top:1px solid rgba(255,255,255,.2)}'
         . 'pre{white-space:pre-wrap;margin:.5em 0}'
         . '</style></head><body>' . $fragment . '</body></html>';
}

function htmlSafeStyle(string $css, string $for): string
{
    if (strlen($css) > 2000) $css = substr($css, 0, 2000);
    $css = str_replace(["\r", "\n", "\t"], ' ', $css);
    $out = [];
    foreach (explode(';', $css) as $decl) {
        $pos = strpos($decl, ':');
        if ($pos === false) continue;
        $prop = strtolower(trim(substr($decl, 0, $pos)));
        $val  = trim(substr($decl, $pos + 1));
        $val  = (string)preg_replace('/\s*!\s*important\s*$/i', '', $val);
        if ($prop === '' || $val === '' || strlen($val) > 300) continue;
        if (preg_match('/[\\\\@<>{}`!\x00-\x1F\x7F]|\/\*|\*\/|url\s*\(|expression|javascript|behavio|binding|image-set|var\s*\(|env\s*\(|attr\s*\(|calc\s*\(/i', $val)) continue;
        $norm = htmlSafeCssValue($prop, $val, $for);
        if ($norm !== null && $norm !== '') $out[$prop] = $norm;
    }
    $parts = [];
    foreach ($out as $p => $v) $parts[] = $p . ':' . $v;
    return implode(';', $parts);
}

function htmlSafeCssColorNames(): array
{
    static $n = null;
    if ($n === null) {
        $n = array_fill_keys(explode(' ', 'aliceblue antiquewhite aqua aquamarine azure beige bisque black blanchedalmond blue '
            . 'blueviolet brown burlywood cadetblue chartreuse chocolate coral cornflowerblue cornsilk crimson cyan darkblue '
            . 'darkcyan darkgoldenrod darkgray darkgreen darkgrey darkkhaki darkmagenta darkolivegreen darkorange darkorchid '
            . 'darkred darksalmon darkseagreen darkslateblue darkslategray darkslategrey darkturquoise darkviolet deeppink '
            . 'deepskyblue dimgray dimgrey dodgerblue firebrick floralwhite forestgreen fuchsia gainsboro ghostwhite gold '
            . 'goldenrod gray green greenyellow grey honeydew hotpink indianred indigo ivory khaki lavender lavenderblush '
            . 'lawngreen lemonchiffon lightblue lightcoral lightcyan lightgoldenrodyellow lightgray lightgreen lightgrey '
            . 'lightpink lightsalmon lightseagreen lightskyblue lightslategray lightslategrey lightsteelblue lightyellow '
            . 'lime limegreen linen magenta maroon mediumaquamarine mediumblue mediumorchid mediumpurple mediumseagreen '
            . 'mediumslateblue mediumspringgreen mediumturquoise mediumvioletred midnightblue mintcream mistyrose moccasin '
            . 'navajowhite navy oldlace olive olivedrab orange orangered orchid palegoldenrod palegreen paleturquoise '
            . 'palevioletred papayawhip peachpuff peru pink plum powderblue purple red rosybrown royalblue saddlebrown '
            . 'salmon sandybrown seagreen seashell sienna silver skyblue slateblue slategray slategrey snow springgreen '
            . 'steelblue tan teal thistle tomato turquoise violet wheat white whitesmoke yellow yellowgreen '
            . 'transparent currentcolor inherit'), true);
    }
    return $n;
}

function htmlSafeCssColor(string $v): ?string
{
    $v = strtolower(trim($v));
    if (preg_match('/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $v)) return $v;
    if (isset(htmlSafeCssColorNames()[$v])) return $v;
    $n = '\d{1,3}(?:\.\d{1,3})?%?';
    if (preg_match('/^(rgba?|hsla?)\(\s*(' . $n . ')\s*[,\s]\s*(' . $n . ')\s*[,\s]\s*(' . $n . ')\s*(?:[,\/]\s*(\d{0,3}(?:\.\d{1,3})?%?)\s*)?\)$/', $v, $m)) {
        return preg_replace('/\s+/', ' ', $v);
    }
    return null;
}

function htmlSafeCssLen(string $v, bool $neg = false, bool $pct = true): ?string
{
    $v = strtolower(trim($v));
    if (!preg_match('/^(-?)(\d{1,4}(?:\.\d{1,3})?|\.\d{1,3})(px|em|rem|pt|%)?$/', $v, $m)) return null;
    if ($m[1] === '-' && !$neg) return null;
    if (($m[3] ?? '') === '%' && !$pct) return null;
    if (($m[3] ?? '') === '') return ((float)$m[2] == 0.0) ? '0' : null;
    return $m[1] . $m[2] . $m[3];
}

function htmlSafeCssList(string $v, int $max, callable $one): ?string
{
    $parts = preg_split('/\s+/', trim($v)) ?: [];
    if (!$parts || count($parts) > $max) return null;
    $out = [];
    foreach ($parts as $p) {
        $r = $one($p);
        if ($r === null) return null;
        $out[] = $r;
    }
    return implode(' ', $out);
}

function htmlSafeCssValue(string $prop, string $val, string $for): ?string
{
    $site = $for === 'site';
    $v = strtolower(trim($val));
    $kw = static fn(array $set): ?string => in_array($v, $set, true) ? $v : null;
    $borderStyles = ['none', 'hidden', 'dotted', 'dashed', 'solid', 'double', 'groove', 'ridge', 'inset', 'outset'];
    $borderWidth = static function (string $p): ?string {
        $p = strtolower($p);
        return in_array($p, ['thin', 'medium', 'thick'], true) ? $p : htmlSafeCssLen($p, false, false);
    };

    switch ($prop) {
        case 'color':
        case 'background-color':
            return htmlSafeCssColor($v);
        case 'background':
            return htmlSafeCssColor($v);
        case 'font-size': {
            if (in_array($v, ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'smaller', 'larger'], true)) return $v;
            $l = htmlSafeCssLen($v, false);
            if ($l === null) return null;
            if ($site && preg_match('/^(\d*\.?\d+)(px|em|rem|pt|%)$/', $l, $m)) {
                $max = ['px' => 32, 'pt' => 24, 'em' => 2, 'rem' => 2, '%' => 200][$m[2]];
                if ((float)$m[1] > $max) return $max . $m[2];
            }
            return $l;
        }
        case 'font-weight':
            return $kw(['normal', 'bold', 'bolder', 'lighter', '100', '200', '300', '400', '500', '600', '700', '800', '900']);
        case 'font-style':
            return $kw(['normal', 'italic', 'oblique']);
        case 'font-family': {
            $generic = ['serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui'];
            $names = [];
            foreach (explode(',', $val) as $n) {
                $n = trim($n);
                if (preg_match('/^(["\'])(.*)\1$/s', $n, $m)) $n = trim($m[2]);
                if (in_array(strtolower($n), $generic, true)) { $names[] = strtolower($n); continue; }
                if (!preg_match('/^[\p{L}][\p{L}\p{N} _\-]{0,39}$/u', $n)) continue;
                $names[] = preg_match('/^[A-Za-z][A-Za-z0-9_\-]*$/', $n) ? $n : "'" . $n . "'";
                if (count($names) >= 6) break;
            }
            return $names ? implode(',', $names) : null;
        }
        case 'text-align':
            return $kw(['left', 'right', 'center', 'justify', 'start', 'end']);
        case 'text-decoration':
            return htmlSafeCssList($v, 3, static fn($p) => in_array($p, ['none', 'underline', 'overline', 'line-through'], true) ? $p : null);
        case 'text-transform':
            return $kw(['none', 'uppercase', 'lowercase', 'capitalize']);
        case 'line-height':
            if ($v === 'normal') return $v;
            if (preg_match('/^\d(?:\.\d{1,3})?$/', $v) && (float)$v <= 4) return $v;
            return htmlSafeCssLen($v, false);
        case 'letter-spacing':
            if ($v === 'normal') return $v;
            $l = htmlSafeCssLen($v, true, false);
            return ($l !== null && (float)$l >= -5 && (float)$l <= 20) ? $l : null;
        case 'white-space':
            return $kw(['normal', 'nowrap', 'pre-wrap', 'pre-line']);
        case 'word-break':
            return $kw(['normal', 'break-all', 'keep-all', 'break-word']);
        case 'vertical-align':
            if (in_array($v, ['baseline', 'top', 'middle', 'bottom', 'text-top', 'text-bottom', 'sub', 'super'], true)) return $v;
            return htmlSafeCssLen($v, true);
        case 'list-style-type':
            return $kw(['disc', 'circle', 'square', 'decimal', 'lower-alpha', 'upper-alpha', 'lower-roman', 'upper-roman', 'none']);
        case 'display': {
            $ok = ['block', 'inline', 'inline-block', 'table', 'inline-table', 'table-row', 'table-cell', 'table-row-group',
                   'table-header-group', 'table-footer-group', 'list-item'];
            if (!$site) $ok[] = 'none';
            return $kw($ok);
        }
        case 'width': case 'height': case 'min-width': case 'min-height':
            return $v === 'auto' ? $v : htmlSafeCssLen($v, false);
        case 'max-width': case 'max-height':
            return $v === 'none' ? $v : htmlSafeCssLen($v, false);
        case 'padding': case 'padding-top': case 'padding-right': case 'padding-bottom': case 'padding-left':
            return htmlSafeCssList($v, $prop === 'padding' ? 4 : 1, static fn($p) => htmlSafeCssLen($p, false));
        case 'margin': case 'margin-top': case 'margin-right': case 'margin-bottom': case 'margin-left':
            return htmlSafeCssList($v, $prop === 'margin' ? 4 : 1, static fn($p) => $p === 'auto' ? 'auto' : htmlSafeCssLen($p, !$site));
        case 'border': case 'border-top': case 'border-right': case 'border-bottom': case 'border-left': {
            $parts = preg_split('/\s+/', trim($v)) ?: [];
            if (!$parts || count($parts) > 3) return null;
            $got = ['w' => null, 's' => null, 'c' => null];
            foreach ($parts as $p) {
                if (in_array($p, $borderStyles, true) && $got['s'] === null) { $got['s'] = $p; continue; }
                if (($w = $borderWidth($p)) !== null && $got['w'] === null) { $got['w'] = $w; continue; }
                if (($c = htmlSafeCssColor($p)) !== null && $got['c'] === null) { $got['c'] = $c; continue; }
                return null;
            }
            return implode(' ', array_values(array_filter($got, static fn($x) => $x !== null)));
        }
        case 'border-width':
            return htmlSafeCssList($v, 4, $borderWidth);
        case 'border-style':
            return htmlSafeCssList($v, 4, static fn($p) => in_array($p, $borderStyles, true) ? $p : null);
        case 'border-color':
            return htmlSafeCssList($v, 4, static fn($p) => htmlSafeCssColor($p));
        case 'border-radius':
            return htmlSafeCssList($v, 4, static fn($p) => htmlSafeCssLen($p, false));
        case 'border-collapse':
            return $kw(['collapse', 'separate']);
        case 'border-spacing':
            return htmlSafeCssList($v, 2, static fn($p) => htmlSafeCssLen($p, false, false));
    }
    return null;
}

function htmlToText(string $html): string
{
    if ($html === '') return '';
    $s = str_replace(["\r\n", "\r"], "\n", $html);
    $s = preg_replace('#<(script|style|head|title|template|noscript)\b[^>]*>.*?</\1\s*>#is', '', $s) ?? $s;
    $s = preg_replace('/<!--.*?-->/s', '', $s) ?? $s;
    $s = preg_replace_callback('#(<pre\b[^>]*>)(.*?)(</pre\s*>)#is',
        static fn(array $m): string => $m[1] . str_replace(["\n", ' '], ["\x01", "\x02"], str_starts_with($m[2], "\n") ? substr($m[2], 1) : $m[2]) . $m[3], $s) ?? $s;
    $s = preg_replace('/[ \t\n\f]+/', ' ', $s) ?? $s;

    $s = preg_replace_callback('#<a\b([^>]*)>(.*?)</a\s*>#is', static function (array $m): string {
        if (!preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $m[1], $h)) return $m[2];
        $url = '';
        for ($i = 1; $i <= 3; $i++) if (isset($h[$i]) && $h[$i] !== '') { $url = $h[$i]; break; }
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (!preg_match('#^(?:https?://|mailto:)#i', $url)) return $m[2];
        $text = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $bare = (string)preg_replace('#^mailto:#i', '', $url);
        if ($text === '') $out = $url;
        elseif (strcasecmp(rtrim($text, '/'), rtrim($url, '/')) === 0 || strcasecmp($text, $bare) === 0) $out = $text;
        else $out = $text . ' (' . $url . ')';
        return htmlspecialchars($out, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }, $s) ?? $s;
    $s = preg_replace_callback('#<img\b[^>]*>#i', static function (array $m): string {
        if (!preg_match('/\balt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[0], $a)) return '';
        $alt = trim(html_entity_decode(($a[1] ?? '') !== '' ? $a[1] : ($a[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $alt === '' ? '' : htmlspecialchars('[' . $alt . ']', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }, $s) ?? $s;

    $s = preg_replace('#<br\b[^>]*>#i', "\n", $s) ?? $s;
    $s = preg_replace('#<hr\b[^>]*>#i', "\x05--------\x05", $s) ?? $s;
    $lists = [];
    $s = preg_replace_callback('#<(/?)(ol|ul|li)\b([^>]*)>#i', static function (array $m) use (&$lists): string {
        if (strcasecmp($m[2], 'li') !== 0) {
            if ($m[1] !== '') array_pop($lists);
            else $lists[] = strcasecmp($m[2], 'ol') !== 0 ? null : (preg_match('/\bstart\s*=\s*["\']?(-?\d{1,6})/i', $m[3], $from) ? (int)$from[1] : 1);
            return $m[0];
        }
        if ($m[1] !== '') return $m[0];
        $at = array_key_last($lists);
        return "\x04" . (isset($lists[$at]) ? $lists[$at]++ . '. ' : '- ');
    }, $s) ?? $s;
    $s = preg_replace('#</?(?:p|h[1-6]|blockquote|pre|ul|ol|table)\b[^>]*>#i', "\x05", $s) ?? $s;
    $s = preg_replace('#</?(?:div|center|tr|section|article|header|footer|main|nav|aside|figure|dl|dt|dd|li|thead|tbody|tfoot|caption)\b[^>]*>#i', "\x04", $s) ?? $s;
    $s = preg_replace('#</t[dh]\s*>#i', ' ', $s) ?? $s;

    $s = strip_tags($s);
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = str_replace("\u{00A0}", ' ', $s);
    $s = preg_replace_callback('/[\x04\x05]+/', static fn(array $m): string => str_contains($m[0], "\x05") ? "\n\n" : "\n", $s) ?? $s;

    $lines = [];
    foreach (explode("\n", $s) as $line) $lines[] = trim((string)preg_replace('/[ \t]+/', ' ', $line));
    $s = implode("\n", $lines);
    $s = preg_replace('/\n{3,}/', "\n\n", $s) ?? $s;
    $s = str_replace(["\x01", "\x02"], ["\n", ' '], $s);
    return trim($s);
}
