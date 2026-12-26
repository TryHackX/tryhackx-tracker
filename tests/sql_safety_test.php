<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

final class QueriesOf
{
    private const REQUEST = ['$_GET', '$_POST', '$_COOKIE', '$_REQUEST', '$_SERVER', '$_FILES', '$argv'];
    private const BODIES = ['$input', '$payload', '$data', '$post', '$body', '$raw'];
    private const HARMLESS = ['intval', 'floatval', 'count', 'in_array', 'strlen', 'mb_strlen', 'array_fill', 'is_array', 'is_string', 'is_numeric', 'ctype_digit', 'quote',
                             'namewordssql', 'factslistfilters'];
    private const JOINING = ['max', 'min', 'implode', 'str_repeat', 'trim', 'rtrim', 'ltrim', 'array_merge', 'array_values', 'array_filter', 'array_unique', 'array_keys', 'sprintf', 'str_replace', 'substr'];
    private const COMPARED = [T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_SPACESHIP, 60, 62];
    private array $t;
    private array $in = [];
    private array $given = [];
    private array $refused = [];

    /** @param string[] $numbers */
    public function __construct(string $code, private array $numbers = [])
    {
        $this->t = array_values(array_filter(PhpToken::tokenize($code), static fn(PhpToken $t): bool => !$t->isIgnorable()));
        foreach ($this->t as $i => $t) {
            if (!$t->is([T_FUNCTION, T_FN])) continue;
            $at = $i + 1 + (int)($this->text($i + 1) === '&');
            $name = $this->at($at, T_STRING) ? $this->text($at) : $this->in[$i] ?? '';
            for ($k = $this->next($i, '('), $end = $this->closing($k); $k < $end; $k++) {
                if ($this->at($k, T_VARIABLE) && in_array($this->text($k - 1), ['int', 'float', 'bool'], true)) $this->given[$name][$this->text($k)] ??= [];
            }
            if (!$this->at($at, T_STRING)) continue;
            for ($k = $end; isset($this->t[$k]) && !in_array($this->text($k), ['{', ';'], true); $k++);
            if ($this->text($k) === '{') for ($end = $this->closing($k); $k < $end; $k++) $this->in[$k] = $name;
        }
        foreach ($this->t as $i => $t) {
            if ($t->is(T_VARIABLE)) {
                for ($k = $i + 1; $this->text($k) === '['; $k = $this->closing($k) + 1);
                if ($this->at($k, [61, T_CONCAT_EQUAL, T_COALESCE_EQUAL])) $this->give($t->text, $k + 1, $this->end($k + 1));
            } elseif ($t->text === '[' || $t->is(T_LIST)) {
                $to = $this->closing($open = $i + (int)$t->is(T_LIST));
                if ($this->text($to + 1) === '=') $this->giveAll($open, $to, $to + 2, $this->end($to + 2));
            } elseif ($t->is(T_FOREACH)) {
                for ($as = $i + 2; !$this->at($as, T_AS); $as++);
                $this->giveAll($as, $this->closing($i + 1), $i + 2, $as);
            } elseif ($t->is(T_STRING) && in_array($t->text, ['preg_match', 'preg_match_all'], true) && $this->text($i - 1) !== '!') {
                $to = $this->closing($i + 1);
                if ($this->at($to - 1, T_VARIABLE)) $this->give($this->t[$to - 1]->text, $i + 2, $to - 1);
            }
            if ($t->text === '!' && $this->at($i + 3, T_VARIABLE) && $this->text($i + 1) === 'in_array' && $this->text($i + 4) === ',') $this->refused[$this->in[$i] ?? ''][$this->text($i + 3)] = true;
            if ($t->text === '!' && $this->at($i + 1, T_ISSET) && $this->text($i + 4) === '[' && $this->at($i + 5, T_VARIABLE) && $this->text($i + 6) === ']') $this->refused[$this->in[$i] ?? ''][$this->text($i + 5)] = true;
        }
    }

