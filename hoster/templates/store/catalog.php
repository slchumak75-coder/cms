<?php
$q = $query;
$priceType = $result['price_type'];
$selectedCategory = (string)($result['selected_category'] ?? '');
$selectedSubcategory = (string)($result['selected_subcategory'] ?? '');
$selectedBrand = (string)($result['selected_brand'] ?? '');
$selectedDelivery = (string)($result['selected_delivery'] ?? '');
$selectedStock = $result['selected_stock'] ?? [];
if (!is_array($selectedStock)) {
    $selectedStock = $selectedStock === '' ? [] : [$selectedStock];
}
$pageSize = (string)($result['page_size'] ?? '20');
$catalogQuery = array_filter($q, static fn($key) => !in_array($key, ['search', 'page', 'cart'], true), ARRAY_FILTER_USE_KEY);
if (array_key_exists('price_type', $catalogQuery)) { $catalogQuery['price_type'] = [$priceType]; }
$hiddenInputs = static function (array $except = []) use ($catalogQuery): void {
    foreach ($catalogQuery as $key => $value) {
        if (in_array($key, $except, true)) {
            continue;
        }
        foreach ((array)$value as $item) {
            echo '<input type="hidden" name="' . e($key) . '" value="' . e($item) . '">';
        }
    }
};
$sortOptions = [
    'shuffle' => t('catalog.sort.shuffle'),
    'newest' => t('catalog.sort.newest'),
    'price_asc' => t('catalog.sort.price_asc'),
    'price_desc' => t('catalog.sort.price_desc'),
    'name' => t('catalog.sort.name'),
];
$stockOptions = [
    'available' => t('catalog.stock.available'),
    'on_order' => t('catalog.stock.on_order'),
    'out' => t('catalog.stock.out'),
];
?>
<section class="store-hero">
  <div>
    <span class="store-eyebrow"><?= e(t('catalog.hero.eyebrow')) ?></span>
    <h1><?= e(t('catalog.hero.title')) ?></h1>
    <p><?= e(t('catalog.hero.text')) ?></p>
  </div>
  <form class="store-search" method="get" action="<?= e(storeUrl('/store/', [], false)) ?>" data-search-autocomplete data-search-endpoint="/api/search-suggestions" data-product-base="<?= e(storeProductUrl(0)) ?>">
    <?= $hiddenInputs() ?>
    <div class="store-search-field">
      <input type="search" name="search" value="<?= e($result['search'] ?? '') ?>" placeholder="<?= e(t('catalog.search.placeholder')) ?>" aria-label="<?= e(t('catalog.search.aria')) ?>" autocomplete="off" role="combobox" aria-autocomplete="list" aria-haspopup="listbox" aria-expanded="false" aria-controls="store-search-suggestions">
      <div class="store-search-suggestions" id="store-search-suggestions" role="listbox" aria-label="<?= e(t('catalog.search.suggestions_aria')) ?>" hidden></div>
    </div>
    <button type="submit"><?= e(t('catalog.search.button')) ?></button>
  </form>
</section>

<div class="store-section-heading">
  <h2><?= e($selectedSubcategory !== '' ? $selectedSubcategory : ($selectedCategory !== '' ? $selectedCategory : t('catalog.default_heading'))) ?></h2>
</div>

