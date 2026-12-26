<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$helper = $root . '/tools/opentracker/tracker-mode.sh';
$bash = testBash();
if ($bash === null || !trackerExecAvailable() || !is_file($helper)) {
    skip('tracker-mode.sh end to end', 'no usable bash (or exec() disabled)');
    finish();
}

$posix = testPosix(...);

$tmp = sys_get_temp_dir() . '/mode_test_' . getmypid();
$home = $tmp . '/home';
$bin  = $tmp . '/bin';
@mkdir($home . '/instances', 0777, true);
@mkdir($bin, 0777, true);

$stubSystemctl = <<<'STUB'
#!/bin/bash
S="${MODE_STUB_STATE:?}"
H="${TRACKER_HOME:?}"
log() { printf '%s
' "$*" >>"$S/calls.log"; }
unit_file() { printf '%s/unit-%s' "$S" "$(printf '%s' "$1" | tr '/@.' '___')"; }
pid_of() { printf '%s' "$(( 1000 + $(printf '%s' "$1" | cksum | cut -d' ' -f1) % 8000 ))"; }
# what the SHARED binary symlink points at right now — which is what a restart would re-exec
shared_mode() { grep -o 'MODE=[a-z]*' "$H/opentracker" 2>/dev/null | head -1 | cut -d= -f2; }
case "$1" in
  show)
    f="$(unit_file "$2")"
    [ -f "$f.pid" ] && cat "$f.pid" || echo 0
    exit 0 ;;
  is-active)
    shift; [ "$1" = "--quiet" ] && shift
    f="$(unit_file "$1")"; log "is-active $1"
    [ -f "$f.active" ] && exit 0 || exit 3 ;;
  restart)
    u="$2"; f="$(unit_file "$u")"; log "restart $u"
    if [ -f "$S/fail-$u" ] || [ -f "$S/fail-build-$(shared_mode)" ]; then rm -f "$f.active" "$f.pid"; exit 1; fi
    p="$(pid_of "$u")"
    : >"$f.active"; printf '%s' "$p" >"$f.pid"
    printf '%s' "$(shared_mode)" >"$S/pid-$p.mode"
    exit 0 ;;
  stop)
    u="$2"; f="$(unit_file "$u")"; log "stop $u"
    rm -f "$f.active"; printf '0' >"$f.pid"
    exit 0 ;;
  status) log "status $2"; echo "opentracker: cannot open its list"; exit 0 ;;
  *) log "$*"; exit 0 ;;
esac
STUB;

