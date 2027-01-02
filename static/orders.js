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
      const control = choice.querySelector('.admin-delivery-control');
      const saveStatus = choice.querySelector('[data-delivery-save-status]');
      const statusSelect = document.querySelector(`select[form="${choice.id}"]`);
      if (!mode || !amount || !control) return;
      const isItemChoice = choice.classList.contains('admin-item-delivery-choice');

      const sync = () => {
        const isFree = mode.value === 'free';
        control.classList.toggle('is-amount', !isFree);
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

      let saving = false;
      let queued = false;
      let queuedReload = false;
      let statusOnly = false;
      let inputTimer = null;
      const cancelInputTimer = () => {
        if (inputTimer) {
          window.clearTimeout(inputTimer);
          inputTimer = null;
        }
      };

      const setSaveStatus = (message, isError = false) => {
        if (!saveStatus) return;
        saveStatus.textContent = message;
        saveStatus.classList.toggle('error', isError);
      };

      const updateFromResponse = async (response, reload) => {
        if (!response.ok) throw new Error(`Save failed: ${response.status}`);
        const responseUrl = new URL(response.url, window.location.href);
        if (responseUrl.pathname.endsWith('/admin/login')) {
          throw new Error('Administrator session expired');
        }
        if (reload) {
          window.location.reload();
          return;
        }

        // The existing endpoint redirects back to the orders page. Read that
        // page to refresh totals without interrupting amount editing.
        const html = await response.text();
        const updatedDocument = new DOMParser().parseFromString(html, 'text/html');
        const updatedForm = updatedDocument.getElementById(choice.id);
        const currentOrder = choice.closest('.admin-order');
        const updatedOrder = updatedForm ? updatedForm.closest('.admin-order') : null;
        if (!currentOrder || !updatedOrder) {
          window.location.reload();
          return;
        }

        const currentTotal = currentOrder.querySelector('.admin-order-grand-total');
        const updatedTotal = updatedOrder.querySelector('.admin-order-grand-total');
        const currentDelivery = currentOrder.querySelector('[data-order-delivery-total]');
        const updatedDelivery = updatedOrder.querySelector('[data-order-delivery-total]');
        const currentLink = currentOrder.querySelector('.admin-order-link-row input[type="text"]');
        const updatedLink = updatedOrder.querySelector('.admin-order-link-row input[type="text"]');
        if (!currentTotal || !updatedTotal || !currentDelivery || !updatedDelivery || Boolean(currentLink) !== Boolean(updatedLink)) {
          window.location.reload();
          return;
        }

        currentTotal.innerHTML = updatedTotal.innerHTML;
        currentDelivery.innerHTML = updatedDelivery.innerHTML;
        const updatedMode = updatedForm.querySelector('[data-delivery-mode]');
        const updatedAmount = updatedForm.querySelector('[data-delivery-amount]');
        if (updatedMode && updatedAmount && updatedMode.value === 'free' && Number(amount.value) === 0) {
          mode.value = 'free';
          amount.value = '0';
          sync();
        }
        const currentSidebar = document.querySelector('.admin-orders-sidebar');
        const updatedSidebar = updatedDocument.querySelector('.admin-orders-sidebar');
        if (currentSidebar && updatedSidebar) currentSidebar.innerHTML = updatedSidebar.innerHTML;
        setSaveStatus('Сохранено');
      };

      const send = async reload => {
        const data = new FormData(choice);
        // A status change must not overwrite independent per-line amounts.
        // Older clients without this marker keep the legacy behavior.
        const deliveryUpdate = statusOnly ? '0' : '1';
        statusOnly = false;
        data.set('delivery_update', deliveryUpdate);
        // The status select lives in the card header and is associated with
        // this form through its form attribute. Set it explicitly for fetch.
        if (statusSelect) data.set('status', statusSelect.value);
        setSaveStatus('Сохраняем…');
        const response = await fetch(choice.action, {
          method: 'POST',
          body: data,
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        await updateFromResponse(response, reload);
      };

      const save = (reload = false) => {
        queuedReload = queuedReload || reload;
        if (saving) {
          queued = true;
          return;
        }
        saving = true;
        const run = async () => {
          do {
            queued = false;
            const shouldReload = queuedReload;
            queuedReload = false;
            await send(shouldReload);
            if (shouldReload) return;
          } while (queued);
        };
        run().catch(() => {
          queuedReload = false;
          setSaveStatus('Не сохранено. Попробуйте ещё раз.', true);
        }).finally(() => {
          saving = false;
        });
      };

      mode.addEventListener('change', () => {
        statusOnly = false;
        cancelInputTimer();
        sync();
        if (mode.value === 'free' || amount.value) {
          save(!isItemChoice);
        } else {
          setSaveStatus('Введите сумму доставки');
          amount.focus();
        }
      });
      amount.addEventListener('input', () => {
        if (!amount.hidden) amount.dataset.amountValue = amount.value;
        if (!isItemChoice) return;
        cancelInputTimer();
        inputTimer = window.setTimeout(() => {
          inputTimer = null;
          statusOnly = false;
          save(false);
        }, 700);
      });
      amount.addEventListener('change', () => {
        statusOnly = false;
        if (isItemChoice) {
          if (inputTimer) {
            cancelInputTimer();
            save(false);
          }
        } else if (amount.value !== '') {
          save(true);
        } else {
          setSaveStatus('Введите сумму доставки');
        }
      });
      choice.addEventListener('submit', event => {
        event.preventDefault();
        statusOnly = false;
        cancelInputTimer();
        save(!isItemChoice);
      });
      if (statusSelect) statusSelect.addEventListener('change', () => {
        statusOnly = true;
        save(true);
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
