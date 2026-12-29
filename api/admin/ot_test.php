<?php
$out = ['ok' => false, 'cmd' => otPerfCommand($cfg), 'exec_available' => trackerExecAvailable()];
if ($out['cmd'] === '') {
    $out['error'] = __('api.test.ot_no_cmd');
} elseif (!rootHelperCommandOk($out['cmd'])) {
    $out['error'] = __('api.test.ot_chars');
} elseif (!trackerExecAvailable()) {
    $out['error'] = __('api.helper.exec_disabled');
} else {
    $chk = otCheck($cfg);
    $out = array_merge($out, $chk);
    $out['ok'] = !empty($chk['ok']);
}
jsonResponse($out);
