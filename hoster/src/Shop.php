<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';
require_once __DIR__ . '/ProductRepository.php';
require_once __DIR__ . '/Config.php';

final class Shop
{
    public const CHANNELS = [
        'email' => 'Email',
        'viber' => 'Viber',
        'telegram' => 'Telegram',
        'sms' => 'SMS',
    ];
    public const PAYMENTS = ['erip' => 'ЕРИП', 'store' => 'В магазине'];
    public const STATUSES = [
        'preorder' => 'Предзаказ',
        'new' => 'Новый',
        'confirmed' => 'Подтверждён',
        'completed' => 'Завершён',
        'cancelled' => 'Отменён',
    ];
    private const PRICE_FIELDS = [
        'retail' => 'retail_price',
        'wholesale' => 'wholesale_price',
        'recommended' => 'recommended_price',
    ];

    private PDO $pdo;
    private ProductRepository $repository;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->repository = new ProductRepository($pdo, maxProducts());
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function repository(): ProductRepository
    {
        return $this->repository;
    }

    public function catalog(array $query): array
    {
        $priceType = $this->priceType(isset($query['price_type']) ? (string)$query['price_type'] : null);
        $priceColumn = self::PRICE_FIELDS[$priceType];
        $clauses = [];
        $params = [];
        $search = trim((string)($query['search'] ?? ''));
        $terms = $search !== '' ? preg_split('/\s+/u', $search) : [];
        foreach ($terms ?: [] as $term) {
            $clauses[] = '(name LIKE ? OR sku LIKE ? OR brand LIKE ? OR category LIKE ? OR description LIKE ? OR characteristics LIKE ?)';
            $like = '%' . $term . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        foreach (['category', 'subcategory', 'supplier', 'brand'] as $field) {
            $value = trim((string)($query[$field] ?? ''));
            if ($value !== '') {
                $clauses[] = $field . ' = ?';
                $params[] = $value;
            }
        }
        $stock = (string)($query['stock'] ?? '');
        $stockSql = [
            'available' => "stock_state IN ('in_stock', 'low_stock')",
            'on_order' => "stock_state = 'unknown'",
            'out' => "stock_state = 'out_of_stock'",
        ];
        if (isset($stockSql[$stock])) {
            $clauses[] = $stockSql[$stock];
        }
        if (!empty($query['new_only'])) {
            $clauses[] = 'is_new = 1';
        }
        foreach (['price_min' => '>=', 'price_max' => '<='] as $key => $operator) {
            if (isset($query[$key]) && trim((string)$query[$key]) !== '') {
                $number = $this->parsePrice((string)$query[$key]);
                if ($number !== null) {
                    $clauses[] = $priceColumn . ' ' . $operator . ' ?';
                    $params[] = $number;
                }
            }
        }
        $where = $clauses ? ' WHERE ' . implode(' AND ', $clauses) : '';
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM products' . $where);
        $count->execute($params);
        $total = (int)$count->fetchColumn();

        $sort = (string)($query['sort'] ?? 'shuffle');
        $orders = [
            'shuffle' => 'id DESC',
            'newest' => 'created_at DESC, id DESC',
            'price_asc' => $priceColumn . ' IS NULL, ' . $priceColumn . ' ASC, id ASC',
            'price_desc' => $priceColumn . ' IS NULL, ' . $priceColumn . ' DESC, id DESC',
            'name' => 'name ASC, id ASC',
        ];
        $order = $orders[$sort] ?? $orders['shuffle'];
        $pageSize = 20;
        $requestedSize = (string)($query['page_size'] ?? '20');
        if ($requestedSize === 'all') {
            $pageSize = maxProducts();
        } elseif (in_array((int)$requestedSize, [20, 100], true)) {
            $pageSize = (int)$requestedSize;
        }
        $pages = max(1, (int)ceil($total / $pageSize));
        $page = min($pages, max(1, (int)($query['page'] ?? 1)));
        $offset = ($page - 1) * $pageSize;
        $statement = $this->pdo->prepare('SELECT * FROM products' . $where . ' ORDER BY ' . $order . ' LIMIT ' . $pageSize . ' OFFSET ' . $offset);
        $statement->execute($params);
        $products = array_map([$this->repository, 'serializeProduct'], $statement->fetchAll());
        return [
            'products' => $products,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'page_size' => $requestedSize,
            'price_type' => $priceType,
        ];
    }

    public function facets(): array
    {
        return $this->repository->facets();
    }

    public function find(int $id): ?array
    {
        return $this->repository->find($id);
    }

    public function priceType(?string $requested = null): string
    {
        $requested = $requested ?? (string)($_REQUEST['price_type'] ?? 'retail');
        if (!isset(self::PRICE_FIELDS[$requested])) {
            $requested = 'retail';
        }
        if ($requested !== 'retail') {
            $column = self::PRICE_FIELDS[$requested];
            $statement = $this->pdo->query('SELECT 1 FROM products WHERE ' . $column . ' IS NOT NULL LIMIT 1');
            if (!$statement->fetchColumn()) {
                return 'retail';
            }
        }
        return $requested;
    }

    public function cart(): array
    {
        $raw = $_SESSION['cart'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $cart = [];
        foreach ($raw as $id => $quantity) {
            $id = (int)$id;
            $quantity = (int)$quantity;
            if ($id > 0 && $quantity > 0) {
                $cart[$id] = min(999, $quantity);
            }
        }
        return $cart;
    }

    public function saveCart(array $cart): void
    {
        $normalized = [];
        foreach ($cart as $id => $quantity) {
            $id = (int)$id;
            $quantity = (int)$quantity;
            if ($id > 0 && $quantity > 0) {
                $normalized[$id] = min(999, $quantity);
            }
        }
        $_SESSION['cart'] = $normalized;
    }

    public function cartCount(): int
    {
        return array_sum($this->cart());
    }

    public function addToCart(int $productId, int $quantity = 1): void
    {
        $product = $this->find($productId);
        if ($product === null) {
            throw new CmsException('Товар не найден.', 404);
        }
        if (($product['stock_state'] ?? '') === 'out_of_stock') {
            throw new CmsException('Этот товар сейчас отсутствует.', 409);
        }
        $cart = $this->cart();
        $cart[$productId] = min(999, ($cart[$productId] ?? 0) + max(1, $quantity));
        $this->saveCart($cart);
    }

    public function changeCart(int $productId, int $quantity): void
    {
        $cart = $this->cart();
        if ($quantity <= 0) {
            unset($cart[$productId]);
        } else {
            $cart[$productId] = min(999, $quantity);
        }
        $this->saveCart($cart);
    }

    public function cartItems(string $priceType = 'retail'): array
    {
        $priceType = isset(self::PRICE_FIELDS[$priceType]) ? $priceType : 'retail';
        $cart = $this->cart();
        if (!$cart) {
            return [];
        }
        $ids = array_keys($cart);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare('SELECT * FROM products WHERE id IN (' . $placeholders . ')');
        $statement->execute($ids);
        $rows = [];
        foreach ($statement->fetchAll() as $row) {
            $rows[(int)$row['id']] = $row;
        }
        $items = [];
        $valid = [];
        $column = self::PRICE_FIELDS[$priceType];
        foreach ($cart as $id => $quantity) {
            if (!isset($rows[$id])) {
                continue;
            }
            $row = $rows[$id];
            $selected = $row[$column] ?? null;
            $fallback = ($selected === null || $selected === '') && $priceType !== 'retail';
            if ($fallback) {
                $selected = $row['retail_price'] ?? null;
            }
            $available = $selected !== null && $selected !== '';
            $unitPrice = $available ? (float)$selected : 0.0;
            $row['quantity'] = $quantity;
            $row['price_type'] = $priceType;
            $row['price_fallback'] = $fallback;
            $row['price_available'] = $available;
            $row['unit_price'] = $unitPrice;
            $row['line_total'] = round($unitPrice * $quantity, 2);
            $items[] = $row;
            $valid[$id] = $quantity;
        }
        if (count($valid) !== count($cart)) {
            $this->saveCart($valid);
        }
        return $items;
    }

    public function delivery(array $items): array
    {
        $subtotal = round(array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $items)), 2);
        $conditions = array_map([$this, 'deliveryCondition'], $items);
        $notes = [];
        $fixed = [];
        $thresholds = [];
        $pending = false;
        foreach ($conditions as $condition) {
            if ($condition['note'] !== '' && !in_array($condition['kind'], ['none', 'free'], true) && !in_array($condition['note'], $notes, true)) {
                $notes[] = $condition['note'];
            }
            if ($condition['kind'] === 'fixed') {
                $fixed[number_format((float)$condition['amount'], 2, '.', '')] = true;
            }
            if ($condition['kind'] === 'conditional') {
                $thresholds[] = (float)$condition['threshold'];
            }
            if (in_array($condition['kind'], ['manager', 'unknown'], true)) {
                $pending = true;
            }
        }
        if (count($fixed) > 1) {
            $pending = true;
            $notes[] = 'Несколько сумм доставки требуют согласования';
        }
        foreach ($thresholds as $threshold) {
            if ($subtotal + 0.000001 < $threshold) {
                $pending = true;
            }
        }
        if ($pending) {
            return ['status' => 'preorder', 'subtotal' => $subtotal, 'cost' => null, 'total' => $subtotal, 'note' => implode(' · ', array_unique($notes)), 'requires_manager' => true];
        }
        $cost = $fixed ? round((float)array_key_first($fixed), 2) : 0.0;
        return ['status' => 'order', 'subtotal' => $subtotal, 'cost' => $cost, 'total' => round($subtotal + $cost, 2), 'note' => implode(' · ', array_unique($notes)), 'requires_manager' => false];
    }

