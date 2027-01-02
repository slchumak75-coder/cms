<?php
$statusOptions = Shop::STATUSES;
$channelOptions = Shop::CHANNELS;
$nowMs = (int) floor(microtime(true) * 1000);
$parseOrderDate = static function ($value): ?int {
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable $error) {
        return null;
    }
};
$formatElapsed = static function (int $seconds): string {
    $seconds = max(0, $seconds);
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
};
$price = static fn($value): string => number_format((float) $value, 2, '.', '') . ' BYN';
$amountValue = static fn($value): string => $value === '' ? '' : json_encode((float) $value, JSON_PRESERVE_ZERO_FRACTION);
foreach ($orders as &$order) {
    $timestamp = $parseOrderDate($order['created_at'] ?? '');
    $order['created_at_ms'] = $timestamp === null ? '' : $timestamp * 1000;
    $order['elapsed_display'] = $timestamp === null ? '—' : $formatElapsed(intdiv(max(0, $nowMs - $timestamp * 1000), 1000));
}
unset($order);
$copyIcon = static function (): void {
    echo '<svg class="admin-copy-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="9" y="3" width="12" height="12" rx="2"></rect><path d="M15 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h4"></path></svg>';
};
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Заказы — CMS</title>
  <link rel="stylesheet" href="/static/store.css?v=store-ui-73.4">
  <script src="/static/orders.js?v=orders-5.3" defer></script>
