<?php if ($accHasEmail): $accMail = mailChoices($db, (string)$meUser['email']); ?>
<section class="account-card acc-card acc-mail-card" id="acc-card-mail">
    <h2><?= _h('account.mail_prefs') ?></h2>
    <p class="acc-card-desc"><?= _h('account.card_mail_desc') ?></p>
    <label class="search-check acc-pref-row">
        <input type="checkbox" id="acc-mail-pref"<?= $accMail['account'] ? ' checked' : '' ?>><span class="search-check-box" aria-hidden="true"></span>
        <span class="acc-pref-text">
            <span class="acc-pref-name"><?= _h('account.pref_account') ?> <span class="acc-pref-state" id="acc-mail-pref-label"><?= _h($accMail['account'] ? 'js.app.pref_enabled' : 'js.app.pref_disabled') ?></span></span>
            <span class="acc-pref-note"><?= _h('account.pref_account_note') ?></span>
        </span>
    </label>
    <label class="search-check acc-pref-row">
        <input type="checkbox" id="acc-bulk-pref"<?= $accMail['bulk'] ? ' checked' : '' ?>><span class="search-check-box" aria-hidden="true"></span>
        <span class="acc-pref-text">
            <span class="acc-pref-name"><?= _h('account.pref_bulk') ?> <span class="acc-pref-state" id="acc-bulk-pref-label"><?= _h($accMail['bulk'] ? 'js.app.pref_enabled' : 'js.app.pref_disabled') ?></span></span>
            <span class="acc-pref-note"><?= _h('account.pref_bulk_note') ?></span>
        </span>
    </label>
</section>
<?php endif; ?>
