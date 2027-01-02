<?php
declare(strict_types=1);

/**
 * Full PHP storefront smoke test on an isolated in-memory SQLite database.
 * Run from repository root with PHP + pdo_sqlite: php hoster/tests/store_smoke.php
 */
putenv('CMS_DB_DRIVER=sqlite');
putenv('CMS_SECRET_KEY=store-smoke-test-secret-not-for-production');
putenv('CMS_ADMIN_AUTH_REQUIRED=0');
require __DIR__ . '/../src/bootstrap.php';

if (!extension_loaded('pdo_sqlite')) {
    throw new RuntimeException('Для store smoke test нужен PHP расширение pdo_sqlite.');
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Schema::ensure($pdo);
$shop = new Shop($pdo);
$repository = $shop->repository();
$first = $repository->create([
    'sku' => 'PHP-STORE-1', 'name' => 'Тестовый товар один', 'retail_price' => '10.00',
    'stock_note' => 'В наличии', 'delivery_cost' => '',
]);
$second = $repository->create([
    'sku' => 'PHP-STORE-2', 'name' => 'Тестовый товар два', 'retail_price' => '20.00',
    'stock_note' => 'В наличии', 'delivery_cost' => '5',
]);
$shop->addToCart((int)$first['id'], 1);
$shop->addToCart((int)$second['id'], 1);
$created = $shop->createOrder([
    'customer_name' => 'Тест Покупатель',
    'customer_phone' => '+375 29 123-45-67',
    'customer_email' => 'buyer@example.com',
    'pickup_point' => 'mir',
    'payment_method' => 'store',
    'contact_channels' => ['sms'],
    'comment' => 'Smoke test',
]);
$order = $shop->orderWithItems($created['id']);
if ($order['status'] !== 'new' || (float)$order['total'] !== 35.0 || count($order['items']) !== 2) {
    throw new RuntimeException('Ordinary order totals/items are incorrect: ' . json_encode($order));
}
if ((float)$order['items'][0]['delivery_amount'] !== 0.0 || (float)$order['items'][1]['delivery_amount'] !== 5.0 || (float)$order['delivery_cost'] !== 5.0) {
    throw new RuntimeException('Delivery was not stored independently for each item: ' . json_encode($order['items']));
}
$itemIds = array_column($order['items'], 'id');
$shop->updateOrder($created['id'], [
    'delivery_mode' => [$itemIds[0] => 'free', $itemIds[1] => 'amount'],
    'delivery_cost' => [$itemIds[0] => '0', $itemIds[1] => '7.25'],
]);
$order = $shop->orderWithItems($created['id']);
if ((float)$order['items'][0]['delivery_amount'] !== 0.0 || (float)$order['items'][1]['delivery_amount'] !== 7.25 || (float)$order['total'] !== 37.25) {
    throw new RuntimeException('Per-item delivery update did not recalculate the order: ' . json_encode($order));
}
$shop->authorizedOrder($created['id'], $created['token']);
try {
    $shop->authorizedOrder($created['id'], 'wrong-token');
    throw new RuntimeException('A bad customer token was accepted.');
} catch (CmsException $error) {
    if ($error->status() !== 404) {
        throw $error;
    }
}
$shop->updateOrder($created['id'], ['status' => 'confirmed', 'delivery_mode' => 'free']);
$order = $shop->orderWithItems($created['id']);
if ((float)$order['delivery_cost'] !== 0.0 || (float)$order['total'] !== 30.0) {
    throw new RuntimeException('Free delivery did not recalculate the total.');
}
$shop->markSent($created['id']);
if (empty($shop->orderWithItems($created['id'])['link_sent_at'])) {
    throw new RuntimeException('Manual link-sent marking failed.');
}
$shop->confirmOrder($created['id'], [
    'customer_name' => 'Тест Покупатель', 'customer_phone' => '+375 29 123-45-67',
    'customer_email' => 'buyer@example.com',
], $created['token']);
if (empty($shop->orderWithItems($created['id'])['confirmed_at'])) {
    throw new RuntimeException('Ordinary order confirmation failed.');
}

$differentFixed = $shop->delivery([
    ['line_total' => 1.0, 'delivery_cost' => '5.50'],
    ['line_total' => 1.0, 'delivery_cost' => '5.75'],
]);
if ($differentFixed['status'] !== 'order' || (float)$differentFixed['cost'] !== 11.25 || (float)$differentFixed['items'][0]['delivery_amount'] !== 5.50 || (float)$differentFixed['items'][1]['delivery_amount'] !== 5.75) {
    throw new RuntimeException('Different fixed delivery amounts were not calculated per item.');
}
$mixedPending = $shop->delivery([
    ['line_total' => 10.0, 'delivery_cost' => 'Бесплатно'],
    ['line_total' => 20.0, 'delivery_cost' => '5'],
    ['line_total' => 12.0, 'delivery_cost' => 'уточните у менеджера'],
]);
if ($mixedPending['status'] !== 'preorder' || $mixedPending['cost'] !== null || (float)$mixedPending['total'] !== 42.0 || (float)$mixedPending['items'][0]['delivery_amount'] !== 0.0 || (float)$mixedPending['items'][1]['delivery_amount'] !== 5.0 || $mixedPending['items'][2]['delivery_amount'] !== null) {
    throw new RuntimeException('A pending line changed the independent delivery of other lines.');
}

// A manager-controlled delivery condition creates a preorder.
$pending = $repository->create([
    'sku' => 'PHP-STORE-PENDING', 'name' => 'Товар с согласованием доставки',
    'retail_price' => '12.00', 'stock_note' => 'В наличии', 'delivery_cost' => 'уточните у менеджера',
]);
$shop->addToCart((int)$pending['id'], 2);
$preorder = $shop->createOrder([
    'customer_name' => 'Тест Предзаказ', 'customer_phone' => '+375 29 123-45-67',
    'customer_email' => 'preorder@example.com', 'pickup_point' => 'korelichi', 'payment_method' => 'erip',
    'contact_channels' => ['email', 'sms'],
]);
$preorderRow = $shop->orderWithItems($preorder['id']);
if ($preorderRow['order_type'] !== 'preorder' || $preorderRow['delivery_cost'] !== null || !$preorderRow['delivery_pending']) {
    throw new RuntimeException('Manager delivery did not create a pending preorder.');
}
$shop->updateOrder($preorder['id'], ['status' => 'new', 'delivery_mode' => 'amount', 'delivery_cost' => '7.50']);
$preorderRow = $shop->orderWithItems($preorder['id']);
if (!$preorderRow['can_finalize'] || (float)$preorderRow['total'] !== 31.5) {
    throw new RuntimeException('Approved preorder is not finalizable or total is wrong: ' . json_encode($preorderRow));
}
$shop->finalizeOrder($preorder['id'], [
    'customer_name' => 'Тест Предзаказ', 'customer_phone' => '+375 29 123-45-67',
    'customer_email' => 'preorder@example.com', 'pickup_point' => 'korelichi',
    'payment_method' => 'erip', 'contact_channels' => ['email', 'sms'],
    'contact_email' => 'preorder@example.com', 'contact_sms' => '+375 29 123-45-67',
    'comment' => 'Confirmed',
], $preorder['token']);
$confirmed = $shop->orderWithItems($preorder['id']);
if (empty($confirmed['confirmed_at']) || $confirmed['order_type'] !== 'order' || (float)$confirmed['total'] !== 31.5) {
    throw new RuntimeException('Preorder confirmation failed.');
}
try {
    $shop->finalizeOrder($preorder['id'], [], $preorder['token']);
    throw new RuntimeException('Repeated confirmation was accepted.');
} catch (CmsException $error) {
    if ($error->status() !== 409) {
        throw $error;
    }
}

echo json_encode([
    'ok' => true,
    'ordinary_order' => 'ok',
    'customer_token' => 'protected',
    'free_delivery_total' => 30.0,
    'preorder_finalized_total' => 31.5,
    'repeat_confirmation_status' => 409,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
