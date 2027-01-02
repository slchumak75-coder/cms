<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/Product.php';
require_once __DIR__ . '/ProductRepository.php';
require_once __DIR__ . '/SiteCatalog.php';
require_once __DIR__ . '/SiteContent.php';
require_once __DIR__ . '/Storefront.php';
require_once __DIR__ . '/XlsxImporter.php';
require_once __DIR__ . '/CatalogImport.php';
require_once __DIR__ . '/Shop.php';

Security::start();
ini_set('display_errors', '0');
error_reporting(E_ALL);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function e($value): string
{
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }
    if (is_array($value) || is_object($value)) {
        $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function safeUrl($value): string
{
    $value = trim((string)($value ?? ''));
    if ($value === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $value)) {
        return $value;
    }
    // Local absolute paths are safe; protocol-relative and other schemes are
    // deliberately rejected so imported values cannot become active links.
    return preg_match('#^/(?!/)#', $value) ? $value : '';
}

function url(string $path, array $params = []): string
{
    if ($params) {
        $path .= (strpos($path, '?') === false ? '?' : '&') . http_build_query($params);
    }
    return $path;
}

/** Encode one query component using Python's quote_plus byte rules. */
function storeUrlEncode(string $value, bool $flaskSafe = false): string
{
    $safe = $flaskSafe ? "!$'()*,/:;?@" : '';
    $result = '';
    $length = strlen($value);
    for ($i = 0; $i < $length; $i++) {
        $char = $value[$i];
        $ord = ord($char);
        if ($char === ' ') {
            $result .= '+';
        } elseif (ctype_alnum($char) || strpos('_.-~', $char) !== false || strpos($safe, $char) !== false) {
            $result .= $char;
        } else {
            $result .= sprintf('%%%02X', $ord);
        }
    }
    return $result;
}

/** Encode query parameters like Flask's repeated-value urlencode. */
function storeQuery(array $params): string
{
    $pairs = [];
    foreach ($params as $key => $value) {
        if ($value === null) {
            continue;
        }
        $values = is_array($value) ? $value : [$value];
        foreach ($values as $item) {
            if ($item === null) {
                continue;
            }
            $pairs[] = storeUrlEncode((string)$key, true) . '=' . storeUrlEncode((string)$item, true);
        }
    }
    return implode('&', $pairs);
}

/** The inner return_to query uses urllib.parse.urlencode, not Flask's safe set. */
function storeReturnQuery(array $params): string
{
    $pairs = [];
    foreach ($params as $key => $value) {
        if ($value === null) {
            continue;
        }
        $values = is_array($value) ? $value : [$value];
        foreach ($values as $item) {
            if ($item === null) {
                continue;
            }
            $pairs[] = storeUrlEncode((string)$key) . '=' . storeUrlEncode((string)$item);
        }
    }
    return implode('&', $pairs);
}

function storeCartToken(): string
{
    return shop()->cartToken();
}

/** Build a storefront URL with the same cart/price-type parameters as Python. */
function storeUrl(string $path, array $params = [], bool $preservePriceType = true): string
{
    if (!array_key_exists('cart', $params)) {
        $params['cart'] = storeCartToken();
    }
    if ($preservePriceType && isset($_REQUEST['price_type'])) {
        $params['price_type'] = requestedPriceType();
    }
    $query = storeQuery($params);
    return $path . ($query !== '' ? '?' . $query : '');
}

function storeCurrentCatalogReturnTo(int $productId): ?string
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/store/');
    $path = parse_url($uri, PHP_URL_PATH) ?: '/store/';
    if (!in_array($path, ['/store', '/store/'], true)) {
        return null;
    }
    $query = storeReturnQuery($_GET);
    return $path . ($query !== '' ? '?' . $query : '') . ($productId > 0 ? '#product-' . $productId : '');
}

function storeProductUrl(int $productId, bool $preservePriceType = true): string
{
    $params = ['cart' => storeCartToken()];
    if ($preservePriceType && isset($_REQUEST['price_type'])) {
        $params['price_type'] = requestedPriceType();
    }
    $returnTo = storeCurrentCatalogReturnTo($productId);
    if ($returnTo !== null) {
        $params['return_to'] = $returnTo;
    }
    return '/store/product/' . $productId . '?' . storeQuery($params);
}

