(() => {
  'use strict';

  const state = {
    view: 'overview',
    dashboard: null,
    facets: { categories: [], subcategories: [], suppliers: [], brands: [] },
    imports: [],
    products: { products: [], total: 0, page: 1, pages: 1, page_size: 25 },
    page: 1,
    pageSize: 25,
    filters: { search: '', category: '', subcategory: '', supplier: '', brand: '', stock: '', sort: 'updated_at_desc' },
    importFile: null,
    lastImport: null,
    publication: null,
    currentProduct: null,
    siteContent: null,
    siteFields: [],
    pickupPoints: [],
  };

  const main = document.getElementById('main');
  const modalRoot = document.getElementById('modal-root');
  const toastRoot = document.getElementById('toast-root');
  const globalSearch = document.getElementById('global-search');
  const sidebar = document.getElementById('sidebar');
  const numberFormat = new Intl.NumberFormat('ru-RU');
  const titles = { overview: 'Обзор', products: 'Товары', categories: 'Категории', site: 'Сайт', pickups: 'Пункты выдачи', import: 'Импорт XLSX' };
  const stockLabels = { in_stock: 'В наличии', low_stock: 'В наличии, мало', out_of_stock: 'Нет в наличии', unknown: 'Не указано' };
  let searchTimer = null;

  const iconPaths = {
    dashboard: '<path d="M4 13h6V4H4v9Zm0 7h6v-4H4v4Zm10 0h6v-9h-6v9Zm0-16v4h6V4h-6Z"/>',
    box: '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
    grid: '<path d="M4 4h6v6H4V4Zm10 0h6v6h-6V4ZM4 14h6v6H4v-6Zm10 0h6v6h-6v-6Z"/>',
    upload: '<path d="M12 16V4m0 0 4 4m-4-4L8 8M5 15v5h14v-5"/>',
    download: '<path d="M12 4v12m0 0 4-4m-4 4-4-4M5 20h14"/>',
    search: '<path d="m21 21-4.35-4.35M19 11a8 8 0 1 1-16 0 8 8 0 0 1 16 0Z"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    edit: '<path d="m4 20 4.5-1 10-10a2.1 2.1 0 0 0-3-3l-10 10L4 20Zm10-13 3 3"/>',
    trash: '<path d="M4 7h16M9 7V4h6v3m-8 0 1 13h8l1-13M10 11v5m4-5v5"/>',
    eye: '<path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/>',
    close: '<path d="m6 6 12 12M18 6 6 18"/>',
    left: '<path d="m15 18-6-6 6-6"/>',
    right: '<path d="m9 18 6-6-6-6"/>',
    file: '<path d="M14 3H6v18h12V7l-4-4Zm0 0v4h4M9 13h6m-6 4h4"/>',
    check: '<path d="m5 12 4 4L19 6"/>',
    alert: '<path d="M12 3 2 21h20L12 3Zm0 6v5m0 3v.1"/>',
    category: '<path d="M4 4h6v6H4V4Zm10 0h6v6h-6V4ZM4 14h6v6H4v-6Zm10 0h6v6h-6v-6Z"/>',
    users: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z"/>',
    tag: '<path d="M20.6 13.6 11 23l-9-9V3h11l7.6 7.6a2 2 0 0 1 0 3Z"/><circle cx="7.5" cy="7.5" r="1"/>',
    refresh: '<path d="M20 11a8 8 0 0 0-14-5L3 9m0-5v5h5M4 13a8 8 0 0 0 14 5l3-3m0 5v-5h-5"/>',
  };

  function icon(name) {
    return `<svg viewBox="0 0 24 24" aria-hidden="true">${iconPaths[name] || iconPaths.box}</svg>`;
  }

  function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[character]));
  }

  function fmtNumber(value) {
    if (value === null || value === undefined || value === '') return '—';
    const number = Number(value);
    return Number.isFinite(number) ? numberFormat.format(number) : esc(value);
  }

  function fmtPrice(value) {
    if (value === null || value === undefined || value === '') return '—';
    const number = Number(value);
    return Number.isFinite(number) ? `${numberFormat.format(number)} ₽` : esc(value);
  }

  function fmtDate(value, includeMidnight = true) {
    if (!value) return '—';
    const text = String(value).trim();
    const iso = text.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T\s]+(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:\s*(?:Z|[+-]\d{2}:?\d{2}))?)?$/i);
    const short = text.match(/^(\d{2})[.-](\d{2})[.-](\d{4})(?:[T\s]+(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:\s*(?:Z|[+-]\d{2}:?\d{2}))?)?$/i);
    const match = iso || short;
    if (match) {
      const year = iso ? match[1] : match[3];
      const month = match[2];
      const day = iso ? match[3] : match[1];
      const hour = match[4] ? Number(match[4]) : 0;
      const minute = match[5] ? Number(match[5]) : 0;
      const second = match[6] ? Number(match[6]) : 0;
      const probe = new Date(0);
      probe.setUTCFullYear(Number(year), Number(month) - 1, Number(day));
      probe.setUTCHours(hour, minute, second, 0);
      if (
        probe.getUTCFullYear() !== Number(year) ||
        probe.getUTCMonth() !== Number(month) - 1 ||
        probe.getUTCDate() !== Number(day) ||
        probe.getUTCHours() !== hour ||
        probe.getUTCMinutes() !== minute ||
        probe.getUTCSeconds() !== second
      ) return text;
      const hasTime = match[4] && (includeMidnight || hour || minute || second);
      const time = hasTime
        ? ` ${match[4]}:${match[5]}${match[6] ? `:${match[6]}` : ''}`
        : '';
      return `${day}-${month}-${year}${time}`;
    }

    // Keep support for other date strings without changing recognized values.
    const date = new Date(text);
    if (Number.isNaN(date.getTime())) return text;
    const pad = number => String(number).padStart(2, '0');
    const hasTime = /\d{2}:\d{2}/.test(text) &&
      (includeMidnight || date.getHours() || date.getMinutes() || date.getSeconds());
    const hasSeconds = /\d{2}:\d{2}:\d{2}/.test(text);
    const time = hasTime
      ? ` ${pad(date.getHours())}:${pad(date.getMinutes())}${hasSeconds ? `:${pad(date.getSeconds())}` : ''}`
      : '';
    return `${pad(date.getDate())}-${pad(date.getMonth() + 1)}-${date.getFullYear()}${time}`;
  }

  function textWithBreaks(value) {
    return esc(value || '—').replace(/\n/g, '<br>');
  }

  function safeUrl(value) {
    if (!value) return '';
    try {
      const url = new URL(String(value), window.location.origin);
      return url.protocol === 'http:' || url.protocol === 'https:' ? esc(url.href) : '';
    } catch (_error) {
      return '';
    }
  }

  function imageMarkup(product, large = false) {
    const url = safeUrl(product.image_url);
    const initial = esc(String(product.name || 'Т').trim().charAt(0) || 'Т');
    return `<div class="product-thumb${large ? ' large' : ''}"><span>${initial}</span>${url ? `<img src="${url}" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">` : ''}</div>`;
  }

  function stockBadge(stockState) {
    const key = stockLabels[stockState] ? stockState : 'unknown';
    return `<span class="badge badge-${key}">${esc(stockLabels[key])}</span>`;
  }

  async function api(url, options = {}) {
    const config = { ...options, headers: { ...(options.headers || {}) } };
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const method = String(config.method || 'GET').toUpperCase();
    if (csrfMeta && !['GET', 'HEAD', 'OPTIONS', 'TRACE'].includes(method)) {
      config.headers['X-CSRF-Token'] = csrfMeta.content;
    }
    if (config.body && !(config.body instanceof FormData) && !config.headers['Content-Type']) {
      config.headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(url, config);
    const contentType = response.headers.get('content-type') || '';
    const payload = contentType.includes('application/json') ? await response.json() : await response.text();
    if (!response.ok) {
      const message = payload && payload.error ? payload.error : `Ошибка запроса (${response.status})`;
      const error = new Error(message);
      error.status = response.status;
      error.details = payload && payload.details;
      throw error;
    }
    return payload;
  }

  function toast(message, type = 'success') {
    const element = document.createElement('div');
    element.className = `toast${type === 'error' ? ' error' : ''}`;
    element.textContent = message;
    toastRoot.appendChild(element);
    window.setTimeout(() => element.remove(), 4500);
  }

  function loading(message = 'Загружаем данные…') {
    main.innerHTML = `<div class="loading-state"><span class="spinner"></span><span>${esc(message)}</span></div>`;
  }

  function errorState(error) {
    main.innerHTML = `<div class="panel error-state"><strong>Не удалось загрузить данные</strong><span>${esc(error.message || 'Попробуйте ещё раз')}</span><div class="heading-actions" style="justify-content:center;margin-top:18px"><button class="button button-secondary" data-action="retry">${icon('refresh')} Повторить</button></div></div>`;
  }

  function updateCapacity() {
    const dashboard = state.dashboard;
    if (!dashboard) return;
    const percent = Math.min(100, Math.max(0, dashboard.capacity_percent || 0));
    document.getElementById('sidebar-capacity-percent').textContent = `${numberFormat.format(percent)}%`;
    document.getElementById('sidebar-capacity-fill').style.width = `${percent}%`;
    document.getElementById('sidebar-capacity-count').textContent = `${numberFormat.format(dashboard.total)} / 5 000`;
    document.getElementById('nav-product-count').textContent = numberFormat.format(dashboard.total);
  }

  async function refreshDashboard() {
    state.dashboard = await api('/api/dashboard');
    updateCapacity();
    return state.dashboard;
  }

  async function refreshPublication() {
    state.publication = await api('/api/publication');
    return state.publication;
  }

  async function loadFacets() {
    state.facets = await api('/api/facets');
    return state.facets;
  }

  function setView(view) {
    if (!titles[view]) view = 'overview';
    state.view = view;
    document.querySelectorAll('.nav-item').forEach(item => item.classList.toggle('active', item.dataset.view === view));
    document.getElementById('page-title').textContent = titles[view];
    globalSearch.value = view === 'products' ? state.filters.search : '';
    sidebar.classList.remove('open');
    if (view === 'overview') renderOverview();
    if (view === 'products') renderProducts();
    if (view === 'categories') renderCategories();
    if (view === 'site') renderSite();
    if (view === 'pickups') renderPickups();
    if (view === 'import') renderImport();
  }

  function overviewTemplate(dashboard) {
    const categories = dashboard.categories || [];
    const maxCategory = categories.length ? categories[0].count : 1;
    const categoryRows = categories.slice(0, 7).map(category => `
      <div class="category-row">
        <button data-action="view-category" data-category="${esc(category.name)}" title="${esc(category.name)}"><div class="category-name">${esc(category.name)}</div></button>
        <div class="category-count">${fmtNumber(category.count)}</div>
        <div class="category-bar"><span style="width:${Math.round((category.count / maxCategory) * 100)}%"></span></div>
      </div>`).join('');
    const recentImports = (dashboard.recent_imports || []).map(item => `
      <div class="import-row">
        <div class="import-row-main"><div class="import-file" title="${esc(item.filename)}">${esc(item.filename)}</div><div class="import-meta">${esc(fmtDate(item.created_at))} · создано ${fmtNumber(item.created_count)}</div></div>
        <span class="history-status${item.skipped_count ? ' errors' : ''}">${item.skipped_count ? 'с ошибками' : 'готово'}</span>
      </div>`).join('');
    const recentProducts = (dashboard.recent_products || []).map(product => `
      <div class="recent-row"><button data-action="open-product" data-id="${product.id}"><div class="recent-name">${esc(product.name)}</div><div class="recent-meta">${esc(product.sku)} · ${esc(product.category || 'без категории')}</div></button><span class="cell-price">${fmtPrice(product.retail_price)}</span></div>`).join('');
    const quality = dashboard.quality || {};
    const activeStock = (dashboard.stock.in_stock || 0) + (dashboard.stock.low_stock || 0);
    return `
      <div class="page-heading">
        <div><h2>Каталог под контролем</h2><p>Все поставки, остатки и характеристики — в одном месте.</p></div>
        <div class="heading-actions"><button class="button button-secondary" data-action="go-import">${icon('upload')} Импортировать XLSX</button><button class="button button-primary" data-action="add-product">${icon('plus')} Новый товар</button></div>
      </div>
      <div class="stats-grid">
        <div class="stat-card"><div class="stat-top"><span class="stat-label">Всего товаров</span><span class="stat-icon">${icon('box')}</span></div><div class="stat-value">${fmtNumber(dashboard.total)}</div><div class="stat-note"><strong>${numberFormat.format(dashboard.capacity_percent)}%</strong> от лимита 5 000</div></div>
        <div class="stat-card"><div class="stat-top"><span class="stat-label">Категории</span><span class="stat-icon green">${icon('category')}</span></div><div class="stat-value">${fmtNumber(dashboard.categories_count)}</div><div class="stat-note">${fmtNumber(dashboard.suppliers_count)} поставщика в каталоге</div></div>
        <div class="stat-card"><div class="stat-top"><span class="stat-label">Бренды</span><span class="stat-icon orange">${icon('tag')}</span></div><div class="stat-value">${fmtNumber(dashboard.brands_count)}</div><div class="stat-note">уникальных производителей</div></div>
        <div class="stat-card"><div class="stat-top"><span class="stat-label">В наличии</span><span class="stat-icon green">${icon('check')}</span></div><div class="stat-value">${fmtNumber(activeStock)}</div><div class="stat-note">${fmtNumber(dashboard.stock.out_of_stock)} позиций нет в наличии</div></div>
      </div>
      <div class="dashboard-grid">
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Товары по категориям</h3><p class="panel-subtitle">Нажмите на категорию, чтобы открыть фильтр</p></div><button class="panel-link" data-action="view-products">Все товары →</button></div><div class="category-list">${categoryRows || '<div class="cell-muted">Категории появятся после импорта</div>'}</div></section>
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Остатки</h3><p class="panel-subtitle">Статусы из supplier-файлов</p></div></div><div class="stock-grid">
          ${Object.keys(stockLabels).map(key => `<div class="stock-item"><div class="stock-item-top"><span class="stock-item-label"><span class="stock-dot ${key}"></span>${esc(stockLabels[key])}</span><span class="stock-item-value">${fmtNumber(dashboard.stock[key] || 0)}</span></div></div>`).join('')}
        </div></section>
      </div>
      <div class="dashboard-grid equal">
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Последние импорты</h3><p class="panel-subtitle">Журнал загруженных файлов</p></div><button class="panel-link" data-action="go-import">Открыть журнал →</button></div><div class="import-list">${recentImports || '<div class="cell-muted">Импортов пока нет</div>'}</div></section>
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Качество данных</h3><p class="panel-subtitle">Что стоит проверить перед публикацией</p></div></div><div class="quality-list">
          <div class="quality-row"><span class="quality-label">Не указана розничная цена</span><span class="quality-value ${quality.missing_price ? 'warning' : 'good'}">${fmtNumber(quality.missing_price || 0)}</span></div>
          <div class="quality-row"><span class="quality-label">Нет ссылки на изображение</span><span class="quality-value ${quality.missing_image ? 'warning' : 'good'}">${fmtNumber(quality.missing_image || 0)}</span></div>
          <div class="quality-row"><span class="quality-label">Нет описания</span><span class="quality-value ${quality.missing_description ? 'warning' : 'good'}">${fmtNumber(quality.missing_description || 0)}</span></div>
        </div></section>
      </div>
      <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Добавлены недавно</h3><p class="panel-subtitle">Быстрый доступ к последним позициям</p></div></div><div class="recent-list">${recentProducts || '<div class="cell-muted">Товары пока не добавлены</div>'}</div></section>`;
  }

  async function renderOverview() {
    const view = state.view;
    loading('Собираем сводку каталога…');
    try {
      const dashboard = await refreshDashboard();
      if (state.view !== view) return;
      main.innerHTML = overviewTemplate(dashboard);
    } catch (error) {
      if (state.view === view) errorState(error);
    }
  }

  function optionsMarkup(items, selected, allLabel) {
    return `<option value="">${esc(allLabel)}</option>${items.map(item => `<option value="${esc(item.name)}"${item.name === selected ? ' selected' : ''}>${esc(item.name)} (${fmtNumber(item.count)})</option>`).join('')}`;
  }

  function productQuery() {
    const params = new URLSearchParams();
    Object.entries(state.filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    params.set('page', state.page);
    params.set('page_size', state.pageSize);
    return params.toString();
  }

  function paginationMarkup(data) {
    if (data.pages <= 1) return '';
    const current = data.page;
    const pages = [];
    for (let page = 1; page <= data.pages; page += 1) {
      if (page === 1 || page === data.pages || Math.abs(page - current) <= 1) pages.push(page);
      else if (pages[pages.length - 1] !== '…') pages.push('…');
    }
    return `<div class="pagination"><button class="page-button" data-action="page" data-page="${current - 1}" ${current === 1 ? 'disabled' : ''} aria-label="Назад">${icon('left')}</button>${pages.map(page => page === '…' ? '<span class="page-ellipsis">…</span>' : `<button class="page-button${page === current ? ' active' : ''}" data-action="page" data-page="${page}">${page}</button>`).join('')}<button class="page-button" data-action="page" data-page="${current + 1}" ${current === data.pages ? 'disabled' : ''} aria-label="Вперёд">${icon('right')}</button></div>`;
  }

  function productsTemplate(data) {
    const filters = state.filters;
    const hasFilters = Object.entries(filters).some(([key, value]) => key !== 'sort' && value);
    const rows = data.products.map(product => `
      <tr>
        <td><div class="product-cell">${imageMarkup(product)}<div class="product-info"><button class="product-name-button" data-action="open-product" data-id="${product.id}" title="${esc(product.name)}">${esc(product.name)}</button><div class="sku">${esc(product.sku)}</div></div></div></td>
        <td class="optional-cell"><div class="cell-category" title="${esc(product.category)}">${esc(product.category || '—')}</div><div class="cell-muted">${esc(product.subcategory || '')}</div></td>
        <td class="optional-cell"><div class="cell-muted">${esc(product.supplier || '—')}</div><div class="cell-muted">${esc(product.brand || '')}</div></td>
        <td><div class="cell-price">${fmtPrice(product.retail_price)}</div><div class="cell-muted">${esc(product.unit || '')}</div></td>
        <td>${stockBadge(product.stock_state)}</td>
        <td class="optional-cell"><div class="cell-muted">${esc(fmtDate(product.updated_at))}</div></td>
        <td><div class="row-actions"><button class="row-action" data-action="open-product" data-id="${product.id}" title="Открыть">${icon('eye')}</button><button class="row-action" data-action="edit-product" data-id="${product.id}" title="Редактировать">${icon('edit')}</button><button class="row-action delete" data-action="delete-product" data-id="${product.id}" title="Удалить">${icon('trash')}</button></div></td>
      </tr>`).join('');
    const start = data.total ? (data.page - 1) * data.page_size + 1 : 0;
    const end = Math.min(data.page * data.page_size, data.total);
    const stockOptions = Object.entries(stockLabels).map(([value, label]) => `<option value="${value}"${filters.stock === value ? ' selected' : ''}>${esc(label)}</option>`).join('');
    const sortOptions = [
      ['updated_at_desc', 'Сначала обновлённые'], ['name_asc', 'По названию А–Я'], ['price_asc', 'Цена: по возрастанию'], ['price_desc', 'Цена: по убыванию'], ['sku_asc', 'По артикулу'],
    ].map(([value, label]) => `<option value="${value}"${filters.sort === value ? ' selected' : ''}>${esc(label)}</option>`).join('');
    return `
      <div class="page-heading"><div><h2>Все товары</h2><p>Поиск, фильтры и редактирование каталога.</p></div><div class="heading-actions"><button class="button button-secondary" data-action="export-products">${icon('download')} Экспорт</button><button class="button button-primary" data-action="add-product">${icon('plus')} Добавить товар</button></div></div>
      ${publicationPanelMarkup()}
      <section class="panel">
        <div class="filters">
          <div class="filter-field"><label for="product-search">Поиск</label><div class="search-field">${icon('search')}<input class="input" id="product-search" data-filter="search" type="search" value="${esc(filters.search)}" placeholder="Название, артикул, бренд…"></div></div>
          <div class="filter-field"><label for="filter-category">Категория</label><select class="select" id="filter-category" data-filter="category">${optionsMarkup(state.facets.categories, filters.category, 'Все категории')}</select></div>
          <div class="filter-field"><label for="filter-subcategory">Подкатегория</label><select class="select" id="filter-subcategory" data-filter="subcategory">${optionsMarkup(state.facets.subcategories, filters.subcategory, 'Все подкатегории')}</select></div>
          <div class="filter-field"><label for="filter-supplier">Поставщик</label><select class="select" id="filter-supplier" data-filter="supplier">${optionsMarkup(state.facets.suppliers, filters.supplier, 'Все поставщики')}</select></div>
          <div class="filter-field"><label for="filter-stock">Наличие</label><select class="select" id="filter-stock" data-filter="stock"><option value="">Любой статус</option>${stockOptions}</select></div>
          <div class="filter-field"><label for="filter-brand">Бренд</label><select class="select" id="filter-brand" data-filter="brand">${optionsMarkup(state.facets.brands, filters.brand, 'Все бренды')}</select></div>
          <div class="filter-field"><label for="filter-sort">Сортировка</label><select class="select" id="filter-sort" data-filter="sort">${sortOptions}</select></div>
        </div>
        <div class="table-meta"><span>Показано <strong>${fmtNumber(start)}–${fmtNumber(end)}</strong> из <strong>${fmtNumber(data.total)}</strong></span>${hasFilters ? '<button class="panel-link" data-action="clear-filters">Сбросить фильтры</button>' : '<span>Данные из SQLite</span>'}</div>
        ${data.products.length ? `<div class="table-wrap"><table class="data-table"><thead><tr><th>Товар</th><th class="optional-cell">Категория</th><th class="optional-cell">Поставщик / бренд</th><th>Цена</th><th>Наличие</th><th class="optional-cell">Обновлено</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>${paginationMarkup(data)}` : `<div class="empty-state"><div class="empty-icon">${icon('search')}</div><h3>Ничего не найдено</h3><p>Попробуйте изменить запрос или сбросить фильтры.</p>${hasFilters ? '<button class="button button-secondary" data-action="clear-filters">Сбросить фильтры</button>' : '<button class="button button-primary" data-action="add-product">Добавить товар</button>'}</div>`}
      </section>`;
  }

  async function renderProducts(options = {}) {
    const view = state.view;
    loading('Ищем товары…');
    try {
      if (!state.facets.categories.length) await loadFacets();
      const [data, publication] = await Promise.all([
        api(`/api/products?${productQuery()}`),
        api('/api/publication'),
      ]);
      if (state.view !== view) return;
      state.products = data;
      state.publication = publication;
      state.page = data.page;
      main.innerHTML = productsTemplate(data);
      if (options.focusSearch) {
        const input = document.getElementById('product-search');
        if (input) { input.focus(); input.setSelectionRange(input.value.length, input.value.length); }
      }
    } catch (error) {
      if (state.view === view) errorState(error);
    }
  }

  function categoriesTemplate(dashboard) {
    const categories = dashboard.categories || [];
    return `
      <div class="page-heading"><div><h2>Структура каталога</h2><p>Категории, поставщики и бренды после импорта.</p></div><button class="button button-primary" data-action="go-import">${icon('upload')} Загрузить еще</button></div>
      <div class="category-cards">${categories.map(category => `<button class="category-card" data-action="view-category" data-category="${esc(category.name)}" style="text-align:left"><div class="category-card-top"><h3>${esc(category.name)}</h3><span class="category-card-count">${fmtNumber(category.count)}</span></div><p>Открыть товары категории →</p></button>`).join('') || '<div class="empty-state">Категорий пока нет</div>'}</div>
      <div class="dashboard-grid equal">
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Поставщики</h3><p class="panel-subtitle">${fmtNumber(dashboard.suppliers_count)} уникальных поставщика</p></div></div><div class="tag-list">${(dashboard.suppliers || []).map(item => `<span class="tag">${esc(item.name)} <strong>${fmtNumber(item.count)}</strong></span>`).join('') || '<span class="cell-muted">Поставщики не указаны</span>'}</div></section>
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Популярные бренды</h3><p class="panel-subtitle">По количеству позиций</p></div></div><div class="tag-list">${(dashboard.brands || []).map(item => `<span class="tag">${esc(item.name)} <strong>${fmtNumber(item.count)}</strong></span>`).join('') || '<span class="cell-muted">Бренды не указаны</span>'}</div></section>
      </div>`;
  }

  async function renderCategories() {
    const view = state.view;
    loading('Загружаем структуру каталога…');
    try {
      const dashboard = await refreshDashboard();
      if (state.view === view) main.innerHTML = categoriesTemplate(dashboard);
    } catch (error) {
      if (state.view === view) errorState(error);
    }
  }

  function selectedFileMarkup() {
    const file = state.importFile;
    if (!file) return '';
    return `<div class="file-icon">XLSX</div><div class="selected-file-info"><strong>${esc(file.name)}</strong><span>${fmtNumber(file.size / 1024 / 1024)} МБ · готов к импорту</span></div><button class="row-action" data-action="clear-file" title="Убрать файл">${icon('close')}</button>`;
  }

  function publicationPanelMarkup() {
    const publication = state.publication || {};
    const siteCount = publication.site_count ?? 0;
    const cmsCount = publication.cms_count ?? 0;
    const lastPublished = publication.last_published_at
      ? `Последняя публикация: ${fmtDate(publication.last_published_at)}`
      : 'Публикация ещё не выполнялась';
    const nextImport = publication.next_import;
    const publishHint = nextImport
      ? nextImport.products_linked === 0
        ? `Последний импорт «${nextImport.filename}» требует повторной загрузки: точная связь с товарами не восстановлена автоматически.`
        : `По умолчанию будет выгружен файл «${nextImport.filename}». Файл можно выбрать в истории импорта.`
      : 'Импортов нет — будет выгружен весь каталог CMS.';
    return `
      <section class="panel publication-panel">
        <div class="panel-header"><div><h3 class="panel-title">Публикация каталога</h3><p class="panel-subtitle">Сначала проверьте товары в CMS, затем перенесите их на сайт.</p></div><span class="publication-count">${fmtNumber(siteCount)} на сайте</span></div>
        <div class="publication-summary"><span>В CMS: <strong>${fmtNumber(cmsCount)}</strong></span><span>${esc(lastPublished)}</span></div>
        <div class="import-actions publication-actions">
          <button type="button" class="button button-secondary" data-action="view-products">${icon('eye')} Проверить товары</button>
          <button type="button" class="button button-primary" data-action="publish-site">${icon('upload')} Выгрузить на сайт</button>
          <button type="button" class="button button-danger" data-action="clear-site">${icon('trash')} Очистить сайт</button>
        </div>
        <p class="form-hint publication-note">${esc(publishHint)} Очистка удаляет только товары с сайта. Каталог CMS, заказы и настройки сайта сохраняются.</p>
      </section>`;
  }

  function importTemplate() {
    const history = state.imports.map(item => `<tr><td><div class="import-file" title="${esc(item.filename)}">${esc(item.filename)}</div><div class="import-meta">${esc(fmtDate(item.created_at))}</div></td><td>${fmtNumber(item.created_count)}</td><td>${fmtNumber(item.updated_count)}</td><td>${fmtNumber(item.skipped_count)}</td><td><span class="history-status${item.skipped_count ? ' errors' : ''}">${item.skipped_count ? 'с ошибками' : 'готово'}</span></td><td><button type="button" class="panel-link" data-action="publish-import" data-id="${item.id}" title="Выгрузить товары этого файла">Выгрузить</button></td></tr>`).join('');
    const result = state.lastImport ? `<div class="selected-file" style="margin-bottom:14px"><div class="file-icon">✓</div><div class="selected-file-info"><strong>Файл загружен в CMS</strong><span>Создано: ${fmtNumber(state.lastImport.created_count)} · обновлено: ${fmtNumber(state.lastImport.updated_count)} · пропущено: ${fmtNumber(state.lastImport.skipped_count)}. Проверьте товары и затем выгрузите их на сайт.</span></div></div>` : '';
    return `
      <div class="page-heading"><div><h2>Импорт каталога</h2><p>Загрузите XLSX с колонками «Артикул» и «Наименование».</p></div><button class="button button-secondary" data-action="download-template">${icon('download')} Шаблон CSV</button></div>
      ${publicationPanelMarkup()}
      <div class="import-grid">
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Новый файл</h3><p class="panel-subtitle">Формат .xlsx · максимум 50 МБ · лимит каталога 5 000</p></div></div>${result}<div class="dropzone" id="dropzone" data-action="choose-file"><input id="file-input" type="file" accept=".xlsx" hidden><div class="upload-icon">${icon('upload')}</div><strong>Перетащите файл сюда</strong><p>или нажмите, чтобы выбрать XLSX на компьютере</p><span class="button button-secondary">Выбрать файл</span></div><div class="selected-file" id="selected-file">${selectedFileMarkup()}</div><div class="import-actions"><button class="button button-primary" id="start-import" data-action="start-import" ${state.importFile ? '' : 'disabled'}>${icon('upload')} Загрузить в каталог</button></div></section>
        <section class="panel"><div class="panel-header"><div><h3 class="panel-title">Как это работает</h3><p class="panel-subtitle">Формат поддерживает оба ваших файла</p></div></div><div class="import-rules">
          <div class="rule-row"><span class="rule-number">1</span><div><strong>Найдём заголовок</strong><p>Строка может находиться не в начале листа — как в файле ТД Комплект.</p></div></div>
          <div class="rule-row"><span class="rule-number">2</span><div><strong>Сопоставим колонки</strong><p>Поддерживаются <span class="code">Артикул</span>, <span class="code">Наименование</span>, цены, категории и характеристики.</p></div></div>
          <div class="rule-row"><span class="rule-number">3</span><div><strong>Обновим по артикулу</strong><p>Повторная загрузка не создаёт дубликаты, а обновляет существующие товары.</p></div></div>
          <div class="rule-row"><span class="rule-number">4</span><div><strong>Сохраним исходник</strong><p>Исходные значения остаются в поле raw_json для контроля.</p></div></div>
        </div></section>
      </div>
      <section class="panel"><div class="panel-header"><div><h3 class="panel-title">История импортов</h3><p class="panel-subtitle">Последние 50 операций</p></div></div><div class="table-wrap"><table class="data-table history-table"><thead><tr><th>Файл</th><th>Создано</th><th>Обновлено</th><th>Пропущено</th><th>Статус</th><th>Публикация</th></tr></thead><tbody>${history || '<tr><td colspan="6" class="cell-muted">История пуста</td></tr>'}</tbody></table></div></section>`;
  }

  async function renderImport() {
    const view = state.view;
    loading('Загружаем журнал импортов…');
    try {
      const [data, publication] = await Promise.all([
        api('/api/imports'),
        api('/api/publication'),
      ]);
      if (state.view !== view) return;
      state.imports = data.imports;
      state.publication = publication;
      main.innerHTML = importTemplate();
    } catch (error) {
      if (state.view === view) errorState(error);
    }
  }

  function updateSelectedFile() {
    const container = document.getElementById('selected-file');
    const button = document.getElementById('start-import');
    if (container) container.innerHTML = selectedFileMarkup();
    if (button) button.disabled = !state.importFile;
  }

  function chooseFile(file) {
    if (!file) return;
    if (!file.name.toLowerCase().endsWith('.xlsx')) { toast('Выберите файл с расширением .xlsx', 'error'); return; }
    if (file.size > 50 * 1024 * 1024) { toast('Файл больше 50 МБ', 'error'); return; }
    state.importFile = file;
    state.lastImport = null;
    updateSelectedFile();
  }

  async function startImport() {
    if (!state.importFile) { toast('Сначала выберите XLSX-файл', 'error'); return; }
    const button = document.getElementById('start-import');
    if (button) { button.disabled = true; button.textContent = 'Импортируем…'; }
    const body = new FormData();
    body.append('file', state.importFile);
    try {
      const result = await api('/api/import', { method: 'POST', body });
      state.lastImport = result;
      state.importFile = null;
      toast(`Файл загружен в CMS: создано ${result.created_count}, обновлено ${result.updated_count}. Сайт пока не изменён.`);
      await Promise.all([refreshDashboard(), loadFacets(), refreshPublication()]);
      if (state.view === 'import') await renderImport();
    } catch (error) {
      toast(error.message, 'error');
      if (button) { button.disabled = false; button.innerHTML = `${icon('upload')} Загрузить в каталог`; }
    }
  }

  async function publishSite(importId = null) {
    const buttons = document.querySelectorAll('[data-action="publish-site"], [data-action="publish-import"]');
    buttons.forEach(button => { button.disabled = true; });
    try {
      const body = importId === null ? {} : { import_id: importId };
      const result = await api('/api/publish', { method: 'POST', body: JSON.stringify(body), headers: { 'Content-Type': 'application/json' } });
      state.publication = result;
      toast(result.import_id
        ? `Файл «${result.source_filename}» выгружен: ${result.published_count} товаров. Другие импорты не добавлены.`
        : `Каталог CMS выгружен на сайт: ${result.published_count} товаров`);
      await Promise.all([refreshDashboard(), refreshPublication()]);
      if (state.view === 'import') await renderImport();
      if (state.view === 'products') await renderProducts();
    } catch (error) {
      toast(error.message, 'error');
      buttons.forEach(button => { button.disabled = false; });
    }
  }

  async function clearSite() {
    const confirmed = window.confirm('Удалить все товары с сайта? Товары в CMS, заказы и настройки сайта останутся.');
    if (!confirmed) return;
    const buttons = document.querySelectorAll('[data-action="clear-site"]');
    buttons.forEach(button => { button.disabled = true; });
    try {
      const result = await api('/api/clear-site', { method: 'POST' });
      state.publication = result;
      toast(`С сайта удалено товаров: ${result.cleared_count}. Каталог CMS сохранён.`);
      await Promise.all([refreshDashboard(), refreshPublication()]);
      if (state.view === 'import') await renderImport();
      if (state.view === 'products') await renderProducts();
    } catch (error) {
      toast(error.message, 'error');
      buttons.forEach(button => { button.disabled = false; });
    }
  }

  function siteFieldMarkup(field) {
    const value = state.siteContent.texts[field.key] ?? '';
    const id = `site-${field.key.replace(/[^a-z0-9]/g, '-')}`;
    if (field.type === 'textarea') {
      return `<div class="form-field full"><label for="${id}">${esc(field.label)}</label><textarea class="textarea site-textarea" id="${id}" data-site-key="${esc(field.key)}">${esc(value)}</textarea></div>`;
    }
    return `<div class="form-field"><label for="${id}">${esc(field.label)}</label><input class="input" id="${id}" data-site-key="${esc(field.key)}" type="text" value="${esc(value)}"></div>`;
  }

  function siteTemplate() {
    const sections = [...new Set(state.siteFields.map(field => field.section))];
    const sectionMarkup = sections.map(section => {
      const fields = state.siteFields.filter(field => field.section === section);
      const sectionLabel = fields[0]?.section_label || section;
      return `<section class="panel site-section"><div class="panel-header"><div><h3 class="panel-title">${esc(sectionLabel)}</h3><p class="panel-subtitle">Тексты и данные, которые видит покупатель</p></div></div><div class="form-grid">${fields.map(siteFieldMarkup).join('')}</div></section>`;
    }).join('');
    const pages = Object.entries(state.siteContent.info_pages).map(([slug, page]) => `
      <details class="panel site-page-panel">
        <summary><strong>${esc(page.title)}</strong><span>/store/info/${esc(slug)}</span></summary>
        <div class="form-grid">
          <div class="form-field full"><label>Заголовок страницы</label><input class="input" data-page-title="${esc(slug)}" type="text" value="${esc(page.title)}"></div>
          <div class="form-field full"><label>Абзацы</label><textarea class="textarea site-textarea" data-page-body="${esc(slug)}">${esc(page.paragraphs.join('\\n\\n'))}</textarea><span class="form-hint">Разделяйте абзацы пустой строкой.</span></div>
        </div>
      </details>`).join('');
    return `
      <div class="page-heading"><div><h2>Содержимое сайта</h2><p>Одна настройка для всего сайта. Товары, заказы и пункты выдачи остаются отдельными разделами.</p></div><div class="heading-actions"><a class="button button-secondary" href="/store/" target="_blank" rel="noopener">Открыть сайт</a></div></div>
      <form id="site-content-form">
        <div class="site-sections">${sectionMarkup}</div>
        <section class="panel site-pages-section"><div class="panel-header"><div><h3 class="panel-title">Информационные страницы</h3><p class="panel-subtitle">Заголовки и тексты открываются по прежним адресам</p></div></div><div class="site-page-list">${pages}</div></section>
        <div class="site-save-bar"><span>Изменения применяются сразу после сохранения.</span><button class="button button-primary" type="submit">${icon('check')} Сохранить сайт</button></div>
      </form>`;
  }

  async function renderSite() {
    const view = state.view;
    loading('Загружаем содержимое сайта…');
    try {
      const data = await api('/api/site-content');
      if (state.view !== view) return;
      state.siteContent = data.content;
      state.siteFields = data.fields || [];
      main.innerHTML = siteTemplate();
    } catch (error) {
      if (state.view === view) errorState(error);
    }
  }

  async function saveSite(form) {
    const content = JSON.parse(JSON.stringify(state.siteContent));
    form.querySelectorAll('[data-site-key]').forEach(input => {
      content.texts[input.dataset.siteKey] = input.value;
    });
    Object.keys(content.info_pages).forEach(slug => {
      const title = Array.from(form.querySelectorAll('[data-page-title]')).find(input => input.dataset.pageTitle === slug);
      const body = Array.from(form.querySelectorAll('[data-page-body]')).find(input => input.dataset.pageBody === slug);
      content.info_pages[slug] = {
        title: title ? title.value : content.info_pages[slug].title,
        paragraphs: body ? body.value.split(/\n\s*\n/).map(value => value.trim()).filter(Boolean) : content.info_pages[slug].paragraphs,
      };
    });
    const button = form.querySelector('[type="submit"]');
    if (button) { button.disabled = true; button.textContent = 'Сохраняем…'; }
    try {
      const result = await api('/api/site-content', { method: 'PUT', body: JSON.stringify({ content }) });
      state.siteContent = result.content;
      toast('Содержимое сайта сохранено');
      await renderSite();
    } catch (error) {
      toast(error.message, 'error');
      if (button) { button.disabled = false; button.innerHTML = `${icon('check')} Сохранить сайт`; }
    }
  }

  function pickupTemplate() {
    const cards = state.pickupPoints.map(point => `
      <section class="panel pickup-admin-card">
        <div class="panel-header"><div><h3 class="panel-title">${esc(point.name)}</h3><p class="panel-subtitle">${esc(point.code)} · ${esc(point.address)}</p></div><div class="row-actions"><button class="row-action" data-action="edit-pickup" data-id="${point.id}" title="Редактировать">${icon('edit')}</button></div></div>
        <div class="pickup-admin-details"><span>${esc(point.phone || 'Телефон не указан')}</span><span>${esc(point.schedule || 'График не указан')}</span>${point.map_url ? `<a href="${esc(point.map_url)}" target="_blank" rel="noopener noreferrer">Открыть карту ↗</a>` : ''}</div>
      </section>`).join('');
    return `<div class="page-heading"><div><h2>Пункты выдачи</h2><p>Отдельная сущность: адреса, телефоны, графики и карты используются в витрине и заказах.</p></div><div class="heading-actions"><button class="button button-primary" data-action="add-pickup">${icon('plus')} Добавить пункт</button></div></div><div class="pickup-admin-grid">${cards || '<div class="panel empty-state">Пунктов выдачи пока нет</div>'}</div>`;
  }

  async function renderPickups() {
    const view = state.view;
    loading('Загружаем пункты выдачи…');
    try {
      const data = await api('/api/pickup-points');
      if (state.view !== view) return;
      state.pickupPoints = data.pickup_points || [];
      main.innerHTML = pickupTemplate();
    } catch (error) {
      if (state.view === view) errorState(error);
    }
  }

  function pickupFormMarkup(point = {}) {
    const id = point.id || '';
    const field = (label, name, required = false) => `<div class="form-field${name === 'address' || name === 'map_url' || name === 'map_embed_url' ? ' full' : ''}"><label for="pickup-${name}">${esc(label)}${required ? ' <span class="required">*</span>' : ''}</label><input class="input" id="pickup-${name}" name="${name}" type="text" value="${esc(point[name] || '')}"${required ? ' required' : ''}></div>`;
    return `<div class="modal-backdrop"><div class="modal modal-large" role="dialog" aria-modal="true" aria-label="Пункт выдачи"><div class="modal-header"><div><h2>${id ? 'Редактирование пункта' : 'Новый пункт выдачи'}</h2><p>Эти данные не смешиваются с текстами сайта</p></div><button class="modal-close" data-action="close-modal" aria-label="Закрыть">${icon('close')}</button></div><form id="pickup-point-form" data-id="${id}"><div class="modal-body"><div class="form-grid">
      ${field('Код', 'code', true)}${field('Название', 'name', true)}
      ${field('Адрес', 'address', true)}${field('График', 'schedule')}
      ${field('Телефон', 'phone')}${field('Телефон для tel:', 'phone_href')}
      ${field('Ссылка на Яндекс Карты', 'map_url')}${field('Ссылка для встраиваемой карты', 'map_embed_url')}
    </div></div><div class="modal-footer">${id ? `<button type="button" class="button button-danger" data-action="delete-pickup" data-id="${id}">${icon('trash')} Удалить</button>` : ''}<button type="button" class="button button-secondary" data-action="close-modal">Отмена</button><button type="submit" class="button button-primary">${icon('check')} Сохранить</button></div></form></div></div>`;
  }

  async function openPickupForm(id = null) {
    let point = {};
    if (id) point = state.pickupPoints.find(item => item.id === Number(id)) || {};
    modalRoot.innerHTML = pickupFormMarkup(point);
  }

  async function savePickup(form) {
    const id = form.dataset.id;
    const data = Object.fromEntries(new FormData(form).entries());
    const button = form.querySelector('[type="submit"]');
    if (button) { button.disabled = true; button.textContent = 'Сохраняем…'; }
    try {
      await api(id ? `/api/pickup-points/${id}` : '/api/pickup-points', { method: id ? 'PUT' : 'POST', body: JSON.stringify(data) });
      closeModal();
      toast(id ? 'Пункт выдачи обновлён' : 'Пункт выдачи добавлен');
      if (state.view === 'pickups') await renderPickups();
    } catch (error) {
      toast(error.message, 'error');
      if (button) { button.disabled = false; button.innerHTML = `${icon('check')} Сохранить`; }
    }
  }

  async function deletePickup(id) {
    if (!window.confirm('Удалить этот пункт выдачи?')) return;
    try {
      await api(`/api/pickup-points/${id}`, { method: 'DELETE' });
      closeModal();
      toast('Пункт выдачи удалён');
      if (state.view === 'pickups') await renderPickups();
    } catch (error) { toast(error.message, 'error'); }
  }

  function detailItem(label, value) {
    return `<div class="detail-item"><div class="detail-label">${esc(label)}</div><div class="detail-value">${value === null || value === undefined || value === '' ? '—' : esc(value)}</div></div>`;
  }

  function closeModal() {
    modalRoot.innerHTML = '';
    state.currentProduct = null;
  }

  async function openProduct(id) {
    try {
      const product = await api(`/api/products/${id}`);
      state.currentProduct = product;
      const descriptions = [
        ['Описание', product.description], ['Краткая характеристика', product.short_description], ['Полная характеристика', product.characteristics],
      ].filter(([, value]) => value);
      modalRoot.innerHTML = `<div class="modal-backdrop"><div class="modal modal-large" role="dialog" aria-modal="true" aria-label="Карточка товара"><div class="modal-header"><div><h2>Карточка товара</h2><p>${esc(product.sku)} · ${esc(product.source_file || 'ручное добавление')}</p></div><button class="modal-close" data-action="close-modal" aria-label="Закрыть">${icon('close')}</button></div><div class="modal-body">
        <div class="detail-hero">${imageMarkup(product, true)}<div class="detail-hero-info"><h3>${esc(product.name)}</h3><div class="detail-hero-meta">${stockBadge(product.stock_state)}<span class="tag">${esc(product.brand || 'Без бренда')}</span></div></div></div>
        <div class="detail-grid">${detailItem('Артикул', product.sku)}${detailItem('Розничная цена', fmtPrice(product.retail_price))}${detailItem('Оптовая цена', fmtPrice(product.wholesale_price))}${detailItem('Категория', product.category)}${detailItem('Подкатегория', product.subcategory)}${detailItem('Поставщик', product.supplier)}${detailItem('Страна', product.country)}${detailItem('Производитель', product.manufacturer)}${detailItem('Единица измерения', product.unit)}${detailItem('Минимальное количество', product.min_quantity)}${detailItem('Срок доставки', fmtDate(product.delivery_time, false))}${detailItem('Стоимость доставки', product.delivery_cost)}${detailItem('Гарантия, мес.', product.warranty_months)}${detailItem('Длина', product.length)}${detailItem('Ширина', product.width)}${detailItem('Высота', product.height)}${detailItem('Вес', product.weight)}${detailItem('Обновлён', fmtDate(product.updated_at))}</div>
        ${descriptions.map(([label, value]) => `<div class="description-block"><h4>${esc(label)}</h4><div class="description-text">${textWithBreaks(value)}</div></div>`).join('')}
        <details class="raw-details"><summary>Исходные данные из XLSX</summary><pre>${esc(JSON.stringify(product.raw_json || {}, null, 2))}</pre></details>
      </div><div class="modal-footer"><button class="button button-danger" data-action="delete-product" data-id="${product.id}">${icon('trash')} Удалить</button><button class="button button-secondary" data-action="edit-product" data-id="${product.id}">${icon('edit')} Редактировать</button><button class="button button-primary" data-action="close-modal">Готово</button></div></div></div>`;
    } catch (error) { toast(error.message, 'error'); }
  }

  function formField(label, name, value, options = {}) {
    const { type = 'text', full = false, placeholder = '', required = false, hint = '' } = options;
    return `<div class="form-field${full ? ' full' : ''}"><label for="field-${name}">${esc(label)}${required ? ' <span class="required">*</span>' : ''}</label><input class="input" id="field-${name}" name="${name}" type="${type}" value="${esc(value ?? '')}" placeholder="${esc(placeholder)}"${required ? ' required' : ''}${type === 'number' ? ' step="any"' : ''}>${hint ? `<span class="form-hint">${esc(hint)}</span>` : ''}</div>`;
  }

  function formArea(label, name, value, full = true) {
    return `<div class="form-field${full ? ' full' : ''}"><label for="field-${name}">${esc(label)}</label><textarea class="textarea" id="field-${name}" name="${name}" placeholder="${esc(label)}">${esc(value || '')}</textarea></div>`;
  }

  async function openProductForm(id = null) {
    let product = {};
    try {
      if (id) product = state.currentProduct && state.currentProduct.id === Number(id) ? state.currentProduct : await api(`/api/products/${id}`);
      const isEdit = Boolean(id);
      const stockOptions = Object.entries(stockLabels).map(([value, label]) => `<option value="${value}"${(product.stock_state || 'unknown') === value ? ' selected' : ''}>${esc(label)}</option>`).join('');
      modalRoot.innerHTML = `<div class="modal-backdrop"><div class="modal modal-large" role="dialog" aria-modal="true" aria-label="${isEdit ? 'Редактирование' : 'Новый'} товар"><div class="modal-header"><div><h2>${isEdit ? 'Редактирование товара' : 'Новый товар'}</h2><p>${isEdit ? esc(product.sku) : 'Заполните обязательные поля — остальное можно дополнить позже'}</p></div><button class="modal-close" data-action="close-modal" aria-label="Закрыть">${icon('close')}</button></div><form id="product-form" data-id="${id || ''}"><div class="modal-body"><div class="form-grid">
        <div class="form-section-title">Основная информация</div>
        ${formField('Артикул', 'sku', product.sku, { required: true, placeholder: 'Например, ART-001' })}
        ${formField('Наименование', 'name', product.name, { required: true, placeholder: 'Название товара' })}
        ${formField('Поставщик', 'supplier', product.supplier)}
        ${formField('Бренд', 'brand', product.brand)}
        ${formField('Категория', 'category', product.category)}
        ${formField('Подкатегория', 'subcategory', product.subcategory)}
        <div class="form-section-title">Цены и наличие</div>
        ${formField('Розничная цена, ₽', 'retail_price', product.retail_price, { type: 'number' })}
        ${formField('Оптовая цена, ₽', 'wholesale_price', product.wholesale_price, { type: 'number' })}
        ${formField('Рекомендованная цена, ₽', 'recommended_price', product.recommended_price, { type: 'number' })}
        ${formField('Минимальное количество', 'min_quantity', product.min_quantity || 1, { type: 'number' })}
        <div class="form-field"><label for="field-stock_state">Статус наличия</label><select class="select" id="field-stock_state" name="stock_state">${stockOptions}</select></div>
        ${formField('Примечание об остатке', 'stock_note', product.stock_note)}
        ${formField('Ссылка на изображение', 'image_url', product.image_url, { full: true, placeholder: 'https://…' })}
        <div class="form-section-title">Описание и характеристики</div>
        ${formArea('Описание', 'description', product.description)}
        ${formArea('Краткая характеристика', 'short_description', product.short_description)}
        ${formArea('Полная характеристика', 'characteristics', product.characteristics)}
        <div class="form-section-title">Доставка и размеры</div>
        ${formField('Срок доставки', 'delivery_time', product.delivery_time)}
        ${formField('Стоимость доставки', 'delivery_cost', product.delivery_cost)}
        ${formField('Гарантия, мес.', 'warranty_months', product.warranty_months, { type: 'number' })}
        ${formField('Длина', 'length', product.length)}
        ${formField('Ширина', 'width', product.width)}
        ${formField('Высота', 'height', product.height)}
        ${formField('Вес', 'weight', product.weight)}
        <div class="form-field full"><label class="form-hint" style="display:flex;align-items:center;gap:8px"><input type="checkbox" name="is_new" value="1"${product.is_new ? ' checked' : ''}> Отметить товар как новинку</label></div>
      </div></div><div class="modal-footer"><button type="button" class="button button-secondary" data-action="close-modal">Отмена</button><button type="submit" class="button button-primary" id="save-product">${icon('check')} ${isEdit ? 'Сохранить изменения' : 'Добавить товар'}</button></div></form></div></div>`;
    } catch (error) { toast(error.message, 'error'); }
  }

  async function saveProduct(form) {
    const id = form.dataset.id;
    const data = Object.fromEntries(new FormData(form).entries());
    data.is_new = form.querySelector('[name="is_new"]').checked ? 1 : 0;
    const button = document.getElementById('save-product');
    if (button) { button.disabled = true; button.textContent = 'Сохраняем…'; }
    try {
      await api(id ? `/api/products/${id}` : '/api/products', { method: id ? 'PUT' : 'POST', body: JSON.stringify(data) });
      closeModal();
      toast(id ? 'Изменения сохранены' : 'Товар добавлен в каталог');
      await Promise.all([refreshDashboard(), loadFacets()]);
      if (state.view === 'products') await renderProducts();
      if (state.view === 'overview') await renderOverview();
      if (state.view === 'categories') await renderCategories();
    } catch (error) {
      toast(error.message, 'error');
      if (button) { button.disabled = false; button.innerHTML = `${icon('check')} Сохранить`; }
    }
  }

  async function deleteProduct(id) {
    const product = state.currentProduct && state.currentProduct.id === Number(id) ? state.currentProduct : null;
    const message = product ? `Удалить «${product.name}» из каталога?` : 'Удалить этот товар из каталога?';
    if (!window.confirm(message)) return;
    try {
      await api(`/api/products/${id}`, { method: 'DELETE' });
      closeModal();
      toast('Товар удалён');
      await Promise.all([refreshDashboard(), loadFacets()]);
      if (state.view === 'products') await renderProducts();
      if (state.view === 'overview') await renderOverview();
      if (state.view === 'categories') await renderCategories();
    } catch (error) { toast(error.message, 'error'); }
  }

  function clearFilters() {
    state.filters = { search: '', category: '', subcategory: '', supplier: '', brand: '', stock: '', sort: 'updated_at_desc' };
    state.page = 1;
    globalSearch.value = '';
    renderProducts();
  }

  function exportCatalog() {
    const params = new URLSearchParams({ format: 'csv' });
    if (state.view === 'products') {
      Object.entries(state.filters).forEach(([key, value]) => { if (value && key !== 'sort') params.set(key, value); });
    }
    window.location.href = `/api/export?${params.toString()}`;
    toast('Формируем CSV-файл');
  }

  function handleAction(action, element) {
    const id = element.dataset.id;
    if (action === 'open-product') openProduct(id);
    if (action === 'edit-product') openProductForm(id);
    if (action === 'delete-product') deleteProduct(id);
    if (action === 'close-modal') closeModal();
    if (action === 'add-product') openProductForm();
    if (action === 'add-pickup') openPickupForm();
    if (action === 'edit-pickup') openPickupForm(id);
    if (action === 'delete-pickup') deletePickup(id);
    if (action === 'view-products') setView('products');
    if (action === 'go-import') setView('import');
    if (action === 'view-category') {
      state.filters.category = element.dataset.category || '';
      state.filters.subcategory = '';
      state.page = 1;
      setView('products');
    }
    if (action === 'clear-filters') clearFilters();
    if (action === 'page') { state.page = Number(element.dataset.page); renderProducts(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
    if (action === 'retry') setView(state.view);
    if (action === 'export-products') exportCatalog();
    if (action === 'download-template') window.location.href = '/api/template';
    if (action === 'choose-file') document.getElementById('file-input')?.click();
    if (action === 'clear-file') { state.importFile = null; updateSelectedFile(); }
    if (action === 'start-import') startImport();
    if (action === 'publish-site') publishSite();
    if (action === 'publish-import') publishSite(Number(element.dataset.id));
    if (action === 'clear-site') clearSite();
  }

  function bindEvents() {
    document.querySelectorAll('.nav-item[data-view]').forEach(item => item.addEventListener('click', () => setView(item.dataset.view)));
    document.getElementById('add-button').addEventListener('click', () => openProductForm());
    document.getElementById('export-button').addEventListener('click', exportCatalog);
    document.getElementById('mobile-menu').addEventListener('click', () => sidebar.classList.toggle('open'));

    globalSearch.addEventListener('input', event => {
      state.filters.search = event.target.value;
      state.page = 1;
      window.clearTimeout(searchTimer);
      if (state.view !== 'products') setView('products');
      else searchTimer = window.setTimeout(() => renderProducts(), 300);
    });
    globalSearch.addEventListener('keydown', event => {
      if (event.key === 'Enter') { window.clearTimeout(searchTimer); if (state.view === 'products') renderProducts(); }
    });

    main.addEventListener('click', event => {
      // The programmatic click on the hidden file input also bubbles through
      // the dropzone; do not recursively open the file picker.
      if (event.target.id === 'file-input') return;
      const element = event.target.closest('[data-action]');
      if (element) handleAction(element.dataset.action, element);
    });
    main.addEventListener('submit', event => {
      if (event.target.id === 'site-content-form') { event.preventDefault(); saveSite(event.target); }
    });
    main.addEventListener('input', event => {
      if (event.target.dataset.filter === 'search') {
        state.filters.search = event.target.value;
        state.page = 1;
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(() => renderProducts({ focusSearch: true }), 300);
      }
    });
    main.addEventListener('change', event => {
      const filter = event.target.dataset.filter;
      if (filter) {
        state.filters[filter] = event.target.value;
        state.page = 1;
        renderProducts();
      }
      if (event.target.id === 'file-input') chooseFile(event.target.files[0]);
    });
    main.addEventListener('dragover', event => {
      const zone = event.target.closest('#dropzone');
      if (zone) { event.preventDefault(); zone.classList.add('dragover'); }
    });
    main.addEventListener('dragleave', event => {
      const zone = event.target.closest('#dropzone');
      if (zone) zone.classList.remove('dragover');
    });
    main.addEventListener('drop', event => {
      const zone = event.target.closest('#dropzone');
      if (zone) { event.preventDefault(); zone.classList.remove('dragover'); chooseFile(event.dataTransfer.files[0]); }
    });

    modalRoot.addEventListener('click', event => {
      if (event.target.classList.contains('modal-backdrop')) { closeModal(); return; }
      const element = event.target.closest('[data-action]');
      if (element) handleAction(element.dataset.action, element);
    });
    modalRoot.addEventListener('submit', event => {
      if (event.target.id === 'product-form') { event.preventDefault(); saveProduct(event.target); }
      if (event.target.id === 'pickup-point-form') { event.preventDefault(); savePickup(event.target); }
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') closeModal(); });
  }

  bindEvents();
  loadFacets().catch(error => toast(error.message, 'error'));
  setView('overview');
})();