<?php if (!empty($filterErrors)): ?><div class="form-errors catalog-filter-errors" role="alert"><ul><?php foreach ($filterErrors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="catalog-layout">
  <aside class="catalog-sidebar" aria-label="<?= e(t('catalog.filters.aria')) ?>">
    <details class="catalog-category-dropdown">
      <summary><span><?= e(t('catalog.filters.category_dropdown')) ?></span><span class="catalog-dropdown-chevron" aria-hidden="true">⌄</span></summary>
      <div class="catalog-category-dropdown-menu">
        <a class="catalog-category-all" href="<?= e(storeUrl('/store/', [], false)) ?>"><?= e(t('catalog.filters.all_categories')) ?></a>
        <?php foreach ($catalogMenu ?? [] as $category): ?>
        <details class="catalog-category-group">
          <summary><span><?= e($category['name']) ?> <small><?= (int)$category['count'] ?></small></span><span class="catalog-dropdown-chevron" aria-hidden="true">⌄</span></summary>
          <div class="catalog-category-subcategories">
            <a href="<?= e(storeUrl('/store/', ['category' => $category['name']])) ?>"><?= e(t('catalog.filters.all_category_products')) ?></a>
            <?php foreach ($category['subcategories'] as $subcategory): ?><a href="<?= e(storeUrl('/store/', ['category' => $category['name'], 'subcategory' => $subcategory['name']])) ?>"><span><?= e($subcategory['name']) ?></span><small><?= (int)$subcategory['count'] ?></small></a><?php endforeach; ?>
          </div>
        </details>
        <?php endforeach; ?>
      </div>
    </details>
    <form class="catalog-filter-form" method="get" action="<?= e(storeUrl('/store/', [], false)) ?>" data-auto-submit>
      <input type="hidden" name="search" value="<?= e($result['search'] ?? '') ?>">
      <input type="hidden" name="page_size" value="<?= e($pageSize) ?>">
      <input type="hidden" name="page" value="1">
      <input type="hidden" name="sort" value="<?= e($result['sort'] ?? 'shuffle') ?>">
      <div class="catalog-filter-heading"><h2><?= e(t('catalog.filters.title_line1')) ?> <?= e(t('catalog.filters.title_line2')) ?></h2><a class="catalog-filter-reset" href="<?= e(storeUrl('/store/', [], false)) ?>" aria-label="<?= e(t('catalog.filters.reset')) ?>"><span aria-hidden="true">×</span></a></div>
      <?php if ($priceType !== 'retail'): ?><input type="hidden" name="price_type" value="<?= e($priceType) ?>"><?php endif; ?>
      <?php if ($selectedCategory !== ''): ?><input type="hidden" name="category" value="<?= e($selectedCategory) ?>"><?php endif; ?>
      <?php if ($selectedSubcategory !== ''): ?><input type="hidden" name="subcategory" value="<?= e($selectedSubcategory) ?>"><?php endif; ?>
      <?php if ($result['selected_supplier'] ?? ''): ?><input type="hidden" name="supplier" value="<?= e($result['selected_supplier']) ?>"><?php endif; ?>
      <details class="catalog-filter-group" <?= ($result['price_min_raw'] ?? '') !== '' || ($result['price_max_raw'] ?? '') !== '' ? 'open' : '' ?>>
        <summary><?= e(t('catalog.filters.price')) ?></summary>
        <div class="catalog-filter-group-body"><div class="catalog-price-inputs"><label><?= e(t('catalog.filters.from')) ?><input type="number" name="price_min" value="<?= e($result['price_min_raw'] ?? '') ?>" min="0" step="0.01" placeholder="0"></label><label><?= e(t('catalog.filters.to')) ?><input type="number" name="price_max" value="<?= e($result['price_max_raw'] ?? '') ?>" min="0" step="0.01" placeholder="<?= e(t('catalog.filters.max_placeholder')) ?>"></label></div></div>
      </details>
      <details class="catalog-filter-group" <?= $selectedStock ? 'open' : '' ?>>
        <summary><?= e(t('catalog.filters.availability')) ?></summary>
        <div class="catalog-filter-group-body catalog-stock-options">
          <?php foreach ($stockOptions as $value => $label): ?><label><input type="checkbox" name="stock" value="<?= e($value) ?>" <?= in_array($value, $selectedStock, true) ? 'checked' : '' ?>><span><?= e($label) ?></span></label><?php endforeach; ?>
        </div>
      </details>
      <details class="catalog-filter-group" <?= $selectedBrand !== '' ? 'open' : '' ?>>
        <summary><?= e(t('catalog.filters.brand')) ?></summary>
        <div class="catalog-filter-group-body catalog-option-list">
          <label class="catalog-option"><input type="radio" name="brand" value="" <?= $selectedBrand === '' ? 'checked' : '' ?>><span><?= e(t('catalog.filters.all_brands')) ?></span></label>
          <?php foreach ($facets['brands'] ?? [] as $brand): ?><label class="catalog-option"><input type="radio" name="brand" value="<?= e($brand['name']) ?>" <?= $selectedBrand === $brand['name'] ? 'checked' : '' ?>><span><?= e($brand['name']) ?> (<?= (int)$brand['count'] ?>)</span></label><?php endforeach; ?>
        </div>
      </details>
      <details class="catalog-filter-group" <?= $selectedDelivery !== '' ? 'open' : '' ?>>
        <summary><?= e(t('catalog.filters.delivery')) ?></summary>
        <div class="catalog-filter-group-body catalog-option-list">
          <label class="catalog-option"><input type="radio" name="delivery" value="" <?= $selectedDelivery === '' ? 'checked' : '' ?>><span><?= e(t('catalog.filters.all_delivery')) ?></span></label>
          <?php foreach ($deliveryOptions ?? [] as $option): ?><label class="catalog-option"><input type="radio" name="delivery" value="<?= e($option['value']) ?>" <?= $selectedDelivery === $option['value'] ? 'checked' : '' ?>><span><?= e($option['name']) ?></span></label><?php endforeach; ?>
        </div>
      </details>
      <details class="catalog-filter-group" <?= !empty($result['is_new']) ? 'open' : '' ?>>
        <summary><?= e(t('catalog.filters.new_only')) ?></summary>
        <div class="catalog-filter-group-body catalog-new-options"><label><input type="radio" name="is_new" value="1" <?= !empty($result['is_new']) ? 'checked' : '' ?>><span><?= e(t('catalog.filters.new_only')) ?></span></label><label><input type="radio" name="is_new" value="" <?= empty($result['is_new']) ? 'checked' : '' ?>><span><?= e(t('catalog.filters.all_products')) ?></span></label></div>
      </details>
    </form>
  </aside>

  <section class="catalog-results" aria-label="<?= e(t('catalog.results.aria')) ?>">
    <div class="catalog-results-meta">
      <span><?= e(t('catalog.results.label')) ?></span>
      <form class="catalog-page-size-form" method="get" action="<?= e(storeUrl('/store/', [], false)) ?>" data-auto-submit>
        <input type="hidden" name="cart" value="<?= e(storeCartToken()) ?>">
        <input type="hidden" name="search" value="<?= e($result['search'] ?? '') ?>">
        <input type="hidden" name="page" value="1">
        <?php $hiddenInputs(['page_size', 'sort']); ?>
        <label class="catalog-results-sort"><span><?= e(t('catalog.filters.sort')) ?></span><select name="sort"><?php $currentSort = $result['sort'] ?? 'shuffle'; foreach ($sortOptions as $value => $label): ?><option value="<?= e($value) ?>" <?= $currentSort === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
        <label for="catalog-page-size"><?= e(t('catalog.results.show')) ?></label>
        <select id="catalog-page-size" name="page_size"><?php foreach (['20' => '20', '100' => '100', 'all' => t('catalog.page_size.all')] as $value => $label): ?><option value="<?= e($value) ?>" <?= (string)$value === $pageSize ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
      </form>
    </div>
    <?php if ($result['products']): ?>
    <div class="product-grid catalog-product-grid">
      <?php foreach ($result['products'] as $product): $card = Storefront::present($product, $priceType); $imageUrl = safeUrl($card['image_url']); ?>
      <article class="product-card">
        <a class="product-image" id="product-<?= (int)$card['id'] ?>" href="<?= e(storeProductUrl((int)$card['id'])) ?>">
          <?php if (!empty($card['is_new'])): ?><span class="product-new-badge"><?= e(t('catalog.product.new_badge')) ?></span><?php endif; ?>
          <?php if ($imageUrl !== ''): ?><img src="<?= e($imageUrl) ?>" alt="<?= e($card['card_name']) ?>" loading="lazy" referrerpolicy="no-referrer"><?php else: ?><span><?= e(t('common.no_image')) ?></span><?php endif; ?>
        </a>
        <div class="product-card-body">
          <?php if (!empty($card['brand']) || !empty($card['supplier'])): ?><span class="product-meta"><?= e(!empty($card['brand']) ? $card['brand'] : $card['supplier']) ?></span><?php endif; ?>
          <a class="product-name" href="<?= e(storeProductUrl((int)$card['id'])) ?>"><?= e($card['card_name']) ?></a>
          <div class="product-price"><?php if ($card['display_price'] !== null): ?><?= e(Storefront::money($card['display_price'])) ?><?php if ($card['price_fallback']): ?><small class="product-price-note"><?= e(t('catalog.product.retail_note')) ?></small><?php endif; ?><?php else: ?><?= e(t('catalog.product.price_request')) ?><?php endif; ?></div>
          <p class="product-stock<?= $card['stock_state'] === 'out_of_stock' ? ' product-stock-out' : '' ?>"><?= e($card['stock_text']) ?></p>
          <p class="product-delivery"><?= e(t('catalog.product.delivery_prefix')) ?> <?= $card['delivery_html'] ?></p>
          <?php if ($card['price_available'] || $priceType === 'retail'): ?><form method="post" action="<?= e(storeUrl('/store/cart/add/' . (int)$card['id'], [], false)) ?>"><?= storeCsrfField() ?><input type="hidden" name="quantity" value="<?= $card['stock_state'] !== 'out_of_stock' ? '1' : '' ?>" <?= $card['stock_state'] === 'out_of_stock' ? 'disabled' : '' ?>><?php if ($priceType !== 'retail'): ?><input type="hidden" name="price_type" value="<?= e($priceType) ?>"><?php endif; ?><button class="store-button<?= $card['stock_state'] === 'out_of_stock' ? ' store-button-disabled' : '' ?>" type="submit" <?= $card['stock_state'] === 'out_of_stock' ? 'disabled aria-disabled="true"' : '' ?>><?= e(t('catalog.product.add_to_cart')) ?></button></form><?php else: ?><span class="product-price-request"><?= e(t('catalog.product.price_request_button')) ?></span><?php endif; ?>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php else: ?><div class="store-empty"><h2><?= e(t('catalog.empty.title')) ?></h2><p><?= e(t('catalog.empty.text')) ?></p><a class="store-button" href="<?= e(storeUrl('/store/', [], false)) ?>"><?= e(t('catalog.empty.button')) ?></a></div><?php endif; ?>
    <?php if ($result['pages'] > 1): ?><nav class="store-pagination" aria-label="<?= e(t('catalog.pagination.aria')) ?>"><?php if ($result['page'] > 1): ?><a href="<?= e(storeCatalogUrl($q, $result['page'] - 1)) ?>"><?= e(t('catalog.pagination.back')) ?></a><?php endif; ?><span><?= e(t('catalog.pagination.page')) ?> <?= (int)$result['page'] ?> <?= e(t('catalog.pagination.of')) ?> <?= (int)$result['pages'] ?></span><?php if ($result['page'] < $result['pages']): ?><a href="<?= e(storeCatalogUrl($q, $result['page'] + 1)) ?>"><?= e(t('catalog.pagination.forward')) ?></a><?php endif; ?></nav><?php endif; ?>
  </section>
</div>
