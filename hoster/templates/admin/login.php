<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Вход в CMS</title>
  <link rel="stylesheet" href="/static/store.css?v=store-ui-32">
</head>
<body class="admin-orders-page">
  <main class="admin-orders-main admin-login-main">
    <section class="admin-order admin-login-card">
      <span class="store-eyebrow">CMS · Управление</span>
      <h1>Вход администратора</h1>
      <?php if ($error): ?><div class="form-errors" role="alert"><?= e($error) ?></div><?php endif; ?>
      <?php if (!$configured): ?><p class="admin-delivery-note">Для включения защиты задайте пароль администратора в переменной окружения <code>CMS_ADMIN_PASSWORD</code> или хэш в <code>CMS_ADMIN_PASSWORD_HASH</code>.</p><?php endif; ?>
      <form method="post" action="/admin/login" class="checkout-form">
        <?= Security::adminCsrfField() ?>
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <label>Пароль <input type="password" name="password" autocomplete="current-password" required autofocus></label>
        <button class="store-button" type="submit">Войти</button>
      </form>
      <p><a href="/store/">← Вернуться в магазин</a></p>
    </section>
  </main>
</body>
</html>
