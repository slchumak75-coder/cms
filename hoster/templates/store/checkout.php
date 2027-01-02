<?php
$items = $delivery['items'] ?? $items;
$subtotal = $delivery['subtotal'] ?? array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $items));
$total = $delivery['total'] ?? $subtotal;
$deliveryCost = array_key_exists('cost', $delivery) ? $delivery['cost'] : null;
$selectedChannels = $form['contact_channels'] ?? [];
$selectedPaymentMethod = $form['payment_method'] ?? 'store';
$hideContactEmptyNote = true;
?>
<div class="store-section-heading"><h1><?= e(($delivery['status'] ?? 'order') === 'preorder' ? t('checkout.preorder_title') : t('checkout.order_title')) ?></h1><a href="<?= e(storeUrl('/store/cart')) ?>"><?= e(t('checkout.back')) ?></a></div>
<?php if ($errors): ?><div class="form-errors" role="alert"><strong><?= e(t('checkout.check_errors')) ?></strong><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="checkout-layout">
  <form class="checkout-form" method="post" action="<?= e(storeUrl('/store/checkout', [], false)) ?>">
    <?= storeCsrfField() ?><?php if ($priceType !== 'retail'): ?><input type="hidden" name="price_type" value="<?= e($priceType) ?>"><?php endif; ?>
    <h2><?= e(t('checkout.contacts')) ?></h2>
    <label><?= e(t('checkout.customer_name')) ?><input type="text" name="customer_name" value="<?= e($form['customer_name'] ?? '') ?>" maxlength="120" required></label>
    <label><?= e(t('checkout.phone')) ?><input type="tel" name="customer_phone" value="<?= e($form['customer_phone'] ?? '') ?>" maxlength="40" required></label>
    <label><?= e(t('checkout.email')) ?><input type="email" name="customer_email" value="<?= e($form['customer_email'] ?? '') ?>" maxlength="255"></label>
    <?php require dirname(__FILE__) . '/_contact_channels.php'; ?>
    <fieldset class="payment-fieldset"><legend><?= e(t('checkout.payment_legend')) ?></legend><div class="payment-options">
      <?php foreach (Shop::PAYMENTS as $value => $label): ?><label class="payment-option"><input type="radio" name="payment_method" value="<?= e($value) ?>" <?= $selectedPaymentMethod === $value ? 'checked' : '' ?> required><span><?= e($value === 'erip' ? t('checkout.payment_erip') : t('checkout.payment_store')) ?></span></label><?php endforeach; ?>
    </div></fieldset>
    <fieldset class="pickup-fieldset"><legend><?= e(t('checkout.pickup_legend')) ?></legend>
      <?php foreach ($points as $point): ?><label class="pickup-option"><input type="radio" name="pickup_point" value="<?= e($point['code']) ?>" <?= ($form['pickup_point'] ?? '') === $point['code'] ? 'checked' : '' ?> required><span><strong><?= e($point['name']) ?></strong><small><?= e($point['address']) ?><br><?= e($point['schedule']) ?></small></span></label><?php endforeach; ?>
    </fieldset>
    <label><?= e(t('checkout.comment')) ?><textarea name="comment" rows="4" maxlength="2000" placeholder="<?= e(t('checkout.comment_placeholder')) ?>"><?= e($form['comment'] ?? '') ?></textarea></label>
    <button class="store-button" type="submit"><?= e(($delivery['status'] ?? 'order') === 'preorder' ? t('checkout.submit_preorder') : t('checkout.submit_order')) ?></button>
    <p class="form-note"><?= e(($delivery['status'] ?? 'order') === 'preorder' ? t('checkout.preorder_note') : t('checkout.order_note')) ?></p>
  </form>
  <aside class="order-summary"><h2><?= e(($delivery['status'] ?? 'order') === 'preorder' ? t('checkout.summary_preorder') : t('checkout.summary_order')) ?></h2>
    <?php foreach ($items as $item): $amount = array_key_exists('delivery_amount', $item) ? $item['delivery_amount'] : null; ?><div class="summary-row"><span><?= e($item['name']) ?> × <?= (int)$item['quantity'] ?><?php if (!empty($item['price_fallback'])): ?> <small>(<?= e(t('common.retail_price')) ?>)</small><?php endif; ?><small class="summary-item-delivery"><?= e(t('cart.summary.delivery')) ?> <?php if ($amount === null || $amount === ''): ?><?= e(t('common.delivery_pending_short')) ?><?php elseif ((float)$amount == 0.0): ?><?= e(Storefront::money($amount)) ?> (бесплатно)<?php else: ?><?= e(Storefront::money($amount)) ?><?php endif; ?></small></span><strong><?php if (!empty($item['price_available'])): ?><?= e(Storefront::money($item['line_total'])) ?><?php else: ?>—<?php endif; ?></strong></div><?php endforeach; ?>
    <div class="summary-row"><span><?= e(t('checkout.summary.items')) ?></span><strong><?= e(Storefront::money($subtotal)) ?></strong></div>
    <div class="summary-row"><span><?= e(t('checkout.summary.delivery')) ?></span><strong><?php if ($deliveryCost === null): ?><?= e(t('common.delivery_pending_short')) ?><?php elseif ((float)$deliveryCost == 0.0): ?><?= e(t('common.free')) ?><?php else: ?><?= e(Storefront::money($deliveryCost)) ?><?php endif; ?></strong></div>
    <div class="summary-total"><span><?= e(($delivery['status'] ?? 'order') === 'preorder' ? t('checkout.summary.preorder_total') : t('checkout.summary.total')) ?></span><strong><?= e(Storefront::money($total)) ?></strong></div>
    <?php if (!empty($delivery['note'])): ?><p class="delivery-reference"><?= e(t('checkout.summary.delivery_note_prefix')) ?> <?= e($delivery['note']) ?></p><?php endif; ?>
    <?php if (($delivery['status'] ?? 'order') === 'preorder'): ?><p class="preorder-note"><?= e(t('checkout.summary.preorder_note')) ?></p><?php endif; ?>
  </aside>
</div>
