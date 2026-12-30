<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// PHP's built-in development server can serve existing static assets directly.
// Apache uses .htaccess for the same purpose in production.
if (PHP_SAPI === 'cli-server') {
    $candidate = realpath(__DIR__ . $path);
    $publicRoot = realpath(__DIR__);
    if ($path !== '/index.html' && $candidate !== false && is_file($candidate) && $publicRoot !== false && strpos($candidate, $publicRoot . DIRECTORY_SEPARATOR) === 0) {
        return false;
    }
}

require dirname(__DIR__) . '/src/bootstrap.php';

function redirectTo(string $location, int $status = 302): void
{
    header('Location: ' . $location, true, $status);
    exit;
}

function isApiRequest(): bool
{
    $path = (string)($_SERVER['REQUEST_URI'] ?? '');
    return $path === '/api' || strpos($path, '/api/') === 0;
}

function shop(): Shop
{
    static $instance = null;
    if (!$instance instanceof Shop) {
        $instance = new Shop(Database::connection());
    }
    return $instance;
}

function requestedPriceType(): string
{
    $requested = (string)($_REQUEST['price_type'] ?? ($_SESSION['price_type'] ?? 'retail'));
    $type = shop()->priceType($requested);
    $_SESSION['price_type'] = $type;
    return $type;
}

function checkoutView(Shop $shop, array $items, array $form = [], array $errors = [], ?array $delivery = null): array
{
    $defaults = [
        'customer_name' => '', 'customer_phone' => '', 'customer_email' => '',
        'pickup_point' => '', 'comment' => '', 'payment_method' => 'store',
        'contact_channels' => [], 'contact_details' => [],
    ];
    return array_merge(storeViewData($shop), [
        'items' => $items,
        'form' => array_merge($defaults, $form),
        'errors' => $errors,
        'delivery' => $delivery ?? $shop->delivery($items),
        'priceType' => $form['price_type'] ?? requestedPriceType(),
    ]);
}

function showOrder(Shop $shop, int $id, array $form = [], array $errors = [], ?string $notice = null, int $status = 200): void
{
    $order = $shop->orderWithItems($id);
    if ($order === null) {
        throw new CmsException('Заказ не найден.', 404);
    }
    http_response_code($status);
    renderPage('store/success', array_merge(storeViewData($shop), [
        'order' => $order,
        'items' => $order['items'],
        'form' => $form,
        'errors' => $errors,
        'notice' => $notice,
    ]), ($order['order_type'] === 'preorder' ? 'Предзаказ' : 'Заказ') . ' ' . $order['order_number']);
}

