<article class="info-page">
  <h1><?= e($title) ?></h1>
  <?php foreach ($paragraphs as $paragraph): ?><p><?= e($paragraph) ?></p><?php endforeach; ?>
  <?php if (!empty($priceExport)): ?><p><a class="store-button" href="/api/export?format=csv&amp;published=1"><?= e(t('info.price_export')) ?></a></p><?php endif; ?>
  <?php if ($points): ?><div class="pickup-points">
    <?php foreach ($points as $point): ?><section><h2><?= e($point['name']) ?></h2><p><?= e($point['address']) ?></p><p><?= e($point['schedule']) ?></p><?php if (!empty($point['map_embed_url'])): ?><iframe class="pickup-map" src="<?= e(safeUrl($point['map_embed_url'])) ?>" title="<?= e(t('info.map_title')) ?> <?= e($point['name']) ?>" loading="lazy" allowfullscreen></iframe><?php endif; ?><?php if (!empty($point['map_url'])): ?><a class="store-text-link" href="<?= e($point['map_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(t('header.map_link')) ?></a><?php endif; ?></section><?php endforeach; ?>
  </div><?php endif; ?>
  <a class="store-text-link" href="<?= e(storeUrl('/store/')) ?>"><?= e(t('info.back')) ?></a>
</article>