function storeCatalogUrl(array $query, ?int $page = null): string
{
    unset($query['page']);
    if ($page !== null) {
        $query['page'] = $page;
    }
    return storeUrl('/store/', $query);
}

function storeCsrfField(): string
{
    return Security::csrfField(Security::cartCsrfToken(storeCartToken()));
}

function t(string $key): string
{
    return SiteContent::text($key);
}

function money($value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    return number_format((float)$value, 2, ',', ' ') . ' BYN';
}

/** Python csv.writer(..., lineterminator="\\r\\n") compatible row. */
function csvLine(array $row): string
{
    $fields = [];
    foreach ($row as $value) {
        if ($value === null) {
            $value = '';
        } elseif (is_bool($value)) {
            $value = $value ? 'True' : 'False';
        } elseif (is_float($value)) {
            $value = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        } else {
            $value = (string)$value;
        }
        if (strpbrk($value, ",\"\r\n") !== false) {
            $value = '"' . str_replace('"', '""', $value) . '"';
        }
        $fields[] = $value;
    }
    return implode(',', $fields) . "\r\n";
}

/** Flask/Werkzeug's default HTML error response for unmatched routes. */
function httpError(int $status, ?string $description = null): void
{
    $titles = [
        400 => 'Bad Request',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        500 => 'Internal Server Error',
    ];
    $defaults = [
        400 => 'The browser (or proxy) sent a request that this server could not understand.',
        403 => "You don't have the permission to access the requested resource. It is either read-protected or not readable by the server.",
        404 => 'The requested URL was not found on the server. If you entered the URL manually please check your spelling and try again.',
        405 => 'The method is not allowed for the requested URL.',
        409 => 'The request conflicts with the current state of the server.',
        500 => 'The server encountered an internal error and was unable to complete your request. Either the server is overloaded or there is an error in the application.',
    ];
    $title = $titles[$status] ?? 'Error';
    $description = $description ?? ($defaults[$status] ?? 'An error occurred.');
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo "<!doctype html>\n<html lang=en>\n<title>{$status} " . e($title) . "</title>\n";
    echo '<h1>' . e($title) . "</h1>\n<p>" . e($description) . "</p>\n";
    exit;
}

function deliveryLabel(array $item): string
{
    if (!array_key_exists('delivery_amount', $item) || $item['delivery_amount'] === null || $item['delivery_amount'] === '') {
        return 'Согласуется с менеджером';
    }
    $amount = (float)$item['delivery_amount'];
    return $amount == 0.0 ? 'Бесплатно' : money($amount);
}

function formatDate($value, bool $includeMidnight = true): string
{
    if ($value instanceof DateTimeInterface) {
        $value = $value->format('Y-m-d\TH:i:sP');
    }
    $text = trim((string)($value ?? ''));
    if ($text === '') {
        return '';
    }
    $time = '(?:[T\\s]+(?<hour>\\d{2}):(?<minute>\\d{2})(?::(?<second>\\d{2})(?:\\.\\d+)?)?(?:\\s*(?:[Zz]|[+-]\\d{2}:?\\d{2}))?)?';
    $patterns = [
        '/^(?<year>\\d{4})-(?<month>\\d{2})-(?<day>\\d{2})' . $time . '$/',
        '/^(?<day>\\d{2})[.-](?<month>\\d{2})[.-](?<year>\\d{4})' . $time . '$/',
    ];
    foreach ($patterns as $pattern) {
        if (!preg_match($pattern, $text, $match)) {
            continue;
        }
        $get = static function (string $name) use ($match): string {
            return isset($match[$name]) ? (string)$match[$name] : '';
        };
        $year = (int)$get('year');
        $month = (int)$get('month');
        $day = (int)$get('day');
        $hourText = $get('hour');
        $minuteText = $get('minute');
        $secondText = $get('second');
        $hour = $hourText === '' ? 0 : (int)$hourText;
        $minute = $minuteText === '' ? 0 : (int)$minuteText;
        $second = $secondText === '' ? 0 : (int)$secondText;
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return $text;
        }
        $result = sprintf('%02d-%02d-%04d', $day, $month, $year);
        $hasTime = $hourText !== '' && ($includeMidnight || $hour !== 0 || $minute !== 0 || $second !== 0);
        if ($hasTime) {
            $result .= sprintf(' %02d:%02d', $hour, $minute);
            if ($secondText !== '') {
                $result .= sprintf(':%02d', $second);
            }
        }
        return $result;
    }
    return $text;
}

