<?php
require_once __DIR__ . '/_firewall.php';

$log = $fw->at . '/state/asked_nft';
rename($fw->at . '/bin/nft', $fw->at . '/bin/nft_real');
file_put_contents($fw->at . '/bin/nft', "#!/bin/bash\necho \"\$*\" >>\"$log\"\nexec \"$fw->at/bin/nft_real\" \"\$@\"\n");
chmod($fw->at . '/bin/nft', 0755);
$ask = function (string $args = 'status --brief') use ($fw, $log): array {
    @unlink($log);
    $r = $fw->helper($args);
    return [$r, is_file($log) ? count(file($log)) : 0];
};

[$none, $n] = $ask();
check('with nothing loaded one question is enough', $none['ok'] && $none['table'] === false && $none['mode'] === 'none' && $none['counters'] === [] && $n === 1, json_encode([$n, $none]));

$fw->helper('monitor 6969');
[$count, $n] = $ask();
check('counting only: it says so, and that it is saved', $count['mode'] === 'count' && $count['port'] === 6969 && $count['persistent'] === true && $count['counters']['in_total']['packets'] === 1000 && $n <= 3, json_encode([$n, $count]));

$fw->stand('t_out');
$fw->stand('epps', '45000');
$fw->helper('set 40000 200 6969 --trusted=203.0.113.5 --blocked=198.51.100.7');
[$limit, $n] = $ask();
check('a limit, the lists and the outbound budget: five questions at most', $n <= 5, json_encode($n));
check('… and everything is in the answer', $limit['mode'] === 'limit' && $limit['pps'] === 40000 && $limit['burst'] === 200 && $limit['port'] === 6969 && $limit['cfg'] !== '' && $limit['persistent'] === true && $limit['file_matches'] === true
      && $limit['egress']['table'] === true && $limit['egress']['pps'] === 45000 && $limit['egress']['rules'] === 1 && $limit['egress']['counters']['capped']['packets'] === 40, json_encode($limit));
check('the budget for addresses under pressure is not taken for the limit', $limit['pps'] === 40000 && str_contains((string)$fw->loaded(), 'limit rate over 8000/second'), substr((string)$fw->loaded(), 0, 200));

$fw->helper('set 30000 200 6969 --trusted=203.0.113.5 --blocked=198.51.100.7');
check('after a change the very next answer has the new limit', $ask()[0]['pps'] === 30000);
file_put_contents($fw->at . '/nftd/ottrack-in.nft', str_replace('30000/second', '20000/second', str_replace('pps=30000', 'pps=20000', (string)$fw->saved())));
$drift = $ask()[0];
check('saved rules that say something else are noticed', $drift['file_matches'] === false && $drift['persistent'] === false && $drift['file_pps'] === 20000, json_encode($drift));

$fw->stand('manual');
$fw->stand('egress_twice');
[$full, $n] = $ask('status');
check('the full answer still finds rules made by hand and a budget loaded twice', count($full['manual_rules']) === 1 && $full['manual_rules'][0]['handle'] === '7' && $full['egress']['rules'] === 2 && $n <= 6, json_encode([$n, $full['manual_rules'], $full['egress']['rules']]));
$fw->lose();
$fw->stand('t_out', null);
check('rules lost behind its back are gone from the answer', $ask()[0]['mode'] === 'none' && $ask()[0]['egress']['table'] === false, json_encode($ask()[0]));
finish();
