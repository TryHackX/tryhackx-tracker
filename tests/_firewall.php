<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb();
if (!testDatabaseName((string)$db->query('SELECT DATABASE()')->fetchColumn())) stopSuite(2, 'not a test database');
$cfg = getSettings($db);
ensureSchema($db, $cfg);
langInit([], 'en');

$bash = testBash();
if ($bash === null || !trackerExecAvailable()) { skip('the firewall helper', 'no bash, or exec() is disabled'); finish(); }

final class Firewall
{
    public string $at;

    public function __construct(private PDO $db, string $bash)
    {
        $this->at = str_replace('\\', '/', sys_get_temp_dir()) . '/firewall_' . bin2hex(random_bytes(4));
        foreach (['', '/bin', '/state', '/nftd', '/spool'] as $d) mkdir($this->at . $d, 0777, true);
        copy(__DIR__ . '/_nft.sh', $this->at . '/bin/nft');
        file_put_contents($this->at . '/bin/id', "#!/bin/bash\n[ \"\$1\" = \"-u\" ] && { echo 0; exit 0; }\nexec /usr/bin/id \"\$@\"\n");
        foreach (['nft', 'id'] as $f) chmod($this->at . '/bin/' . $f, 0755);
        file_put_contents($this->at . '/nftables.conf', "include \"$this->at/nftd/*.nft\"\n");
        $path = $this->at . '/bin' . PATH_SEPARATOR . (str_contains($bash, '\\') ? dirname(trim($bash, '"')) . PATH_SEPARATOR : '') . getenv('PATH');
        foreach (['STUB_STATE' => "$this->at/state", 'NFT_BIN' => "$this->at/bin/nft", 'NFT_DIR' => "$this->at/nftd", 'NFT_CONF' => "$this->at/nftables.conf",
                  'NETLIMIT_SPOOL' => "$this->at/spool", 'NETLIMIT_CONF' => "$this->at/root.conf", 'PATH' => $path] as $k => $v) putenv("$k=$v");
        chdir(dirname(__DIR__));
        register_shutdown_function([$this, 'clear']);
    }

    public function settings(array $values = []): array
    {
        if ($values) setSettings($this->db, $values);
        return getSettings($this->db, true);
    }

    public function loaded(): ?string { return is_file("$this->at/state/t_in") ? (string)file_get_contents("$this->at/state/loaded") : null; }
    public function saved(): ?string { return is_file("$this->at/nftd/ottrack-in.nft") ? (string)file_get_contents("$this->at/nftd/ottrack-in.nft") : null; }

    public function rate(): int { return preg_match('/\n\s*limit rate over (\d+)\/second/', (string)$this->loaded(), $m) ? (int)$m[1] : 0; }

    public function set(string $name): array
    {
        if (!preg_match('/set ' . $name . ' \{[^\n]*elements = \{ ([^}]*) \}/', (string)$this->loaded(), $m)) return [];
        $in = preg_split('/,\s*/', trim($m[1]));
        sort($in);
        return $in;
    }

    public function same(): bool
    {
        $chain = static fn(?string $text): string => trim(preg_replace('/ +/', ' ', (string)strstr((string)$text, 'chain input')));
        return $chain($this->saved()) !== '' && $chain($this->saved()) === $chain($this->loaded());
    }

    public function reloaded(): bool { return @unlink("$this->at/state/reloaded"); }

    public function lose(): void { @unlink("$this->at/state/t_in"); }

    public function stand(string $what, ?string $with = ''): void { $with === null ? @unlink("$this->at/state/$what") : file_put_contents("$this->at/state/$what", $with); }

    public function readOnly(bool $on): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $who = (string)getenv('USERNAME');
            exec('icacls "' . str_replace('/', '\\', "$this->at/nftd") . '" ' . ($on ? "/deny \"$who:(OI)(CI)(W,D,DC)\"" : "/remove:d \"$who\"") . ' /T /C 2>&1');
        } else {
            chmod("$this->at/nftd", $on ? 0555 : 0777);
        }
        clearstatcache();
    }

    public function helper(string $args): array
    {
        exec('bash tools/opentracker/tracker-netlimit.sh ' . $args . ' 2>&1', $out, $rc);
        $json = array_values(array_filter($out, static fn(string $l): bool => str_starts_with($l, '{')));
        return (array)json_decode($json[0] ?? '', true) + ['rc' => $rc, 'out' => implode("\n", $out)];
    }

    public function clear(): void
    {
        $this->readOnly(false);
        foreach (['/bin', '/state', '/nftd', '/spool', ''] as $d) {
            foreach (glob($this->at . $d . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) @unlink($f);
            @rmdir($this->at . $d);
        }
        @unlink(ipListSetsFile());
    }
}

$fw = new Firewall($db, $bash);
$cfg = $fw->settings(['net_limit_cmd' => 'bash tools/opentracker/tracker-netlimit.sh', 'net_limit_enabled' => '0', 'net_limit_pps' => '40000', 'net_limit_burst' => '200', 'net_limit_port' => '6969',
                      'net_limit_trusted' => '', 'net_limit_blocked' => '', 'net_limit_ceiling' => '0', 'net_limit_guard' => '1', 'net_lists_enabled' => '0', 'net_lists_dirty' => '0', 'net_lists_stamp' => '',
                      'net_monitor_enabled' => '0', 'net_auto_enabled' => '0']);
