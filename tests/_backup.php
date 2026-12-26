<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_lib.php';
final class BackupBench {
    public string $tmp;
    public string $here;
    public string $dir;
    private int $turn = 0;
    private string $bash;
    private array $set = [];

    public function __construct() {
        $found = testBash();
        if ($found === null || !trackerExecAvailable()) { skip('the backup program', 'no bash, or exec() is disabled'); finish(); }
        $this->bash = $found;
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/backup_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/bin', 0777, true);
        $this->fresh();
        copy(__DIR__ . '/_toolkit.sh', $this->tmp . '/bin/Backup-serwera.sh');
        foreach (self::PROGRAMS as $name => $text) file_put_contents("$this->tmp/bin/$name", "#!/bin/bash\n$text\n");
        foreach (glob($this->tmp . '/bin/*') as $f) chmod($f, 0755);
        $bin = $this->posix($this->tmp . '/bin');
        $this->env(['BACKUP_ALLOW_ANY_DIR' => '1', 'BACKUP_SCRIPT' => "$bin/Backup-serwera.sh", 'MARIADB_DUMP_BIN' => "$bin/mariadb-dump", 'MARIADB_BIN' => "$bin/mariadb",
                    'SYSTEMD_RUN' => '/nonexistent/systemd-run', 'SYSTEMCTL_BIN' => '/nonexistent/systemctl', 'BACKUP_CLOSE_WAIT' => '0', 'BENCH' => $this->posix($this->tmp),
                    'PATH' => $this->tmp . '/bin' . PATH_SEPARATOR . getenv('PATH')]);
        register_shutdown_function(fn() => $this->clear($this->tmp));
    }

    private const PROGRAMS = [
        'id' => '[ "$1" = "-u" ] && { echo 0; exit 0; }; exec /usr/bin/id "$@"',
        'mariadb-dump' => 'printf \'%s\n\' "$*" >> "$BENCH/dumped.txt"
case " $* " in *" --no-data "*) [ -z "${DUMP_FAIL_NODATA:-}" ] || exit 2 ;; esac
printf -- "-- builtin dump of %s\nCREATE TABLE x (id INT);\n" "${!#}"
[ -z "${DUMP_SLOW:-}" ] || sleep "$DUMP_SLOW"
[ -z "${DUMP_FAIL:-}" ] || exit 3',
        'mariadb' => 'printf \'%s\n\' "$*" >> "$BENCH/asked.txt"
case " $* " in
  *" --help "*) [ -n "${OLD_CLIENT:-}" ] || echo "  --sandbox  Disallow system commands"; exit 0 ;;
  *@@datadir*) echo "$BENCH"; exit 0 ;;
  *schema_version*) echo "${TRIAL_SCHEMA-118}"; exit 0 ;;
  *GROUP_CONCAT*) echo "${TRIAL_MISSING:-NULL}"; exit 0 ;;
  *"TABLE_NAME IN"*) printf "users\nwhitelist\n"; exit 0 ;;
  *"BASE TABLE"*) echo 88; exit 0 ;;
  *"COUNT(*)"*) echo 7; exit 0 ;;
  *information_schema*) echo "${DB_BYTES:-0}"; exit 0 ;;
  *" -e "*) exit 0 ;;
esac
case " $* " in *" -- "*) ;; *) cat > /dev/null; exit 0 ;; esac
printf \'%s\n\' "$*" > "$BENCH/loaded-with.txt"
cat > "$BENCH/loaded.sql"
[ "${LOAD_FAIL:-}" != once ] || [ -e "$BENCH/failed-once" ] || { : > "$BENCH/failed-once"; exit 1; }
[ "${LOAD_FAIL:-}" != always ] || exit 1',
        'gpg' => 'case " $* " in
  *" --list-keys "*) [ "${!#}" = "${GPG_KEY:-}" ]; exit ;;
  *" --encrypt "*) [ -z "${GPG_FAIL:-}" ] || { echo "No public key" >&2; exit 2; }
     out=""; prev=""; for a in "$@"; do [ "$prev" = -o ] && out="$a"; prev="$a"; done; { echo encrypted; cat -- "${!#}"; } > "$out" ;;
esac',
        'ends-meanwhile' => 'printf \'{"state":"done","id":"x","pid":0,"started_at":1,"unit":"","step":"finished","log_tail":"","ts":2}\n\' > "$STATE_FILE"; echo inactive; exit 3',
        'nice' => 'shift 2; exec "$@"',
        'somebody' => 'sleep 120 > /dev/null 2>&1 & echo "$!"',
        'two-lines' => 'exec bash "$1" test-path "$(printf \'/var/backups/tracker\n/etc\')"',
        'df' => '[ -n "${FREE_BYTES:-}" ] || exec /usr/bin/df "$@"; printf "Filesystem 1B-blocks Used Available Capacity Mounted\nx 1 1 %s 1%% /\n" "$FREE_BYTES"',
        'gzip' => 'case " $* " in *" -t "*) [ -z "${GZIP_SAYS_BAD:-}" ] || exit 1 ;; esac; exec /usr/bin/gzip "$@"',
        'systemctl-stub' => 'printf \'%s\n\' "$*" >> "$BENCH/systemctl.txt"
case "$1" in is-active) case " ${ACTIVE_UNITS:-} " in *" $2 "*) echo active; exit 0 ;; esac; echo inactive; exit 3 ;; esac',
        'systemd-run-stub' => 'printf \'%s\n\' "$@" > "$BENCH/unit.txt"
