<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// PHP's parse_str() keeps only the last repeated stock=value. Python's
// getlist() keeps every checkbox, so recover repeated storefront values from
// the original query string without changing any other route parameters.
$queryString = (string)($_SERVER['QUERY_STRING'] ?? '');
if ($queryString === '') {
    $queryString = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY) ?? '');
}
if ($queryString !== '' && preg_match_all('/(?:^|&)stock=([^&]*)/', $queryString, $stockMatches)) {
    $_GET['stock'] = array_map('urldecode', $stockMatches[1]);
}
$_REQUEST = array_merge($_GET, $_POST);

// Like Flask's getlist(), preserve repeated contact-channel fields. PHP's
// native form parser otherwise keeps only the last contact_channels value.
if ($method === 'POST') {
    $rawPost = file_get_contents('php://input');
    $rawPost = is_string($rawPost) ? $rawPost : '';
    $channelFields = ['contact_channels', 'contact_channels[]', 'channels', 'channels[]', 'contact_channel', 'send_via', 'send_channel', 'channel'];
    $channelValues = [];
    foreach ($channelFields as $field) {
        $values = [];
        if ($rawPost !== '') {
            $pattern = '/(?:^|&)' . preg_quote($field, '/') . '=([^&]*)/';
            if (preg_match_all($pattern, $rawPost, $matches)) {
                $values = array_map('urldecode', $matches[1]);
            }
        }
        if (!$values && isset($_POST[$field])) {
            $values = is_array($_POST[$field]) ? array_values($_POST[$field]) : [$_POST[$field]];
        }
        foreach ($values as $value) {
            if (is_scalar($value)) {
                $channelValues[] = (string)$value;
            }
        }
    }
    if ($channelValues) {
        $_POST['contact_channels'] = $channelValues;
        $_REQUEST = array_merge($_GET, $_POST);
    }
}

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
    header('Content-Type: text/html; charset=utf-8');
    $safe = e($location);
    echo "<!doctype html>\n<html lang=en>\n<title>Redirecting...</title>\n<h1>Redirecting...</h1>\n";
    echo '<p>You should be redirected automatically to the target URL: <a href="' . $safe . '">' . $safe . '</a>. If not, click the link.' . "\n";
    exit;
}

function storeRedirect(string $path, array $params = []): void
{
    $cart = (string)($_REQUEST['cart'] ?? $_GET['cart'] ?? '');
    if (preg_match('/^[a-f0-9]{32}$/D', $cart)) {
        $params['cart'] = $cart;
    }
    if (isset($_REQUEST['price_type'])) {
        $params['price_type'] = requestedPriceType();
    }
    redirectTo(url($path, $params));
}

function isApiRequest(): bool
{
    $path = (string)($_SERVER['REQUEST_URI'] ?? '');
    return strpos($path, '/api/') === 0;
}

/** Methods in the Python Flask URL map; null means no matching route. */
function routeMethods(string $path): ?array
{
    $apiMethods = [
        '/api/clear-site' => ['POST'], '/api/dashboard' => ['GET'],
        '/api/export' => ['GET'], '/api/facets' => ['GET'], '/api/health' => ['GET'],
        '/api/import' => ['POST'], '/api/imports' => ['GET'], '/api/orders' => ['GET'],
        '/api/pickup-points' => ['GET', 'POST'], '/api/products' => ['GET', 'POST'],
        '/api/publication' => ['GET'], '/api/publish' => ['POST'],
        '/api/search-suggestions' => ['GET'], '/api/site-content' => ['GET', 'PUT'],
        '/api/site/clear' => ['POST'], '/api/site/publication' => ['GET'],
        '/api/site/publish' => ['POST'], '/api/template' => ['GET'],
    ];
    if (isset($apiMethods[$path])) {
        return $apiMethods[$path];
    }
    if (preg_match('#^/api/(?:products|orders|pickup-points)/\d+$#', $path)) {
        if (str_starts_with($path, '/api/orders/')) {
            return ['GET'];
        }
        if (str_starts_with($path, '/api/pickup-points/')) {
            return ['PUT', 'DELETE'];
        }
        return ['GET', 'PUT', 'DELETE'];
    }
    if (preg_match('#^/api/products/\d+/image$#', $path)) {
        return ['GET'];
    }
    $adminMethods = [
        '/' => ['GET'], '/admin/login' => ['GET', 'POST'],
        '/admin/logout' => ['POST'], '/admin/orders' => ['GET'],
    ];
    if (isset($adminMethods[$path])) {
        return $adminMethods[$path];
    }
    if (preg_match('#^/admin/orders/\d+/(?:status|mark-sent|send-link)$#', $path)) {
        return ['POST'];
    }
    if ($path === '/store') {
        return ['GET'];
    }
    $storeMethods = [
        '/store/' => ['GET'], '/store/cart' => ['GET'], '/store/cart/clear' => ['POST'],
        '/store/checkout' => ['GET', 'POST'], '/store/order/success' => ['GET'],
    ];
    if (isset($storeMethods[$path])) {
        return $storeMethods[$path];
    }
    if (preg_match('#^/store/(?:product|cart/add|cart/change)/\d+$#', $path)) {
        return str_contains($path, '/product/') ? ['GET'] : ['POST'];
    }
    if (preg_match('#^/store/info/[^/]+$#', $path)) {
        return ['GET'];
    }
    if (preg_match('#^/store/(?:preorder|order)/\d+/(?:finalize|confirm)$#', $path)) {
        return ['POST'];
    }
    return null;
}

