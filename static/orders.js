(() => {
  'use strict';

  function formatElapsed(totalSeconds) {
    const seconds = Math.max(0, Math.floor(totalSeconds));
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remainingSeconds = seconds % 60;
    const pad = value => String(value).padStart(2, '0');
    return `${pad(hours)}:${pad(minutes)}:${pad(remainingSeconds)}`;
  }

  function initOrderTimers() {
    const timers = Array.from(document.querySelectorAll('[data-created-at-ms]'));
    if (!timers.length) return;

    const update = () => {
      const now = Date.now();
      timers.forEach(timer => {
        const value = timer.querySelector('[data-elapsed-value]');
        if (!value) return;
        const createdAtMs = Number(timer.dataset.createdAtMs);
        if (!Number.isFinite(createdAtMs) || createdAtMs <= 0) {
          value.textContent = '—';
          return;
        }
        const elapsedSeconds = Math.max(0, Math.floor((now - createdAtMs) / 1000));
        value.textContent = formatElapsed(elapsedSeconds);
      });
    };

    update();
    window.setInterval(update, 1000);
  }

  function initOrderImageZoom() {
    const dialog = document.querySelector('[data-admin-order-image-lightbox]');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const image = dialog.querySelector('[data-admin-order-image-lightbox-image]');
    const closeButton = dialog.querySelector('[data-admin-order-image-close]');
    const close = () => {
      if (dialog.open) dialog.close();
    };

    document.querySelectorAll('[data-admin-order-image-zoom]').forEach(link => {
      link.addEventListener('click', event => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const thumbnail = link.querySelector('img');
        if (image && thumbnail) {
          image.src = link.href;
          image.alt = thumbnail.alt;
        }
        if (!dialog.open) dialog.showModal();
      });
    });

    if (closeButton) closeButton.addEventListener('click', close);
    dialog.addEventListener('click', event => {
      if (event.target !== dialog) return;
      const bounds = dialog.getBoundingClientRect();
      const outside = event.clientX < bounds.left || event.clientX > bounds.right
        || event.clientY < bounds.top || event.clientY > bounds.bottom;
      if (outside) close();
    });
  }

  function initDeliveryChoices() {
    document.querySelectorAll('[data-delivery-choice]').forEach(choice => {
      const mode = choice.querySelector('[data-delivery-mode]');
      const amount = choice.querySelector('[data-delivery-amount]');
      if (!mode || !amount) return;

      const sync = () => {
        const isFree = mode.value === 'free';
        if (isFree) {
          if (!amount.hidden && amount.value !== '0') {
            amount.dataset.amountValue = amount.value;
          }
          amount.value = '0';
          amount.hidden = true;
          amount.readOnly = true;
        } else {
          amount.hidden = false;
          amount.readOnly = false;
          if (!amount.value || amount.value === '0') {
            amount.value = amount.dataset.amountValue || '';
          }
        }
      };

      mode.addEventListener('change', sync);
      amount.addEventListener('input', () => {
        if (!amount.hidden) amount.dataset.amountValue = amount.value;
      });
      sync();
    });
  }

  function initOrderPage() {
    initOrderTimers();
    initOrderImageZoom();
    initDeliveryChoices();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initOrderPage, { once: true });
  } else {
    initOrderPage();
  }
})();
