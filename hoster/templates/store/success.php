<?php
$isPreorder = $order['order_type'] === 'preorder';
$deliveryPending = !empty($order['delivery_pending']) || ($isPreorder && array_key_exists('delivery_cost', $order) && $order['delivery_cost'] === null);
$finalizeForm = array_merge([
    'customer_name' => $order['customer_name'] ?? '',
    'customer_phone' => '',
    'customer_email' => '',
    'contact_channels' => $order['contact_channels'] ?? [],
    'contact_details' => $order['contact_details'] ?? [],
    'pickup_point' => $order['pickup_code'] ?? '',
    'comment' => $order['comment'] ?? '',
], $form ?? []);
?>
<section class="order-success <?= $isPreorder ? 'preorder-success' : '' ?>">
  <span class="success-mark"><?= $deliveryPending ? '…' : '✓' ?></span>
  <?php if ($isPreorder): ?><h1><?= e($deliveryPending ? t('success.preorder_sent') : t('success.delivery_agreed')) ?></h1><p><?= e(t('success.preorder_number')) ?> <strong><?= e($order['order_number']) ?></strong></p><p><?= e($deliveryPending ? t('success.manager_will_agree') : t('success.manager_agreed_text')) ?></p><?php else: ?><h1><?= e(t('success.order_title')) ?></h1><p><?= e(t('success.order_number')) ?> <strong><?= e($order['order_number']) ?></strong></p><?php endif; ?>
  <?php if ($notice): ?><div class="form-note confirmation-note" role="status"><?= e($notice) ?></div><?php endif; ?>
  <?php if ($errors): ?><div class="form-errors" role="alert"><strong><?= e(t('checkout.check_errors')) ?></strong><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <div class="success-details">
    <h2><?= e(t('success.order_composition')) ?></h2>
    <ul class="success-items">
      <?php foreach ($items as $item): $amount = array_key_exists('delivery_amount', $item) ? $item['delivery_amount'] : null; ?><li><?= e($item['name']) ?> · <?= (int)$item['quantity'] ?> × <?= e(Storefront::money($item['unit_price'])) ?> = <strong><?= e(Storefront::money($item['line_total'])) ?></strong><span class="success-item-delivery"><?= e(t('cart.summary.delivery')) ?> <?php if ($amount === null || $amount === ''): ?><?= e(t('success.delivery_pending')) ?><?php elseif ((float)$amount == 0.0): ?><?= e(Storefront::money($amount)) ?> (бесплатно)<?php else: ?><?= e(Storefront::money($amount)) ?><?php endif; ?></span></li><?php endforeach; ?>
    </ul>
    <?php if ($isPreorder): ?><p><strong><?= e(t('success.items_label')) ?></strong> <?= e(Storefront::money($order['items_total'] ?? 0)) ?></p><?php endif; ?>
    <p><strong><?= e(t('success.delivery_label')) ?></strong> <?php if ($order['delivery_cost'] === null): ?><?= e(t('success.delivery_pending')) ?><?php elseif ((float)$order['delivery_cost'] == 0.0): ?><?= e(t('common.free')) ?><?php else: ?><?= e(Storefront::money($order['delivery_cost'])) ?><?php endif; ?></p>
    <?php if (!empty($order['delivery_note'])): ?><p class="delivery-reference"><?= e(t('success.delivery_note_prefix')) ?> <?= e($order['delivery_note']) ?></p><?php endif; ?>
    <p><strong><?= e(t('checkout.payment_legend')) ?>:</strong> <?= e($order['payment_method_label']) ?></p>
    <p><strong><?= e(!$isPreorder || !$deliveryPending ? t('success.total_label') : t('success.preorder_total_label')) ?>:</strong> <?= e(Storefront::money($order['total'])) ?></p>
    <p><strong><?= e(t('success.pickup_label')) ?></strong> <?= e(!empty($order['confirmed_at']) && !empty($order['confirmed_pickup_name']) ? $order['confirmed_pickup_name'] : $order['pickup_name']) ?></p>
    <p><?= e(!empty($order['confirmed_at']) && !empty($order['confirmed_pickup_address']) ? $order['confirmed_pickup_address'] : $order['pickup_address']) ?></p>
    <?php if (!empty($order['confirmed_at'])): ?><p><strong><?= e(t('success.confirmed_by_buyer')) ?></strong> <?= e(formatDate($order['confirmed_at'])) ?></p><?php endif; ?>
    <p><strong><?= e(t('success.link_manual')) ?></strong><?php foreach ($order['contact_channels'] as $channel): ?><span class="masked-contact"><?= e(Shop::CHANNELS[$channel] ?? $channel) ?>: <?= e(Shop::maskContact((string)($order['contact_details'][$channel] ?? ''))) ?></span><?php endforeach; ?></p>
  </div>
  <?php if (!empty($order['can_finalize'])): ?>
  <form class="checkout-form preorder-finalize-form" method="post" action="<?= e(storeUrl('/store/preorder/' . (int)$order['id'] . '/finalize')) ?>">
    <?= Security::csrfField(Security::orderCsrfToken($order['customer_token'])) ?><input type="hidden" name="customer_token" value="<?= e($order['customer_token']) ?>">
    <h2><?= e(t('success.confirmation_title')) ?></h2>
    <label><?= e(t('checkout.customer_name')) ?><input type="text" name="customer_name" required value="<?= e($finalizeForm['customer_name']) ?>"></label>
    <label><?= e(t('checkout.phone')) ?><input type="tel" name="customer_phone" required value=""></label>
    <label><?= e(t('checkout.email')) ?><input type="email" name="customer_email" value=""></label>
    <?php $form = $finalizeForm; $selectedChannels = $finalizeForm['contact_channels']; require dirname(__FILE__) . '/_contact_channels.php'; ?>
    <fieldset class="pickup-fieldset"><legend><?= e(t('checkout.pickup_legend')) ?></legend><?php foreach ($points as $point): ?><label class="pickup-option"><input type="radio" name="pickup_point" value="<?= e($point['code']) ?>" <?= ($finalizeForm['pickup_point'] ?? '') === $point['code'] ? 'checked' : '' ?> required><span><strong><?= e($point['name']) ?></strong><small><?= e($point['address']) ?><br><?= e($point['schedule']) ?></small></span></label><?php endforeach; ?></fieldset>
    <label><?= e(t('checkout.comment')) ?><textarea name="comment" rows="4" maxlength="2000"><?= e($finalizeForm['comment']) ?></textarea></label>
    <button class="store-button" type="submit"><?= e(t('success.finalize_button')) ?></button>
  </form>
  <?php elseif (!empty($order['confirmed_at'])): ?><p class="confirmation-note"><?= e(t('success.already_confirmed')) ?></p><?php elseif ($isPreorder): ?><p><?= e(t('success.manager_ready_note')) ?></p><?php endif; ?>
  <a class="store-button" href="<?= e(storeUrl('/store/')) ?>"><?= e(t('success.back_catalog')) ?></a>
</section>