    public function deliveryCondition(array $product): array
    {
        $note = trim((string)($product['delivery_cost'] ?? ''));
        $folded = $this->lower($note);
        $condition = ['kind' => 'none', 'note' => $note, 'amount' => 0.0, 'threshold' => null];
        if ($note === '') {
            return $condition;
        }
        $number = null;
        if (preg_match('/\d+(?:[.,]\d+)?/u', $note, $match)) {
            $number = $this->parsePrice($match[0]);
        }
        $hasFreeFrom = strpos($folded, 'бесплатн') !== false && preg_match('/(?:^|\s)от(?:\s|$)/u', $folded);
        if ($hasFreeFrom && $number !== null) {
            $condition['kind'] = 'conditional';
            $condition['amount'] = null;
            $condition['threshold'] = $number;
            return $condition;
        }
        if (strpos($folded, 'менеджер') !== false || strpos($folded, 'уточн') !== false || strpos($folded, 'соглас') !== false) {
            $condition['kind'] = 'manager';
            $condition['amount'] = null;
            return $condition;
        }
        if (strpos($folded, 'бесплатн') === 0 && $number === null) {
            $condition['kind'] = 'free';
            return $condition;
        }
        if ($number !== null) {
            $condition['kind'] = 'fixed';
            $condition['amount'] = $number;
            return $condition;
        }
        $condition['kind'] = 'unknown';
        $condition['amount'] = null;
        return $condition;
    }