    private function text(int $i): string { return ($this->t[$i] ?? null)?->text ?? ''; }
    private function at(int $i, int|array $kind): bool { return isset($this->t[$i]) && $this->t[$i]->is($kind); }
    private function next(int $i, string $text): int { while (isset($this->t[$i]) && $this->text($i) !== $text) $i++; return $i; }

    private function closing(int $i): int
    {
        for ($deep = 0; isset($this->t[$i]); $i++) {
            if ($this->at($i, [40, 91, 123, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) $deep++;
            elseif ($this->at($i, [41, 93, 125]) && --$deep <= 0) return $i;
        }
        return $i;
    }

    private function end(int $i): int
    {
        for (; isset($this->t[$i]) && !$this->at($i, [41, 93, 125, 44, 59, T_CLOSE_TAG]); $i++) {
            if ($this->at($i, [40, 91, 123, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) $i = $this->closing($i);
        }
        return $i;
    }

    private function past(int $i): int
    {
        while ($this->at($i, [33, 45, 64, T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST, T_STRING_CAST, T_ARRAY_CAST])) $i++;
        $i = $this->at($i, [40, 91]) ? $this->closing($i) + 1 : $i + 1;
        while (true) {
            if ($this->at($i, [40, 91])) $i = $this->closing($i) + 1;
            elseif ($this->at($i, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) $i += 2;
            else return $i;
        }
    }

    private function give(string $name, int $from, int $to): void { $this->given[$this->in[$from] ?? ''][$name][] = [$from, $to]; }

    private function giveAll(int $from, int $till, int $a, int $b): void
    {
        for ($i = $from; $i < $till; $i++) if ($this->at($i, T_VARIABLE) && !($this->text($i - 1) === '[' && $this->at($i - 2, [T_VARIABLE, 93]))) $this->give($this->text($i), $a, $b);
    }

    private function onlyAsked(int $from, int $to): bool
    {
        return $this->at($to, self::COMPARED) || $this->at($from - 1, self::COMPARED) || $this->text($from - 1) === '!'
            || $this->at($to, [T_BOOLEAN_AND, T_BOOLEAN_OR]) || $this->text($to) === '?' && $this->text($to + 1) !== ':';
    }

    /** @return Generator<int> */
    private function inText(int $from, int $to): Generator
    {
        for ($i = $from; $i < $to; $i++) {
            $call = $this->at($i, [T_STRING, T_NAME_FULLY_QUALIFIED]) && $this->text($i + 1) === '(';
            $name = $call ? ltrim(strtolower($this->text($i)), '\\') : '';
            if ($this->at($i, [T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST, T_ISSET, T_EMPTY, T_MATCH]) || $call && (in_array($name, self::HARMLESS, true) || in_array($name, $this->numbers, true)) || $name === 'array_map' && $this->text($i + 2) === "'intval'") {
                $i = $this->past($i) - 1;
                continue;
            }
            $variable = $this->at($i, [T_VARIABLE, T_STRING_VARNAME]);
            if (!$variable && !$call && $this->text($i) !== '(' && $this->text($i) !== '[') continue;
            $past = $this->past($i);
            if ($this->onlyAsked($i, $past)) { $i = $past - 1; continue; }
            if ($variable || $call) yield $i;
            if ($call || $this->text($i) === '(') continue;
            for ($k = $i + (int)$variable; $k < $past; $k++) {
                if (!$this->at($k, [40, 91])) continue;
                $end = $this->closing($k);
                if (($this->text($k) === '(' || $k === $i) && !in_array(strtolower($this->text($k - 1)), self::HARMLESS, true)) yield from $this->inText($k + 1, $end);
                $k = $end;
            }
            $i = $past - 1;
        }
    }

    private function source(int $from, int $to, string $in, array &$been = []): ?string
    {
        foreach ($this->inText($from, $to) as $i) {
            if ($this->at($i, [T_STRING, T_NAME_FULLY_QUALIFIED])) continue;
            $name = '$' . ltrim($this->text($i), '$');
            if (in_array($name, self::REQUEST, true) || in_array($name, self::BODIES, true) && $this->text($i + 1) === '[') return $name;
            if (isset($been[$name]) || isset($this->refused[$in][$name])) continue;
            $been[$name] = true;
            foreach ($this->given[$in][$name] ?? [] as [$a, $b]) if ($found = $this->source($a, $b, $in, $been)) return "$name, $found";
        }
        return null;
    }

    private function written(string $name, string $in, array &$been): bool
    {
        if (isset($been[$name]) || isset($this->refused[$in][$name])) return true;
        $been[$name] = true;
        foreach ($this->given[$in][$name] ?? [] as [$a, $b]) {
            foreach ($this->inText($a, $b) as $i) {
                if ($this->at($i, [T_STRING, T_NAME_FULLY_QUALIFIED])) {
                    if (!in_array(ltrim(strtolower($this->text($i)), '\\'), self::JOINING, true)) return false;
                } elseif (!$this->written('$' . ltrim($this->text($i), '$'), $in, $been)) return false;
            }
        }
        return isset($this->given[$in][$name]);
    }

    /** @return array<array{line: int, in: string, variables: string[], request: ?string}> */
    public function all(): array
    {
        $found = [];
        foreach ($this->t as $i => $t) {
            $asked = $t->is(T_STRING) && $t->text === 'indexAsk' && !$this->at($i - 1, T_FUNCTION);
            if (!$asked && !($this->at($i - 1, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && in_array(strtolower($t->text), ['query', 'exec', 'prepare'], true))) continue;
            if ($this->text($i + 1) !== '(') continue;
            $from = $asked ? $this->end($i + 2) + 1 : $i + 2;
            $to = $this->end($from);
            $names = [];
            $in = $this->in[$i] ?? '';
            foreach ($this->inText($from, $to) as $k) {
                if ($this->at($k, [T_STRING, T_NAME_FULLY_QUALIFIED])) continue;
                $been = [];
                $name = '$' . ltrim($this->text($k), '$');
                $names[$name] = $this->written($name, $in, $been);
            }
            $found[] = ['line' => $t->line, 'in' => $in, 'variables' => $names, 'request' => $this->source($from, $to, $in)];
        }
        return $found;
    }
}

$ask = static fn(string $code): array => (new QueriesOf('<?php ' . $code))->all()[0] ?? ['request' => 'no query found', 'variables' => []];
$holes = [
    '$sql = "SELECT 1 FROM users WHERE login = \'" . $_GET["login"] . "\'"; $db->query($sql);',
    '$where = $_GET["where"]; $db->query("SELECT 1 FROM t WHERE $where");',
    '$limit = $_GET["limit"] ?? 20; $db->query("SELECT 1 FROM t LIMIT " . $limit);',
    '$db->exec("DELETE FROM t WHERE id = " . $_GET["id"]);',
    '$db->query("SELECT 1 FROM t WHERE a = \'$_GET[a]\'");',
    'function a($db) { $input = readJsonBody(); $clause = "ORDER BY " . ($input["sort"] ?? "id"); $st = $db->prepare("SELECT 1 FROM t $clause"); }',
    '$field = $input["field"] ?? ""; $db->prepare("UPDATE whitelist SET $field = ? WHERE id = ?");',
    'foreach ($_POST["cols"] as $col) $cols[] = "$col = ?"; $db->prepare("UPDATE t SET " . implode(", ", $cols));',
    'foreach ($_POST["rows"] as [$a, $b]) $db->query("SELECT 1 FROM t WHERE $a");',
    '[$a, $b] = explode(",", $_GET["sort"]); $order = "$a $b"; $db->query("SELECT 1 FROM t ORDER BY $order");',
    '$n = max(1, $_GET["n"]); $db->query("SELECT 1 FROM t LIMIT $n");',
    '$q = $_GET["q"] !== "" ? $_GET["q"] : "x"; $db->query("SELECT 1 FROM t WHERE $q");',
    'preg_match("/x(.*)/", $_GET["q"], $m); $db->query("SELECT 1 FROM t WHERE a = \'{$m[1]}\'");',
    '$s = $_COOKIE["s"] ?: "id"; indexAsk($db, "SELECT 1 FROM t ORDER BY $s", []);',
];
$missed = array_values(array_filter($holes, static fn(string $code): bool => $ask($code)['request'] === null));
check('every sample with a hole in it is seen', $missed === [], implode(' || ', $missed));
$sound = [
    '$limit = (int)$_GET["limit"]; $db->query("SELECT 1 FROM t LIMIT $limit");',
    '$n = max(1, min(100, (int)($_GET["n"] ?? 20))); $db->query("SELECT 1 FROM t LIMIT $n");',
    '$map = ["a" => "name"]; $order = $map[$_GET["sort"] ?? ""] ?? "id"; $db->query("SELECT 1 FROM t ORDER BY $order");',
    '$c = $_GET["c"]; if (!in_array($c, ["a", "b"], true)) exit; $db->query("SELECT $c FROM t");',
    '$where = ($_GET["q"] ?? "") !== "" ? "name LIKE ?" : "1"; $db->prepare("SELECT 1 FROM t WHERE $where");',
    '$dir = match ($_GET["s"] ?? "") { "a" => "ASC", default => "DESC" }; $db->query("SELECT 1 FROM t ORDER BY a $dir");',
    '$w .= isset($_GET["z"]) ? " AND z = 1" : ""; $db->query("SELECT 1 FROM t WHERE 1 $w");',
    '$ph = implode(",", array_fill(0, count($input["ids"]), "?")); $db->prepare("SELECT 1 FROM t WHERE id IN ($ph)");',
    '$st = $db->prepare("SELECT 1 FROM t WHERE a = ?"); $st->execute([$_GET["a"]]);',
];
$accused = array_values(array_filter($sound, static fn(string $code): bool => $ask($code)['request'] !== null || in_array(false, $ask($code)['variables'], true)));
check('… and no sample without one', $accused === [], implode(' || ', $accused));
check('a variable nobody wrote out in the function is a question', $ask('function a($db, $cfg) { $db->query("SELECT \'{$cfg[\'site_name\']}\'"); }')['variables'] === ['$cfg' => false]);

$files = glob("$root/*.php");
foreach (['api', 'includes', 'tools', 'templates'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$folder", FilesystemIterator::SKIP_DOTS)) as $f) if ($f->getExtension() === 'php') $files[] = $f->getPathname();
}
$codes = [];
foreach ($files as $f) $codes[substr(strtr($f, '\\', '/'), strlen(strtr($root, '\\', '/')) + 1)] = (string)file_get_contents($f);
preg_match_all('~function\s+&?(\w+)\s*\([^{;]*\)\s*:\s*\??(?:int|float|bool)\b~', implode("\n", $codes), $m);
$numbers = array_map('strtolower', $m[1]);

$NAMES = ['clause', 'col', 'cols', 'column', 'in', 'joinClause', 'offset', 'orderBy', 'sel', 'sql', 'table', 'w', 'where', 'whereClause'];

$APART = ['api/admin/whitelist_review.php  $col, $hashes, $h, $input'];

$REVIEWED = [
    'api/admin/fetch_message_reports.php:$base'            => 'the FROM with its joins, written out in the file',
    'api/admin/fetch_whitelist.php:$wA'                    => 'the WHERE of the page and of its filters with a condition on the name; the values are bound',
    'api/admin/fetch_whitelist.php:$wB'                    => 'the same WHERE with a condition on the files',
    'api/admin/wl_content.php:$f'                          => 'the FROM … WHERE of each half of the queue and its order out of a closed list; the values are bound',
    'api/check_block.php:$named'                           => 'reportNamesSql(): one of three literal conditions, and a literal one after it',
    'api/transparency.php:$named'                          => 'the same',
    'api/user_people.php:$from'                            => 'the FROM … WHERE of the tab, a literal of $tabs',
    'includes/audit.php:auditFetch:$off'                   => 'a number counted from a page and a size that were both held in their limits',
    'includes/content.php:contentRehome:$to'               => "'wl' or 'idx' from its two callers; only picks one of two literal queries and a table out of contentTableFor()",
    'includes/facts_filter.php:factsVersionsFind:$by'             => 'a condition of factsVersionsBy() with ? in it; what it compares with is bound',
    'includes/federation.php:fedAcceptRows:$set'           => 'IF(…) over a literal list of columns',
    'includes/archive.php:archiveMove:$to'               => 'a table named by archiveReport() or archiveAppeal()',
    'includes/archive.php:archiveMove:$names'            => 'the keys of the literal arrays those two pass',
    'includes/archive.php:archiveMove:$onAgain'          => 'a literal of those two',
    'includes/archive.php:archiveMove:$from'             => 'a table named by those two',
    'includes/imagerefs.php:imagesRefsTextOf:$src'         => 'a key of imagesPlaceTextSql(), whose every answer is a literal query',
    'includes/imagerefs.php:imagesTextEmptied:$src'        => 'the same',
    'includes/index/catalog.php:indexCatalogWalk:$keys'    => 'indexIn(): one ? per hash; the hashes are bound',
    'includes/index/compact.php:indexCompactStep:$iso'     => 'the isolation level the server itself has named, letters and spaces only',
    'includes/index/life.php:indexRowsBy:$more'            => "the constant IDX_ALIVE_SQL or '1'",
    'includes/index/life.php:indexRowsBy:$index'           => 'the name of an index, a literal of its callers',
    'includes/index/life.php:indexDropRows:$cond'          => 'literal conditions of its callers, with numbers out of functions that hold them in their limits',
    'includes/index/life.php:indexPruneExpired:$over'      => 'the same; indexKeepSavedClause() is literal but for a number from 1 to 3650',
    'includes/index/life.php:indexTidy:$tagged'            => 'meta_source IN (?, …) with the tags bound, or nothing',
    'includes/index/list.php:indexListByHashes:$from'      => 'FROM index_hashes with literal conditions; the values are bound',
    'includes/index/list.php:indexListSelect:$sort'        => 'only asks indexListOrder(), whose columns come out of the constant INDEX_LIST_SORTS',
    'includes/index/queue.php:indexMostShared:$and'        => 'a literal condition of its callers, or nothing',
    'includes/index/queue.php:indexRequestMeta:$grace'     => 'indexRefetchGraceSql(): literal but for a number from 1 to 90',
    'includes/index/queue.php:indexMetaStep:$size'         => 'a number the function counts itself',
    'includes/index/queue.php:indexMetaStep:$set'          => 'a literal of its own $jobs',
    'includes/index/search.php:indexSearchPage:$s'         => 'the page and its size, numbers that indexSearchInput() has held in their limits',
    'includes/index/search.php:indexSearchCount:$arms'     => 'the SELECTs of indexSearchArm(): literal conditions, every value bound',
    'includes/index/search.php:indexSearchCount:$arm'      => 'one of them',
    'includes/index/search.php:indexSearchCount:$most'     => 'a number: how far a search counts',
    'includes/messages.php:pmBoxCounts:$db'                => "only asks pmNotHiddenSql(), literal but for a number of days; the reader's id is bound",
    'includes/messages.php:pmUnreadCount:$db'              => 'the same',
    'includes/messages.php:pmUnreadCountFriends:$db'       => 'the same',
    'includes/messages.php:pmInboxStamp:$db'               => 'the same',
    'includes/messages.php:pmListThreads:$db'              => 'the same',
    'includes/messages.php:pmDeepSearchIds:$listed'        => 'the joins and the same condition',
    'includes/messages.php:pmAfterMessage:$writerCol'      => 'u_low_hidden or u_high_hidden, picked by pmSide()',
    'includes/messages.php:pmAfterMessage:$readerCol'      => 'the other one of the two',
    'includes/reputation.php:repRecountMany:$tally'        => 'repTallySql(): one of two literals',
    'includes/reputation.php:repFor:$tally'                => 'the same',
    'includes/schema/steps.php:schemaSteps:$ids'           => 'numbers read from the database, each through intval()',
    'includes/schema/run.php:schemaApplyGuarded:$one'      => 'one of the CREATE and ALTER statements of includes/schema/alters.php',
    'includes/shout.php:shoutChanges:$changed'             => 'numbers of lines read a moment before',
    'includes/shout.php:shoutUnreadCounts:$isFriend'       => "shoutFriendIds(): numbers read from the database, or '0'",
    'includes/shout.php:shoutUnreadCounts:$counts'         => 'a literal condition with the numbers of blockedBy()',
    'includes/whitelist.php:whitelistQueueMetaByScope:$scope' => 'a key of WHITELIST_META_SCOPES, whose every value is a literal condition',
    'includes/wlmaint.php:wlMaintDeadCount:$cfg'           => 'only asks wlMaintDeadSql(), literal but for a number of days',
    'includes/wlmaint.php:wlMaintDeadTick:$cfg'            => 'the same',
    'install.php:installConnect:$at'                       => 'the name of the database; the second step takes only letters, digits and _',
];

$hot = $unread = $named = $asked = [];
foreach ($codes as $f => $code) {
    foreach ((new QueriesOf($code, $numbers))->all() as $q) {
        $asked[$f] = true;
        if ($q['request'] !== null) $hot[] = "$f:{$q['line']}  {$q['request']}";
        foreach (array_keys($q['variables'], false, true) as $name) {
            $key = $f . ($q['in'] === '' ? '' : ':' . $q['in']) . ':' . $name;
            if (in_array(substr($name, 1), $NAMES, true)) $named[substr($name, 1)] = true;
            elseif (isset($REVIEWED[$key])) $unread[$key] = false;
            else $unread[$key] = $q['line'];
        }
    }
}
check('the queries were found (' . count($asked) . ' files ask some)', count($asked) > 150, (string)count($asked));
$hot = array_diff(preg_replace('/:\d+  /', '  ', $hot), $APART);
check('nothing that came with a request goes into the text of a query', $hot === [], "bind it with a ?:\n     " . implode("\n     ", $hot));
$new = array_filter($unread, static fn(int|false $line): bool => $line !== false);
check('every variable in the text of a query is written out in its function or has been looked at', $new === [],
      "bind these with a ?, or read where they come from and write it down above:\n     " . implode("\n     ", array_map(static fn(string $k, int $line): string => "$k (line $line)", array_keys($new), $new)));
$gone = array_merge(array_diff(array_keys($REVIEWED), array_keys($unread)), array_diff($NAMES, array_keys($named)));
check('… and what is written down above is still there', $gone === [], implode(', ', $gone));

$rt = (string)file_get_contents($root . '/includes/richtext/limits.php');
check('a description is length-checked before it is stored, not truncated by the column',
      str_contains($rt, 'richtextMaxChars') && str_contains($rt, 'mb_strlen($text) > $max'));
$sub = (string)file_get_contents($root . '/api/whitelist_submit.php');
check('… and the submit path runs that check before it writes anything',
      strpos($sub, 'richtextValidate') !== false
      && inOrder($sub, 'richtextValidate', 'whitelistAddHashes($db, $cfg, $items, $addCtx)')
      && inOrder($sub, 'richtextValidate', 'contentAttach('));
$door = (string)file_get_contents($root . '/includes/content.php');
check('… and so does the shared door, before its own UPDATE',
      strpos($door, 'richtextValidate') !== false
      && inOrder($door, 'richtextValidate', 'UPDATE `$table` SET source_url'));

finish();
