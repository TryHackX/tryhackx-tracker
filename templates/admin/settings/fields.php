<?php
/** @param array<string, mixed> $vars */
function settingSay(string $key, array $vars = []): string {
    if (!preg_match('/^[a-z0-9_.]+$/', $key)) return sanitize($key);
    $key = str_contains($key, '.') ? $key : 'settings.' . $key;
    return str_contains(__($key), '<') ? __($key, $vars) : _h($key, $vars);
}

function settingNow(string $key): string {
    [$type, $fresh] = settingsRegistry()[$key];
    $v = (string)($GLOBALS['cfg'][$key] ?? $fresh ?? (isset(SETTINGS_OWN_WORDS[$key]) ? constant(SETTINGS_OWN_WORDS[$key]) : ''));
    if ($type === 'switch') return $v === '1' ? '1' : '0';
    if ($type === 'choice') return in_array($v, settingChoices($key), true) ? $v : (string)$fresh;
    if ($type === 'int' || ($type === 'int?' && $v !== '')) {
        [$min, $max] = settingLimits($key);
        return (string)max($min, min($max, is_numeric($v) ? (int)$v : (int)$fresh));
    }
    return $v;
}

function settingMore(string $words, string $title = 'more'): string {
    return '<details class="settings-more"><summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i>' . settingSay($title) . '</summary>' . $words . '</details>';
}

function settingBasic(string $key): string {
    return ' data-setting="' . $key . '"' . (in_array($key, SETTINGS_BASIC, true) ? ' data-basic' : '');
}

function settingHint(string $words, string $class = ''): string {
    return '<small class="settings-hint' . ($class !== '' ? ' ' . $class : '') . '">' . $words . '</small>';
}

/** @param array<string, mixed> $vars */
function settingAround(string $key, int|string $col, string $control, ?string $label = null, ?string $unit = null, string|false|null $hint = null, array $vars = [], string $after = '', string $block = ''): string {
    if ($hint === null) $hint = langHas('settings.' . $key . '_hint') ? $key . '_hint' : false;
    return '<div class="' . (is_int($col) ? 'col-md-' . $col : $col) . '"' . settingBasic($key) . $block . '><label for="set-' . $key . '" class="form-label">' . settingSay($label ?? $key, $vars)
        . ($unit !== null ? ' ' . settingHint(settingSay($unit, $vars)) : '') . '</label>' . $control . ($hint !== false ? settingHint(settingSay($hint, $vars)) : '') . $after . "</div>\n";
}

/** @param array<string, string|int|float> $attr */
function settingInput(string $key, string $type, array $attr, string $class = ''): string {
    $out = '<input id="set-' . $key . '" type="' . $type . '" class="form-control bg-dark text-light border-secondary' . $class . '" name="' . $key . '" value="' . sanitize(settingNow($key)) . '"';
    foreach ($attr as $k => $v) $out .= ' ' . $k . '="' . sanitize((string)$v) . '"';
    return $out . '>';
}

/** @param array<string, mixed> $vars */
function settingNumber(string $key, int|string $col = 3, ?string $label = null, ?string $unit = null, string|false|null $hint = null, array $vars = [], int|float|null $step = null, ?string $placeholder = null, string $after = '', string $block = ''): string {
    [$min, $max] = settingLimits($key);
    $attr = ['min' => $min, 'max' => $max] + ($step !== null ? ['step' => $step] : []) + ($placeholder !== null ? ['placeholder' => $placeholder] : []);
    return settingAround($key, $col, settingInput($key, 'number', $attr), $label, $unit, $hint, $vars, $after, $block);
}

/**
 * @param array<string, mixed> $vars
 * @param array<string, string|int> $attr
 */
function settingText(string $key, int|string $col = 4, ?string $label = null, ?string $unit = null, string|false|null $hint = null, array $vars = [], string $type = 'text', ?string $placeholder = null, array $attr = [], string $after = '', string $block = ''): string {
    return settingAround($key, $col, settingInput($key, $type, ['maxlength' => settingLength($key)] + ($placeholder !== null ? ['placeholder' => $placeholder] : []) + $attr), $label, $unit, $hint, $vars, $after, $block);
}

function settingSecret(string $key, int|string $col, ?string $label = null, string|false|null $hint = false, string $block = '', string $button = '', string $after = ''): string {
    $kept = trim((string)($GLOBALS['cfg'][$key] ?? '')) !== '';
    $box = '<span class="pw-field"><input id="set-' . $key . '" type="password" autocomplete="new-password" class="form-control bg-dark text-light border-secondary" name="' . $key . '" value="" maxlength="' . settingLength($key)
        . '" data-secret="1"' . ($kept ? ' data-stored="1"' : '') . ' placeholder="' . _h($kept ? 'settings.secret_set' : 'settings.secret_unset') . '">' . passwordEye() . '</span>';
    return settingAround($key, $col, $button !== '' ? '<div class="input-group">' . $box . $button . '</div>' : $box, $label, null, $hint, [], $after, $block);
}

/** @param array<string, mixed> $vars */
function settingLines(string $key, int|string $col = 12, int $rows = 4, ?string $label = null, ?string $unit = null, string|false|null $hint = null, array $vars = [], ?string $placeholder = null, bool $code = false, string $after = ''): string {
    $box = '<textarea id="set-' . $key . '" class="form-control bg-dark text-light border-secondary' . ($code ? ' font-monospace' : '') . '" name="' . $key . '" rows="' . $rows . '" maxlength="' . settingLength($key) . '"'
        . ($code ? ' spellcheck="false"' : '') . ($placeholder !== null ? ' placeholder="' . sanitize($placeholder) . '"' : '') . '>' . sanitize(settingNow($key)) . '</textarea>';
    return settingAround($key, $col, $box, $label, $unit, $hint, $vars, $after);
}

