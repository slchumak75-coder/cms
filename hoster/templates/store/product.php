<div class="product-detail">
  <a href="/store/">← Вернуться в каталог</a>
  <div class="product-detail-grid">
    <div class="product-detail-image">
      <?php if (safeUrl($product['image_url'])): ?><img src="<?= e(safeUrl($product['image_url'])) ?>" alt="<?= e($product['name']) ?>" referrerpolicy="no-referrer"><?php else: ?><span>Нет фото</span><?php endif; ?>
    </div>
    <div class="product-detail-info">
      <span class="store-eyebrow"><?= e($product['sku']) ?></span>
      <h1><?= e($product['name']) ?></h1>
      <p class="product-price"><?= $product['retail_price'] === null || $product['retail_price'] === '' ? 'Цена по запросу' : e(money($product['retail_price'])) ?></p>
      <p class="stock stock-<?= e($product['stock_state']) ?>"><?= e($product['stock_label']) ?></p>
      <?php if (!empty($product['short_description'])): ?><p><?= nl2br(e($product['short_description'])) ?></p><?php endif; ?>
      <p><strong>Доставка:</strong> <?= e(trim(($product['delivery_time'] ?? '') . ' · ' . ($product['delivery_cost'] ?? ''), ' ·')) ?: 'уточняется у менеджера' ?></p>
      <form method="post" action="/store/cart/add/<?= (int)$product['id'] ?>" class="product-add-form">
        <?= Security::csrfField() ?>
        <label>Количество<input type="number" name="quantity" min="1" max="999" value="1" <?= $product['stock_state'] === 'out_of_stock' ? 'disabled' : '' ?>></label>
        <button class="store-button" type="submit" <?= $product['stock_state'] === 'out_of_stock' ? 'disabled' : '' ?>><?= $product['stock_state'] === 'out_of_stock' ? 'Нет в наличии' : 'В корзину' ?></button>
      </form>
    </div>
  </div>
  <?php if (!empty($product['description']) || !empty($product['characteristics'])): ?><section class="product-description"><h2>Описание</h2><?= nl2br(e($product['description'] ?: $product['characteristics'])) ?></section><?php endif; ?>
</div>
