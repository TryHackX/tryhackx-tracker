<h1><?= _h('bridge.switch_h1') ?></h1>
<p><?= __('bridge.switch_ask', ['me' => sanitize($bridgeAsk['me']['username']), 'them' => sanitize($bridgeAsk['them']['username'])]) ?></p>
<p class="text-muted"><?= _h('bridge.switch_why') ?></p>
<form method="post" class="form-center">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <button type="submit" class="btn"><?= _h('bridge.switch_yes', ['them' => $bridgeAsk['them']['username']]) ?></button>
    <a class="btn btn-secondary" href="<?= $baseUrl ?>"><?= _h('bridge.switch_no', ['me' => $bridgeAsk['me']['username']]) ?></a>
</form>
