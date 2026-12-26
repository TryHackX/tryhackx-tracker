<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/qr.php';

$m = qrMatrix('HELLO');
$size = count($m);
check('a short string produces a version-1 matrix (21x21)', $size === 21, (string)$size);
check('every row is as long as the matrix is tall', count(array_filter($m, fn($r) => count($r) === $size)) === $size);
check('every module is 0 or 1', (function ($m) {
    foreach ($m as $r) foreach ($r as $v) if ($v !== 0 && $v !== 1) return false;
    return true;
})($m));

$finderOk = function (array $m, int $r, int $c): bool {
    for ($i = 0; $i < 7; $i++) {
        for ($j = 0; $j < 7; $j++) {
            $want = ($i === 0 || $i === 6 || $j === 0 || $j === 6
                     || ($i >= 2 && $i <= 4 && $j >= 2 && $j <= 4)) ? 1 : 0;
            if ($m[$r + $i][$c + $j] !== $want) return false;
        }
    }
    return true;
};
check('the top-left finder pattern is there', $finderOk($m, 0, 0));
check('the top-right finder pattern is there', $finderOk($m, 0, $size - 7));
check('the bottom-left finder pattern is there', $finderOk($m, $size - 7, 0));
check('the dark module is set, as the standard requires', $m[$size - 8][8] === 1);
check('the horizontal timing pattern alternates',
      $m[6][8] === 1 && $m[6][9] === 0 && $m[6][10] === 1);

$uri = 'otpauth://totp/TryHackX%3Aadmin?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=TryHackX&algorithm=SHA1&digits=6&period=30';
$mu = qrMatrix($uri);
check('a real otpauth URI encodes, and needs a bigger version',
      count($mu) > 21 && count($mu) === count($mu[0]), (string)count($mu));

$svg = qrSvg($m, 'A <label>', 4, 4);
check('the SVG fetches nothing',
      !str_contains($svg, 'xlink') && !str_contains($svg, 'href=') && !str_contains($svg, 'src=')
      && !str_contains($svg, 'url('), $svg);
check('the SVG paints a light background, so a dark panel cannot invert it',
      str_contains($svg, 'fill="#ffffff"'));
check('the SVG carries a label for anything not looking at it', str_contains($svg, 'aria-label'));
check('the quiet zone is included in the viewBox',
      str_contains($svg, 'width="' . (($size + 8) * 4) . '"'));

try {
    qrMatrix(str_repeat('x', 400));
    check('a string too big for the supported versions is refused', false, 'no exception');
} catch (RuntimeException $e) {
    check('a string too big for the supported versions is refused, by name',
          str_contains($e->getMessage(), 'above 10'), $e->getMessage());
}

function qrReadMask(array $m): ?int {
    $strip = [];
    for ($i = 0; $i < 6; $i++) $strip[] = $m[8][$i];
    $strip[] = $m[8][7]; $strip[] = $m[8][8]; $strip[] = $m[7][8];
    for ($i = 9; $i < 15; $i++) $strip[] = $m[14 - $i][8];
    for ($mask = 0; $mask < 8; $mask++) {
        $bits = qrFormatBits($mask);
        $want = [];
        for ($i = 0; $i < 15; $i++) $want[] = ($bits >> (14 - $i)) & 1;
        if ($want === $strip) return $mask;
    }
    return null;
}

function qrReadCodewords(array $matrix, int $version, int $mask): array {
    $size = count($matrix);
    $base = array_fill(0, $size, array_fill(0, $size, 0));
    $reserved = array_fill(0, $size, array_fill(0, $size, false));
    qrPlaceFunctionPatterns($base, $reserved, $version);
    $m = $matrix;
    for ($i = 0; $i < $size; $i++) {
        for ($j = 0; $j < $size; $j++) {
            if (!$reserved[$i][$j] && qrMaskBit($mask, $i, $j)) $m[$i][$j] ^= 1;
        }
    }
    $bits = '';
    $up = true;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) $right = 5;
        for ($v = 0; $v < $size; $v++) {
            $row = $up ? ($size - 1 - $v) : $v;
            for ($k = 0; $k < 2; $k++) {
                $col = $right - $k;
                if ($reserved[$row][$col]) continue;
                $bits .= $m[$row][$col];
            }
        }
        $up = !$up;
    }
    $out = [];
    foreach (str_split($bits, 8) as $b) if (strlen($b) === 8) $out[] = bindec($b);
    return $out;
}