function handleStore(string $path, string $method): void
{
    $shop = shop();
    if ($path === '/' || $path === '/store' || $path === '/store/') {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            throw new CmsException('Метод не поддерживается.', 405);
        }
        $query = $_GET;
        $result = $shop->catalog($query);
        renderPage('store/catalog', array_merge(storeViewData($shop), [
            'result' => $result,
            'facets' => $shop->facets(),
            'query' => $query,
        ]), 'Каталог');
        return;
    }
    if (preg_match('#^/store/product/(\d+)$#', $path, $matches)) {
        $product = $shop->find((int)$matches[1]);
        if ($product === null) {
            throw new CmsException('Товар не найден.', 404);
        }
        renderPage('store/product', array_merge(storeViewData($shop), ['product' => $product]), $product['name']);
        return;
    }
    if (preg_match('#^/store/cart/add/(\d+)$#', $path, $matches) && $method === 'POST') {
        Security::requireCsrf();
        requestedPriceType();
        $shop->addToCart((int)$matches[1], max(1, (int)($_POST['quantity'] ?? 1)));
        redirectTo('/store/cart');
    }
    if ($path === '/store/cart' && in_array($method, ['GET', 'HEAD'], true)) {
        $priceType = requestedPriceType();
        $items = $shop->cartItems($priceType);
        renderPage('store/cart', array_merge(storeViewData($shop), [
            'items' => $items,
            'delivery' => $shop->delivery($items),
            'priceType' => $priceType,
        ]), 'Корзина');
        return;
    }
    if (preg_match('#^/store/cart/change/(\d+)$#', $path, $matches) && $method === 'POST') {
        Security::requireCsrf();
        requestedPriceType();
        $shop->changeCart((int)$matches[1], (int)($_POST['quantity'] ?? 0));
        redirectTo('/store/cart');
    }
    if ($path === '/store/cart/clear' && $method === 'POST') {
        Security::requireCsrf();
        $shop->saveCart([]);
        redirectTo('/store/cart');
    }
    if ($path === '/store/checkout' && $method === 'GET') {
        $items = $shop->cartItems(requestedPriceType());
        if (!$items) {
            redirectTo('/store/cart');
        }
        renderPage('store/checkout', checkoutView($shop, $items), 'Оформление заказа');
        return;
    }
    if ($path === '/store/checkout' && $method === 'POST') {
        Security::requireCsrf();
        $priceType = requestedPriceType();
        $items = $shop->cartItems($priceType);
        if (!$items) {
            redirectTo('/store/cart');
        }
        try {
            $created = $shop->createOrder($_POST);
            redirectTo('/store/order/success?order_id=' . $created['id'] . '&token=' . rawurlencode($created['token']));
        } catch (CmsException $error) {
            $details = $error->details();
            if (isset($details['errors'])) {
                http_response_code($error->status());
                renderPage('store/checkout', checkoutView($shop, $details['items'] ?? $items, $details['form'] ?? [], $details['errors'], $details['delivery'] ?? null), 'Оформление заказа');
                return;
            }
            throw $error;
        }
    }
    if ($path === '/store/order/success' && in_array($method, ['GET', 'HEAD'], true)) {
        $id = (int)($_GET['order_id'] ?? 0);
        $token = (string)($_GET['token'] ?? ($_GET['customer_token'] ?? ''));
        $shop->authorizedOrder($id, $token);
        showOrder($shop, $id);
        return;
    }
    if (preg_match('#^/store/(?:preorder|order)/(\d+)/(?:finalize|confirm)$#', $path, $matches) && $method === 'POST') {
        $id = (int)$matches[1];
        $token = (string)($_POST['customer_token'] ?? ($_POST['token'] ?? ($_GET['token'] ?? '')));
        $shop->authorizedOrder($id, $token);
        Security::requireCsrf($token, true);
        try {
            if (substr($path, -8) === '/confirm') {
                $shop->confirmOrder($id, $_POST, $token);
            } else {
                $shop->finalizeOrder($id, $_POST, $token);
            }
            redirectTo('/store/order/success?order_id=' . $id . '&token=' . rawurlencode($token));
        } catch (CmsException $error) {
            $details = $error->details();
            if ($error->status() === 409) {
                showOrder($shop, $id, [], [], $error->getMessage(), 409);
                return;
            }
            if (isset($details['errors'])) {
                showOrder($shop, $id, $details['form'] ?? [], $details['errors'], null, $error->status());
                return;
            }
            throw $error;
        }
    }
    if (preg_match('#^/store/info/([a-z_]+)$#', $path, $matches) && in_array($method, ['GET', 'HEAD'], true)) {
        $pages = [
            'about' => ['О магазине', ['Наличие товаров, сроки и условия получения подтверждаются менеджером.', 'Вы можете выбрать самовывоз из Мира или Корелич.']],
            'delivery' => ['Доставка и самовывоз', ['Стоимость доставки рассчитывается при оформлении заказа.', 'Если условия требуют согласования, заказ становится предзаказом. Менеджер свяжется с вами.']],
            'payment' => ['Оплата', ['Доступны оплата в магазине и выбор ЕРИП как способа оплаты.', 'Онлайн-платёж на сайте не выполняется.']],
            'contacts' => ['Контакты', ['Интернет-магазин работает по будням с 08:30 до 17:00.', 'Телефон менеджера: +375 29 122-81-19.']],
            'returns' => ['Возврат и обмен', ['Условия возврата и обмена согласовываются с менеджером.']],
            'privacy' => ['Политика обработки персональных данных', ['Контактные данные заказа используются для обработки заказа и отправки ссылки менеджером.']],
            'terms' => ['Условия продажи', ['Цены, наличие и условия получения подтверждаются менеджером.']],
        ];
        $page = $matches[1];
        if (!isset($pages[$page])) {
            throw new CmsException('Страница не найдена.', 404);
        }
        renderPage('store/info', array_merge(storeViewData($shop), [
            'title' => $pages[$page][0],
            'paragraphs' => $pages[$page][1],
            'points' => in_array($page, ['contacts', 'delivery'], true) ? $shop->pickupPoints() : [],
        ]), $pages[$page][0]);
        return;
    }
    throw new CmsException('Страница не найдена.', 404);
}

