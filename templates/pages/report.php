<h1><?= _h('report.h1') ?></h1>
<p><?= _h('report.intro') ?></p>

<div id="report-alert" class="alert"></div>

<div id="report-done" class="card report-done" role="group" tabindex="-1" aria-labelledby="report-done-title" hidden>
    <h2 id="report-done-title"><?= _h('report.done_title') ?></h2>
    <p class="report-number"><?= _h('report.done_number') ?> <strong id="report-done-id"></strong>
        <button type="button" class="btn btn-secondary btn-small ic-btn" id="report-done-copy" aria-label="<?= _h('report.done_copy') ?>" data-tip="<?= _h('report.done_copy') ?>"><i class="bi bi-copy" aria-hidden="true"></i></button></p>
    <div id="report-done-text"></div>
    <p><?= __('report.done_keep', ['url' => sanitize($baseUrl . '?action=status')]) ?></p>
    <button type="button" class="btn btn-secondary" id="report-again"><?= _h('report.done_again') ?></button>
</div>

<form id="report-form" novalidate data-captcha-first="<?= isCaptchaRequired($cfg, 'report') ? '1' : '0' ?>">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">

    <div class="form-group"><label for="name"><?= _h('report.name') ?> *</label>
    <input type="text" id="name" name="name" maxlength="255" placeholder="<?= _h('report.name_ph') ?>" required>
    <div class="error-msg"><?= _h('report.required') ?></div></div>

    <div class="form-group"><label for="representative"><?= _h('report.rep') ?> *</label>
    <input type="text" id="representative" name="representative" maxlength="255" placeholder="<?= _h('report.rep_ph') ?>" required>
    <div class="error-msg"><?= _h('report.required') ?></div></div>

    <div class="form-group"><label for="company"><?= _h('report.company') ?> *</label>
    <input type="text" id="company" name="company" maxlength="255" placeholder="<?= _h('report.company_ph') ?>" required>
    <div class="error-msg"><?= _h('report.required') ?></div></div>

    <?php $rpNames = reportNamesShown($cfg); if ($rpNames !== 'none'): ?>
    <p class="form-hint report-public-note"><?= $rpNames === 'decided' && transparencyEnabled($cfg)
        ? __('report.public_note', ['url' => sanitize($baseUrl . '?action=transparency')]) : _h('report.public_note_blocked') ?></p>
    <?php endif; ?>

    <div class="form-group"><label for="email"><?= _h('report.email') ?> *</label>
    <input type="email" id="email" name="email" maxlength="255" placeholder="contact@company.com" required>
    <div class="error-msg"><?= _h('report.email_err') ?></div></div>

    <div class="form-group"><label for="objectTitle"><?= _h('report.object') ?> *</label>
    <input type="text" id="objectTitle" name="objectTitle" maxlength="255" placeholder="<?= _h('report.object_ph') ?>" required>
    <div class="error-msg"><?= _h('report.required') ?></div></div>

    <div class="form-group"><label for="link"><?= _h('report.link') ?> *</label>
    <input type="url" id="link" name="link" maxlength="500" placeholder="https://example.com/torrent/12345" required>
    <div class="error-msg"><?= _h('report.link_err') ?></div></div>

    <?php $rpMost = reportTorrentsMax($cfg); ?>
    <div class="form-group"><label for="report-torrents"><?= _h($rpMost > 1 ? 'report.torrents' : 'report.torrent') ?> * <small class="form-hint">— <span id="report-torrents-count"><?= _h('js.app.wl_count_valid', ['n' => 0]) ?></span></small></label>
    <textarea id="report-torrents" name="torrents" rows="3" maxlength="<?= $rpMost * 2100 ?>" data-max="<?= $rpMost ?>" placeholder="a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2&#10;magnet:?xt=urn:btih:a1b2c3d4e5f6…" spellcheck="false" required></textarea>
    <div class="error-msg"><?= _h('report.torrents_err') ?></div>
    <?php if ($rpMost > 1): ?><p class="form-hint report-torrents-hint"><?= _h('report.torrents_hint', ['n' => $rpMost]) ?></p><?php endif; ?></div>

    <?php $maxMsg = (int)($cfg['max_message_length'] ?? 2000); ?>
    <div class="form-group"><label for="add_message"><?= _h('report.message') ?> <small class="form-hint">— <span id="msg-counter">0/<?= $maxMsg ?></span></small></label>
    <textarea id="add_message" name="add_message" maxlength="<?= $maxMsg ?>" rows="4" placeholder="<?= _h('report.message_ph') ?>" data-maxlength="<?= $maxMsg ?>"></textarea>
    <div class="error-msg"><?= _h('report.message_err') ?></div></div>

    <div class="form-center">
        <button type="submit" class="btn" id="report-submit"><?= _h('report.submit') ?></button>
    </div>
</form>