$cases = [
    'HELLO', 'HELLO WORLD',
    str_repeat('A', 20), str_repeat('B', 40), str_repeat('C', 60), str_repeat('D', 80),
    str_repeat('E', 100), str_repeat('F', 120), str_repeat('G', 140), str_repeat('H', 170),
    str_repeat('I', 200),
    $uri,
    'otpauth://totp/Tracker%3Aadmin?secret=ABCDEFGHIJKLMNOPQRSTUVWXYZ234567&issuer=Tracker&algorithm=SHA1&digits=6&period=30',
    'otpauth://totp/A%20Very%20Long%20Site%3Aadministrator?secret=NBSWY3DPFQQHO33SNRSCC&issuer=A%20Very%20Long%20Site&algorithm=SHA1&digits=6&period=30',
    'otpauth://totp/TryHackX%3ATryHackX?secret=NBSWY3DPFQQHO33SNRSCCABCDEFGHIJK&issuer=TryHackX&algorithm=SHA1&digits=6&period=30',
];

$roundTripFail = null;
foreach ($cases as $case) {
    $version = qrPickVersion(strlen($case));
    $want = qrBuildCodewords($case, $version);
    $m = qrMatrix($case);
    $mask = qrReadMask($m);
    if ($mask === null) { $roundTripFail = 'the format information does not name any valid mask'; break; }
    $got = array_slice(qrReadCodewords($m, $version, $mask), 0, count($want));
    if ($got !== $want) {
        $roundTripFail = 'version ' . $version . ', mask ' . $mask . ': what comes back out is not what went in';
        break;
    }
}
check('every symbol reads back as exactly the codewords that went in — the mask it declares, the '
      . 'placement, and the format bits all agree', $roundTripFail === null, (string)$roundTripFail);