function handleAdmin(string $path, string $method): void
{
    if ($path === '/admin/login') {
        $configured = (bool)(Config::get('admin.password_hash', '') || Config::get('admin.password', '') || !Config::get('admin.auth_required', true));
        $next = (string)($_REQUEST['next'] ?? '/admin/orders');
        if (!str_starts_with($next, '/') || str_starts_with($next, '//') || strpos($next, '\\') !== false) {
            $next = '/admin/orders';
        }
        if (!Config::get('admin.auth_required', true) || Security::adminAuthenticated()) {
            redirectTo($next);
        }
        if ($method === 'POST') {
            Security::requireCsrf();
            if (!$configured) {
                http_response_code(503);
                renderTemplate('admin/login', ['error' => 'Админ-пароль не настроен. Задайте CMS_ADMIN_PASSWORD_HASH или CMS_ADMIN_PASSWORD.', 'next' => $next, 'configured' => false]);
                return;
            }
            if (Security::login((string)($_POST['password'] ?? ''))) {
                redirectTo($next);
            }
            http_response_code(401);
            renderTemplate('admin/login', ['error' => 'Неверный пароль администратора.', 'next' => $next, 'configured' => true]);
            return;
        }
        renderTemplate('admin/login', ['error' => null, 'next' => $next, 'configured' => $configured]);
        return;
    }
    if ($path === '/admin/logout' && $method === 'POST') {
        Security::requireAdmin();
        Security::requireCsrf();
        Security::logout();
        redirectTo('/admin/login');
    }
    Security::requireAdmin();
    if ($path === '/admin' || $path === '/admin/' || $path === '/index.html') {
        redirectTo('/admin/orders');
    }
    if ($path === '/admin/catalog' && in_array($method, ['GET', 'HEAD'], true)) {
        $html = file_get_contents(__DIR__ . '/index.html');
        $html = str_replace('{{CSRF_TOKEN}}', Security::csrfToken(), $html);
        if (strpos($html, 'name="csrf-token"') === false) {
            $html = str_replace('</head>', '<meta name="csrf-token" content="' . e(Security::csrfToken()) . '"></head>', $html);
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        return;
    }
    if ($path === '/admin/orders' && in_array($method, ['GET', 'HEAD'], true)) {
        $selected = isset($_GET['status']) && $_GET['status'] !== '' ? (string)$_GET['status'] : null;
        $orders = shop()->orders($selected);
        renderPage('admin/orders', [
            'orders' => $orders,
            'statistics' => shop()->statistics(),
            'selectedStatus' => $selected,
        ], 'Заказы', 'admin_layout');
        return;
    }
    if (preg_match('#^/admin/orders/(\d+)/status$#', $path, $matches) && $method === 'POST') {
        Security::requireCsrf();
        shop()->updateOrder((int)$matches[1], $_POST);
        redirectTo('/admin/orders');
    }
    if (preg_match('#^/admin/orders/(\d+)/(?:mark-sent|send-link)$#', $path, $matches) && $method === 'POST') {
        Security::requireCsrf();
        if (($_POST['action'] ?? '') !== 'mark_sent') {
            throw new CmsException('Автоматическая отправка отключена. Скопируйте ссылку и отправьте её вручную.', 400);
        }
        shop()->markSent((int)$matches[1]);
        redirectTo('/admin/orders');
    }
    throw new CmsException('Страница не найдена.', 404);
}

function handleApi(string $path, string $method): void
{
    if ($path === '/api/health' && $method === 'GET') {
        Database::connection();
        jsonResponse(['ok' => true, 'database' => Database::driver(), 'max_products' => maxProducts()]);
    }
    Security::requireAdmin();
    $repository = shop()->repository();
    $unsafe = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    if ($unsafe) {
        Security::requireCsrf();
    }
    if ($path === '/api/dashboard' && $method === 'GET') {
        jsonResponse($repository->dashboard());
    }
    if ($path === '/api/facets' && $method === 'GET') {
        jsonResponse($repository->facets());
    }
    if ($path === '/api/products' && $method === 'GET') {
        jsonResponse($repository->products($_GET));
    }
    if ($path === '/api/products' && $method === 'POST') {
        jsonResponse($repository->create(requestJson()), 201);
    }
    if ($path === '/api/imports' && $method === 'GET') {
        jsonResponse(['imports' => $repository->imports()]);
    }
    if ($path === '/api/import' && $method === 'POST') {
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            throw new CmsException('Выберите XLSX-файл.');
        }
        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new CmsException('Не удалось загрузить файл. Проверьте лимит upload_max_filesize.', 413);
        }
        $filename = basename(str_replace('\\', '/', (string)$file['name']));
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new CmsException('Поддерживаются только файлы .xlsx.');
        }
        if ((int)$file['size'] > 50 * 1024 * 1024) {
            throw new CmsException('Файл слишком большой. Максимум 50 МБ.', 413);
        }
        $importer = new XlsxImporter(Database::connection(), maxProducts());
        jsonResponse($importer->import((string)$file['tmp_name'], $filename), 201);
    }
    if ($path === '/api/export' && $method === 'GET') {
        $result = $repository->products($_GET, false);
        $format = strtolower((string)($_GET['format'] ?? 'csv'));
        if ($format === 'json') {
            header('Content-Disposition: attachment; filename=products.json');
            jsonResponse($result['products']);
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=products.csv');
        $output = fopen('php://output', 'w');
        fprintf($output, "\xEF\xBB\xBF");
        fputcsv($output, array_column(exportFields(), 1));
        foreach ($result['products'] as $product) {
            $row = [];
            foreach (exportFields() as [$field, $label]) {
                $row[] = $product[$field] ?? '';
            }
            fputcsv($output, $row);
        }
        fclose($output);
        exit;
    }
    if ($path === '/api/template' && $method === 'GET') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=import-template.csv');
        $output = fopen('php://output', 'w');
        fprintf($output, "\xEF\xBB\xBF");
        fputcsv($output, array_column(array_values(array_filter(exportFields(), static fn($item) => !in_array($item[0], ['stock_state', 'source_file', 'source_row'], true))), 1));
        fclose($output);
        exit;
    }
    if (preg_match('#^/api/products/(\d+)$#', $path, $matches)) {
        $id = (int)$matches[1];
        if ($method === 'GET') {
            $product = $repository->find($id);
            if ($product === null) {
                throw new CmsException('Товар не найден.', 404);
            }
            jsonResponse($product);
        }
        if ($method === 'PUT') {
            jsonResponse($repository->update($id, requestJson()));
        }
        if ($method === 'DELETE') {
            if (!$repository->delete($id)) {
                throw new CmsException('Товар не найден.', 404);
            }
            jsonResponse(['ok' => true, 'id' => $id]);
        }
    }
    if ($path === '/api/orders' && $method === 'GET') {
        jsonResponse(['orders' => shop()->orders()]);
    }
    if (preg_match('#^/api/orders/(\d+)$#', $path, $matches) && $method === 'GET') {
        $order = shop()->orderWithItems((int)$matches[1]);
        if ($order === null) {
            throw new CmsException('Заказ не найден', 404);
        }
        jsonResponse($order);
    }
    throw new CmsException('Маршрут не найден.', 404);
}