</head>
<body class="admin-orders-page">
  <header class="admin-orders-header">
    <div><span class="store-eyebrow">CMS · Управление</span><h1>Заказы</h1></div>
    <nav>
      <a href="/">← Админ-панель</a>
      <a href="/store/">Открыть магазин</a>
      <form method="post" action="/admin/logout" class="admin-logout-form"><?= Security::adminCsrfField() ?><button type="submit">Выйти</button></form>
    </nav>
  </header>
  <main class="admin-orders-main">
    <div class="admin-orders-layout">
      <aside class="admin-orders-sidebar" aria-label="Статистика по статусам">
        <section class="admin-stats-panel">
          <?php foreach ($statusOptions as $status => $label): ?>
          <a href="<?= e(url('/admin/orders', $selectedStatus === $status ? [] : ['status' => $status])) ?>"
             class="admin-status-stat admin-status-<?= e($status) ?><?= $selectedStatus === $status ? ' active' : '' ?>"
             title="<?= $selectedStatus === $status ? 'Показать все заказы' : 'Показать заказы: ' . e($label) ?>"
             <?= $selectedStatus === $status ? 'aria-current="true"' : '' ?>>
            <span><?= e($label) ?></span>
            <strong><?= (int) $statistics[$status]['count'] ?> · <?= e($price($statistics[$status]['total'])) ?></strong>
          </a>
          <?php endforeach; ?>
        </section>
      </aside>
      <section class="admin-orders-list" aria-label="Заказы">
        <?php foreach ($orders as $order): $pending = !empty($order['delivery_pending']); ?>
        <article class="admin-order">
          <header>
            <div class="admin-order-header-identity">
              <h2><?= e($order['order_number']) ?></h2>
              <select name="status" form="order-status-form-<?= (int) $order['id'] ?>" class="admin-header-status" aria-label="Статус заказа">
                <?php foreach ($statusOptions as $value => $label): ?><option value="<?= e($value) ?>" <?= $order['status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="admin-order-header-meta">
              <span class="admin-order-date-status"><?= e(formatDate($order['created_at'])) ?> · <strong class="admin-order-type"><?= $order['order_type'] === 'preorder' ? 'Предзаказ' : 'Заказ' ?></strong></span>
              <span class="admin-order-elapsed" role="timer" aria-live="off" aria-label="Время с момента создания заказа" data-created-at-ms="<?= e($order['created_at_ms']) ?>" title="Время с момента создания заказа">
                <span class="admin-elapsed-label">прошло</span>
                <strong data-elapsed-value><?= e($order['elapsed_display']) ?></strong>
              </span>
            </div>
          </header>
          <div class="admin-order-grid">
            <section class="admin-order-customer">
              <div class="admin-customer-primary-row">
                <h3>Покупатель</h3>
                <p class="admin-customer-primary">
                  <span class="admin-customer-name" title="<?= e($order['customer_name']) ?>"><?= e($order['customer_name']) ?></span>
                  <span class="admin-contact-copy-line">
                    <?= e($order['customer_phone']) ?>
                    <?php if ($order['customer_phone']): ?><button type="button" class="admin-copy-button admin-copy-icon-button admin-contact-copy-button" data-copy-value="<?= e($order['customer_phone']) ?>" aria-label="Скопировать телефон" title="Скопировать телефон"><?php $copyIcon(); ?></button><?php endif; ?>
                  </span>
                </p>
              </div>
              <?php if (!empty($order['contact_channels'])): ?>
              <p class="admin-contact-channels">
                <strong>Каналы ссылки:</strong>
                <?php foreach ($channelOptions as $channel => $label): ?>
                  <?php if (in_array($channel, $order['contact_channels'], true)): ?>
                  <span class="admin-contact-channel">
                    <?= e($label) ?>
                    <?php if ($channel === 'email'): $emailContact = $order['contact_details']['email'] ?? ($order['customer_email'] ?? ''); ?>
                      <?php if ($emailContact !== ''): ?>
                      <span class="admin-contact-email"><?= e($emailContact) ?></span>
                      <button type="button" class="admin-copy-button admin-copy-icon-button admin-contact-copy-button" data-copy-value="<?= e($emailContact) ?>" aria-label="Скопировать email" title="Скопировать email"><?php $copyIcon(); ?></button>
                      <?php endif; ?>
                    <?php endif; ?>
                  </span>
                  <?php endif; ?>
                <?php endforeach; ?>
              </p>
              <?php endif; ?>
              <div class="admin-customer-row-payment"><p><strong>Способ оплаты:</strong> <?= e($order['payment_method_label']) ?></p></div>
              <p class="admin-order-pickup"><strong><?= e($order['pickup_name']) ?></strong><span><?= e($order['pickup_address']) ?></span></p>
              <?php if (!empty($order['confirmed_at'])): ?><p class="admin-order-confirmed"><strong>Подтверждён:</strong> <?= e(formatDate($order['confirmed_at'])) ?><br><?= e($order['confirmed_pickup_name']) ?><br><?= e($order['confirmed_pickup_address']) ?></p><?php endif; ?>
            </section>
            <section class="admin-order-management">
              <div class="admin-order-link">
                <div class="admin-order-link-row">
                  <h3>Ссылка покупателя</h3>
                  <?php if (!$pending): ?>
                  <input id="order-link-<?= (int) $order['id'] ?>" type="text" readonly value="<?= e($order['link_url']) ?>" onclick="this.select()" aria-label="Ссылка покупателя">
                  <button type="button" class="admin-copy-button admin-copy-icon-button" data-copy-target="order-link-<?= (int) $order['id'] ?>" aria-label="Скопировать ссылку" title="Скопировать ссылку"><?php $copyIcon(); ?></button>
                  <?php endif; ?>
                </div>
                <?php if ($pending): ?><p class="admin-delivery-note">Ссылка станет доступна после согласования стоимости доставки.</p><?php endif; ?>
              </div>
              <div class="admin-order-link-sent-row">
                <?php if (!$pending): ?>
                <form method="post" action="/admin/orders/<?= (int) $order['id'] ?>/send-link" class="order-link-form">
                  <?= Security::adminCsrfField() ?><input type="hidden" name="action" value="mark_sent"><button type="submit">Отправлена вручную</button>
                </form>
                <?php endif; ?>
                <?php if (!empty($order['link_sent_at'])): ?><p class="admin-delivery-note admin-link-sent">Отправлена: <?= e(formatDate($order['link_sent_at'])) ?></p><?php endif; ?>
              </div>
              <div class="admin-order-totals">
                <?php $deliveryIsFree = $order['delivery_cost'] !== null && (float) $order['delivery_cost'] == 0.0; $deliveryAmount = $order['delivery_cost'] !== null && (float) $order['delivery_cost'] > 0 ? $order['delivery_cost'] : ''; ?>
                <form id="order-status-form-<?= (int) $order['id'] ?>" method="post" action="/admin/orders/<?= (int) $order['id'] ?>/status" class="order-status-form admin-delivery-choice" data-delivery-choice hidden>
                  <?= Security::adminCsrfField() ?>
                  <div class="admin-delivery-input" hidden>
                    <strong>Доставка:</strong>
                    <span class="admin-delivery-control<?= $deliveryIsFree ? '' : ' is-amount' ?>">
                      <select data-delivery-mode aria-label="Тип доставки">
                        <option value="free" <?= $deliveryIsFree ? 'selected' : '' ?>>Бесплатно</option>
                        <option value="amount" <?= !$deliveryIsFree ? 'selected' : '' ?>>Сумма</option>
                      </select>
                      <input type="number" name="delivery_cost" min="0" step="0.01" value="<?= $deliveryIsFree ? '0' : ($deliveryAmount !== '' ? number_format((float) $deliveryAmount, 2, '.', '') : '') ?>" placeholder="сумма, BYN" aria-label="Сумма доставки, BYN" data-delivery-amount data-amount-value="<?= e($amountValue($deliveryAmount)) ?>" <?= $deliveryIsFree ? 'hidden readonly' : '' ?>>
                    </span>
                  </div>
                  <span class="admin-delivery-save-status" data-delivery-save-status role="status" aria-live="polite"></span>
                </form>
                <div class="admin-order-delivery-total" data-order-delivery-total title="Сумма доставки по всем позициям"><strong>Доставка:</strong> <?php if ($order['delivery_cost'] === null): ?>согласуется с менеджером<?php elseif ((float) $order['delivery_cost'] == 0.0): ?><strong>Бесплатно</strong><?php else: ?><strong><?= e($price($order['delivery_cost'])) ?></strong><?php endif; ?></div>
                <div class="admin-order-grand-total"><strong>Итого:</strong> <strong><?= e($price($order['total'])) ?></strong></div>
              </div>
            </section>
          </div>
          <?php if (!empty($order['comment'])): ?><p class="admin-order-comment"><strong>Комментарий:</strong> <?= e($order['comment']) ?></p><?php endif; ?>
          <ul class="admin-order-items">
            <?php foreach ($order['items'] as $item): $itemFree = $item['delivery_amount'] !== null && (float) $item['delivery_amount'] == 0.0; $itemAmount = $item['delivery_amount'] !== null && (float) $item['delivery_amount'] > 0 ? $item['delivery_amount'] : ''; ?>
            <li class="admin-order-item">
              <?php if (!empty($item['image_url'])): ?>
              <a class="admin-order-item-image admin-order-item-image-zoom" href="<?= e($item['image_url']) ?>" target="_blank" rel="noopener" data-admin-order-image-zoom aria-label="Увеличить изображение <?= e($item['name']) ?>" title="Увеличить изображение"><img src="<?= e($item['image_url']) ?>" alt="<?= e($item['name']) ?>" loading="lazy" referrerpolicy="no-referrer"></a>
              <?php else: ?><span class="admin-order-item-image admin-order-item-image-empty" aria-label="Изображение отсутствует">Нет фото</span><?php endif; ?>
              <?php if (!empty($item['sku'])): ?>
              <div class="admin-order-item-identity">
                <div class="admin-order-item-sku-line"><span class="admin-order-item-sku"><?= e($item['sku']) ?></span><button type="button" class="admin-copy-button admin-copy-icon-button" data-copy-value="<?= e($item['sku']) ?>" aria-label="Скопировать артикул <?= e($item['sku']) ?>" title="Скопировать артикул"><?php $copyIcon(); ?></button></div>
                <span class="admin-order-item-importer">Импортёр: <?= e($item['importer'] ?: 'не указан') ?></span>
              </div>
              <?php endif; ?>
              <span class="admin-order-item-name"><?= e($item['name']) ?></span>
              <div class="admin-order-item-calc">
                <span class="admin-order-item-calc-line">· <?= (int) $item['quantity'] ?> × <?= e($price($item['unit_price'])) ?> = <strong class="admin-order-item-total"><?= e($price($item['line_total'])) ?></strong></span>
                <?php if ($itemFree): ?>
                <span class="admin-order-item-delivery-cost admin-item-delivery-free">Доставка: <strong>Бесплатно</strong></span>
                <?php else: ?>
                <form id="order-item-delivery-form-<?= (int) $order['id'] ?>-<?= (int) $item['id'] ?>" method="post" action="/admin/orders/<?= (int) $order['id'] ?>/status" class="admin-delivery-choice admin-item-delivery-choice" data-delivery-choice>
                  <?= Security::adminCsrfField() ?><input type="hidden" name="delivery_mode[<?= (int) $item['id'] ?>]" value="amount" data-delivery-mode>
                  <span class="admin-item-delivery-label">Доставка:</span>
                  <span class="admin-delivery-control is-amount"><input type="number" name="delivery_cost[<?= (int) $item['id'] ?>]" min="0" step="0.01" value="<?= $itemAmount !== '' ? number_format((float) $itemAmount, 2, '.', '') : '' ?>" placeholder="сумма, BYN" aria-label="Сумма доставки для <?= e($item['name']) ?>, BYN" data-delivery-amount data-amount-value="<?= e($amountValue($itemAmount)) ?>"></span>
                  <span class="admin-delivery-save-status" data-delivery-save-status role="status" aria-live="polite"></span>
                </form>
                <?php endif; ?>
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
        </article>
        <?php endforeach; ?>
        <?php if (!$orders): ?>
        <div class="store-empty">
          <?php if ($selectedStatus): ?><h2>Заказов с этим статусом нет</h2><p><a href="/admin/orders">Показать все заказы</a></p><?php else: ?><h2>Заказов пока нет</h2><p>Оформите заказ через локальную витрину <a href="/store/">/store/</a>.</p><?php endif; ?>
        </div>
        <?php endif; ?>
      </section>
    </div>
  </main>
  <dialog class="product-image-lightbox admin-order-image-lightbox" data-admin-order-image-lightbox aria-label="Увеличенное изображение товара" aria-modal="true">
    <button type="button" class="product-image-lightbox-close" data-admin-order-image-close aria-label="Закрыть увеличенное изображение" title="Закрыть увеличенное изображение">×</button>
    <img data-admin-order-image-lightbox-image alt="" referrerpolicy="no-referrer">
  </dialog>
  <script>
  document.querySelectorAll('[data-copy-target], [data-copy-value]').forEach((button) => {
    const defaultTitle = button.title;
    let resetTimer = null;

    const legacyCopy = (value, input) => {
      if (typeof document.execCommand !== 'function') return false;
      const target = input || document.createElement('textarea');
      if (!input) {
        target.value = value;
        target.setAttribute('readonly', '');
        target.style.position = 'fixed';
        target.style.opacity = '0';
        document.body.appendChild(target);
      }
      target.select();
      let copied = false;
      try {
        copied = document.execCommand('copy');
      } catch (error) {
        copied = false;
      } finally {
        if (!input) target.remove();
      }
      return copied;
    };

    button.addEventListener('click', async () => {
      const input = button.dataset.copyTarget
        ? document.getElementById(button.dataset.copyTarget)
        : null;
      const value = input ? input.value : (button.dataset.copyValue || '');
      if (!value) return;

      if (resetTimer !== null) {
        clearTimeout(resetTimer);
        resetTimer = null;
      }
      button.classList.remove('copied');

      let copied = false;
      try {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
          await navigator.clipboard.writeText(value);
          copied = true;
        }
      } catch (error) {
        // Retry the selection fallback on every click, including repeat copies.
      }
      if (!copied) copied = legacyCopy(value, input);
      button.focus();

      button.classList.toggle('copied', copied);
      button.title = copied ? 'Скопировано' : 'Не удалось скопировать';
      resetTimer = setTimeout(() => {
        button.classList.remove('copied');
        button.title = defaultTitle;
        resetTimer = null;
      }, copied ? 1200 : 1800);
    });
  });
  </script>
</body>
</html>
