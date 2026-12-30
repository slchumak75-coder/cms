<section class="store-section-heading"><div><span class="store-eyebrow">Оформление</span><h1><?= $delivery['status'] === 'preorder' ? 'Предзаказ' : 'Заказ' ?></h1></div><a href="/store/cart">← Корзина</a></section>
<?php if ($errors): ?><div class="form-errors" role="alert"><strong>Проверьте поля формы:</strong><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="checkout-layout">
  <form class="checkout-form" method="post" action="/store/checkout">
    <?= Security::csrfField() ?><input type="hidden" name="price_type" value="<?= e($priceType) ?>">
    <h2>Контакты</h2>
    <label>Имя<input type="text" name="customer_name" maxlength="120" required value="<?= e($form['customer_name'] ?? '') ?>"></label>
    <label>Телефон<input type="tel" name="customer_phone" maxlength="40" required value="<?= e($form['customer_phone'] ?? '') ?>"></label>
    <label>Email<input type="email" name="customer_email" maxlength="255" value="<?= e($form['customer_email'] ?? '') ?>"></label>
    <fieldset class="checkout-fieldset"><legend>Как менеджер отправит ссылку?</legend>
      <p class="form-note">Для Email используется указанный выше email, для Viber, Telegram и SMS — телефон. Автоматическая отправка не выполняется.</p>
      <?php foreach (Shop::CHANNELS as $channel => $label): ?><label class="checkbox-label"><input type="checkbox" name="contact_channels[]" value="<?= e($channel) ?>" <?= in_array($channel, $form['contact_channels'] ?? [], true) ? 'checked' : '' ?>> <?= e($label) ?></label><?php endforeach; ?>
      <details class="contact-details"><summary>Отдельный контакт для канала (необязательно)</summary>
        <?php foreach (Shop::CHANNELS as $channel => $label): ?><label><?= e($label) ?><input type="text" name="contact_<?= e($channel) ?>" value="<?= e($form['contact_details'][$channel] ?? '') ?>"></label><?php endforeach; ?>
      </details>
    </fieldset>
    <fieldset class="checkout-fieldset"><legend>Способ оплаты</legend>
      <?php foreach (Shop::PAYMENTS as $value => $label): ?><label class="radio-label"><input type="radio" name="payment_method" value="<?= e($value) ?>" <?= ($form['payment_method'] ?? 'store') === $value ? 'checked' : '' ?> required> <?= e($label) ?></label><?php endforeach; ?>
      <p class="form-note">ЕРИП выбран как способ оплаты, но онлайн-платёж не подключается.</p>
    </fieldset>
    <fieldset class="checkout-fieldset"><legend>Пункт самовывоза</legend>
      <?php foreach ($points as $point): ?><label class="pickup-option"><input type="radio" name="pickup_point" value="<?= e($point['code']) ?>" <?= ($form['pickup_point'] ?? '') === $point['code'] ? 'checked' : '' ?> required><span><strong><?= e($point['name']) ?></strong><small><?= e($point['address']) ?><br><?= e($point['schedule']) ?></small></span></label><?php endforeach; ?>
    </fieldset>
    <label>Комментарий<textarea name="comment" rows="4" maxlength="2000"><?= e($form['comment'] ?? '') ?></textarea></label>
    <button class="store-button" type="submit"><?= $delivery['status'] === 'preorder' ? 'Отправить предзаказ менеджеру' : 'Оформить заказ' ?></button>
    <p class="form-note"><?= $delivery['status'] === 'preorder' ? 'Менеджер согласует доставку, затем отправит защищённую ссылку.' : 'После согласования менеджер отправит ссылку на заказ.' ?></p>
  </form>
  <aside class="order-summary"><h2>Ваш заказ</h2>
    <?php foreach ($items as $item): ?><div class="summary-row"><span><?= e($item['name']) ?> × <?= (int)$item['quantity'] ?></span><strong><?= $item['price_available'] ? e(money($item['line_total'])) : '—' ?></strong></div><?php endforeach; ?>
    <div class="summary-row"><span>Товары</span><strong><?= e(money($delivery['subtotal'])) ?></strong></div>
    <div class="summary-row"><span>Доставка</span><strong><?= $delivery['cost'] === null ? 'Согласуется' : ($delivery['cost'] == 0 ? 'Бесплатно' : e(money($delivery['cost']))) ?></strong></div>
    <div class="summary-total"><span><?= $delivery['status'] === 'preorder' ? 'Товары без доставки' : 'Итого' ?></span><strong><?= e(money($delivery['total'])) ?></strong></div>
    <?php if ($delivery['note']): ?><p class="delivery-reference"><?= e($delivery['note']) ?></p><?php endif; ?>
  </aside>
</div>