while [ "$1" != -- ]; do shift; done; shift
"$@" > /dev/null 2>&1 & disown',
    ];

    public function posix(string $p): string {
        $p = str_replace('\\', '/', $p);
        return preg_match('#^([A-Za-z]):/#', $p, $m) ? '/' . strtolower($m[1]) . substr($p, 2) : $p;
    }
    public function native(string $p): string {
        return DIRECTORY_SEPARATOR === '\\' && preg_match('#^/([A-Za-z])/#', $p, $m) ? strtoupper($m[1]) . ':/' . substr($p, 3) : $p;
    }

    public function env(array $values): void {
        foreach ($values as $k => $v) {
            $this->set[$k] ??= getenv($k);
            putenv($v === null ? $k : "$k=$v");
        }
    }

    public function command(): ?string {
        file_put_contents("$this->tmp/bin/helper", '#!/bin/bash' . "\nexec bash " . escapeshellarg($this->program()) . ' "$@"' . "\n");
        $cmd = 'bash ' . $this->posix("$this->tmp/bin/helper");
        return rootHelperCommandOk($cmd) && !str_contains($this->tmp, ' ') ? $cmd : null;
    }
    public function program(): string { return $this->posix(dirname(__DIR__) . '/tools/opentracker/tracker-backup.sh'); }

    public function run(string $action, string ...$args): array { return $this->call($this->program(), $action, ...$args); }

    public function call(string $script, string ...$args): array {
        $line = $this->bash . ' ' . escapeshellarg(str_starts_with($script, '/') ? $script : $this->posix("$this->tmp/bin/$script"));
        foreach ($args as $a) $line .= ' ' . escapeshellarg(str_replace('{dir}', $this->dir, $a));
        $out = []; $rc = null;
        @exec($line . ' 2>&1', $out, $rc);
        $json = null;
        foreach (array_reverse($out) as $l) if (is_array($json = json_decode(trim($l), true))) break;
        return ['rc' => (int)$rc, 'out' => implode("\n", $out), 'json' => $json ?? [], 'ok' => ($json['ok'] ?? null) === true && $rc === 0, 'error' => (string)($json['error'] ?? '')];
    }

    public function finished(string $action, string ...$args): array {
        @unlink($this->here . '/.tracker-backup-state.json');
        if ($action === 'run' && !in_array('--nice', $args, true)) array_push($args, '--nice', '0');
        $r = $this->run($action, ...$args);
        if (!$r['ok']) return ['state' => 'refused', 'error' => $r['error']];
        $st = $this->wait();
        $this->until(fn(): bool => !is_dir($this->here . '/.tracker-backup.lock.d'), 10);
        return $st;
    }
    public function wait(int $seconds = 90): array {
        for ($end = time() + $seconds; time() < $end; usleep(100000)) {
            $st = $this->state();
            if (in_array($st['state'] ?? '', ['done', 'failed'], true)) return $st;
        }
        return ['state' => 'timeout'] + $this->state();
    }
    public function state(): array {
        return json_decode((string)@file_get_contents($this->here . '/.tracker-backup-state.json'), true) ?: [];
    }
    public function until(callable $true, int $seconds = 60): bool {
        for ($end = time() + $seconds; time() < $end; usleep(100000)) if ($true()) return true;
        return false;
    }

    public function files(): array {
        return array_values(array_filter(scandir($this->here), static fn(string $f): bool => $f[0] !== '.' && !str_ends_with($f, '.meta.json')));
    }
    public function hidden(): array {
        return array_values(array_diff(scandir($this->here), ['.', '..', '.tracker-backup.log', '.tracker-backup-state.json'], $this->files(),
                                       array_filter(scandir($this->here), static fn(string $f): bool => str_ends_with($f, '.meta.json'))));
    }
    public function old(string $name, int $days, ?string $items = 'tracker-db-lekka', string $verified = 'true', int $bytes = 200): string {
        $file = "$this->here/$name.sql.gz";
        file_put_contents($file, gzencode("-- $name\n" . str_repeat('x', $bytes)));
        if ($items !== null) {
            file_put_contents("$this->here/$name.meta.json", "{\n\"id\":\"$name\",\n\"ts\":1,\n\"profile\":\"p\",\n\"items\":\"$items\",\n\"mode\":\"builtin\",\n\"size\":1,\n\"sha256\":\""
                . hash_file('sha256', $file) . "\",\n\"encrypted\":false,\n\"verified\":$verified,\n\"file\":\"$name.sql.gz\"\n}\n");
        }
        touch($file, time() - $days * 86400);
        return $name;
    }
    public function clear(string $folder): void {
        foreach (array_diff(@scandir($folder) ?: [], ['.', '..']) as $f) is_dir("$folder/$f") && !is_link("$folder/$f") ? $this->clear("$folder/$f") : @unlink("$folder/$f");
        @rmdir($folder);
        if ($folder === $this->tmp) foreach ($this->set as $k => $was) putenv($was === false ? $k : "$k=$was");
    }
    public function fresh(): void {
        $this->here = $this->tmp . '/dir' . ++$this->turn;
        mkdir($this->here, 0700);
        $this->dir = $this->posix($this->here);
        foreach (['dumped.txt', 'asked.txt', 'loaded.sql', 'loaded-with.txt', 'systemctl.txt', 'unit.txt'] as $f) @unlink("$this->tmp/$f");
    }
}
