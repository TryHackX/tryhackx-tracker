<div class="settings-section" id="section-site" data-group="general" data-title="<?= _h('settings.site_heading') ?>">
    <h2 class="h5"><?= _h('settings.site_heading') ?></h2>
    <div class="row g-3">
        <?= settingText('site_name', 6) ?>
        <?= settingText('site_url', 6, type: 'url', attr: ['required' => 'required'], placeholder: 'https://example.com/') ?>
        <?= settingText('announce_url_https', 6, placeholder: 'https://tracker.example.com:443/announce', label: 'site_announce_https') ?>
        <?= settingText('announce_url', 6, placeholder: 'udp://tracker.example.com:6969/announce', label: 'site_announce_udp') ?>
        <?= settingText('github_url', 6, placeholder: 'https://github.com/YourOrg/your-tracker', label: 'site_github_url', unit: 'site_github_url_sub', hint: 'site_github_hint') ?>
        <?php
        $siteTzNow = siteTimezone($cfg);
        ?>
        <?= settingZone('site_timezone', 6, _h('settings.site_timezone_unset', ['zone' => siteTimezone($cfg)]), whole: true, vars: ['php' => sanitize(date_default_timezone_get())]) ?>
        <?= settingChoice('icon_library', 6, settingWordsFor('icon_library')) ?>
    </div>
    <?php
    $faSetup = iconSetup(['icon_library' => 'fontawesome'] + $cfg);
    $faPacks = array_values(array_filter(iconpackList(), fn($p) => empty($p['broken'])));
    $faSourceNow = iconFaSource($cfg);
    $faPackNow = (string)($cfg['fa_pack'] ?? '');
    ?>
    <h3 class="mt-4 mb-1 h6" id="section-site-fontawesome"><i class="bi bi-palette"></i> <?= _h('settings.fa_heading') ?> <small class="settings-hint fw-normal"><?= _h('settings.fa_heading_sub') ?></small></h3>
    <div class="row g-3" id="fa-settings" data-library="<?= sanitize(iconLibrary($cfg)) ?>">
        <?= settingChoice('fa_source', 4, ['cdn6' => 'fa_source_cdn6', 'cdn7' => 'fa_source_cdn7', 'pack' => 'fa_source_pack']) ?>
        <div class="col-md-4" data-setting="fa_pack">
            <label class="form-label" for="set-fa_pack"><?= _h('settings.fa_pack') ?></label>
            <select class="form-select bg-dark text-light border-secondary" name="fa_pack" id="set-fa_pack">
                <?php if ($faPackNow !== '' && !in_array($faPackNow, array_column($faPacks, 'id'), true)): ?>
                <option value="<?= sanitize($faPackNow) ?>" data-gone="1" selected><?= _h('js.iconpack.absent', ['id' => $faPackNow]) ?></option>
                <?php elseif (!$faPacks): ?>
                <option value=""><?= _h('settings.fa_pack_none') ?></option>
                <?php endif; ?>
                <?php foreach ($faPacks as $fp): ?>
                <option value="<?= sanitize($fp['id']) ?>" <?= $fp['id'] === $faPackNow ? 'selected' : '' ?>>Font Awesome <?= sanitize(ucfirst($fp['edition']) . ' ' . $fp['version']) ?> — <?= sanitize($fp['id']) ?></option>
                <?php endforeach; ?>
            </select>
            <small class="settings-hint"><?= __('settings.fa_pack_hint') ?></small>
        </div>
        <?= settingAround('fa_style', 4, settingSelect('fa_style', array_map('sanitize', iconFaStyleChoices($faSetup)), $faSetup['style'])) ?>
        <?= settingSwitch('fa_small', 4) ?>
        <div class="col-md-8 ip-small" id="ip-small" aria-live="polite" hidden></div>
        <?php if ($faSetup['fallback'] === 'pack_missing'): ?>
        <div class="col-12"><div class="alert alert-warning py-2 wl-small mb-0"><i class="bi bi-exclamation-triangle"></i> <?= _h('settings.fa_pack_gone', ['id' => $faPackNow]) ?></div></div>
        <?php endif; ?>
        <div class="col-12" data-setting="fa_pack_styles">
            <input type="hidden" name="fa_pack_styles" id="set-fa_pack_styles" value="<?= sanitize(json_encode(iconFaPackStyles($cfg))) ?>">
            <div class="ip-styles" id="ip-styles" hidden>
                <div class="ip-styles-head"><div class="form-label mb-0"><?= _h('settings.fa_pack_styles') ?></div>
                    <span class="settings-hint" id="ip-styles-core"></span>
                    <span class="ip-styles-all"><button type="button" class="btn btn-sm btn-outline-secondary" id="ip-styles-every"><?= _h('settings.fa_styles_every') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="ip-styles-none"><?= _h('settings.fa_styles_none') ?></button></span></div>
                <div class="ip-styles-grid" id="ip-styles-grid"></div>
                <small class="settings-hint"><?= __('settings.fa_pack_styles_hint') ?></small>
            </div>
        </div>
        <div class="col-12">
            <div class="ip-preview-head">
                <div class="form-label mb-0"><?= _h('settings.fa_preview') ?></div>
                <span class="settings-hint" id="ip-preview-note"></span>
            </div>
            <iframe class="ip-preview" id="ip-preview" title="<?= _h('settings.fa_preview_frame') ?>" sandbox="allow-same-origin"
                    data-css="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>" data-base="<?= sanitize($baseUrl) ?>"></iframe>
            <div class="ip-coverage" id="ip-coverage" aria-live="polite"></div>
        </div>
    </div>
    <div class="mt-4 ip-manager" id="admin-iconpacks">
        <div class="admin-sounds-head">
            <div class="form-label mb-0"><?= _h('settings.fa_packages') ?></div>
            <span class="admin-sounds-count" id="ip-count" hidden></span>
        </div>
        <div id="ip-list" class="mb-3"><span class="text-muted small"><?= _h('js.common.loading') ?></span></div>
        <div class="ip-add">
            <h3 class="admin-sound-add-title h6"><i class="bi bi-plus-circle"></i> <?= _h('settings.fa_add_heading') ?></h3>
            <div class="ipl-drop ipl-drop-wide" id="ip-drop">
                <i class="bi bi-file-earmark-arrow-up ipl-drop-icon"></i>
                <span class="ipl-drop-main"><u><?= _h('settings.fa_drop_choose') ?></u> <?= _h('settings.fa_drop_or') ?></span>
                <span class="ipl-drop-sub" id="ip-drop-sub"><?= _h('settings.fa_drop_sub') ?></span>
                <input type="file" id="ip-file" class="ipl-drop-input" accept=".zip,application/zip" aria-label="<?= _h('settings.fa_drop_aria') ?>">
            </div>
            <div class="admin-sound-add-row">
                <button type="button" class="btn btn-sm btn-info" id="ip-upload"><i class="bi bi-upload"></i> <?= _h('settings.fa_upload') ?></button>
            </div>
            <div class="admin-sound-add-row ip-path-row">
                <input type="text" id="ip-path" class="form-control form-control-sm bg-dark text-light border-secondary"
                       placeholder="<?= _h('settings.fa_path_ph') ?>" aria-label="<?= _h('settings.fa_path_label') ?>" autocomplete="off" spellcheck="false">
                <button type="button" class="btn btn-sm btn-outline-info" id="ip-install-path"><i class="bi bi-hdd"></i> <?= _h('settings.fa_path_install') ?></button>
            </div>
            <div class="ip-report" id="ip-report" hidden></div>
        </div>
        <small class="settings-hint"><?= __('settings.fa_packages_hint') ?></small>
    </div>
