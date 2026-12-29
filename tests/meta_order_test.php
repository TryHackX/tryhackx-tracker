<?php
require_once __DIR__ . '/_lib.php';
require_once dirname(__DIR__) . '/includes/meta_order.php';
langInit([], 'en');

check('a known mode survives', metaOrderNormalise('seeders', [])[0] === 'seeders');
check('case does not matter', metaOrderNormalise('SEEDERS', [])[0] === 'seeders');
check('surrounding space does not matter', metaOrderNormalise('  mix ', [])[0] === 'mix');
check('an unknown mode becomes the default', metaOrderNormalise('sideways', [])[0] === 'oldest');
check('an empty mode becomes the default', metaOrderNormalise('', [])[0] === 'oldest');
foreach (metaOrderModes() as $m) {
    check('mode "' . $m . '" is accepted', metaOrderNormalise($m, [])[0] === $m);
}

[, $wl0] = metaOrderNormalise('mix', ['whitelist' => 0, 'seeders' => 100]);
check('a whitelist share of zero is preserved, not rounded away', $wl0['whitelist'] === 0, json_encode($wl0));
[, $wl30] = metaOrderNormalise('mix', ['whitelist' => 30, 'seeders' => 70]);
check('a whitelist share survives normalisation', $wl30['whitelist'] === 30, json_encode($wl30));
check('the shipped default leaves the whitelist on absolute priority',
      metaOrderDefaultMix()['whitelist'] === 0);

$cases = [
    'already correct'      => ['oldest' => 0, 'newest' => 15, 'seeders' => 70, 'random' => 15],
    'short of 100'         => ['oldest' => 10, 'newest' => 10, 'seeders' => 10, 'random' => 10],
    'over 100'             => ['oldest' => 90, 'newest' => 90, 'seeders' => 90, 'random' => 90],
    'one field only'       => ['seeders' => 40],
    'one field at 100'     => ['seeders' => 100],
    'awkward thirds'       => ['oldest' => 1, 'newest' => 1, 'seeders' => 1],
    'huge and tiny'        => ['seeders' => 999, 'random' => 1],
    'strings from a form'  => ['oldest' => '0', 'newest' => '15', 'seeders' => '70', 'random' => '15'],
    'a stray negative'     => ['seeders' => -20, 'newest' => 50],
    'nonsense beside real' => ['seeders' => 'lots', 'newest' => 30],
    'nothing at all'       => [],
];
foreach ($cases as $what => $in) {
    [, $out] = metaOrderNormalise('mix', $in);
    check('shares total exactly 100 (' . $what . ')', array_sum($out) === 100, json_encode($out));
    check('no share is out of range (' . $what . ')',
          count(array_filter($out, fn($v) => $v < 0 || $v > 100)) === 0, json_encode($out));
    check('every mix key is present (' . $what . ')',
          array_keys($out) === metaOrderMixKeys(), json_encode(array_keys($out)));
}

check('every share at zero falls back to the shipped mix',
      metaOrderNormalise('mix', ['seeders' => 0])[1] === metaOrderDefaultMix());
check('the shipped mix itself totals 100', array_sum(metaOrderDefaultMix()) === 100);

[, $once] = metaOrderNormalise('mix', ['oldest' => 10, 'newest' => 10, 'seeders' => 10, 'random' => 10]);
[, $twice] = metaOrderNormalise('mix', $once);
check('normalising an already-normalised mix changes nothing', $once === $twice, json_encode([$once, $twice]));

[, $prop] = metaOrderNormalise('mix', ['seeders' => 30, 'newest' => 10]);
check('proportions survive rescaling', $prop['seeders'] === 75 && $prop['newest'] === 25, json_encode($prop));

[, $thirds] = metaOrderNormalise('mix', ['oldest' => 1, 'newest' => 1, 'seeders' => 1]);
check('a share left at zero stays at zero after rescaling', $thirds['random'] === 0, json_encode($thirds));
check('the remainder lands on the largest share', max($thirds) === 34, json_encode($thirds));

check('there are six selectors', count(metaOrderSelectors()) === 6, json_encode(metaOrderSelectors()));
check('the mix distributes over the selectors plus the whitelist',
      metaOrderMixKeys() === array_merge(['whitelist'], metaOrderSelectors()), json_encode(metaOrderMixKeys()));
check('whitelist is not offered as a mode', !in_array('whitelist', metaOrderModes(), true));
check('every ordering names the index it rides on',
      count(array_diff(metaOrderMixKeys(), array_keys(metaOrderIndexes()))) === 0
      && count(array_diff(array_keys(metaOrderIndexes()), metaOrderMixKeys())) === 0,
      json_encode(array_keys(metaOrderIndexes())));
check('only random and whitelist need no secondary index',
      array_keys(array_filter(metaOrderIndexes(), fn($v) => $v === null)) === ['random', 'whitelist'],
      json_encode(metaOrderIndexes()));
$schemaSrc = schemaSource();
foreach (metaOrderIndexes() as $sel => $idx) {
    if ($idx === null) continue;
    check("schema.php creates $idx (needed by \"$sel\")", str_contains($schemaSrc, '`' . $idx . '`'));
}
check('the modes are the selectors plus "mix"',
      metaOrderModes() === array_merge(metaOrderSelectors(), ['mix']), json_encode(metaOrderModes()));
check('every mode has a label',
      array_keys(metaOrderModeLabels()) === metaOrderModes(), json_encode(array_keys(metaOrderModeLabels())));
check('every mix key has a share label',
      count(array_diff(metaOrderMixKeys(), array_keys(metaOrderShareLabels()))) === 0);
check('the default mix names exactly the mix keys',
      array_keys(metaOrderDefaultMix()) === metaOrderMixKeys(), json_encode(array_keys(metaOrderDefaultMix())));

$db = getDb();
$section = testSettingsPage('section-fetch-order');
$lost = array_filter([...array_map(static fn($k) => 'value="' . $k . '"', metaOrderModes()), ...array_map(static fn($k) => 'name="meta_order_mix_' . $k . '"', metaOrderMixKeys())], static fn($x) => !str_contains($section, $x));
check('the page offers every mode there is and a share of every kind', $lost === [], implode(', ', $lost));
$save = static function (array $body) use ($db): array {
    $r = testRoute('admin/save_settings', ['panel' => true, 'body' => $body]);
    $now = getSettings($db, true);
    return [$r['code'], array_combine(metaOrderMixKeys(), array_map(static fn($k) => (int)($now['meta_order_mix_' . $k] ?? -1), metaOrderMixKeys()))];
};
$give = static fn(array $shares): array => ['meta_order_mode' => 'mix'] + array_combine(array_map(static fn($k) => 'meta_order_mix_' . $k, metaOrderMixKeys()), array_map(static fn($k) => (string)($shares[$k] ?? 0), metaOrderMixKeys()));
[$code, $now] = $save($give(['newest' => 1, 'oldest' => 1]));
check('shares that do not make a hundred are kept in proportion', $code === 200 && $now['newest'] === 50 && $now['oldest'] === 50 && array_sum($now) === 100, json_encode([$code, $now]));
[$code, $now] = $save($give([]));
check('… and none at all are the shares it ships with', $code === 200 && $now === metaOrderDefaultMix(), json_encode([$code, $now]));

finish();
