(() => {
  document.querySelectorAll('.shop-catalog-menu, .catalog-category-dropdown, .store-header-contacts').forEach((catalogMenu) => {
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
  });

  document.querySelectorAll('form[data-search-autocomplete]').forEach((form) => {
    const input = form.querySelector('input[name="search"]');
    const list = form.querySelector('.store-search-suggestions');
    if (!input || !list) return;

    let debounceTimer;
    let controller;
    let requestSerial = 0;
    let suggestions = [];
    let activeIndex = -1;

    const productUrl = (product) => {
      const base = form.dataset.productBase;
      if (!base) return '';
      const url = new URL(base, window.location.origin);
      url.pathname = url.pathname.replace(/\/0$/, `/${product.id}`);
      const returnTo = url.searchParams.get('return_to');
      if (returnTo) {
        const returnUrl = new URL(returnTo, window.location.origin);
        returnUrl.hash = `product-${product.id}`;
        url.searchParams.set(
          'return_to',
          `${returnUrl.pathname}${returnUrl.search}${returnUrl.hash}`,
        );
      }
      return url.href;
    };

    const closeSuggestions = () => {
      requestSerial += 1;
      if (controller) controller.abort();
      list.hidden = true;
      list.replaceChildren();
      suggestions = [];
      activeIndex = -1;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
    };

    const setActive = (index) => {
      const options = Array.from(list.querySelectorAll('[role="option"]'));
      if (!options.length) return;
      activeIndex = (index + options.length) % options.length;
      options.forEach((option, optionIndex) => {
        const active = optionIndex === activeIndex;
        option.classList.toggle('active', active);
        option.setAttribute('aria-selected', String(active));
      });
      input.setAttribute('aria-activedescendant', options[activeIndex].id);
      options[activeIndex].scrollIntoView({ block: 'nearest' });
    };

    const openSuggestion = (product) => {
      const url = productUrl(product);
      if (url) window.location.assign(url);
    };

    const renderSuggestions = (products) => {
      list.replaceChildren();
      suggestions = products;
      activeIndex = -1;
      if (!products.length) {
        closeSuggestions();
        return;
      }
      products.forEach((product, index) => {
        const option = document.createElement('a');
        option.className = 'store-search-suggestion';
        option.id = `store-search-suggestion-${index}`;
        option.href = productUrl(product);
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        const name = document.createElement('span');
        name.textContent = product.name;
        const meta = document.createElement('small');
        meta.textContent = [product.sku, product.category].filter(Boolean).join(' · ');
        option.append(name, meta);
        option.addEventListener('mouseenter', () => setActive(index));
        option.addEventListener('click', closeSuggestions);
        list.append(option);
      });
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    };

    const loadSuggestions = async (query) => {
      const serial = ++requestSerial;
      if (controller) controller.abort();
      controller = new AbortController();
      const url = new URL(form.dataset.searchEndpoint || '/api/search-suggestions', window.location.origin);
      url.searchParams.set('search', query);
      try {
        const response = await fetch(url, {
          signal: controller.signal,
          headers: { Accept: 'application/json' },
        });
        if (!response.ok) throw new Error(`Search failed: ${response.status}`);
        const data = await response.json();
        if (serial !== requestSerial || input.value.trim() !== query) return;
        const products = (Array.isArray(data.products) ? data.products : [])
          .filter((product) => product.id && product.name)
          .slice(0, 8);
        renderSuggestions(products);
      } catch (error) {
        if (error.name !== 'AbortError' && serial === requestSerial) closeSuggestions();
      }
    };

    input.addEventListener('input', () => {
      const query = input.value.trim();
      clearTimeout(debounceTimer);
      requestSerial += 1;
      if (controller) controller.abort();
      closeSuggestions();
      if (!query) return;
      debounceTimer = setTimeout(() => loadSuggestions(query), 180);
    });

    input.addEventListener('keydown', (event) => {
      const options = list.querySelectorAll('[role="option"]');
      if (event.key === 'ArrowDown' && options.length) {
        event.preventDefault();
        setActive(activeIndex + 1);
      } else if (event.key === 'ArrowUp' && options.length) {
        event.preventDefault();
        setActive(activeIndex < 0 ? options.length - 1 : activeIndex - 1);
      } else if (event.key === 'Enter' && activeIndex >= 0 && suggestions[activeIndex]) {
        event.preventDefault();
        openSuggestion(suggestions[activeIndex]);
      } else if (event.key === 'Escape') {
        closeSuggestions();
      }
    });

    input.addEventListener('blur', () => {
      setTimeout(() => {
        if (!form.contains(document.activeElement)) closeSuggestions();
      }, 0);
    });
    form.addEventListener('submit', closeSuggestions);
    document.addEventListener('click', (event) => {
      if (!form.contains(event.target)) closeSuggestions();
    });
  });

  document.querySelectorAll('form[data-auto-submit]').forEach((form) => {
    form.querySelectorAll('select, input[type="checkbox"], input[type="radio"], input[type="number"]').forEach((control) => {
      control.addEventListener('change', () => {
        // Number inputs submit on change/blur, not on every keystroke.
        form.submit();
      });
    });
  });

  const productImageLink = document.querySelector('[data-product-image-zoom]');
  const productImageDialog = document.querySelector('[data-product-image-lightbox]');
  if (productImageLink && productImageDialog && typeof productImageDialog.showModal === 'function') {
    const closeProductImage = () => {
      if (productImageDialog.open) productImageDialog.close();
    };
    productImageLink.addEventListener('click', (event) => {
      event.preventDefault();
      if (!productImageDialog.open) productImageDialog.showModal();
    });
    const closeButton = productImageDialog.querySelector('[data-product-image-close]');
    if (closeButton) closeButton.addEventListener('click', closeProductImage);
    productImageDialog.addEventListener('click', (event) => {
      if (event.target !== productImageDialog) return;
      const bounds = productImageDialog.getBoundingClientRect();
      const outside = event.clientX < bounds.left || event.clientX > bounds.right
        || event.clientY < bounds.top || event.clientY > bounds.bottom;
      if (outside) closeProductImage();
    });
  }
})();