/** @param array<string|int, string> $words */
function settingSelect(string $key, array $words, ?string $now = null): string {
    $now ??= settingNow($key);
    $out = '<select id="set-' . $key . '" class="form-select bg-dark text-light border-secondary" name="' . $key . '">';
    foreach ($words as $v => $w) $out .= '<option value="' . sanitize((string)$v) . '"' . ((string)$v === $now ? ' selected' : '') . '>' . $w . '</option>';
    return $out . '</select>';
}

/**
 * @param array<string|int, string> $words
 * @param array<string, mixed> $vars
 */
function settingChoice(string $key, int|string $col, array $words, ?string $label = null, ?string $unit = null, string|false|null $hint = null, array $vars = [], string $after = '', string $block = ''): string {
    return settingAround($key, $col, settingSelect($key, array_map('settingSay', $words)), $label, $unit, $hint, $vars, $after, $block);
}

/** @return array<string, string> */
function settingWordsFor(string $key): array {
    $out = [];
    foreach (settingChoices($key) as $v) $out[$v] = $key . '_' . $v;
    return $out;
}

/** @param array<string, mixed> $vars */
function settingSwitch(string $key, int|string $col = 3, string $on = 'opt_enabled', string $off = 'opt_disabled', ?string $label = null, ?string $unit = null, string|false|null $hint = null, array $vars = [], string $after = '', string $block = ''): string {
    return settingChoice($key, $col, ['1' => $on, '0' => $off], $label, $unit, $hint, $vars, $after, $block);
}

/** A number with a unit of size beside it; assets/js/admin-settings.js keeps the hidden field in bytes. */
function settingBytes(string $key, int|string $col = 3, ?string $label = null, ?string $unit = null, string|false|null $hint = null): string {
    [$min, $max] = settingLimits($key);
    $units = '';
    foreach (['1' => _h('settings.api_unit_bytes'), '1024' => 'KiB', '1048576' => 'MiB', '1073741824' => 'GiB', '1099511627776' => 'TiB'] as $n => $w) $units .= '<option value="' . $n . '">' . $w . '</option>';
    $box = '<div class="input-group settings-size"><input type="number" class="form-control bg-dark text-light border-secondary" id="set-' . $key . '" min="0" step="any">'
        . '<select class="form-select bg-dark text-light border-secondary" aria-label="' . _h('settings.api_unit_aria') . '">' . $units . '</select></div>'
        . '<input type="hidden" name="' . $key . '" data-size-min="' . $min . '" data-size-max="' . $max . '" value="' . sanitize(settingNow($key)) . '">';
    return settingAround($key, $col, $box, $label, $unit, $hint);
}

/** One list of zones on the page is whole; the others are filled from it by assets/js/admin-settings.js. */
function settingZone(string $key, int|string $col, string $none = '', bool $whole = false, ?string $label = null, string|false|null $hint = null, array $vars = [], string $after = ''): string {
    $now = tzValidName(settingNow($key)) ? settingNow($key) : '';
    $box = '<select id="set-' . $key . '" class="form-select bg-dark text-light border-secondary" name="' . $key . '"' . ($whole ? '' : ' data-zones="' . sanitize($now) . '"') . '>'
        . ($none !== '' ? '<option value=""' . ($now === '' ? ' selected' : '') . '>' . $none . '</option>' : '')
        . ($whole ? tzOptions($now) : ($now !== '' ? '<option value="' . sanitize($now) . '" selected>' . sanitize($now) . '</option>' : '')) . '</select>';
    return settingAround($key, $col, $box, $label, null, $hint, $vars, $after);
}

function settingSound(string $kind, string $options, string $hint): string {
    $key = 'sound_default_' . $kind;
    return settingAround($key, 3, '<div class="d-flex gap-1"><select id="set-' . $key . '" class="form-select bg-dark text-light border-secondary js-sound-select" name="' . $key . '" data-snd-label="' . _h('settings.sounds_ev_' . $kind) . '">' . $options . '</select>'
        . '<button type="button" class="btn btn-sm btn-outline-secondary js-sound-preview" data-target="set-' . $key . '" title="' . _h('settings.sounds_preview') . '" aria-label="'
        . _h('settings.sounds_preview_of', ['what' => __('settings.sounds_ev_' . $kind)]) . '"><i class="bi bi-play-fill"></i></button></div>', label: 'sounds_default_' . $kind, hint: $hint);
}

function settingShare(string $kind, string $label): string {
    $key = 'meta_order_mix_' . $kind;
    return '<div class="col-6 col-md-3" data-setting="' . $key . '"><label for="set-' . $key . '" class="form-label">' . $label . '</label><div class="input-group input-group-sm">'
        . settingInput($key, 'number', ['data-share' => $kind, 'data-default' => settingDefault($key), 'min' => 0, 'max' => 100], ' meta-order-share')
        . '<span class="input-group-text bg-dark text-light border-secondary">%</span></div><small class="settings-hint meta-order-note" data-note="' . $kind . '"></small></div>' . "\n";
}
