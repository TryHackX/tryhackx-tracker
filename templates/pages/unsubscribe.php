<?php
$email = strInput($_GET, 'email');
$token = strInput($_GET, 'token');
$valid = false;
$prefs = [];

if ($email && $token) {
    $hmacSecret = $cfg['hmac_secret'] ?? '';
    if (verifyUnsubscribeToken($email, $token, $hmacSecret)) {
        $valid = true;

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['List-Unsubscribe'] ?? '') === 'One-Click') {
            unsubscribeAll($db, $email);
        }

        $prefs = mailChoices($db, $email);
    }
}
?>

<?php if (!$valid): ?>
<div class="unsub-msg">
    <h1><?= _h('unsub.h1') ?></h1>
    <div class="alert show alert-error"><?= _h('unsub.bad_link') ?></div>
</div>
<?php else: ?>
<div class="unsub-page">
    <h1><?= _h('unsub.h1') ?></h1>
    <p class="unsub-desc"><?= __('unsub.desc', ['email' => sanitize($email)]) ?></p>

    <div id="unsub-alert" class="alert"></div>

    <div class="unsub-prefs">
        <div class="unsub-pref-item unsub-pref-master">
            <div class="unsub-pref-info">
                <span class="unsub-pref-label" id="pref-all-name"><?= _h('unsub.all') ?></span>
                <span class="unsub-pref-hint" id="pref-all-hint"><?= _h('unsub.all_hint') ?></span>
            </div>
            <label class="toggle">
                <input type="checkbox" id="pref-all" aria-labelledby="pref-all-name" aria-describedby="pref-all-hint" <?= in_array(false, $prefs, true) ? '' : 'checked' ?>>
                <span class="toggle-slider"></span>
            </label>
        </div>

        <div class="unsub-pref-divider"></div>

        <?php foreach ($prefs as $kind => $on): ?>
        <div class="unsub-pref-item">
            <div class="unsub-pref-info">
                <span class="unsub-pref-label" id="pref-<?= $kind ?>-name"><?= _h('unsub.' . $kind) ?></span>
                <span class="unsub-pref-hint" id="pref-<?= $kind ?>-hint"><?= _h('unsub.' . $kind . '_hint') ?></span>
            </div>
            <label class="toggle">
                <input type="checkbox" data-pref="<?= $kind ?>" aria-labelledby="pref-<?= $kind ?>-name" aria-describedby="pref-<?= $kind ?>-hint" <?= $on ? 'checked' : '' ?>>
                <span class="toggle-slider"></span>
            </label>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="form-center">
        <button type="button" class="btn" id="unsub-save"><?= _h('unsub.save') ?></button>
    </div>
</div>

<script<?= nonceAttr() ?>>
(function() {
    const masterToggle = document.getElementById('pref-all');
    const typeToggles = document.querySelectorAll('[data-pref]');
    const saveBtn = document.getElementById('unsub-save');
    const alert = document.getElementById('unsub-alert');

    function syncMaster() {
        const all = [...typeToggles].every(cb => cb.checked);
        masterToggle.checked = all;
    }

    masterToggle.addEventListener('change', () => {
        typeToggles.forEach(cb => cb.checked = masterToggle.checked);
    });

    typeToggles.forEach(cb => cb.addEventListener('change', syncMaster));

    saveBtn.addEventListener('click', async () => {
        saveBtn.disabled = true;
        saveBtn.textContent = t.key('unsub.saving');

        const preferences = {};
        typeToggles.forEach(cb => {
            preferences[cb.dataset.pref] = cb.checked;
        });

        try {
            const res = await siteFetch(APP_API + 'save_email_preferences', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    email: <?= json_encode($email) ?>,
                    token: <?= json_encode($token) ?>,
                    preferences: preferences
                })
            });
            const json = await res.json();
            if (json.success) {
                alert.className = 'alert alert-success show';
                alert.textContent = t.key('unsub.saved');
            } else {
                alert.className = 'alert alert-error show';
                alert.textContent = json.error || t.key('unsub.save_failed');
            }
        } catch {
            alert.className = 'alert alert-error show';
            alert.textContent = t.key('unsub.net_error');
        }

        saveBtn.disabled = false;
        saveBtn.textContent = t.key('unsub.save');
        if (alert.classList.contains('alert-success')) setTimeout(() => { alert.className = 'alert'; }, 5000);
    });
})();
</script>
<?php endif; ?>