function renderTemplate(string $template, array $data = []): void
{
    $file = dirname(__DIR__) . '/templates/' . $template . '.php';
    if (!is_file($file)) {
        throw new RuntimeException('Шаблон не найден: ' . $template);
    }
    extract($data, EXTR_SKIP);
    require $file;
}

function renderPage(string $template, array $data = [], string $title = '', string $layout = 'layout'): void
{
    $file = dirname(__DIR__) . '/templates/' . $template . '.php';
    if (!is_file($file)) {
        throw new RuntimeException('Шаблон не найден: ' . $template);
    }
    extract($data, EXTR_SKIP);
    $pageTitle = $title !== '' ? $title : (string)Config::get('app.name', 'СТРОЙМАРКЕТ');
    ob_start();
    require $file;
    $content = ob_get_clean();
    require dirname(__DIR__) . '/templates/' . $layout . '.php';
}

function storeViewData(Shop $shop): array
{
    // Resolve the URL token before counting, so the first no-cookie render and
    // all subsequent links use the same cart_sessions row.
    $shop->cartToken();
    return [
        'cartCount' => $shop->cartCount(),
        'points' => $shop->pickupPoints(),
        'footerPoints' => $shop->pickupPoints(),
        'siteName' => Config::get('app.name', 'СТРОЙМАРКЕТ'),
        'contactPhone' => Config::get('contacts.phone', ''),
    ];
}

/** Encode like Python json.dumps(..., ensure_ascii=False, indent=2). */
function pythonJsonEncode($value, int $level = 0): string
{
    $indent = static fn(int $depth): string => str_repeat('  ', $depth);
    if (is_object($value)) {
        $value = get_object_vars($value);
        if ($value === []) {
            return '{}';
        }
        $parts = [];
        foreach ($value as $key => $item) {
            $parts[] = $indent($level + 1) . json_encode((string)$key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ': ' . pythonJsonEncode($item, $level + 1);
        }
        return "{\n" . implode(",\n", $parts) . "\n" . $indent($level) . '}';
    }
    if (is_array($value)) {
        if ($value === []) {
            return '[]';
        }
        $isList = array_is_list($value);
        $parts = [];
        foreach ($value as $key => $item) {
            $prefix = $isList ? '' : json_encode((string)$key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ': ';
            $parts[] = $indent($level + 1) . $prefix . pythonJsonEncode($item, $level + 1);
        }
        return ($isList ? "[\n" : "{\n") . implode(",\n", $parts) . "\n" . $indent($level) . ($isList ? ']' : '}');
    }
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    return $json === false ? 'null' : $json;
}

function jsonResponse($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    echo ($json === false ? '{"error":"JSON encoding error"}' : $json) . "\n";
    exit;
}

function apiError(string $message, int $status = 400, array $details = []): void
{
    $payload = ['error' => $message];
    if ($details !== []) {
        $payload['details'] = $details;
    }
    jsonResponse($payload, $status);
}

function requestJsonObject(string $message = 'Ожидается JSON с данными товара'): stdClass
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '');
    if (!$data instanceof stdClass) {
        throw new InvalidArgumentException($message);
    }
    return $data;
}

function requestJson(string $message = 'Ожидается JSON с данными товара'): array
{
    $object = requestJsonObject($message);
    $data = json_decode(json_encode($object), true);
    return is_array($data) ? $data : [];
}

function maxProducts(): int
{
    $value = getenv('CMS_MAX_PRODUCTS');
    return $value !== false && is_numeric($value) ? max(1, (int)$value) : 5000;
}