    public function pickupPoints(): array
    {
        return $this->pdo->query('SELECT * FROM pickup_points ORDER BY id')->fetchAll();
    }

    public function checkoutForm(array $input): array
    {
        $channelsInput = $input['contact_channels'] ?? ($input['contact_channels[]'] ?? []);
        if (is_string($channelsInput)) {
            $decoded = json_decode($channelsInput, true);
            $channelsInput = is_array($decoded) ? $decoded : (preg_split('/[,;\s]+/u', $channelsInput) ?: []);
        }
        if (!is_array($channelsInput)) {
            $channelsInput = [$channelsInput];
        }
        $channels = [];
        foreach ($channelsInput as $channel) {
            $channel = strtolower(trim((string)$channel));
            if (isset(self::CHANNELS[$channel]) && !in_array($channel, $channels, true)) {
                $channels[] = $channel;
            }
        }
        $form = [
            'customer_name' => trim((string)($input['customer_name'] ?? '')),
            'customer_phone' => trim((string)($input['customer_phone'] ?? ($input['phone'] ?? ''))),
            'customer_email' => trim((string)($input['customer_email'] ?? ($input['email'] ?? ''))),
            'pickup_point' => trim((string)($input['pickup_point'] ?? '')),
            'comment' => trim((string)($input['comment'] ?? '')),
            'payment_method' => (string)($input['payment_method'] ?? ($input['payment'] ?? 'store')),
            'price_type' => $this->priceType(isset($input['price_type']) ? (string)$input['price_type'] : null),
            'contact_channels' => $channels,
            'contact_details' => [],
        ];
        foreach ($channels as $channel) {
            $specific = trim((string)($input['contact_' . $channel] ?? ''));
            if ($specific === '') {
                $specific = $channel === 'email' ? $form['customer_email'] : $form['customer_phone'];
            }
            $form['contact_details'][$channel] = $specific;
        }
        return $form;
    }

