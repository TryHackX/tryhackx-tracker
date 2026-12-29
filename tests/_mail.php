<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$box = (getenv('TEST_FILES') ?: sys_get_temp_dir()) . '/mail';
@mkdir($box, 0777, true);
if (is_file($box . '/refuse')) exit(1);
file_put_contents(sprintf('%s/%.6f-%d.eml', $box, microtime(true), getmypid()), stream_get_contents(STDIN));
