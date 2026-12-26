<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$cfg = [
    'desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1',
    'desc_max_chars' => '5000', 'desc_max_images' => '3', 'desc_max_links' => '10',
    'link_trusted_domains' => 'tryhackx.org',
];

$evil = "Hi <script>alert(1)</script>\nsecond line";
$plain = bulkBodyHtml($evil, 'plain', $cfg);
check('plain: a script tag is escaped, not passed through',
      strpos($plain, '<script') === false && strpos($plain, '&lt;script') !== false, $plain);
check('plain: a newline becomes a break', strpos($plain, '<br') !== false, $plain);
check('plain: markup is not interpreted',
      strpos(bulkBodyHtml('**bold**', 'plain', $cfg), '<strong>') === false);

$md = bulkBodyHtml("**bold** and *italic*", 'markdown', $cfg);
check('markdown: bold renders', strpos($md, '<strong>bold</strong>') !== false, $md);
check('markdown: italic renders', strpos($md, '<em>italic</em>') !== false, $md);

$bb = bulkBodyHtml('[b]bold[/b]', 'bbcode', $cfg);
check('bbcode: bold renders', strpos($bb, '<strong>bold</strong>') !== false, $bb);

check('markup formats still escape HTML the author typed',
      strpos(bulkBodyHtml('<script>alert(1)</script> **x**', 'markdown', $cfg), '<script') === false);

check('an unknown format falls back to plain rather than rendering',
      strpos(bulkBodyHtml('**bold**', 'nonsense', $cfg), '<strong>') === false
      && strpos(bulkBodyHtml('<b>x</b>', 'nonsense', $cfg), '<b>') === false);
check('html is a format of its own: markdown is not rendered, the markup is cleaned and wrapped in a <div> (never a <p>)',
      strpos(bulkBodyHtml('**bold**', 'html', $cfg), '<strong>') === false
      && str_starts_with(bulkBodyHtml('<p>x</p>', 'html', $cfg), '<div>') && str_ends_with(bulkBodyHtml('<p>x</p>', 'html', $cfg), '</div>')
      && strpos(bulkBodyHtml('<p onclick="x()">hi</p><script>alert(1)</script>', 'html', $cfg), 'script') === false
      && strpos(bulkBodyHtml('<p onclick="x()">hi</p>', 'html', $cfg), 'onclick') === false);
check('every format is wrapped in a <div>: block HTML in a <p> is closed by the browser at its first <div>',
      str_starts_with(bulkBodyHtml('a', 'plain', $cfg), '<div>') && str_starts_with(bulkBodyHtml('[b]a[/b]', 'bbcode', $cfg), '<div>')
      && str_starts_with(bulkBodyHtml('*a*', 'markdown', $cfg), '<div>'));
check('an empty body does not become stray markup',
      trim(strip_tags(bulkBodyHtml('', 'markdown', $cfg))) === '');

$rich = "# Heading\n\n> quoted\n\n- one\n- two\n\n`code`\n\n```\nblock\n```";
$mail = richtextRenderForEmail($rich, 'markdown', $cfg);
check('email render: no class attribute survives',
      strpos($mail, 'class="rt-') === false, $mail);
foreach (['rt-h' => 'font-weight:600', 'rt-quote' => 'border-left', 'rt-list' => 'margin',
          'rt-inline' => 'font-family', 'rt-code' => 'background'] as $what => $css) {
    check("email render: what was $what carries an inline style",
          strpos($mail, $css) !== false, $mail);
}

$ext = richtextRenderForEmail('[link](https://elsewhere.example/x)', 'markdown', $cfg);
check('email render: data-external is dropped — there is no leave-site dialog in an inbox',
      strpos($ext, 'data-external') === false, $ext);
check('email render: the link itself survives',
      strpos($ext, 'https://elsewhere.example/x') !== false, $ext);
check('email render: rel and target are kept on the link',
      strpos($ext, 'rel="nofollow') !== false, $ext);

$callers = [
    'includes/bulkmail.php'    => 'bulkMailParts((string)$r[\'subject\'], (string)$r[\'body\'], (string)($r[\'format\'] ?? \'plain\'),',
    'api/admin/bulk_send.php'  => 'bulkMailParts($subject, trim($body), $format, $frame, $cfg, $unsub)',
];
foreach ($callers as $file => $needle) {
    $src = (string)file_get_contents($root . '/' . $file);
    check("$file builds its mail with bulkMailParts()", strpos($src, $needle) !== false);
}
$send = (string)file_get_contents($root . '/api/admin/bulk_send.php');
check('the preview is the same function with the same arguments: format and frame as chosen, not a hardcoded plain one',
      strpos($send, 'bulkMailParts($subject !== \'\' ? $subject : \'…\', $body, $format, $frame, $cfg,') !== false);
check('bulkMailParts() calls bulkBodyHtml(), and nothing else builds the body', substr_count((string)file_get_contents($root . '/includes/bulkmail.php'), 'bulkBodyHtml(') >= 2);

$bulk = (string)file_get_contents($root . '/includes/bulkmail.php');
check('mail_queue rows carry their own format and frame',
      strpos($bulk, 'INSERT INTO mail_queue (batch_id, user_id, email, subject, body, format, frame)') !== false);
check('the sender reads the format and the frame off the row',
      preg_match('/SELECT id, user_id, email, subject, body, format, frame, attempts FROM mail_queue/', $bulk) === 1);
$schema = schemaSource();
check('the columns exist in the schema (fresh) and in a migration (widened only when it differs)',
      substr_count($schema, "ENUM('plain','bbcode','markdown','html','flarum')") >= 2 && strpos($schema, "ENUM('site','none') NOT NULL DEFAULT 'site'") !== false
      && strpos($schema, 'schemaColumnType($db, \'mail_queue\', \'format\')') !== false);

finish();
