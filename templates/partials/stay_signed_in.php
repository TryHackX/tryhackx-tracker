        <div class="form-group">
            <label for="<?= $stayId ?>"><?= _h('login.stay') ?></label>
            <select id="<?= $stayId ?>" name="session">
                <?php foreach (userSessionChoices() as $code => [$ttl, $label]): ?>
                <option value="<?= $code ?>"<?= $code === 'forever' ? ' selected' : '' ?>><?= sanitize($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
