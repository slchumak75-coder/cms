<section class="store-section-heading"><div><span class="store-eyebrow">Ваш выбор</span><h1>Корзина</h1></div><a href="/store/">Продолжить покупки</a></section>
<?php if (!$items): ?><div class="store-empty"><h2>Корзина пуста</h2><p>Выберите товары в каталоге.</p><a class="store-button" href="/store/">Перейти в каталог</a></div><?php else: ?>
<div class="cart-layout">
  <div class="cart-items">
    <?php foreach ($items as $item): ?><article class="cart-item">
      <div><a href="/store/product/<?= (int)$item['id'] ?>"><strong><?= e($item['name']) ?></strong></a><small><?= e($item['sku']) ?></small></div>
      <form method="post" action="/store/cart/change/<?= (int)$item['id'] ?>" class="cart-quantity-form"><?= Security::csrfField() ?><input type="hidden" name="price_type" value="<?= e($priceType) ?>"><label>Количество <input type="number" name="quantity" min="0" max="999" value="<?= (int)$item['quantity'] ?>"></label><button type="submit">Обновить</button></form>
      <strong><?= $item['price_available'] ? e(money($item['line_total'])) : '—' ?></strong>
    </article><?php endforeach; ?>
    <form method="post" action="/store/cart/clear"><?= Security::csrfField() ?><button class="store-link-button" type="submit">Очистить корзину</button></form>
  </div>
  <aside class="order-summary">
    <h2>Итого</h2>
    <div class="summary-row"><span>Товары</span><strong><?= e(money($delivery['subtotal'])) ?></strong></div>
    <div class="summary-row"><span>Доставка</span><strong><?= $delivery['cost'] === null ? 'Согласуется' : ($delivery['cost'] == 0 ? 'Бесплатно' : e(money($delivery['cost']))) ?></strong></div>
    <div class="summary-total"><span><?= $delivery['status'] === 'preorder' ? 'Товары без доставки' : 'Итого' ?></span><strong><?= e(money($delivery['total'])) ?></strong></div>
    <?php if ($delivery['note']): ?><p class="delivery-reference"><?= e($delivery['note']) ?></p><?php endif; ?>
    <?php if ($delivery['status'] === 'preorder'): ?><p class="preorder-note">Это предзаказ. Менеджер согласует стоимость доставки.</p><?php endif; ?>
    <a class="store-button" href="/store/checkout?price_type=<?= e($priceType) ?>"><?= $delivery['status'] === 'preorder' ? 'Оформить предзаказ' : 'Оформить заказ' ?></a>
  </aside>
</div>
<?php endif; ?>
