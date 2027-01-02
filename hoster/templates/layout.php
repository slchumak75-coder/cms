<?php
$documentTitle = ($pageTitle !== '' ? $pageTitle . ' — ' : '') . t('common.site_name');
$logoUrl = safeUrl(t('common.logo_url')) ?: '/static/store-logo.png';
$footerPoints = $footerPoints ?? ($points ?? []);
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#16324a">
  <title><?= e($documentTitle) ?></title>
  <link rel="stylesheet" href="/static/store.css?v=store-ui-73.4">
  <script src="/static/store.js?v=store-ui-70" defer></script>
</head>
<body>
  <?php if (t('common.demo_banner') !== ''): ?><div class="store-demo-banner"><?= e(t('common.demo_banner')) ?></div><?php endif; ?>
  <header class="store-header">
    <div class="store-header-inner">
      <a class="store-logo" href="<?= e(storeUrl('/store/')) ?>" aria-label="<?= e(t('common.logo_aria')) ?>">
        <img class="store-logo-image" src="<?= e($logoUrl) ?>" alt="<?= e(t('common.logo_alt')) ?>" width="368" height="55">
      </a>
      <div class="store-header-contact">
        <span><?= e(t('header.store_label')) ?></span>
        <small><?= e(t('header.store_schedule')) ?></small>
      </div>
      <a class="store-header-phone" href="tel:<?= e(t('header.phone_href')) ?>"><?= e(t('header.phone_display')) ?></a>
      <details class="store-header-contacts">
        <summary class="store-contacts-button"><?= e(t('header.contacts')) ?> <span class="store-contacts-chevron" aria-hidden="true">⌄</span></summary>
        <div class="store-header-contacts-menu">
          <div class="store-header-contact-points">
            <?php foreach ($footerPoints as $point): ?>
            <section class="store-header-contact-point">
              <strong><?= e(t('header.shop_label')) ?> <?= e($point['name']) ?></strong>
              <?php if (!empty($point['phone'])): ?><a href="tel:<?= e($point['phone_href']) ?>"><?= e($point['phone']) ?></a><?php endif; ?>
              <?php if (!empty($point['schedule'])): ?><span class="store-header-contact-hours store-header-contact-point-hours"><strong><?= e(t('header.hours_title')) ?>:</strong> <?= e($point['schedule']) ?></span><?php endif; ?>
              <span><?= e($point['address']) ?></span>
              <?php if (!empty($point['map_url'])): ?><a class="store-header-map-link" href="<?= e($point['map_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(t('header.map_link')) ?></a><?php endif; ?>
            </section>
            <?php endforeach; ?>
          </div>
          <section class="store-header-contact-point store-header-contact-manager">
            <strong><?= e(t('footer.contacts.manager_label')) ?></strong>
            <?php if (t('footer.contacts.manager_phone_display') !== ''): ?><a href="tel:<?= e(t('footer.contacts.manager_phone_href')) ?>"><?= e(t('footer.contacts.manager_phone_display')) ?></a><?php endif; ?>
            <?php if (t('footer.contacts.manager_hours') !== ''): ?><span class="store-header-contact-hours store-header-contact-point-hours"><strong><?= e(t('header.hours_title')) ?>:</strong> <?= e(t('footer.contacts.manager_hours')) ?></span><?php endif; ?>
          </section>
        </div>
      </details>
      <a class="store-cart-link" href="<?= e(storeUrl('/store/cart')) ?>"><?= e(t('header.cart')) ?> <span><?= (int)($cartCount ?? 0) ?></span></a>
    </div>
  </header>
  <main class="store-main <?= e($mainClass ?? '') ?>"><?= $content ?></main>
  <footer class="store-footer">
    <div class="store-footer-inner">
      <div class="store-footer-brand"><strong><?= e(t('common.site_name')) ?></strong></div>
      <div class="store-footer-sections">
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.about.title')) ?></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body"><p><?= e(t('footer.about.text')) ?></p><a href="<?= e(storeUrl('/store/info/about')) ?>"><?= e(t('footer.about.link')) ?></a></div>
        </details>
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.stores.title')) ?></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body">
            <?php foreach ($footerPoints as $point): ?><section class="store-footer-store"><h3><?= e(t('footer.stores.store_label')) ?> <?= e($point['name']) ?></h3><p><?= e($point['address']) ?></p><?php if (!empty($point['map_url'])): ?><a href="<?= e($point['map_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(t('footer.stores.map_link')) ?></a><?php endif; ?></section><?php endforeach; ?>
            <p><?= e(t('footer.stores.note')) ?></p>
          </div>
        </details>
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.requisites.title')) ?> <small><?= e(t('footer.requisites.subtitle')) ?></small></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body">
            <dl class="store-footer-requisites">
              <?php foreach (['organization_label' => 'organization', 'unp_label' => 'unp', 'okpo_label' => 'okpo', 'legal_address_label' => 'legal_address', 'postal_address_label' => 'postal_address', 'iban_label' => 'iban', 'bank_label' => 'bank', 'swift_label' => 'swift'] as $label => $field): ?><div><dt><?= e(t('footer.requisites.' . $label)) ?></dt><dd><?= e(t('footer.requisites.' . $field)) ?></dd></div><?php endforeach; ?>
            </dl>
            <div class="store-footer-legal-notes">
              <p><?= e(t('footer.requisites.phone_prefix')) ?> <a href="tel:<?= e(t('footer.requisites.phone_href')) ?>"><?= e(t('footer.requisites.phone_display')) ?></a> <?= e(t('footer.requisites.phone_suffix')) ?></p>
              <p><?= e(t('footer.requisites.consumer_prefix')) ?> <a href="tel:<?= e(t('footer.requisites.consumer_phone_href')) ?>"><?= e(t('footer.requisites.consumer_phone_display')) ?></a><?= e(t('footer.requisites.consumer_suffix')) ?></p>
            </div>
          </div>
        </details>
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.contacts.title')) ?></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body">
            <div class="store-footer-contact-list">
              <div class="store-footer-contact-item"><a href="tel:<?= e(t('footer.contacts.manager_phone_href')) ?>"><?= e(t('footer.contacts.manager_phone_display')) ?></a><small><?= e(t('footer.contacts.manager_label')) ?></small></div>
              <?php foreach ($footerPoints as $point): ?><div class="store-footer-contact-item"><?php if (!empty($point['phone'])): ?><a href="tel:<?= e($point['phone_href']) ?>"><?= e($point['phone']) ?></a><?php endif; ?><small><?= e(t('header.shop_label')) ?> <?= e($point['name']) ?></small></div><?php endforeach; ?>
            </div>
            <dl class="store-footer-contact-details">
              <div><dt><?= e(t('footer.contacts.hours_label')) ?></dt><dd><?= e(t('footer.contacts.hours')) ?></dd></div>
              <div><dt><?= e(t('footer.contacts.manager_hours_label')) ?></dt><dd><?= e(t('footer.contacts.manager_hours')) ?></dd></div>
              <div><dt><?= e(t('footer.contacts.stores_hours_label')) ?></dt><dd><?= e(t('footer.contacts.stores_hours')) ?></dd></div>
              <div><dt><?= e(t('footer.contacts.address_label')) ?></dt><dd><?php foreach ($footerPoints as $index => $point): ?><?= e(t('footer.contacts.store_address_label')) ?> <?= e($point['name']) ?>: <?= e($point['address']) ?>.<?= $index + 1 < count($footerPoints) ? ' ' : '' ?><?php endforeach; ?></dd></div>
            </dl>
            <div class="store-footer-map-links"><?php foreach ($footerPoints as $point): ?><?php if (!empty($point['map_url'])): ?><a href="<?= e($point['map_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(t('footer.contacts.map_link_prefix')) ?> <?= e($point['name']) ?> <?= e(t('footer.contacts.map_link_suffix')) ?></a><?php endif; ?><?php endforeach; ?></div>
          </div>
        </details>
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.sales.title')) ?></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body"><p><?= e(t('footer.sales.text')) ?></p><a href="<?= e(storeUrl('/store/info/terms')) ?>"><?= e(t('footer.sales.link')) ?></a></div>
        </details>
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.customers.title')) ?></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body"><nav class="store-footer-links" aria-label="<?= e(t('footer.customers.aria')) ?>"><a href="<?= e(storeUrl('/store/info/delivery')) ?>"><?= e(t('footer.customers.delivery')) ?></a><a href="<?= e(storeUrl('/store/info/payment')) ?>"><?= e(t('footer.customers.payment')) ?></a><a href="<?= e(storeUrl('/store/info/returns')) ?>"><?= e(t('footer.customers.returns')) ?></a><a href="<?= e(storeUrl('/store/info/about')) ?>"><?= e(t('footer.customers.about')) ?></a><a href="<?= e(storeUrl('/store/info/contacts')) ?>"><?= e(t('footer.customers.contacts')) ?></a></nav></div>
        </details>
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.returns.title')) ?></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body"><p><?= e(t('footer.returns.text')) ?></p><a href="<?= e(storeUrl('/store/info/returns')) ?>"><?= e(t('footer.returns.link')) ?></a></div>
        </details>
        <details class="store-footer-section">
          <summary><span><?= e(t('footer.privacy.title')) ?></span><span class="store-footer-chevron" aria-hidden="true">⌄</span></summary>
          <div class="store-footer-section-body"><p><?= e(t('footer.privacy.text')) ?></p><a href="<?= e(storeUrl('/store/info/privacy')) ?>"><?= e(t('footer.privacy.link')) ?></a></div>
        </details>
      </div>
      <div class="store-footer-bottom">
        <span><?= e(t('footer.bottom.copyright')) ?> <?= e(t('common.site_name')) ?></span>
        <nav aria-label="<?= e(t('footer.bottom.aria')) ?>"><a href="/admin/orders"><?= e(t('footer.bottom.orders')) ?></a><a href="/"><?= e(t('footer.bottom.admin')) ?></a></nav>
      </div>
    </div>
  </footer>
</body>
</html>
