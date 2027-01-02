<section class="catalog-import-panel">
  <h2>Импорт каталога</h2>
  <p>Загрузите только товары и изображения. Заказы, корзина и настройки не изменяются.</p>
  <?php if ($result): ?><div class="form-note confirmation-note" role="status"><strong>Готово.</strong> Импортировано <?= (int)$result['imported'] ?> товаров: новых <?= (int)$result['created'] ?>, обновлено <?= (int)$result['updated'] ?>, изображений <?= (int)$result['images'] ?>. Всего на сайте <?= (int)$result['total_site_products'] ?>.</div><?php endif; ?>
  <?php if ($error): ?><div class="form-errors" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?php if ($bundled): ?>
  <form method="post" action="/admin/import" class="checkout-form catalog-import-form">
    <?= Security::adminCsrfField() ?><input type="hidden" name="source" value="bundled">
    <p>Готовый каталог уже находится внутри этого архива — товары и изображения.</p>
    <button class="store-button" type="submit">Импортировать каталог</button>
  </form>
  <?php else: ?><p>В этой копии сайта нет встроенного каталога. Выберите ZIP-файл импорта.</p><?php endif; ?>
  <form method="post" action="/admin/import" enctype="multipart/form-data" class="checkout-form catalog-import-form">
    <?= Security::adminCsrfField() ?><input type="hidden" name="source" value="upload">
    <label>ZIP-файл каталога<input type="file" name="file" accept=".zip,application/zip" <?= $bundled ? '' : 'required' ?>></label>
    <button class="store-button" type="submit">Загрузить и импортировать</button>
  </form>
  <p class="form-note">Перед импортом сделайте резервную копию базы. Повторный импорт тех же товаров обновляет их по артикулу, не создавая дубликаты.</p>
</section>
