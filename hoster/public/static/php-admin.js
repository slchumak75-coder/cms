(() => {
  'use strict';
  const copyText = async (value, input) => {
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(value);
        return true;
      }
    } catch (_error) { /* use the selection fallback below */ }
    const target = input || document.createElement('textarea');
    if (!input) {
      target.value = value;
      target.style.position = 'fixed';
      target.style.opacity = '0';
      document.body.appendChild(target);
    }
    target.select();
    let copied = false;
    try { copied = document.execCommand('copy'); } catch (_error) { copied = false; }
    if (!input) target.remove();
    return copied;
  };

  document.querySelectorAll('[data-copy-target]').forEach((button) => {
    button.addEventListener('click', async () => {
      const input = document.getElementById(button.dataset.copyTarget);
      if (!input || !input.value) return;
      const copied = await copyText(input.value, input);
      button.classList.toggle('copied', copied);
      button.textContent = copied ? 'Скопировано' : 'Выделите ссылку';
      window.setTimeout(() => {
        button.classList.remove('copied');
        button.textContent = 'Копировать';
      }, 1400);
    });
  });

  document.querySelectorAll('[data-delivery-choice]').forEach((form) => {
    const mode = form.querySelector('[data-delivery-mode]');
    const amount = form.querySelector('[data-delivery-amount]');
    if (!mode || !amount) return;
    let previousAmount = amount.value === '0' ? '' : amount.value;
    const update = () => {
      const free = mode.value === 'free';
      amount.hidden = free;
      amount.readOnly = free;
      if (free) {
        if (amount.value !== '0') previousAmount = amount.value;
        amount.value = '0';
      } else {
        amount.value = previousAmount;
      }
    };
    mode.addEventListener('change', update);
    update();
  });
})();
