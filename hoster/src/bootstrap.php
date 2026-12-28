<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Product.php';
require_once __DIR__ . '/ProductRepository.php';
require_once __DIR__ . '/XlsxImporter.php';

ini_set('display_errors', '0');
error_reporting(E_ALL);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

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
