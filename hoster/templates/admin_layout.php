<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($pageTitle) ?> — CMS</title>
  <link rel="stylesheet" href="/static/admin.css?v=php-6">
  <script src="/static/php-admin.js?v=php-2" defer></script>
</head>
<body class="admin-orders-page">
<header class="admin-orders-header">
  <div><span class="store-eyebrow">CMS · Управление</span><h1><?= e($pageTitle) ?></h1></div>
  <nav>
    <a href="/admin/orders">Заказы</a>
    <a href="/admin/catalog">Каталог</a>
    <a href="/admin/import">Импорт каталога</a>
    <a href="/store/">Открыть магазин</a>
    <form method="post" action="/admin/logout" class="admin-logout-form"><?= Security::adminCsrfField() ?><button type="submit">Выйти</button></form>
  </nav>
</header>
<main class="admin-orders-main"><?= $content ?></main>
</body>
</html>