try {
    if (isApiRequest()) {
        handleApi($path, $method);
    } elseif ($path === '/admin' || strpos($path, '/admin/') === 0 || $path === '/index.html') {
        handleAdmin($path, $method);
    } else {
        handleStore($path, $method);
    }
} catch (CmsException $error) {
    if (isApiRequest()) {
        apiError($error->getMessage(), $error->status(), $error->details());
    }
    http_response_code($error->status());
    renderPage('store/error', ['message' => $error->getMessage()], 'Ошибка');
} catch (InvalidArgumentException $error) {
    if (isApiRequest()) {
        apiError($error->getMessage(), 400);
    }
    http_response_code(400);
    renderPage('store/error', ['message' => $error->getMessage()], 'Ошибка');
} catch (PDOException $error) {
    if (isApiRequest() && (string)$error->getCode() === '23000') {
        apiError('Товар с таким артикулом уже существует.', 409);
    }
    error_log($error->getMessage());
    if (isApiRequest()) {
        apiError('Ошибка подключения или работы с базой данных.', 500);
    }
    http_response_code(500);
    renderPage('store/error', ['message' => 'Не удалось подключиться к базе данных. Проверьте настройки хостинга.'], 'Ошибка');
} catch (Throwable $error) {
    error_log($error->getMessage());
    if (isApiRequest()) {
        apiError('Внутренняя ошибка сервера. Проверьте журнал PHP.', 500);
    }
    http_response_code(500);
    renderPage('store/error', ['message' => 'Внутренняя ошибка сервера. Проверьте журнал PHP.'], 'Ошибка');
}

/** CSV columns use source XLSX labels wherever possible. */
function exportFields(): array
{
    return [
        ['sku', 'Артикул'], ['name', 'Наименование'], ['supplier', 'Поставщик'],
        ['category', 'Название категории'], ['subcategory', 'Название подкотегории'],
        ['barcode', 'Штрихкод'], ['brand', 'Бренд'], ['country', 'Страна изготовитель'],
        ['manufacturer', 'Производитель'], ['importer', 'Импортер'],
        ['retail_price', 'Розничная цена'], ['wholesale_price', 'Оптовая цена'],
        ['recommended_price', 'Рекомендованная цена'], ['stock_state', 'Статус наличия'],
        ['stock_note', 'Остаток товара'], ['stock_days', 'Остаток товара в днях'],
        ['is_new', 'Новинка'], ['unit', 'Единица измерения'],
        ['min_quantity', 'Минимальное количество'], ['image_url', 'Ссылка на картинку'],
        ['description', 'Описание'], ['short_description', 'Краткая характеристика'],
        ['characteristics', 'Полная характеристика'], ['delivery_time', 'Срок доставки'],
        ['delivery_cost', 'Стоимость доставки'], ['warranty_months', 'Срок гарантии в месяцах'],
        ['length', 'Длина товара'], ['width', 'Ширина товара'], ['height', 'Высота товара'],
        ['weight', 'Вес брутто'], ['source_file', 'Исходный файл'], ['source_row', 'Исходная строка'],
    ];
}