$stubReadlink = <<<'STUB'
#!/bin/bash
# readlink -f <path>. Reports what the "symlink" points at: from the pid map for /proc/<pid>/exe, and
# from the MODE marker inside the copied file everywhere else.
S="${MODE_STUB_STATE:-}"
p="${2:-}"
case "$p" in
  */proc/*/exe)
    pid="$(printf '%s' "$p" | sed -e 's|/exe$||' -e 's|.*/||')"
    m="$(cat "$S/pid-$pid.mode" 2>/dev/null)"
    [ -n "$m" ] && { printf '/fake/opentracker.%s
' "$m"; exit 0; }
    printf '%s
' "$p"; exit 0 ;;
esac
if [ -f "$p" ]; then
  m="$(grep -o 'MODE=[a-z]*' "$p" 2>/dev/null | head -1 | cut -d= -f2)"
  [ -n "$m" ] && { printf '%s/opentracker.%s
' "$(dirname "$p")" "$m"; exit 0; }
fi
exec /usr/bin/readlink "$@"
STUB;

file_put_contents($bin . '/systemctl', $stubSystemctl);
file_put_contents($bin . '/readlink', $stubReadlink);
@chmod($bin . '/systemctl', 0755);
@chmod($bin . '/readlink', 0755);

$state = $tmp . '/state';
@mkdir($state, 0777, true);

$setup = static function (string $mode) use ($home, $state) {
    foreach (glob($state . '/*') ?: [] as $f) @unlink($f);
    foreach (['white', 'black'] as $m) {
        file_put_contents($home . '/opentracker.' . $m, "#!/bin/sh
# MODE=$m
");
        file_put_contents($home . '/opentracker.conf.' . $m, "# MODE=$m
listen.udp 0.0.0.0:6969
listen.tcp 0.0.0.0:6969
access.whitelist /var/lib/tracker/whitelist
");
    }
    @copy($home . '/opentracker.' . $mode, $home . '/opentracker');
    @copy($home . '/opentracker.conf.' . $mode, $home . '/opentracker.conf');
    file_put_contents($state . '/unit-opentracker.active', '');
    file_put_contents($state . '/unit-opentracker.pid', '4242');
    file_put_contents($state . '/pid-4242.mode', $mode);
};

$run = static function (string $args) use ($bash, $helper, $posix, $home, $bin, $state): array {
    $pathBefore = (string)getenv('PATH');
    putenv('PATH=' . $bin . PATH_SEPARATOR . $pathBefore);
    putenv('TRACKER_HOME=' . $posix($home));
    putenv('INSTANCES_DIR=' . $posix($home . '/instances'));
    putenv('MODE_STUB_STATE=' . $posix($state));
    $out = []; $rc = null;
    @exec($bash . ' ' . escapeshellarg($posix($helper)) . ' ' . $args . ' 2>&1', $out, $rc);
    putenv('PATH=' . $pathBefore);
    foreach (['TRACKER_HOME', 'INSTANCES_DIR', 'MODE_STUB_STATE'] as $e) putenv($e);
    $lines = array_values(array_filter(array_map('trim', $out), fn($l) => $l !== ''));
    return ['rc' => (int)$rc, 'lines' => $lines, 'last' => $lines ? end($lines) : '', 'out' => implode("\n", $out)];
};
$calls = static function () use ($state): array {
    $f = $state . '/calls.log';
    return is_file($f) ? array_values(array_filter(array_map('trim', file($f)))) : [];
};

$v = $run('--version');
check('a version is reported, so the panel can tell a stale installed copy from the repo one',
      $v['rc'] === 0 && str_contains($v['last'], 'tracker-mode.sh'), $v['out']);

$setup('black');
$r = $run('status');
check('status ends with the build of the running process', $r['rc'] === 0 && $r['lines'] === ['primary: black (running: black)', 'black'], $r['out']);
file_put_contents($state . '/pid-4242.mode', 'white');
$r = $run('status');
check('… also where the links say something else', $r['rc'] === 0 && $r['lines'] === ['primary: black (running: white)', 'white'], $r['out']);
file_put_contents($state . '/pid-4242.mode', 'white (deleted)');
check('… and where the program file was replaced since', $run('status')['last'] === 'white');
file_put_contents($state . '/unit-opentracker.pid', '0');
$r = $run('status');
check('without a process it says so, and is no success', $r['rc'] === 5 && $r['last'] === 'stopped', $r['out']);

$setup('black');
$r = $run('white');
check('a plain switch still succeeds', $r['rc'] === 0, $r['out']);
check('… and its LAST line is a bare mode word — the contract schedule.php reads',
      in_array($r['last'], ['white', 'black'], true), $r['last']);
check('… reporting the mode it switched to', $r['last'] === 'white', $r['out']);
check('… by restarting exactly one unit',
      count(array_filter($calls(), fn($c) => str_starts_with($c, 'restart '))) === 1, implode(' | ', $calls()));
check('… the primary, by name',
      in_array('restart opentracker', $calls(), true), implode(' | ', $calls()));

$setup('black');
file_put_contents($state . '/fail-opentracker', '');
$r = $run('white');
check('a tracker that starts with neither build is a failure, not a switch', $r['rc'] === 4 && $r['last'] !== 'white', $r['out']);

$setup('black');
file_put_contents($state . '/fail-build-white', '');
$r = $run('white');
$restarts = array_values(array_filter($calls(), fn($c) => str_starts_with($c, 'restart ')));
check('when only the new build does not start, the tracker goes back to the one it ran', $r['rc'] === 6 && $r['last'] === 'black' && str_contains($r['out'], 'back in black') && count($restarts) === 2, $r['out'] . implode(' | ', $calls()));
check('… with both links, and what it said on the way', file_get_contents($home . '/opentracker') === file_get_contents($home . '/opentracker.black')
      && file_get_contents($home . '/opentracker.conf') === file_get_contents($home . '/opentracker.conf.black') && str_contains($r['out'], 'cannot open its list'));
check('… and it runs', $run('status')['last'] === 'black');

$setup('black');
@unlink($home . '/opentracker.white');
$r = $run('white');
check('a missing build is refused', $r['rc'] === 2 && str_contains($r['out'], 'missing'), $r['out']);
check('… having restarted nothing at all', $calls() === [], implode(' | ', $calls()));
check('… and having left the active build alone',
      file_get_contents($home . '/opentracker') === file_get_contents($home . '/opentracker.black'));

$mkInstance = static function (string $name) use ($home) {
    @mkdir($home . '/instances/' . $name, 0777, true);
    foreach (['white', 'black'] as $m) {
        file_put_contents($home . '/instances/' . $name . '/opentracker.conf.' . $m, "listen.udp 0.0.0.0:6970\n");
    }
    @copy($home . '/instances/' . $name . '/opentracker.conf.black', $home . '/instances/' . $name . '/opentracker.conf');
};

$setup('black');
$mkInstance('edge-a');
$mkInstance('edge-b');

$r = $run('white');
check('without --all the extras are not touched',
      count(array_filter($calls(), fn($c) => str_contains($c, '@'))) === 0, implode(' | ', $calls()));

$setup('black');
$r = $run('--all white');
$c = $calls();
$restarts = array_values(array_filter($c, fn($x) => str_starts_with($x, 'restart ')));
check('--all restarts every instance and the primary', count($restarts) === 3, implode(' | ', $restarts));
check('… with the PRIMARY LAST, because it is the port every client announces to',
      end($restarts) === 'restart opentracker', implode(' | ', $restarts));
check('… printing one detail line per instance', str_contains($r['out'], 'edge-a: white') && str_contains($r['out'], 'edge-b: white'), $r['out']);
check('… and STILL ending with a bare mode word', in_array($r['last'], ['white', 'black'], true), $r['last']);
check('… which is the aggregate the schedule will store', $r['last'] === 'white', $r['out']);
check('… and each instance config now points at the new build',
      file_get_contents($home . '/instances/edge-a/opentracker.conf')
      === file_get_contents($home . '/instances/edge-a/opentracker.conf.white'));

$setup('black');
touch($state . '/fail-opentracker@edge-b.service');
$r = $run('--all white');
$c = $calls();
check('a failed instance is stopped rather than left running the old build',
      in_array('stop opentracker@edge-b.service', $c, true), implode(' | ', $c));
check('… and says so in the output', str_contains($r['out'], 'warn: edge-b'), $r['out']);
check('… while the healthy one still switched', str_contains($r['out'], 'edge-a: white'), $r['out']);
check('… the primary was still switched, so tracker_mode can follow it',
      in_array('restart opentracker', $c, true), implode(' | ', $c));
check('… and the exit code is still success, so the schedule records the primary\'s mode',
      $r['rc'] === 0, 'rc=' . $r['rc']);
check('… with the last line still a bare word', in_array($r['last'], ['white', 'black'], true), $r['last']);

$setup('black');
$r = $run('--instance edge-a white');
$c = $calls();
check('--instance restarts only that instance',
      in_array('restart opentracker@edge-a.service', $c, true)
      && !in_array('restart opentracker', $c, true), implode(' | ', $c));
check('--instance refuses a name that does not exist',
      $run('--instance nope white')['rc'] === 2);
check('--instance still ends with a bare mode word', in_array($r['last'], ['white', 'black'], true), $r['last']);

$src = file_get_contents($helper);
check('the fast path reads what the process is executing', str_contains($src, '$PROC_DIR/$pid/exe'));
check('… and not the symlink', !preg_match('/if \[ "\$\(current\)" = "\$want" \]/', $src),
      'the old symlink-based fast path is still there');

$setup('black');
$run('white');
$before = count($calls());
$r = $run('white');
check('asking for the build that is already RUNNING restarts nothing',
      count($calls()) === $before + 1, implode(' | ', array_slice($calls(), $before)));
check('… and still answers with the mode', $r['last'] === 'white', $r['out']);

$setup('black');
$run('white');
copy($home . '/opentracker.black', $home . '/opentracker');
file_put_contents($state . '/pid-' . trim((string)@file_get_contents($state . '/unit-opentracker.pid')) . '.mode', 'black');
copy($home . '/opentracker.white', $home . '/opentracker');
$before = count($calls());
$r = $run('white');
check('a symlink that says white over a process running black is NOT treated as done',
      count(array_filter(array_slice($calls(), $before), fn($c) => str_starts_with($c, 'restart '))) === 1,
      implode(' | ', array_slice($calls(), $before)));

check('an unknown flag is refused', $run('--bogus white')['rc'] === 1);
check('an unknown action is refused', $run('sideways')['rc'] === 1);

$rm = static function (string $d) use (&$rm) {
    foreach (glob($d . '/*') ?: [] as $f) { is_dir($f) ? $rm($f) : @unlink($f); }
    @rmdir($d);
};
$rm($tmp);

finish();
