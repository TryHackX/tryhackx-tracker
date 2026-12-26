<h1><?= _h('notfound.h1') ?></h1>
<p><?= _h('notfound.body', ['site' => $cfg['site_name'] ?? 'this tracker']) ?></p>
<p class="form-center"><a class="btn" href="<?= $baseUrl ?>"><?= _h('common.back_home') ?></a></p>
