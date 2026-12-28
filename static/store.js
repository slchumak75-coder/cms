(() => {
  const catalogMenu = document.querySelector('.shop-catalog-menu');
  if (catalogMenu) {
    document.addEventListener('click', (event) => {
      if (catalogMenu.open && !catalogMenu.contains(event.target)) {
        catalogMenu.open = false;
      }
    });
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        catalogMenu.open = false;
      }
    });
    catalogMenu.querySelectorAll('a').forEach((link) => {
      link.addEventListener('click', () => {
        catalogMenu.open = false;
      });
    });
  }

  document.querySelectorAll('form[data-auto-submit]').forEach((form) => {
    form.querySelectorAll('select, input[type="checkbox"], input[type="number"]').forEach((control) => {
      control.addEventListener('change', () => {
        // Number inputs submit on change/blur, not on every keystroke.
        form.submit();
      });
    });
  });
})();