</div>

<div class="settings-section" id="section-donations" data-group="general" data-title="<?= _h('settings.donations_title') ?>">
    <h2 class="h5"><?= _h('settings.donations_title') ?></h2>
    <div class="row g-3">
        <?= settingSwitch('donations_enabled') ?>
        <div class="col-12">
            <small class="settings-hint"><?= _h('settings.donations_hint') ?></small>
        </div>
    </div>
    <?php
        $donationFields = json_decode($cfg['donation_fields'] ?? '[]', true);
        if (!is_array($donationFields)) $donationFields = [];
    ?>
    <div id="donation-fields-list" class="mt-2" data-setting="donation_fields" data-basic>
        <?php foreach ($donationFields as $field): ?>
        <div class="row g-2 mb-2 donation-field-row">
            <div class="col-md-3">
                <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" maxlength="100" placeholder="<?= _h('settings.donation_field_label_ph') ?>" value="<?= sanitize($field['label'] ?? '') ?>" data-df="label">
            </div>
            <div class="col">
                <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" maxlength="500" placeholder="<?= _h('settings.donation_field_value_ph') ?>" value="<?= sanitize($field['value'] ?? '') ?>" data-df="value">
            </div>
            <div class="col-auto">
                <button type="button" class="btn btn-sm btn-outline-danger donation-field-remove" title="<?= _h('settings.donation_field_remove_title') ?>"><i class="bi bi-x-lg"></i></button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <button type="button" class="btn btn-sm btn-outline-info mt-1" id="donation-field-add" data-setting="donation_fields" data-basic><i class="bi bi-plus-lg"></i> <?= _h('settings.donation_field_add') ?></button>
