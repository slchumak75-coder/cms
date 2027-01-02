<?php
$card = Storefront::present($product, $priceType ?? 'retail');
$imageUrl = safeUrl($card['image_url']);
$returnTo = $returnTo ?? '/store/';
$outOfStock = $card['stock_state'] === 'out_of_stock';
?>
<nav class="store-breadcrumbs"><a href="<?= e($returnTo) ?>"><?= e(t('product.breadcrumb')) ?></a><span> / </span><span><?= e($card['name']) ?></span></nav>
<article class="product-detail">
  <div class="product-detail-image">
    <?php if (!empty($card['is_new'])): ?><span class="product-new-badge"><?= e(t('catalog.product.new_badge')) ?></span><?php endif; ?>
    <?php if ($imageUrl !== ''): ?><a class="product-detail-image-zoom" href="<?= e($imageUrl) ?>" data-product-image-zoom aria-label="<?= e(t('product.image_zoom')) ?>" title="<?= e(t('product.image_zoom')) ?>"><img src="<?= e($imageUrl) ?>" alt="<?= e($card['name']) ?>" referrerpolicy="no-referrer"></a><?php else: ?><span><?= e(t('common.no_image')) ?></span><?php endif; ?>
  </div>
  <div class="product-detail-info">
    <span class="product-meta"><?= e((!empty($card['brand']) ? $card['brand'] : $card['supplier']) . ' · ' . t('cart.sku_prefix') . ' ' . $card['sku']) ?></span>
    <h1><?= e($card['name']) ?></h1>
    <div class="product-price large"><?php if ($card['display_price'] !== null): ?><?= e(Storefront::money($card['display_price'])) ?><?php if ($card['price_fallback']): ?><small class="product-price-note"><?= e(t('catalog.product.retail_note')) ?></small><?php endif; ?><?php else: ?><?= e(t('common.price_request')) ?><?php endif; ?></div>
    <p class="product-stock<?= $outOfStock ? ' product-stock-out' : '' ?>"><?= e($card['stock_text']) ?></p>
    <p class="product-delivery"><?= e(t('catalog.product.delivery_prefix')) ?> <?= $card['delivery_html'] ?></p>
    <?php if ($card['price_available'] || ($priceType ?? 'retail') === 'retail'): ?>
    <form class="add-to-cart-form" method="post" action="<?= e(storeUrl('/store/cart/add/' . (int)$card['id'], [], false)) ?>">
      <?= storeCsrfField() ?>
      <?php if (($priceType ?? 'retail') !== 'retail'): ?><input type="hidden" name="price_type" value="<?= e($priceType) ?>"><?php endif; ?>
      <label><?= e(t('product.quantity')) ?> <input type="number" name="quantity" value="<?= $outOfStock ? '' : '1' ?>" min="1" max="999" <?= $outOfStock ? 'disabled aria-disabled="true"' : '' ?>></label>
      <button class="store-button<?= $outOfStock ? ' store-button-disabled' : '' ?>" type="submit" <?= $outOfStock ? 'disabled aria-disabled="true"' : '' ?>><?= e(t('product.add')) ?></button>
      <a class="product-cart-link store-button" href="<?= e(storeUrl('/store/cart')) ?>"><?= e(t('product.cart_link')) ?></a>
    </form>
    <?php else: ?><p class="product-price-request"><?= e(t('product.price_request_note')) ?></p><?php endif; ?>
    <a class="product-back-catalog" href="<?= e($returnTo) ?>"><?= e(t('product.back_to_catalog')) ?></a>
  </div>
</article>
<?php if ($imageUrl !== ''): ?><dialog class="product-image-lightbox" data-product-image-lightbox aria-label="<?= e(t('product.image_zoom')) ?>" aria-modal="true"><button type="button" class="product-image-lightbox-close" data-product-image-close aria-label="<?= e(t('product.image_close')) ?>" title="<?= e(t('product.image_close')) ?>">×</button><img src="<?= e($imageUrl) ?>" alt="<?= e($card['name']) ?>" referrerpolicy="no-referrer"></dialog><?php endif; ?>
<section class="product-description">
  <h2><?= e(t('product.description')) ?></h2>
  <p><?= nl2br(e($card['description'] !== '' ? $card['description'] : t('product.details_fallback'))) ?></p>
  <?php if ($card['characteristics'] !== ''): ?><h2><?= e(t('product.characteristics')) ?></h2><p class="pre-line"><?= e($card['characteristics']) ?></p><?php endif; ?>
</section>
