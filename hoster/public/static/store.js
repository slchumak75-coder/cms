(() => {
  'use strict';
  // The store works without JavaScript. This small enhancement keeps external
  // product images from breaking the card layout when a host blocks them.
  document.querySelectorAll('.product-image img, .product-detail-image img').forEach((image) => {
    image.addEventListener('error', () => {
      image.style.display = 'none';
      const fallback = document.createElement('span');
      fallback.textContent = 'Нет фото';
      image.parentElement.appendChild(fallback);
    }, { once: true });
  });
})();
