(function () {
    'use strict';
    const ADDRESS = 'https://example.org';
    const FORMATS = {
        markdown: {
            bold: ['**', '**'], italic: ['*', '*'], strike: ['~~', '~~'], code: ['`', '`'],
            highlight: ['==', '=='], sub: ['~', '~'], sup: ['^', '^'],
            link: ['[', '](' + ADDRESS + ')'], image: ['![](', ')'],
            quote: ['> ', ''], list: ['- ', ''], olist: ['1. ', ''],
            spoiler: ['||', '||'],
            table: ['| A | B |\n|---|---|\n| 1 | 2 |', '', true],
            hr: ['\n---\n', '', true],
            magnet: ['[magnet]', '[/magnet]'], hide: ['[hide]', '[/hide]'],
            h1: ['# ', ''], h2: ['## ', ''], h3: ['### ', ''],
        },
        bbcode: {
            bold: ['[b]', '[/b]'], italic: ['[i]', '[/i]'], underline: ['[u]', '[/u]'],
            strike: ['[s]', '[/s]'], code: ['[code]', '[/code]'],
            color: ['[color=#e74c3c]', '[/color]'], size: ['[size=18]', '[/size]'],
            highlight: ['[highlight=yellow]', '[/highlight]'],
            sub: ['[sub]', '[/sub]'], sup: ['[sup]', '[/sup]'],
            link: ['[url=' + ADDRESS + ']', '[/url]'], image: ['[img]', '[/img]'],
            quote: ['[quote]', '[/quote]'],
            list: ['[list]\n[*] ', '\n[/list]'], olist: ['[list=1]\n[*] ', '\n[/list]'],
            spoiler: ['[spoiler=Title]', '[/spoiler]'], center: ['[center]', '[/center]'],
            table: ['[table]\n[tr][th]A[/th][th]B[/th][/tr]\n[tr][td]1[/td][td]2[/td][/tr]\n[/table]', '', true],
            hr: ['\n[hr]\n', '', true],
            magnet: ['[magnet]', '[/magnet]'], youtube: ['[youtube]', '[/youtube]'], hide: ['[hide]', '[/hide]'],
            left: ['[left]', '[/left]'], right: ['[right]', '[/right]'], quote_author: ['[quote=Name]', '[/quote]'],
            alist: ['[list=a]\n[*] ', '\n[/list]'], rlist: ['[list=i]\n[*] ', '\n[/list]'],
        },
    };
    FORMATS.flarum = Object.assign({}, FORMATS.bbcode, { h1: ['# ', ''], h2: ['## ', ''], h3: ['### ', ''] });
    const of = (format) => FORMATS[format] || {};

    function put(field, text, from, to, still) {
        const start = from === undefined ? field.selectionStart : from, end = to === undefined ? field.selectionEnd : to;
        if (field.maxLength > 0 && text.length > end - start && field.value.length - (end - start) + text.length > field.maxLength) {
            window.pubTip(field, window.t.key('js.common.no_room', { max: field.maxLength }), { ms: 4000 });
            return false;
        }
        if (!still) field.focus({ preventScroll: true });
        if (document.activeElement === field) {
            field.setSelectionRange(start, end);
            if (text !== '' ? document.execCommand('insertText', false, text) : start === end || document.execCommand('delete')) return true;
        }
        field.setRangeText(text, start, end, 'end');
        field.dispatchEvent(new Event('input', { bubbles: true }));
        return true;
    }

    function mark(field, format, kind) {
        const one = of(format)[kind];
        if (!one) return;
        const [open, close, block] = one, start = field.selectionStart, end = field.selectionEnd, sel = field.value.slice(start, end);
        if (block) {
            put(field, (end > 0 && field.value[end - 1] !== '\n' ? '\n' : '') + open + '\n', end, end);
            return;
        }
        const address = sel.trim();
        if (kind === 'link' && /^https?:\/\/\S+$/i.test(address)) {
            if (format !== 'markdown') put(field, '[url]' + address + '[/url]', start, end);
            return;
        }
        const words = sel || 'text', lines = words.split('\n'), said = (line) => line.trim() !== '';
        const text = open.endsWith('[*] ') ? open + lines.filter(said).join('\n[*] ') + close
            : close === '' ? lines.map((line) => (kind === 'quote' || said(line) ? open + line : line)).join('\n')
                : open + words + close;
        if (!put(field, text, start, end)) return;
        if (kind === 'link') field.setSelectionRange(start + text.lastIndexOf(ADDRESS), start + text.lastIndexOf(ADDRESS) + ADDRESS.length);
        else if (!sel) field.setSelectionRange(start + open.length, start + open.length + words.length);
    }

    window.Marks = { put, of, mark };
})();