    public function validateCheckout(array $form, array $items): array
    {
        $errors = [];
        $nameLength = function_exists('mb_strlen') ? mb_strlen($form['customer_name']) : strlen($form['customer_name']);
        if ($nameLength < 2 || $nameLength > 120) {
            $errors[] = 'Укажите имя покупателя.';
        }
        if (!$this->validPhone($form['customer_phone'])) {
            $errors[] = 'Укажите корректный телефон.';
        }
        if ($form['customer_email'] !== '' && !filter_var($form['customer_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Проверьте адрес электронной почты.';
        }
        if (!isset(self::PAYMENTS[$form['payment_method']])) {
            $errors[] = 'Выберите способ оплаты: ЕРИП или в магазине.';
        }
        if ($form['price_type'] !== 'retail') {
            foreach ($items as $item) {
                if (empty($item['price_available'])) {
                    $errors[] = 'У некоторых товаров не указана выбранная цена. Выберите другой тип цены.';
                    break;
                }
            }
        }
        if (!$form['contact_channels']) {
            $errors[] = 'Выберите хотя бы один способ отправки ссылки.';
        }
        foreach ($form['contact_channels'] as $channel) {
            $value = $form['contact_details'][$channel] ?? '';
            $label = self::CHANNELS[$channel];
            if ($value === '') {
                $errors[] = 'Укажите контакт для отправки через ' . $label . '.';
            } elseif ($channel === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Проверьте email для отправки ссылки.';
            } elseif (in_array($channel, ['sms', 'viber'], true) && !$this->validPhone($value)) {
                $errors[] = 'Укажите корректный телефон для ' . $label . '.';
            } elseif ($channel === 'telegram' && !preg_match('/^@[A-Za-z0-9_]{3,32}$/', $value) && !$this->validPhone($value)) {
                $errors[] = 'Укажите телефон или username Telegram (например, @nickname).';
            }
        }
        $point = null;
        foreach ($this->pickupPoints() as $candidate) {
            if ($candidate['code'] === $form['pickup_point']) {
                $point = $candidate;
                break;
            }
        }
        if ($point === null) {
            $errors[] = 'Выберите пункт выдачи.';
        }
        $commentLength = function_exists('mb_strlen') ? mb_strlen($form['comment']) : strlen($form['comment']);
        if ($commentLength > 2000) {
            $errors[] = 'Комментарий слишком длинный.';
        }
        return [$point, $errors];
    }

    public function createOrder(array $input): array
    {
        $form = $this->checkoutForm($input);
        $items = $this->cartItems($form['price_type']);
        if (!$items) {
            throw new CmsException('Корзина пуста.', 400);
        }
        $delivery = $this->delivery($items);
        [$point, $errors] = $this->validateCheckout($form, $items);
        if ($errors) {
            throw new CmsException('Проверьте поля формы.', 400, ['errors' => $errors, 'form' => $form, 'delivery' => $delivery, 'items' => $items]);
        }
        $isPreorder = $delivery['status'] === 'preorder';
        $orderNumber = 'SM-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $token = bin2hex(random_bytes(32));
        $details = [];
        foreach ($form['contact_channels'] as $channel) {
            $details[$channel] = $form['contact_details'][$channel] ?? '';
        }
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('INSERT INTO orders (
                order_number, customer_name, customer_phone, customer_email, pickup_point_id,
                comment, status, total, delivery_cost, delivery_note, order_type, customer_token,
                contact_channels, contact_details, payment_method, confirmed_pickup_name, confirmed_pickup_address
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $statement->execute([
                $orderNumber, $form['customer_name'], $form['customer_phone'], $form['customer_email'],
                $point['id'], $form['comment'], $isPreorder ? 'preorder' : 'new', $delivery['total'],
                $isPreorder ? null : $delivery['cost'], $delivery['note'], $isPreorder ? 'preorder' : 'order',
                $token, json_encode($form['contact_channels'], JSON_UNESCAPED_UNICODE),
                json_encode($details, JSON_UNESCAPED_UNICODE), $form['payment_method'], '', '',
            ]);
            $orderId = (int)$this->pdo->lastInsertId();
            $itemStatement = $this->pdo->prepare('INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($items as $item) {
                $itemStatement->execute([$orderId, $item['id'], $item['sku'], $item['name'], $item['quantity'], $item['unit_price'], $item['line_total']]);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
        $this->saveCart([]);
        return ['id' => $orderId, 'token' => $token, 'order_number' => $orderNumber];
    }

    public function order(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT o.*, p.name AS pickup_name, p.address AS pickup_address, p.code AS pickup_code FROM orders o LEFT JOIN pickup_points p ON p.id = o.pickup_point_id WHERE o.id = ?');
        $statement->execute([$id]);
        $order = $statement->fetch();
        if (!$order) {
            return null;
        }
        $order['contact_channels'] = $this->decodeList($order['contact_channels'] ?? '[]');
        $details = json_decode((string)($order['contact_details'] ?? '{}'), true);
        $order['contact_details'] = is_array($details) ? $details : [];
        foreach ($order['contact_channels'] as $channel) {
            if (empty($order['contact_details'][$channel])) {
                $order['contact_details'][$channel] = $channel === 'email' ? ($order['customer_email'] ?? '') : ($order['customer_phone'] ?? '');
            }
        }
        $order['payment_method_label'] = self::PAYMENTS[$order['payment_method'] ?? ''] ?? 'Не указан';
        return $order;
    }

    public function orderItems(int $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT oi.*, p.importer AS importer, p.image_url AS image_url FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id');
        $statement->execute([$orderId]);
        return $statement->fetchAll();
    }

    public function orderWithItems(int $id): ?array
    {
        $order = $this->order($id);
        if ($order === null) {
            return null;
        }
        $order['items'] = $this->orderItems($id);
        $order['items_total'] = round(array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $order['items'])), 2);
        $order['delivery_pending'] = ($order['order_type'] === 'preorder' && $order['delivery_cost'] === null);
        $order['can_finalize'] = ($order['order_type'] === 'preorder' && $order['delivery_cost'] !== null && empty($order['confirmed_at']));
        $order['can_send_link'] = !$order['delivery_pending'] && !empty($order['customer_token']);
        $order['link_url'] = $order['can_send_link'] ? $this->orderLink($order) : '';
        return $order;
    }

    public function authorizedOrder(int $id, string $token): array
    {
        $order = $this->order($id);
        if ($order === null) {
            throw new CmsException('Заказ не найден.', 404);
        }
        $expected = (string)($order['customer_token'] ?? '');
        if (strlen($expected) < 32 || $token === '' || !hash_equals($expected, $token)) {
            throw new CmsException('Заказ не найден.', 404);
        }
        return $order;
    }

    public function finalizeOrder(int $id, array $input, string $token, bool $allowOrdinary = false): array
    {
        $existing = $this->authorizedOrder($id, $token);
        $existing['items_total'] = round(array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $this->orderItems($id))), 2);
        if (!empty($existing['confirmed_at'])) {
            throw new CmsException('Заказ уже подтверждён. Повторная отправка не требуется.', 409);
        }
        $isPreorder = $existing['order_type'] === 'preorder';
        if (!$isPreorder && !$allowOrdinary) {
            throw new CmsException('Для этого заказа не требуется повторное оформление.', 404);
        }
        if ($isPreorder && $existing['delivery_cost'] === null) {
            throw new CmsException('Стоимость доставки ещё не согласована менеджером.', 400);
        }
        // Omitted fields on the compact confirmation form keep saved values.
        if (!isset($input['contact_channels'])) {
            $input['contact_channels'] = $existing['contact_channels'];
        }
        if (!isset($input['payment_method'])) {
            $input['payment_method'] = $existing['payment_method'] ?: 'store';
        }
        if (!isset($input['pickup_point'])) {
            $input['pickup_point'] = $existing['pickup_code'] ?? '';
        }
        if (!isset($input['comment'])) {
            $input['comment'] = $existing['comment'] ?? '';
        }
        foreach (['customer_name', 'customer_phone', 'customer_email'] as $field) {
            if (!isset($input[$field])) {
                $input[$field] = $existing[$field] ?? '';
            }
        }
        foreach ($existing['contact_channels'] as $channel) {
            if (!isset($input['contact_' . $channel]) && !empty($existing['contact_details'][$channel])) {
                $input['contact_' . $channel] = $existing['contact_details'][$channel];
            }
        }
        $form = $this->checkoutForm($input);
        $items = $this->orderItems($id);
        [$point, $errors] = $this->validateCheckout($form, $items);
        if ($errors) {
            throw new CmsException('Проверьте поля формы.', 400, ['errors' => $errors, 'form' => $form]);
        }
        $total = round((float)$existing['items_total'] + (float)$existing['delivery_cost'], 2);
        $confirmedAt = gmdate('Y-m-d H:i:s');
        $details = [];
        foreach ($form['contact_channels'] as $channel) {
            $details[$channel] = $form['contact_details'][$channel] ?? '';
        }
        $sql = 'UPDATE orders SET customer_name = ?, customer_phone = ?, customer_email = ?, pickup_point_id = ?, comment = ?, status = ?, order_type = ?, total = ?, contact_channels = ?, contact_details = ?, confirmed_at = ?, confirmed_pickup_point_id = ?, confirmed_pickup_name = ?, confirmed_pickup_address = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND confirmed_at IS NULL';
        if ($isPreorder) {
            $sql .= " AND order_type = 'preorder'";
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            $form['customer_name'], $form['customer_phone'], $form['customer_email'], $point['id'], $form['comment'],
            $isPreorder ? 'new' : $existing['status'], 'order', $total,
            json_encode($form['contact_channels'], JSON_UNESCAPED_UNICODE), json_encode($details, JSON_UNESCAPED_UNICODE),
            $confirmedAt, $point['id'], $point['name'], $point['address'], $id,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new CmsException('Заказ уже подтверждён. Повторная отправка не требуется.', 409);
        }
        return ['id' => $id, 'token' => $existing['customer_token']];
    }

