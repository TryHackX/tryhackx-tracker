<?php
require_once __DIR__ . '/_lib.php';
require_once dirname(__DIR__) . '/includes/lang.php';
require_once dirname(__DIR__) . '/includes/procstat.php';

$group = static function (string $comm): string {
    foreach (procstatGroups() as $k => $g) if (procstatIs($g, $comm)) return $k;
    return '';
};
$names = ['php-fpm' => 'php-fpm', 'php-fpm8.3' => 'php-fpm', 'php-fpm8.6' => 'php-fpm', 'php-fpm9.0' => 'php-fpm', 'php-fpm10.1' => 'php-fpm', 'mariadbd' => 'mariadb', 'mysqld' => 'mariadb', 'opentracker' => 'opentracker', 'python3' => 'worker',
          'php' => '', 'php8.6' => '', 'php-fpm8' => '', 'php-fpm8.6x' => '', 'my-php-fpm8.6' => '', 'php-fpmX8.6' => ''];
$wrong = array_filter($names, static fn(string $want, string $comm): bool => $group($comm) !== $want, ARRAY_FILTER_USE_BOTH);
check('every process is counted in the row of its program, and nothing else is', $wrong === [], json_encode($wrong));

finish();
