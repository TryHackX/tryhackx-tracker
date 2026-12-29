<?php
$input = readJsonBody();
$op = strtolower(trim((string)($input['op'] ?? '')));
$known = ['create', 'entries', 'update', 'refresh', 'toggle', 'delete', 'push'];
if (!in_array($op, $known, true)) {
    jsonResponse(['error' => __('api.admin.unknown_op_list', ['ops' => implode(', ', $known)])], 400);
}

$id = (int)($input['id'] ?? 0);
$needId = ['entries', 'update', 'refresh', 'toggle', 'delete'];
if (in_array($op, $needId, true)) {
    if ($id <= 0 || !ipListFind($db, $id)) jsonResponse(['error' => __('api.iplist.no_such_list')], 404);
}

$storedMessage = static function (array $e): string {
    return __('api.iplist.entries_stored', [
        'stored'  => __($e['added'] === 1 ? 'api.iplist.stored_one' : 'api.iplist.stored_many', ['n' => langNumber($e['added'])]),
        'skipped' => ($e['skipped'] ? __($e['skipped'] === 1 ? 'api.iplist.ignored_one' : 'api.iplist.ignored_many', ['n' => langNumber($e['skipped'])]) : '')
            . (!empty($e['merged']) ? __('api.iplist.merged', ['n' => langNumber($e['merged'])]) : '')
            . (!empty($e['truncated']) ? __('api.iplist.left_out', ['n' => langNumber($e['truncated']), 'max' => langNumber(IPLIST_MAX_ENTRIES)]) : '')]);
};

