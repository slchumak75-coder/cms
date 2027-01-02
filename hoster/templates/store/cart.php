<?php
$items = $delivery['items'] ?? $items;
$subtotal = $delivery['subtotal'] ?? array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $items));
$total = $delivery['total'] ?? $subtotal;
$deliveryCost = array_key_exists('cost', $delivery) ? $delivery['cost'] : null;
?>
<nav class="store-breadcrumbs" aria-label="<?= e(t('cart.breadcrumbs_aria')) ?>"><a href="<?= e(storeUrl('/store/')) ?>"><?= e(t('cart.back')) ?></a></nav>
<div class="store-section-heading"><h1><?= e(t('cart.title')) ?></h1><span><?php if (($delivery['status'] ?? 'order') === 'preorder'): ?><strong class="cart-mode-badge"><?= e(t('cart.preorder')) ?></strong><?php endif; ?> <?= (int)($cartCount ?? 0) ?> <?= e(t('cart.items_word')) ?></span></div>
<?php if ($items): ?>
<div class="cart-list">
  <?php foreach ($items as $item): $imageUrl = safeUrl($item['image_url'] ?? ''); $amount = array_key_exists('delivery_amount', $item) ? $item['delivery_amount'] : null; ?>
  <article class="cart-row">
    <a class="cart-row-image" href="<?= e(storeProductUrl((int)$item['id'])) ?>"><?php if ($imageUrl !== ''): ?><img src="<?= e($imageUrl) ?>" alt="<?= e($item['name']) ?>" referrerpolicy="no-referrer"><?php else: ?><span><?= e(t('common.no_image')) ?></span><?php endif; ?></a>
    <div class="cart-row-info">
      <a href="<?= e(storeProductUrl((int)$item['id'])) ?>"><strong><?= e($item['name']) ?></strong></a>
      <span><?= e(t('cart.sku_prefix')) ?> <?= e($item['sku']) ?></span>
      <span><?php if (!empty($item['price_available'])): ?><?= e(Storefront::money($item['unit_price'])) ?> / <?= e(t('common.unit')) ?><?php if (!empty($item['price_fallback'])): ?> (<?= e(t('common.retail')) ?>)<?php endif; ?><?php else: ?><?= e(t('common.price_request')) ?><?php endif; ?></span>
      <span class="cart-item-delivery"><?= e(t('cart.summary.delivery')) ?> <?php if ($amount === null || $amount === ''): ?><?= e(t('common.delivery_pending_short')) ?><?php elseif ((float)$amount == 0.0): ?><?= e(Storefront::money($amount)) ?> (бесплатно)<?php else: ?><?= e(Storefront::money($amount)) ?><?php endif; ?></span>
    </div>
    <form class="cart-quantity" method="post" action="<?= e(storeUrl('/store/cart/change/' . (int)$item['id'])) ?>">
      <?= storeCsrfField() ?>
      <label><?= e(t('cart.quantity')) ?> <input type="number" name="quantity" value="<?= (int)$item['quantity'] ?>" min="1" max="999"></label>
      <button type="submit"><?= e(t('cart.update')) ?></button>
      <button type="submit" name="remove" value="1" class="store-link-button"><?= e(t('cart.delete')) ?></button>
    </form>
    <strong class="cart-line-total"><?php if (!empty($item['price_available'])): ?><?= e(Storefront::money($item['line_total'])) ?><?php else: ?>—<?php endif; ?></strong>
  </article>
  <?php endforeach; ?>
</div>
<div class="cart-summary">
  <div class="cart-summary-line"><span><?= e(t('cart.summary.items')) ?></span><strong><?= e(Storefront::money($subtotal)) ?></strong></div>
  <div class="cart-summary-line"><span><?= e(t('cart.summary.delivery')) ?></span><strong><?php if ($deliveryCost === null): ?><?= e(t('common.delivery_pending')) ?><?php elseif ((float)$deliveryCost == 0.0): ?><?= e(t('common.free')) ?><?php else: ?><?= e(Storefront::money($deliveryCost)) ?><?php endif; ?></strong></div>
  <div class="cart-summary-line cart-grand-total"><span><?= e(($delivery['status'] ?? 'order') === 'preorder' ? t('cart.summary.preorder_total') : t('cart.summary.total')) ?>:</span><strong><?= e(Storefront::money($total)) ?></strong></div>
  <?php if (!empty($delivery['note'])): ?><p class="delivery-reference"><?= e(t('cart.summary.delivery_note_prefix')) ?> <?= e($delivery['note']) ?></p><?php endif; ?>
  <?php if (($delivery['status'] ?? 'order') === 'preorder'): ?><p class="preorder-note"><?= e(t('cart.summary.preorder_note')) ?></p><?php else: ?><p><?= e(t('cart.summary.confirm_note')) ?></p><?php endif; ?>
  <a class="store-button" href="<?= e(storeUrl('/store/checkout', ['price_type' => $priceType])) ?>"><?= e(($delivery['status'] ?? 'order') === 'preorder' ? t('cart.summary.preorder_button') : t('cart.summary.order_button')) ?></a>
  <form method="post" action="<?= e(storeUrl('/store/cart/clear')) ?>"><?= storeCsrfField() ?><button class="store-link-button" type="submit"><?= e(t('cart.summary.clear')) ?></button></form>
</div>
<?php else: ?><div class="store-empty"><h2><?= e(t('cart.empty.title')) ?></h2><p><?= e(t('cart.empty.text')) ?></p><a class="store-button" href="<?= e(storeUrl('/store/')) ?>"><?= e(t('cart.empty.button')) ?></a></div><?php endif; ?>
