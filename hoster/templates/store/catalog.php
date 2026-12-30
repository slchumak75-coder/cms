<section class="store-section-heading">
  <div><span class="store-eyebrow">Магазин строительных материалов</span><h1>Каталог товаров</h1></div>
  <span>Найдено: <strong><?= (int)$result['total'] ?></strong></span>
</section>
<form class="store-filters" method="get" action="/store/">
  <label>Поиск<input type="search" name="search" value="<?= e($query['search'] ?? '') ?>" placeholder="Название или артикул"></label>
  <label>Цена от<input type="number" name="price_min" min="0" step="0.01" value="<?= e($query['price_min'] ?? '') ?>"></label>
  <label>Цена до<input type="number" name="price_max" min="0" step="0.01" value="<?= e($query['price_max'] ?? '') ?>"></label>
  <label>Наличие<select name="stock">
    <option value="">Все</option>
    <?php foreach (['available' => 'В наличии', 'on_order' => 'Под заказ', 'out' => 'Нет в наличии'] as $value => $label): ?><option value="<?= e($value) ?>" <?= ($query['stock'] ?? '') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
  </select></label>
  <label>Сортировка<select name="sort">
    <?php foreach (['shuffle' => 'Перемешать', 'newest' => 'Сначала новые', 'price_asc' => 'Сначала дешевле', 'price_desc' => 'Сначала дороже', 'name' => 'По названию'] as $value => $label): ?><option value="<?= e($value) ?>" <?= ($query['sort'] ?? 'shuffle') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
  </select></label>
  <label>На странице<select name="page_size">
    <?php foreach (['20' => '20', '100' => '100', 'all' => 'Все'] as $value => $label): ?><option value="<?= e($value) ?>" <?= (string)($query['page_size'] ?? '20') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
  </select></label>
  <?php if (!empty($query['price_type']) && $query['price_type'] !== 'retail'): ?><input type="hidden" name="price_type" value="<?= e($query['price_type']) ?>"><?php endif; ?>
  <button class="store-button" type="submit">Показать</button>
  <a class="store-reset" href="/store/">Сбросить</a>
</form>
<?php if (!empty($facets['categories'])): ?><div class="category-chips"><a href="/store/">Все категории</a><?php foreach (array_slice($facets['categories'], 0, 12) as $category): ?><a href="<?= e(url('/store/', ['category' => $category['name']])) ?>"><?= e($category['name']) ?> (<?= (int)$category['count'] ?>)</a><?php endforeach; ?></div><?php endif; ?>
<?php if (!$result['products']): ?><div class="store-empty"><h2>Товары не найдены</h2><p>Измените запрос или сбросьте фильтры.</p></div><?php else: ?>
<div class="product-grid">
  <?php foreach ($result['products'] as $product): $price = $product[$result['price_type'] === 'wholesale' ? 'wholesale_price' : ($result['price_type'] === 'recommended' ? 'recommended_price' : 'retail_price')] ?? $product['retail_price']; ?>
  <article class="product-card">
    <a class="product-image" href="/store/product/<?= (int)$product['id'] ?>">
      <?php if (safeUrl($product['image_url'])): ?><img src="<?= e(safeUrl($product['image_url'])) ?>" alt="<?= e($product['name']) ?>" loading="lazy" referrerpolicy="no-referrer"><?php else: ?><span>Нет фото</span><?php endif; ?>
      <?php if (!empty($product['is_new'])): ?><b class="new-badge">Новинка</b><?php endif; ?>
    </a>
    <div class="product-card-body">
      <a href="/store/product/<?= (int)$product['id'] ?>"><h2><?= e($product['name']) ?></h2></a>
      <small><?= e($product['sku']) ?></small>
      <p class="product-price"><?= $price === null || $price === '' ? 'Цена по запросу' : e(money($price)) ?></p>
      <p class="stock stock-<?= e($product['stock_state']) ?>"><?= e($product['stock_label']) ?></p>
      <form method="post" action="/store/cart/add/<?= (int)$product['id'] ?>">
        <?= Security::csrfField() ?><input type="hidden" name="price_type" value="<?= e($result['price_type']) ?>">
        <button class="store-button" type="submit" <?= $product['stock_state'] === 'out_of_stock' ? 'disabled' : '' ?>><?= $product['stock_state'] === 'out_of_stock' ? 'Нет в наличии' : 'В корзину' ?></button>
      </form>
    </div>
  </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($result['pages'] > 1): ?><nav class="pagination" aria-label="Страницы"><?php for ($page = 1; $page <= $result['pages']; $page++): ?><a class="<?= $page === $result['page'] ? 'active' : '' ?>" href="<?= e(url('/store/', array_merge($query, ['page' => $page]))) ?>"><?= $page ?></a><?php endfor; ?></nav><?php endif; ?>
