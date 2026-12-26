<?php
$accLangs = langForUsers($cfg);
if (count($accLangs) > 1):
    $accLangNow = (string)($meUser['language'] ?? '');
?>
    <section class="account-card acc-card acc-lang-block" id="acc-card-lang">
            <h2><?= _h('account.lang_head') ?></h2>
            <p class="acc-card-desc"><?= _h('account.lang_note') ?></p>
            <select id="acc-language" class="acc-language" aria-label="<?= _h('account.lang_head') ?>">
                <option value=""<?= $accLangNow === '' ? ' selected' : '' ?>><?= _h('account.lang_site') ?></option>
                <?php foreach ($accLangs as $accCode => $accName): ?>
                <option value="<?= sanitize($accCode) ?>"<?= $accLangNow === $accCode ? ' selected' : '' ?>><?= sanitize($accName) ?></option>
                <?php endforeach; ?>
            </select>
    </section>
<?php endif; ?>
<?php
$accTzOwn  = trim((string)($meUser['timezone'] ?? ''));
if (!tzValidName($accTzOwn)) $accTzOwn = '';
$accTzSite = new DateTimeZone(siteTimezone($cfg));
?>
    <section class="account-card acc-card acc-tz-block" id="acc-tz">
            <h2><label for="acc-timezone"><?= _h('account.tz_head') ?></label></h2>
            <p class="acc-card-desc"><?= _h('account.tz_note') ?></p>
            <select id="acc-timezone" class="acc-language acc-timezone">
                <option value=""<?= $accTzOwn === '' ? ' selected' : '' ?>><?= _h('account.tz_site', ['zone' => $accTzSite->getName(), 'offset' => tzOffsetLabel($accTzSite)]) ?></option>
                <?= tzOptions($accTzOwn) ?>
            </select>
    </section>