</div>

<div class="settings-section" id="section-transparency" data-group="general" data-title="<?= _h('settings.transparency_title') ?>">
    <h2 class="h5"><?= _h('settings.transparency_title') ?></h2>
    <div class="row g-3">
        <?= settingSwitch('transparency_enabled', 4, label: 'transparency_enable') ?>
        <?= settingNumber('transparency_per_page', 4) ?>
        <?= settingChoice('transparency_names', 4, settingWordsFor('transparency_names')) ?>
    </div>
</div>

<div class="settings-section" id="section-home-layout" data-group="general" data-title="<?= _h('settings.home_title') ?>" data-basic>
    <h2 class="h5"><?= _h('settings.home_title') ?></h2>
    <p class="settings-hint mb-3"><?= __('settings.home_intro') ?></p>
    <div class="pc-card" data-page="home" data-setting="home_layout" data-basic>
        <div class="pc-head">
            <span class="pc-title"><?= _h('settings.home_front_page') ?></span>
            <?php if (homeLayoutIsDefault($cfg)): ?>
                <span class="wl-badge wl-b-muted"><?= _h('settings.home_badge_builtin') ?></span>
            <?php else: ?>
                <span class="wl-badge wl-b-ok"><?= _h('settings.home_badge_rearranged') ?></span>
            <?php endif; ?>
        </div>
        <div class="pc-meta">
            <?php
                $hl = homeLayout($cfg);
                $hlBits = [];
                if ($hl['hidden']) $hlBits[] = count($hl['hidden']) === 1 ? __('settings.home_meta_hidden_one') : __('settings.home_meta_hidden_many', ['n' => count($hl['hidden'])]);
                if ($hl['headings']) $hlBits[] = count($hl['headings']) === 1 ? __('settings.home_meta_renamed_one') : __('settings.home_meta_renamed_many', ['n' => count($hl['headings'])]);
                if ($hl['tagline'] !== null) $hlBits[] = __('settings.home_meta_tagline');
                if ($hl['order'] !== homeSectionKeys()) array_unshift($hlBits, __('settings.home_meta_reordered'));
                echo $hlBits ? sanitize(ucfirst(implode(', ', $hlBits))) . '.'
                             : _h('settings.home_meta_default');
            ?>
        </div>
        <div class="pc-acts">
            <button type="button" class="btn btn-sm btn-outline-info" id="hl-open">
                <i class="bi bi-grid-1x2"></i> <?= _h('settings.home_arrange') ?>
            </button>
            <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="<?= $baseUrl ?>">
                <i class="bi bi-box-arrow-up-right"></i> <?= _h('settings.home_view') ?>
            </a>
        </div>
    </div>
</div>