$python = null;
foreach (['python', 'python3', 'py'] as $cand) {
    $o = []; $rc = null;
    @exec(escapeshellarg($cand) . ' -c "import qrcode" 2>&1', $o, $rc);
    if ($rc === 0) { $python = $cand; break; }
}
if ($python === null) {
    skip('comparison with an independent encoder', 'python-qrcode is not installed (pip install qrcode)');
} else {
    $script = sys_get_temp_dir() . '/qr_ref_' . getmypid() . '.py';
    file_put_contents($script, <<<'PY'
import base64, json, sys, qrcode
from qrcode.util import QRData, MODE_8BIT_BYTE
answers = []
for version, text in json.load(sys.stdin):
    q = qrcode.QRCode(version=version, error_correction=qrcode.constants.ERROR_CORRECT_M, box_size=1, border=0)
    q.add_data(QRData(base64.b64decode(text), mode=MODE_8BIT_BYTE))
    q.make(fit=False)
    answers.append([[1 if v else 0 for v in row] for row in q.get_matrix()])
json.dump(answers, sys.stdout)
PY);
    $ask = static function (string $script, array $all) use ($python): array {
        $p = proc_open(escapeshellarg($python) . ' ' . escapeshellarg($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) return [];
        fwrite($pipes[0], json_encode($all));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        return json_decode($out, true) ?: [];
    };
    $reference = $ask($script, array_map(static fn($case) => [qrPickVersion(strlen($case)), base64_encode($case)], $cases));

    $mismatch = null;
    $compared = 0;
    foreach (array_values($cases) as $number => $case) {
        $version = qrPickVersion(strlen($case));
        $theirs = $reference[$number] ?? null;
        if ($theirs === null) { $mismatch = 'the reference encoder produced nothing'; break; }
        if (count($theirs) !== 17 + 4 * $version) {
            $mismatch = 'the reference chose a different version for a ' . strlen($case) . '-byte input';
            break;
        }
        $theirMask = qrReadMask($theirs);
        if ($theirMask === null) { $mismatch = 'could not read the reference symbol\'s mask'; break; }
        $mine = qrBuildCodewords($case, $version);
        $got = array_slice(qrReadCodewords($theirs, $version, $theirMask), 0, count($mine));
        if ($got !== $mine) {
            $diff = [];
            foreach ($mine as $i => $v) if (($got[$i] ?? null) !== $v) $diff[] = $i;
            $mismatch = 'version ' . $version . ', ' . strlen($case) . ' bytes: codewords differ at index '
                      . implode(',', array_slice($diff, 0, 6));
            break;
        }
        $compared++;
    }
    $canvasFail = null;
    $canvasChecked = 0;
    foreach (array_values($cases) as $number => $case) {
        $version = qrPickVersion(strlen($case));
        $theirs = $reference[$number] ?? null;
        if ($theirs === null) { $canvasFail = 'the reference encoder produced nothing'; break; }
        $size = 17 + 4 * $version;
        $base = array_fill(0, $size, array_fill(0, $size, 0));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));
        qrPlaceFunctionPatterns($base, $reserved, $version);
        qrPlaceData($base, $reserved, qrBuildCodewords($case, $version));
        $hit = false;
        for ($mask = 0; $mask < 8 && !$hit; $mask++) {
            $m = $base;
            for ($i = 0; $i < $size; $i++) {
                for ($j = 0; $j < $size; $j++) {
                    if (!$reserved[$i][$j] && qrMaskBit($mask, $i, $j)) $m[$i][$j] ^= 1;
                }
            }
            qrApplyFormat($m, $reserved, $mask);
            qrApplyVersion($m, $version);
            if ($m === $theirs) $hit = true;
        }
        if (!$hit) {
            $canvasFail = 'version ' . $version . ', ' . strlen($case) . ' bytes: no mask reproduces the reference symbol';
            break;
        }
        $canvasChecked++;
    }
    check('the whole symbol matches module for module — function patterns, version information, the '
          . 'dark module and both copies of the format information included',
          $canvasFail === null && $canvasChecked === count($cases),
          $canvasFail ?? ('checked ' . $canvasChecked . ' of ' . count($cases)));

    $decoder = null;
    $o = []; $rc = null;
    @exec(escapeshellarg($python) . ' -c "import zxingcpp, numpy" 2>&1', $o, $rc);
    if ($rc === 0) $decoder = true;
    if ($decoder === null) {
        skip('reading the symbols back with a real decoder', 'zxing-cpp is not installed (pip install zxing-cpp numpy)');
    } else {
        $dscript = sys_get_temp_dir() . '/qr_dec_' . getmypid() . '.py';
        file_put_contents($dscript, <<<'PY'
import json, sys, numpy as np, zxingcpp
scale = 8; quiet = 4; answers = []
for rows in json.load(sys.stdin):
    n = len(rows)
    img = np.ones(((n + 2 * quiet) * scale, (n + 2 * quiet) * scale), dtype=np.uint8) * 255
    for i, r in enumerate(rows):
        for j, v in enumerate(r):
            if v:
                img[(i + quiet) * scale:(i + quiet + 1) * scale, (j + quiet) * scale:(j + quiet + 1) * scale] = 0
    found = zxingcpp.read_barcode(img)
    answers.append(found.text if found else '')
json.dump(answers, sys.stdout)
PY);
        $readBack = $ask($dscript, array_map(static fn($case) => qrMatrix($case), $cases));
        $decodeFail = null;
        $decoded = 0;
        foreach (array_values($cases) as $number => $case) {
            $got = (string)($readBack[$number] ?? '');
            if ($got !== $case) {
                $decodeFail = 'version ' . qrPickVersion(strlen($case)) . ', ' . strlen($case) . ' bytes: '
                            . ($got === '' ? 'the decoder could not find a symbol at all' : 'came back as something else');
                break;
            }
            $decoded++;
        }
        check('a real decoder reads every symbol back as exactly the string that went in',
              $decodeFail === null && $decoded === count($cases),
              $decodeFail ?? ('decoded ' . $decoded . ' of ' . count($cases)));
        echo '     (' . $decoded . ' symbols through zxing-cpp, the mask this encoder actually picks)' . "
";
        @unlink($dscript);
    }

    check('every codeword matches an independent encoder, across versions 1 to 10',
          $mismatch === null && $compared === count($cases),
          $mismatch ?? ('compared ' . $compared . ' of ' . count($cases)));
    echo '     (' . $compared . ' inputs, data and error correction, versions 1 through 10)' . "\n";
    @unlink($script);
}

finish();
