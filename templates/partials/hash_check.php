<div id="wl-check-block">
    <h2 class="section-heading-spaced"><?= _h('whitelist.check_head') ?></h2>
    <form id="wl-check-form" novalidate>
        <div class="form-group"><label for="wl-check-input"><?= _h('whitelist.check_label') ?></label>
        <input type="text" id="wl-check-input" name="hash" maxlength="2048" placeholder="<?= _h('whitelist.check_ph') ?>"></div>
        <div class="form-center"><button type="submit" class="btn" id="wl-check-submit"><?= _h('common.check') ?></button></div>
    </form>
    <div id="wl-check-alert" class="alert"></div>
</div>
