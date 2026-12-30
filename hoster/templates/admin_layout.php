<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($pageTitle) ?> — CMS</title>
  <link rel="stylesheet" href="/static/store.css?v=php-1">
  <script src="/static/php-admin.js?v=php-1" defer></script>
</head>
<body class="admin-orders-page">
<header class="admin-orders-header">
  <div><span class="store-eyebrow">CMS · Управление</span><h1><?= e($pageTitle) ?></h1></div>
  <nav>
    <a href="/admin/orders">Заказы</a>
    <a href="/admin/catalog">Каталог</a>
    <a href="/store/">Открыть магазин</a>
    <form method="post" action="/admin/logout" class="admin-logout-form"><?= Security::csrfField() ?><button type="submit">Выйти</button></form>
  </nav>
</header>
<main class="admin-orders-main"><?= $content ?></main>
</body>
</html>