<div class="settings-section" id="section-pages" data-group="general" data-title="<?= _h('settings.pages_title') ?>" data-basic>
    <h2 class="h5"><?= _h('settings.pages_heading_2') ?></h2>
    <p class="settings-hint mb-2"><?= __('settings.pages_intro1') ?></p>
    <p class="settings-hint mb-3"><?= __('settings.pages_intro2') ?></p>
    <div class="row g-3" id="pc-rows"><?php
    $pcAll   = pageContentAll($db);
    $pcLangs = langAvailable();
    foreach (pageContentCatalog() as $pcKey => $pcMeta):
        $pcRows = $pcAll[$pcKey] ?? [];
        $pcLive = count(array_filter($pcRows, fn($r) => $r['enabled']));
    ?>
        <div class="col-md-6">
            <div class="pc-card" data-page="<?= sanitize($pcKey) ?>">
                <div class="pc-head">
                    <span class="pc-title"><?= sanitize($pcMeta['label']) ?></span>
                    <?php if ($pcLive): ?>
                        <span class="wl-badge wl-b-ok"><?= _h('settings.pages_badge_live') ?></span>
                    <?php elseif ($pcRows): ?>
                        <span class="wl-badge wl-b-warn"><?= _h('settings.pages_badge_draft') ?></span>
                    <?php else: ?>
                        <span class="wl-badge wl-b-muted"><?= _h('settings.pages_badge_builtin') ?></span>
                    <?php endif; ?>
                </div>
                <div class="pc-meta">
                    <?php if ($pcRows): ?>
                        <?= _h('settings.pages_meta_written', ['n' => count($pcRows), 'total' => count($pcLangs)]) ?>
                    <?php else: ?>
                        <?= _h('settings.pages_meta_never') ?>
                    <?php endif; ?>
                </div>
                <div class="pc-langrow">
                    <?php foreach ($pcLangs as $pcCode => $pcName):
                        $pcOne = $pcRows[$pcCode] ?? null;
                        $pcSt  = !$pcOne ? 'none' : ($pcOne['enabled'] ? ($pcOne['draft'] ? 'both' : 'live') : ($pcOne['draft'] ? 'draft' : 'none'));
                    ?>
                    <button type="button" class="pc-lang pc-edit" data-page="<?= sanitize($pcKey) ?>"
                            data-lang="<?= sanitize($pcCode) ?>"
                            title="<?= sanitize($pcName) ?> &mdash; <?= _h('settings.pages_lang_' . $pcSt) ?>">
                        <span class="pc-lang-code"><?= sanitize(strtoupper($pcCode)) ?></span>
                        <span class="pc-lang-dot pc-dot-<?= $pcSt ?>"></span>
                    </button>
                    <?php endforeach; ?>
                </div>
                <div class="pc-acts">
                    <button type="button" class="btn btn-sm btn-outline-info pc-edit" data-page="<?= sanitize($pcKey) ?>">
                        <i class="bi bi-pencil-square"></i> <?= _h('settings.pages_edit') ?>
                    </button>
                    <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener"
                       href="<?= $baseUrl ?>?action=<?= sanitize($pcMeta['route']) ?>">
                        <i class="bi bi-box-arrow-up-right"></i> <?= _h('settings.pages_view') ?>
                    </a>
                </div>
            </div>
        </div>
    <?php endforeach; ?></div>
</div>

<div class="settings-section" id="section-footer" data-group="general" data-title="<?= _h('settings.footer_heading') ?>">
    <h2 class="h5"><?= _h('settings.footer_heading') ?></h2>
    <div class="row g-3">
        <?= settingNumber('footer_start_year') ?>
        <?= settingChoice('version_display', 4, ['panel' => 'version_panel', 'public' => 'version_public', 'both' => 'version_both', 'none' => 'version_none'], label: 'version_where', hint: 'version_where_hint', vars: ['v' => sanitize(TRACKER_VERSION)]) ?>
    </div>

    <div class="row g-3 mt-2">
        <div class="col-12"><small class="text-info"><?= _h('settings.footer_el1') ?></small></div>
        <?= settingSwitch('footer_brand_enabled', 2, label: 'opt_enabled') ?>
        <?= settingText('footer_brand_name', 5, label: 'footer_name') ?>
        <?= settingText('footer_brand_url', 5, label: 'footer_url') ?>
    </div>

    <div class="row g-3 mt-2">
        <div class="col-12"><small class="text-info"><?= _h('settings.footer_el2') ?></small></div>
        <?= settingSwitch('footer_tracker_enabled', 2, label: 'opt_enabled') ?>
        <?= settingText('footer_tracker_name', 2, label: 'footer_name') ?>
        <?= settingText('footer_tracker_url', 3, label: 'footer_url') ?>
        <?= settingText('footer_tracker_author', 2, label: 'footer_author') ?>
        <?= settingText('footer_tracker_author_url', 3, label: 'footer_author_url') ?>
    </div>

    <div class="row g-3 mt-2">
        <div class="col-12"><small class="text-info"><?= _h('settings.footer_element3') ?></small></div>
        <?= settingSwitch('footer_os_enabled', 2, label: 'opt_enabled') ?>
        <?= settingText('footer_os_name', 3, label: 'footer_name') ?>
        <?= settingText('footer_os_url') ?>
        <?= settingNumber('footer_os_since_year') ?>
    </div>
</div>
