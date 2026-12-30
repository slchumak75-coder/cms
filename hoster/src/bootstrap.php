<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/Product.php';
require_once __DIR__ . '/ProductRepository.php';
require_once __DIR__ . '/XlsxImporter.php';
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

function money($value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    return number_format((float)$value, 2, ',', ' ') . ' BYN';
}

function formatDate($value): string
{
    $text = trim((string)($value ?? ''));
    if ($text === '') {
        return '—';
    }
    $timestamp = strtotime(str_replace('T', ' ', $text));
    if ($timestamp === false) {
        return $text;
    }
    $date = date('d-m-Y', $timestamp);
    $time = date('H:i', $timestamp);
    return $time === '00:00' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) ? $date : $date . ' ' . $time;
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
    return [
        'cartCount' => $shop->cartCount(),
        'points' => $shop->pickupPoints(),
        'siteName' => Config::get('app.name', 'СТРОЙМАРКЕТ'),
        'contactPhone' => Config::get('contacts.phone', ''),
    ];
}

function jsonResponse($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo $json === false ? '{"error":"JSON encoding error"}' : $json;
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

function requestJson(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        throw new InvalidArgumentException('Ожидается JSON с данными товара.');
    }
    return $data;
}

function maxProducts(): int
{
    $value = getenv('CMS_MAX_PRODUCTS');
    return $value !== false && is_numeric($value) ? max(1, (int)$value) : 5000;
}