switch ($op) {
    case 'create': {
        $r = ipListCreate($db, $input);
        if (isset($r['error'])) jsonResponse(['error' => $r['error']], 400);
        $newId = (int)$r['id'];

        $added = 0; $note = '';
        if (($input['source'] ?? 'manual') === 'url') {
            $f = ipListRefresh($db, $newId, true);
            if (isset($f['error'])) {
                $note = __('api.iplist.created_download_failed', ['error' => $f['error']]);
            } else {
                $added = (int)($f['added'] ?? 0);
            }
        } elseif (trim((string)($input['text'] ?? '')) !== '') {
            $e = ipListSetEntries($db, $newId, (string)$input['text'], true);
            if (isset($e['error'])) $note = $e['error'];
            else $added = (int)$e['added'];
        }
        if ($added) ipListsChanged($db);
        if (!empty($e['truncated'])) $note = $storedMessage($e);
        jsonResponse(['success' => true, 'id' => $newId, 'added' => $added, 'note' => $note,
                      'message' => $added
                          ? ($note !== '' ? $note : __($added === 1 ? 'api.iplist.created_with_one' : 'api.iplist.created_with_many', ['n' => langNumber($added)]))
                          : ($note !== '' ? $note : __('api.iplist.created_empty'))]);
    }

    case 'entries': {
        $text = (string)($input['text'] ?? '');
        if (strlen($text) > IPLIST_FETCH_MAX_BYTES) {
            jsonResponse(['error' => __('api.iplist.file_too_large', ['mib' => (IPLIST_FETCH_MAX_BYTES >> 20)])], 400);
        }
        $e = ipListSetEntries($db, $id, $text, ipListFind($db, $id)['source'] === 'manual');
        if (isset($e['error'])) jsonResponse(['error' => $e['error']], 400);
        ipListsChanged($db);
        jsonResponse(['success' => true, 'added' => $e['added'], 'skipped' => $e['skipped'], 'note' => $e['truncated'] ? $storedMessage($e) : '',
                      'message' => $storedMessage($e)]);
    }

    case 'update': {
        $text = null;
        if (ipListFind($db, $id)['source'] === 'manual' && array_key_exists('text', $input)) {
            $text = (string)$input['text'];
            if (strlen($text) > IPLIST_FETCH_MAX_BYTES) {
                jsonResponse(['error' => __('api.iplist.file_too_large', ['mib' => (IPLIST_FETCH_MAX_BYTES >> 20)])], 400);
            }
            if (!ipListParse($text)['entries']) jsonResponse(['error' => __('api.iplist.no_entries')], 400);
        }
        $u = ipListUpdate($db, $id, $input);
        if (isset($u['error'])) jsonResponse(['error' => $u['error']], 400);
        $note = '';
        $stored = null;
        if ($text !== null) {
            $e = ipListSetEntries($db, $id, $text, true);
            if (isset($e['error'])) $note = $e['error'];
            else $stored = $e;
        } elseif ($u['refetch']) {
            $f = ipListRefresh($db, $id, true, true);
            if (isset($f['error'])) $note = __('api.iplist.saved_download_failed', ['error' => $f['error']]);
        }
        if ($u['enforce'] || $u['refetch'] || $stored !== null) ipListsChanged($db);
        jsonResponse(['success' => true, 'note' => $note,
                      'message' => $note !== '' ? $note
                          : ($stored !== null ? $storedMessage($stored)
                          : ($u['enforce'] || $u['refetch'] ? __('api.iplist.saved_push')
                          : __($u['changed'] ? 'api.common.saved' : 'api.iplist.unchanged')))]);
    }

    case 'refresh': {
        $r = ipListRefresh($db, $id, true, !empty($input['any_size']));
        if (isset($r['error'])) jsonResponse($r, isset($r['needs']) ? 409 : 502);
        if (ipListsWaiting($cfg) || !empty($input['any_size'])) ipListsChanged($db);
        jsonResponse(['success' => true, 'added' => $r['added'], 'note' => $r['truncated'] ? $storedMessage($r) : '',
                      'message' => $r['truncated'] ? $storedMessage($r)
                          : __($r['added'] === 1 ? 'api.iplist.downloaded_one' : 'api.iplist.downloaded_many', ['n' => langNumber($r['added'])])]);
    }

    case 'toggle': {
        $on = !empty($input['enabled']);
        if (!ipListToggle($db, $id, $on)) jsonResponse(['error' => __('api.iplist.toggle_failed')], 500);
        ipListsChanged($db);
        jsonResponse(['success' => true, 'enabled' => $on,
                      'message' => __($on ? 'api.iplist.enabled_push' : 'api.iplist.disabled_push')]);
    }

    case 'delete': {
        if (!ipListDelete($db, $id)) jsonResponse(['error' => __('api.iplist.delete_failed')], 500);
        ipListsChanged($db);
        jsonResponse(['success' => true, 'message' => __('api.iplist.deleted_push')]);
    }

    case 'push': {
        requireAdminReauth((string)($input['password'] ?? ''), $cfg);
        if (netlimitCommand($cfg) === '') {
            jsonResponse(['error' => __('api.net.no_helper')], 400);
        }
        if (!trackerExecAvailable()) {
            jsonResponse(['error' => __('api.helper.exec_disabled')], 500);
        }
        if (!netlimitEnabled($cfg)) jsonResponse(['error' => __('api.iplist.limit_not_running')], 400);
        if (tunerBusy()) jsonResponse(['error' => __('api.tuner.busy')], 409);
        if (array_key_exists('enabled', $input)) $cfg['net_lists_enabled'] = !empty($input['enabled']) ? '1' : '0';
        $r = ipListLoad($db, $cfg, 'lists-push');
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.iplist.load_failed'), 'output' => $r['output'] ?? ''], 500);
        setSettings($db, ['net_lists_enabled' => $cfg['net_lists_enabled']]);
        $s = $r['sets'];
        $loaded = (array)($r['json']['lists'] ?? []);
        jsonResponse(['success' => true, 'applied' => $r['json'], 'lines' => $s['lines'], 'loaded' => $loaded, 'truncated' => $s['truncated'],
                      'message' => __('api.iplist.loaded_summary', [
                          'allowed' => langNumber((int)($loaded['allow4'] ?? 0) + (int)($loaded['allow6'] ?? 0)),
                          'blocked' => langNumber((int)($loaded['block4'] ?? 0) + (int)($loaded['block6'] ?? 0)),
                          'soft'    => langNumber((int)($loaded['soft4'] ?? 0) + (int)($loaded['soft6'] ?? 0))])]);
    }
}
