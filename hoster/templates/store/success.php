<section class="order-success <?= $order['order_type'] === 'preorder' ? 'preorder-success' : '' ?>">
  <span class="success-mark"><?= !empty($order['confirmed_at']) ? '✓' : '…' ?></span>
  <h1><?= $order['order_type'] === 'preorder' ? ($order['delivery_cost'] === null ? 'Предзаказ отправлен менеджеру' : 'Стоимость доставки согласована') : 'Заказ оформлен' ?></h1>
  <p>Номер заказа: <strong><?= e($order['order_number']) ?></strong></p>
  <?php if ($notice): ?><div class="form-note confirmation-note" role="status"><?= e($notice) ?></div><?php endif; ?>
  <?php if ($errors): ?><div class="form-errors" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <div class="success-details">
    <h2>Состав заказа</h2>
    <ul class="success-items"><?php foreach ($items as $item): ?><li><?= e($item['name']) ?> · <?= (int)$item['quantity'] ?> × <?= e(money($item['unit_price'])) ?> = <strong><?= e(money($item['line_total'])) ?></strong></li><?php endforeach; ?></ul>
    <p><strong>Доставка:</strong> <?= $order['delivery_cost'] === null ? 'согласуется с менеджером' : ($order['delivery_cost'] == 0 ? 'Бесплатно' : e(money($order['delivery_cost']))) ?></p>
    <?php if (!empty($order['delivery_note'])): ?><p class="delivery-reference"><?= e($order['delivery_note']) ?></p><?php endif; ?>
    <p><strong>Оплата:</strong> <?= e($order['payment_method_label']) ?></p>
    <p><strong>Итого:</strong> <?= e(money($order['total'])) ?></p>
    <p><strong>Самовывоз:</strong> <?= e(!empty($order['confirmed_at']) && !empty($order['confirmed_pickup_name']) ? $order['confirmed_pickup_name'] : $order['pickup_name']) ?><br><?= e(!empty($order['confirmed_at']) && !empty($order['confirmed_pickup_address']) ? $order['confirmed_pickup_address'] : $order['pickup_address']) ?></p>
    <p><strong>Контакты для ссылки:</strong><br><?php foreach ($order['contact_channels'] as $channel): ?><span class="masked-contact"><?= e(Shop::CHANNELS[$channel]) ?>: <?= e(Shop::maskContact((string)($order['contact_details'][$channel] ?? ''))) ?></span><br><?php endforeach; ?></p>
    <?php if (!empty($order['confirmed_at'])): ?><p><strong>Подтверждён покупателем:</strong> <?= e(formatDate($order['confirmed_at'])) ?></p><?php endif; ?>
  </div>
  <?php if (!empty($order['can_finalize'])): ?>
  <form class="checkout-form preorder-finalize-form" method="post" action="/store/preorder/<?= (int)$order['id'] ?>/finalize">
    <?= Security::csrfField(Security::orderCsrfToken($order['customer_token'])) ?><input type="hidden" name="customer_token" value="<?= e($order['customer_token']) ?>">
    <h2>Подтверждение заказа</h2>
    <label>Имя<input type="text" name="customer_name" required value="<?= e($form['customer_name'] ?? $order['customer_name']) ?>"></label>
    <label>Телефон<input type="tel" name="customer_phone" required value="<?= e($form['customer_phone'] ?? $order['customer_phone']) ?>"></label>
    <label>Email<input type="email" name="customer_email" value="<?= e($form['customer_email'] ?? $order['customer_email']) ?>"></label>
    <?php foreach (Shop::CHANNELS as $channel => $label): ?><label class="checkbox-label"><input type="checkbox" name="contact_channels[]" value="<?= e($channel) ?>" <?= in_array($channel, $form['contact_channels'] ?? $order['contact_channels'], true) ? 'checked' : '' ?>> <?= e($label) ?></label><?php endforeach; ?>
    <?php foreach ($points as $point): ?><label class="pickup-option"><input type="radio" name="pickup_point" value="<?= e($point['code']) ?>" <?= ($form['pickup_point'] ?? $order['pickup_code']) === $point['code'] ? 'checked' : '' ?> required><span><strong><?= e($point['name']) ?></strong><small><?= e($point['address']) ?></small></span></label><?php endforeach; ?>
    <label>Комментарий<textarea name="comment" rows="4" maxlength="2000"><?= e($form['comment'] ?? $order['comment']) ?></textarea></label>
    <input type="hidden" name="payment_method" value="<?= e($order['payment_method']) ?>">
    <button class="store-button" type="submit">Подтвердить заказ</button>
  </form>
  <?php elseif ($order['order_type'] === 'preorder' && $order['delivery_cost'] === null): ?><p class="preorder-note">Менеджер ещё не указал стоимость доставки. Ссылка для подтверждения появится позже.</p><?php elseif (!empty($order['confirmed_at'])): ?><p class="confirmation-note">Заказ уже подтверждён.</p><?php endif; ?>
  <a class="store-button" href="/store/">Вернуться в каталог</a>
</section>
