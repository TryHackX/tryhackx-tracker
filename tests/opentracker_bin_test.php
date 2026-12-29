<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$src = fn(string $f): string => (string)@file_get_contents($root . '/' . $f);
$ot = 'tools/opentracker/';
$guides = ['INSTALL.md' => $src('INSTALL.md'), 'README.md' => $src('README.md'), $ot . 'README.md' => $src($ot . 'README.md')];

$versions = [];
foreach (['opentracker.white' => ['whitelist', 'blacklist'], 'opentracker.black' => ['blacklist', 'whitelist']] as $bin => [$own, $other]) {
    $data = $src($ot . 'bin/' . $bin);
    $sum = hash('sha256', $data);
    check("$bin is the file whose sum the guides give", str_contains($guides['INSTALL.md'], "$sum  $bin") && str_contains($guides[$ot . 'README.md'], "$sum  $bin"), $sum);
    check('… a 64-bit position-independent program, with the stack protector and checked calls', str_starts_with($data, "\x7fELF\x02") && ord($data[16] ?? "\0") === 3
          && str_contains($data, '__stack_chk_fail') && preg_match('/__[a-z]+_chk\x00/', $data) === 1);
    check("… that reads a $own only", str_contains($data, "access.$own") && !str_contains($data, "access.$other"));
    check('… and gives a full scrape only to those it is told of', str_contains($data, 'access.fullscrape') && str_contains($data, 'WANT_RESTRICT_FULLSCRAPE'));
    $versions[] = preg_match('/v\d+\.\d+\.\d+-\d+-g([0-9a-f]{7,})/', $data, $m) ? $m : ['none', 'none'];
}
[$version, $commit] = $versions[0];
check('both are the same version, and the guide names it', $versions[0] === $versions[1] && str_contains($guides[$ot . 'README.md'], $version), json_encode($versions));
$pins = $flags = [];
foreach ($guides as $doc => $text) {
    $pins[$doc] = preg_match('/checkout --detach ([0-9a-f]{40})/', $text, $m) ? $m[1] : '';
    $flags[$doc] = preg_match('/^\s*F="(-D[^"]+)"/m', $text, $m) ? $m[1] : '';
    check("$doc: the example settings let only this machine ask for a full scrape, and hold no comment at the end of a line, which the tracker would read as a value",
          str_contains($text, "\naccess.fullscrape 127.0.0.1\n") && !preg_match('/^(access|tracker|listen)\.\S+ \S+[ \t]+#/m', $text));
}
check('the three guides build that very commit, in one way', count(array_unique($pins)) === 1 && $commit !== 'none' && str_starts_with(reset($pins), $commit) && count(array_unique($flags)) === 1 && reset($flags) !== '', json_encode([$pins, $flags]));
check('no patch of ours is needed', !glob($root . '/' . $ot . '*.patch'));
check('egress budget: the reply to a refused client (7020-7379 s, or 86400 from old builds) never marks it good',
      substr_count($src($ot . 'egress-budget/ottrack.nft'), 'udp length >= 28 @th,128,32 != { 7020-7379, 86400 } update @good') === 2);

finish();