function isKnownRoutePath(string $path, string $method): bool
{
    $methods = routeMethods($path);
    if ($methods === null) {
        return false;
    }
    if ($path === '/store') {
        return in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    }
    return true;
}

function httpOptions(array $methods): void
{
    if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) {
        $methods[] = 'HEAD';
    }
    $methods[] = 'OPTIONS';
    header('Allow: ' . implode(', ', $methods));
    header('Content-Type: text/html; charset=utf-8');
    http_response_code(200);
    exit;
}

function routeMethodAllowed(string $path, string $method, array $methods): bool
{
    if ($path === '/store') {
        return in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    }
    if ($method === 'OPTIONS') {
        return true;
    }
    $method = $method === 'HEAD' ? 'GET' : $method;
    return in_array($method, $methods, true);
}

function routeRequiresAdmin(string $path, string $method): bool
{
    if ($path === '/admin/login') {
        return false;
    }
    if ($path === '/' || strpos($path, '/admin/') === 0) {
        return true;
    }
    if (strpos($path, '/api/') !== 0) {
        return false;
    }
    $safe = in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true);
    if (!$safe) {
        return true;
    }
    if (in_array($path, ['/api/health', '/api/search-suggestions'], true)) {
        return false;
    }
    $mode = publicationStatus()['mode'];
    if ($path === '/api/products' || preg_match('#^/api/products/\d+$#', $path)) {
        return $mode !== 'auto';
    }
    if (preg_match('#^/api/products/\d+/image$#', $path)) {
        return (!isset($_GET['site']) || $_GET['site'] !== '1') && $mode !== 'auto';
    }
    return true;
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
    $delivery = $delivery ?? $shop->delivery($items);
    if (isset($delivery['items']) && is_array($delivery['items'])) {
        $items = $delivery['items'];
    }
    $selectedChannels = $form['contact_channels'] ?? [];
    if (!is_array($selectedChannels)) {
        $selectedChannels = $selectedChannels !== '' ? [$selectedChannels] : [];
    }
    return array_merge(storeViewData($shop), [
        'items' => $items,
        'form' => array_merge($defaults, $form),
        'errors' => $errors,
        'delivery' => $delivery,
        'priceType' => $form['price_type'] ?? requestedPriceType(),
        'subtotal' => $delivery['subtotal'] ?? 0,
        'total' => $delivery['total'] ?? 0,
        'selectedChannels' => $selectedChannels,
        'selectedPaymentMethod' => $form['payment_method'] ?? 'store',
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
    ]), t($order['order_type'] === 'preorder' ? 'success.preorder_title' : 'success.order_title'));
}

