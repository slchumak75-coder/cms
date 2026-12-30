<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Вход в админку — CMS</title>
  <link rel="stylesheet" href="/static/store.css?v=php-1">
</head>
<body class="admin-login-page">
<main class="admin-login-card">
  <span class="store-eyebrow">CMS · Управление</span>
  <h1>Вход в админку</h1>
  <p>Админка доступна из браузера с любого устройства.</p>
  <?php if ($error): ?><div class="form-errors" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?php if (!$configured): ?><div class="form-note">Сначала задайте CMS_ADMIN_PASSWORD_HASH или CMS_ADMIN_PASSWORD на хостинге.</div><?php endif; ?>
  <form method="post" action="/admin/login" class="checkout-form">
    <?= Security::csrfField() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <label>Пароль администратора<input type="password" name="password" autocomplete="current-password" required autofocus></label>
    <button class="store-button" type="submit" <?= $configured ? '' : 'disabled' ?>>Войти</button>
  </form>
  <a href="/store/">← Вернуться в магазин</a>
</main>
</body>
</html>
