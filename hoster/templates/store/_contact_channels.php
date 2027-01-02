<fieldset class="contact-channel-fieldset">
  <legend><?= e(t('channels.legend')) ?></legend>
  <p class="form-note"><?= e(t('channels.note')) ?></p>
  <div class="contact-channel-options">
    <?php $selectedChannels = $selectedChannels ?? ($form['contact_channels'] ?? []); ?>
    <?php foreach (Shop::CHANNELS as $channel => $label): ?><label class="contact-channel-option"><input type="checkbox" name="contact_channels" value="<?= e($channel) ?>" <?= in_array($channel, $selectedChannels, true) ? 'checked' : '' ?>><span><?= e(t('channels.' . $channel . '_label')) ?></span></label><?php endforeach; ?>
  </div>
  <?php if (empty($hideContactEmptyNote)): ?><p class="form-note"><?= e(t('channels.empty_note')) ?></p><?php endif; ?>
</fieldset>