    public function confirmOrder(int $id, array $input, string $token): array
    {
        return $this->finalizeOrder($id, $input, $token, true);
    }

    public function orders(?string $status = null): array
    {
        $sql = 'SELECT id FROM orders';
        $params = [];
        if ($status !== null && $status !== '') {
            if (!isset(self::STATUSES[$status])) {
                throw new CmsException('Неизвестный статус заказа.', 400);
            }
            $sql .= ' WHERE status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY id DESC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $ids = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        return array_map(fn(int $id): array => $this->orderWithItems($id), $ids);
    }

    public function statistics(): array
    {
        $result = [];
        foreach (self::STATUSES as $status => $label) {
            $result[$status] = ['count' => 0, 'total' => 0.0];
        }
        foreach ($this->pdo->query('SELECT status, total FROM orders')->fetchAll() as $row) {
            if (isset($result[$row['status']])) {
                $result[$row['status']]['count']++;
                $result[$row['status']]['total'] += (float)$row['total'];
            }
        }
        foreach ($result as &$value) {
            $value['total'] = round($value['total'], 2);
        }
        return $result;
    }

    public function updateOrder(int $id, array $input): void
    {
        $order = $this->order($id);
        if ($order === null) {
            throw new CmsException('Заказ не найден.', 404);
        }
        $status = (string)($input['status'] ?? $order['status']);
        if (!isset(self::STATUSES[$status])) {
            throw new CmsException('Неизвестный статус заказа.', 400);
        }
        $delivery = $order['delivery_cost'];
        if (array_key_exists('delivery_cost', $input) || array_key_exists('delivery_mode', $input)) {
            if (($input['delivery_mode'] ?? '') === 'free') {
                $delivery = 0.0;
            } else {
                $raw = trim((string)($input['delivery_cost'] ?? ''));
                if ($raw === '') {
                    $delivery = $order['order_type'] === 'preorder' ? null : 0.0;
                } else {
                    $delivery = $this->parsePrice($raw);
                    if ($delivery === null) {
                        throw new CmsException('Сумма доставки должна быть неотрицательным числом.', 400);
                    }
                }
            }
        }
        $aggregate = $this->pdo->prepare('SELECT COALESCE(SUM(line_total), 0) FROM order_items WHERE order_id = ?');
        $aggregate->execute([$id]);
        $itemsTotal = (float)$aggregate->fetchColumn();
        $total = round($itemsTotal + (float)($delivery ?? 0), 2);
        $statement = $this->pdo->prepare('UPDATE orders SET status = ?, delivery_cost = ?, total = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $statement->execute([$status, $delivery, $total, $id]);
    }

    public function markSent(int $id): void
    {
        $order = $this->orderWithItems($id);
        if ($order === null) {
            throw new CmsException('Заказ не найден.', 404);
        }
        if (!$order['can_send_link']) {
            throw new CmsException('Сначала согласуйте стоимость доставки.', 400);
        }
        $statement = $this->pdo->prepare('UPDATE orders SET link_sent_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $statement->execute([gmdate('Y-m-d H:i:s'), $id]);
    }

    public function orderLink(array $order): string
    {
        $base = Config::publicBaseUrl();
        if ($base === '') {
            $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
            $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
            $base = ($https ? 'https' : 'http') . '://' . $host;
        }
        return $base . '/store/order/success?order_id=' . (int)$order['id'] . '&token=' . rawurlencode((string)$order['customer_token']);
    }

    public static function maskContact(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if ($value[0] === '@') {
            return '@' . str_repeat('*', max(3, min(12, strlen($value) - 1)));
        }
        if (strpos($value, '@') !== false) {
            [$local, $domain] = explode('@', $value, 2);
            return (substr($local, 0, 1) ?: '*') . '***@' . $domain;
        }
        $digits = preg_replace('/\D/', '', $value);
        if (strlen($digits) >= 7) {
            return substr($value, 0, 3) . ' *** ' . substr($value, -2);
        }
        return (substr($value, 0, 1) ?: '*') . '***';
    }

    private function decodeList(string $value): array
    {
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            $decoded = preg_split('/[,;\s]+/u', $value) ?: [];
        }
        $result = [];
        foreach ($decoded as $channel) {
            $channel = strtolower(trim((string)$channel));
            if (isset(self::CHANNELS[$channel]) && !in_array($channel, $result, true)) {
                $result[] = $channel;
            }
        }
        return $result;
    }

    private function validPhone(string $value): bool
    {
        $digits = preg_replace('/\D/', '', $value);
        return (bool)preg_match('/^[+0-9()\s-]{7,40}$/u', $value) && strlen($digits) >= 7;
    }

    private function parsePrice(string $value): ?float
    {
        $value = str_replace(["\xC2\xA0", ' '], '', trim($value));
        $value = str_replace(',', '.', $value);
        if (!is_numeric($value)) {
            return null;
        }
        $number = (float)$value;
        return is_finite($number) && $number >= 0 ? $number : null;
    }

    private function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }
}