function handleStore(string $path, string $method): void
{
    $shop = shop();
    if ($path === '/store') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['REQUEST_SCHEME'] ?? '') === 'https') ? 'https' : 'http';
        redirectTo($scheme . '://' . $host . '/store/', 308);
    }
    if ($path === '/store/') {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            httpError(405);
        }
        $query = $_GET;
        $result = $shop->catalog($query);
        renderPage('store/catalog', array_merge(storeViewData($shop), [
            'result' => $result,
            'facets' => $shop->facets(),
            'catalogMenu' => $shop->catalogMenu(),
            'deliveryOptions' => $shop->deliveryOptions(),
            'filterErrors' => $result['filter_errors'] ?? [],
            'query' => $query,
            'mainClass' => 'store-catalog-main',
        ]), 'Каталог');
        return;
    }
    if (preg_match('#^/store/product/(\d+)$#', $path, $matches) && in_array($method, ['GET', 'HEAD'], true)) {
        $product = $shop->find((int)$matches[1]);
        if ($product === null) {
            throw new CmsException('Товар не найден.', 404);
        }
        renderPage('store/product', array_merge(storeViewData($shop), [
            'product' => Storefront::present($product, requestedPriceType()),
            'priceType' => requestedPriceType(),
            'returnTo' => Storefront::safeReturnTo($_GET['return_to'] ?? null) ?? storeUrl('/store/'),
        ]), $product['name']);
        return;
    }
    if (preg_match('#^/store/cart/add/(\d+)$#', $path, $matches) && $method === 'POST') {
        Security::requireCsrf();
        requestedPriceType();
        $shop->addToCart((int)$matches[1], max(1, (int)($_POST['quantity'] ?? 1)));
        storeRedirect('/store/cart');
    }
    if ($path === '/store/cart' && in_array($method, ['GET', 'HEAD'], true)) {
        $priceType = requestedPriceType();
        $items = $shop->cartItems($priceType);
        $delivery = $shop->delivery($items);
        renderPage('store/cart', array_merge(storeViewData($shop), [
            'items' => $delivery['items'] ?? $items,
            'delivery' => $delivery,
            'subtotal' => $delivery['subtotal'] ?? 0,
            'total' => $delivery['total'] ?? 0,
            'priceType' => $priceType,
        ]), 'Корзина');
        return;
    }
    if (preg_match('#^/store/cart/change/(\d+)$#', $path, $matches) && $method === 'POST') {
        Security::requireCsrf();
        requestedPriceType();
        $shop->changeCart((int)$matches[1], isset($_POST['remove']) ? 0 : (int)($_POST['quantity'] ?? 0));
        storeRedirect('/store/cart');
    }
    if ($path === '/store/cart/clear' && $method === 'POST') {
        Security::requireCsrf();
        $shop->saveCart([]);
        storeRedirect('/store/cart');
    }
    if ($path === '/store/checkout' && $method === 'GET') {
        $items = $shop->cartItems(requestedPriceType());
        if (!$items) {
            storeRedirect('/store/cart');
        }
        renderPage('store/checkout', checkoutView($shop, $items), 'Оформление заказа');
        return;
    }
    if ($path === '/store/checkout' && $method === 'POST') {
        Security::requireCsrf();
        $priceType = requestedPriceType();
        $items = $shop->cartItems($priceType);
        if (!$items) {
            storeRedirect('/store/cart');
        }
        try {
            $created = $shop->createOrder($_POST);
            storeRedirect('/store/order/success', ['order_id' => $created['id'], 'token' => $created['token']]);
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
            storeRedirect('/store/order/success', ['order_id' => $id, 'token' => $token]);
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
    if (preg_match('#^/store/info/([^/]+)$#', $path, $matches) && in_array($method, ['GET', 'HEAD'], true)) {
        $pages = SiteContent::infoPages();
        $page = $matches[1];
        if (!isset($pages[$page])) {
            throw new CmsException('Страница не найдена.', 404);
        }
        $content = $pages[$page];
        renderPage('store/info', array_merge(storeViewData($shop), [
            'title' => $content['title'],
            'paragraphs' => $content['paragraphs'],
            'points' => in_array($page, ['contacts', 'delivery'], true) ? $shop->pickupPoints() : [],
            'priceExport' => $page === 'price-list',
            'page' => $page,
        ]), $content['title']);
        return;
    }
    httpError(405);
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
                renderTemplate('admin/login', ['error' => 'Админ-пароль не настроен. Задайте CMS_ADMIN_PASSWORD или CMS_ADMIN_PASSWORD_HASH.', 'next' => $next, 'configured' => false]);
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
    if ($path === '/' && in_array($method, ['GET', 'HEAD'], true)) {
        $html = file_get_contents(__DIR__ . '/index.html');
        $html = str_replace('{{CSRF_TOKEN}}', Security::adminCsrfToken(), $html);
        if (strpos($html, 'name="csrf-token"') === false) {
            $html = str_replace('</head>', '<meta name="csrf-token" content="' . e(Security::adminCsrfToken()) . '"></head>', $html);
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        return;
    }
    if ($path === '/admin/orders' && in_array($method, ['GET', 'HEAD'], true)) {
        $selected = isset($_GET['status']) && $_GET['status'] !== '' ? (string)$_GET['status'] : null;
        $orders = shop()->orders($selected, true);
        renderTemplate('admin/orders', [
            'orders' => $orders,
            'statistics' => shop()->statistics(),
            'selectedStatus' => $selected,
        ]);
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
    httpError(405);
}

function publicationStatus(): array
{
    return (new SiteCatalog(Database::connection()))->publicationStatus();
}

function handleApi(string $path, string $method): void
{
    if ($path === '/api/health' && $method === 'GET') {
        Database::connection();
        jsonResponse(['ok' => true, 'database' => Database::driver(), 'max_products' => maxProducts()]);
    }
    if ($path === '/api/search-suggestions' && $method === 'GET') {
        $search = trim((string)($_GET['search'] ?? ''));
        if ($search === '') {
            jsonResponse(['products' => []]);
        }
        $fold = Database::driver() === 'sqlite' ? 'CASEFOLD' : 'LOWER';
        $collation = Database::driver() === 'sqlite' ? ' COLLATE NOCASE' : '';
        $folded = Product::lower($search);
        $statement = shop()->pdo()->prepare(
            "SELECT id, name, sku, category FROM site_products " .
            "WHERE instr({$fold}(COALESCE(name, '')), ?) > 0 OR instr({$fold}(COALESCE(sku, '')), ?) > 0 " .
            "ORDER BY CASE WHEN instr({$fold}(COALESCE(name, '')), ?) = 1 THEN 0 ELSE 1 END, name{$collation} ASC, id ASC LIMIT 8"
        );
        $statement->execute([$folded, $folded, $folded]);
        $products = array_map(static function (array $row): array {
            $row['id'] = (int)$row['id'];
            return $row;
        }, $statement->fetchAll());
        jsonResponse(['products' => $products]);
    }
    if (preg_match('#^/api/products/(\d+)/image$#', $path, $matches) && $method === 'GET') {
        $productId = (int)$matches[1];
        $siteImage = isset($_GET['site']) && is_string($_GET['site']) && $_GET['site'] === '1';
        // A published snapshot is public; other catalog reads become private
        // as soon as the CMS enters staged review mode.
        $publicImage = $siteImage || publicationStatus()['mode'] === 'auto';
        if (!$publicImage) {
            Security::requireAdmin();
        }
        $table = $siteImage ? 'site_product_images' : 'product_images';
        $statement = Database::connection()->prepare('SELECT mime_type, data FROM ' . $table . ' WHERE product_id = ?');
        $statement->execute([$productId]);
        $image = $statement->fetch();
        if ($image) {
            $data = (string)$image['data'];
            header('Content-Type: ' . $image['mime_type']);
            header('Content-Length: ' . strlen($data));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            echo $data;
            exit;
        }
        throw new CmsException('Изображение не найдено', 404);
    }
    $publicCatalogRead = false;
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true)
        && ($path === '/api/products' || preg_match('#^/api/products/\d+$#', $path))) {
        // Before the first staged import the original CMS catalog API is
        // public. Review mode makes these CMS (not site snapshot) reads private.
        $publicCatalogRead = publicationStatus()['mode'] === 'auto';
    }
    if (!$publicCatalogRead) {
        Security::requireAdmin();
    }
    $repository = shop()->repository();
    $unsafe = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    if ($unsafe) {
        Security::requireCsrf();
    }
    if (in_array($path, ['/api/publication', '/api/site/publication'], true) && $method === 'GET') {
        jsonResponse(publicationStatus());
    }
    if ($path === '/api/site-content' && $method === 'GET') {
        jsonResponse(array_merge([
            'content' => SiteContent::content(Database::connection()),
        ], SiteContent::fieldDefinitions()));
    }
    if ($path === '/api/site-content' && $method === 'PUT') {
        $object = requestJsonObject('Ожидается JSON с содержимым сайта');
        $data = get_object_vars($object);
        $incomingObject = array_key_exists('content', $data) ? $data['content'] : ($data['values'] ?? null);
        if (!$incomingObject instanceof stdClass) {
            throw new InvalidArgumentException('Передайте содержимое сайта в поле content');
        }
        foreach (['texts', 'info_pages'] as $field) {
            if (property_exists($incomingObject, $field) && !$incomingObject->{$field} instanceof stdClass) {
                throw new InvalidArgumentException($field . ' должно быть объектом');
            }
        }
        if (property_exists($incomingObject, 'info_pages')) {
            foreach (get_object_vars($incomingObject->info_pages) as $slug => $page) {
                if (!$page instanceof stdClass) {
                    throw new InvalidArgumentException('Страница ' . $slug . ' должна быть объектом');
                }
                if (property_exists($page, 'paragraphs') && !is_array($page->paragraphs)) {
                    throw new InvalidArgumentException('Страница ' . $slug . ' должна содержать список абзацев');
                }
            }
        }
        $incoming = json_decode(json_encode($incomingObject), true);
        jsonResponse(['content' => SiteContent::updateContent($incoming, Database::connection())]);
    }
    if ($path === '/api/pickup-points' && $method === 'GET') {
        jsonResponse(['pickup_points' => shop()->pickupPoints()]);
    }
    if ($path === '/api/pickup-points' && $method === 'POST') {
        jsonResponse(shop()->createPickupPoint(requestJson('Ожидается JSON с данными пункта выдачи')), 201);
    }
    if (preg_match('#^/api/pickup-points/(\d+)$#', $path, $matches)) {
        $id = (int)$matches[1];
        if ($method === 'PUT') {
            jsonResponse(shop()->updatePickupPoint($id, requestJson('Ожидается JSON с данными пункта выдачи')));
        }
        if ($method === 'DELETE') {
            shop()->deletePickupPoint($id);
            jsonResponse(['ok' => true, 'id' => $id]);
        }
    }
    if (in_array($path, ['/api/publish', '/api/site/publish'], true) && $method === 'POST') {
        $raw = file_get_contents('php://input');
        $raw = is_string($raw) ? $raw : '';
        $body = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                if (json_last_error() === JSON_ERROR_NONE && $decoded !== null) {
                    throw new CmsException('Ожидается JSON с параметрами публикации');
                }
                throw new CmsException('Некорректный JSON с параметрами публикации');
            }
            if (!str_starts_with(ltrim($raw), '{')) {
                throw new CmsException('Ожидается JSON с параметрами публикации');
            }
            $body = $decoded;
        } elseif ($_POST) {
            $body = $_POST;
        }
        $rawImportId = array_key_exists('import_id', $body)
            ? $body['import_id']
            : ($_GET['import_id'] ?? null);
        $importId = null;
        if ($rawImportId !== null && $rawImportId !== '') {
            if (!is_numeric($rawImportId) || (int)$rawImportId <= 0) {
                throw new CmsException('Некорректный номер импорта');
            }
            $importId = (int)$rawImportId;
        }
        $catalog = new SiteCatalog(Database::connection());
        $latestImport = Database::connection()->query('SELECT id, filename FROM imports ORDER BY id DESC LIMIT 1')->fetch();
        if ($importId === null && $latestImport) {
            $importId = (int)$latestImport['id'];
        }
        if ($importId !== null) {
            $publishedCount = $catalog->publishImport($importId);
            $scope = 'import';
            $statement = Database::connection()->prepare('SELECT filename FROM imports WHERE id = ?');
            $statement->execute([$importId]);
            $sourceFilename = (string)$statement->fetchColumn();
        } else {
            $publishedCount = $catalog->publishAll();
            $scope = 'all';
            $sourceFilename = null;
        }
        $result = array_merge(publicationStatus(), [
            'published_count' => $publishedCount,
            'scope' => $scope,
            'import_id' => $importId,
            'source_filename' => $sourceFilename,
        ]);
        jsonResponse($result);
    }
    if (in_array($path, ['/api/clear-site', '/api/site/clear'], true) && $method === 'POST') {
        $catalog = new SiteCatalog(Database::connection());
        $cleared = $catalog->clearSite();
        $result = publicationStatus();
        $result['cleared_count'] = $cleared;
        jsonResponse($result);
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
        $result = $repository->products($_GET, false, ($_GET['published'] ?? '') === '1' ? 'site_products' : 'products');
        $format = strtolower((string)($_GET['format'] ?? 'csv'));
        if ($format === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename=products.json');
            echo pythonJsonEncode($result['products']);
            exit;
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=products.csv');
        $output = fopen('php://output', 'w');
        fprintf($output, "\xEF\xBB\xBF");
        fwrite($output, csvLine(array_column(exportFields(), 1)));
        foreach ($result['products'] as $product) {
            $row = [];
            foreach (exportFields() as [$field, $label]) {
                $row[] = $product[$field] ?? '';
            }
            fwrite($output, csvLine($row));
        }
        fclose($output);
        exit;
    }
    if ($path === '/api/template' && $method === 'GET') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=import-template.csv');
        $output = fopen('php://output', 'w');
        fprintf($output, "\xEF\xBB\xBF");
        fwrite($output, csvLine(array_column(array_values(array_filter(exportFields(), static fn($item) => !in_array($item[0], ['stock_state', 'source_file', 'source_row'], true))), 1)));
        fclose($output);
        exit;
    }
    if (preg_match('#^/api/products/(\d+)$#', $path, $matches)) {
        $id = (int)$matches[1];
        if ($method === 'GET') {
            $product = $repository->find($id);
            if ($product === null) {
                throw new CmsException('Товар не найден', 404);
            }
            jsonResponse($product);
        }
        if ($method === 'PUT') {
            jsonResponse($repository->update($id, requestJson()));
        }
        if ($method === 'DELETE') {
            if (!$repository->delete($id)) {
                throw new CmsException('Товар не найден', 404);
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
        unset($order['pickup_code']);
        jsonResponse($order);
    }
    httpError(405);
}

try {
    $allowedMethods = routeMethods($path);
    $slashRedirect = $path === '/store' && in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    $routeMatched = $allowedMethods !== null && routeMethodAllowed($path, $method, $allowedMethods);

    // Flask runs authentication for a matched endpoint before CSRF, but not
    // for an unmatched path or a method-not-allowed routing error.
    if ($routeMatched && Config::get('admin.auth_required', true) && routeRequiresAdmin($path, $method)) {
        Security::requireAdmin();
    }
    $safeMethod = in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true);
    if (!$safeMethod) {
        $orderToken = null;
        $allowOrder = false;
        if ($routeMatched && preg_match('#^/store/(?:preorder|order)/\d+/(?:finalize|confirm)$#', $path)) {
            $candidate = (string)($_POST['customer_token'] ?? '');
            if ($candidate === '') {
                $candidate = (string)($_GET['token'] ?? '');
            }
            if ($candidate === '') {
                $candidate = (string)($_GET['customer_token'] ?? '');
            }
            if ($candidate !== '') {
                $orderToken = $candidate;
                $allowOrder = true;
            }
        }
        $allowCart = $routeMatched && ($path === '/store' || strpos($path, '/store/') === 0);
        Security::requireCsrf($orderToken, $allowOrder, $allowCart);
    }

    if ($slashRedirect) {
        handleStore($path, 'GET');
    }
    if (!$routeMatched) {
        httpError($allowedMethods === null || $path === '/store' ? 404 : 405);
    }
    if ($method === 'OPTIONS') {
        httpOptions($allowedMethods);
    }
    $handlerMethod = $method === 'HEAD' ? 'GET' : $method;
    if (strpos($path, '/api/') === 0) {
        handleApi($path, $handlerMethod);
    } elseif ($path === '/' || strpos($path, '/admin/') === 0) {
        handleAdmin($path, $handlerMethod);
    } else {
        handleStore($path, $handlerMethod);
    }
} catch (CmsException $error) {
    if (isApiRequest()) {
        apiError($error->getMessage(), $error->status(), $error->details());
    }
    if (in_array($error->status(), [404, 405], true)) {
        httpError($error->status());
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
        apiError('Товар с таким артикулом уже существует', 409);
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
