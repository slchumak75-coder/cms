<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#16324a">
  <title><?= e($pageTitle) ?></title>
  <link rel="stylesheet" href="/static/store.css?v=php-1">
  <script src="/static/store.js?v=php-1" defer></script>
</head>
<body>
<header class="store-header">
  <div class="store-header-inner">
    <a class="store-logo" href="/store/"><?= e($siteName ?? Config::get('app.name', 'СТРОЙМАРКЕТ')) ?></a>
    <nav class="store-nav" aria-label="Основная навигация">
      <a href="/store/">Каталог</a>
      <a href="/store/cart">Корзина <span class="cart-count"><?= (int)($cartCount ?? 0) ?></span></a>
      <a href="/admin/orders">Админка</a>
    </nav>
    <?php if (!empty($contactPhone)): ?><a class="store-phone" href="tel:<?= e(preg_replace('/[^+0-9]/', '', $contactPhone)) ?>"><?= e($contactPhone) ?></a><?php endif; ?>
  </div>
</header>
<main class="store-main"><?= $content ?></main>
<footer class="store-footer">
  <div class="store-footer-inner">
    <strong><?= e($siteName ?? Config::get('app.name', 'СТРОЙМАРКЕТ')) ?></strong>
    <nav aria-label="Информация">
      <a href="/store/info/about">О магазине</a>
      <a href="/store/info/delivery">Доставка</a>
      <a href="/store/info/payment">Оплата</a>
      <a href="/store/info/contacts">Контакты</a>
    </nav>
    <?php if (!empty($points)): ?><div class="footer-points"><?php foreach ($points as $point): ?><span><strong><?= e($point['name']) ?>:</strong> <?= e($point['address']) ?></span><?php endforeach; ?></div><?php endif; ?>
    <small>Заказы и контакты хранятся на хостинге. Ссылка на заказ отправляется менеджером вручную.</small>
  </div>
</footer>
</body>
</html>
