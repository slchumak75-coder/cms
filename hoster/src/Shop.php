<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';
require_once __DIR__ . '/ProductRepository.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/PythonRandom.php';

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
    private ?string $cartToken = null;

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
        $priceValue = $priceType === 'retail' ? $priceColumn : 'COALESCE(' . $priceColumn . ', retail_price)';
        $caseFold = Database::driver() === 'sqlite' ? 'CASEFOLD' : 'LOWER';
        $first = static function ($value): string {
            if (is_array($value)) {
                $value = reset($value);
            }
            return (string)$value;
        };
        $clauses = [];
        $params = [];
        $filterErrors = [];
        $search = trim($first($query['search'] ?? ''));
        $selectedCategory = trim($first($query['category'] ?? ''));
        $selectedSubcategory = trim($first($query['subcategory'] ?? ''));
        $selectedBrand = trim($first($query['brand'] ?? ''));
        $selectedSupplier = trim($first($query['supplier'] ?? ''));
        $selectedDelivery = trim($first($query['delivery'] ?? ''));
        $terms = $search !== '' ? preg_split('/\s+/u', $search) : [];
        foreach ($terms ?: [] as $term) {
            // Match Python's literal, casefolded substring search. LIKE would
            // additionally give user-supplied % and _ wildcard semantics.
            $clauses[] = '(INSTR(' . $caseFold . '(COALESCE(name, \'\')), ' . $caseFold . '(?)) > 0 OR INSTR(' . $caseFold . '(COALESCE(sku, \'\')), ' . $caseFold . '(?)) > 0)';
            $params[] = $term;
            $params[] = $term;
        }
        foreach ([
            'category' => $selectedCategory,
            'subcategory' => $selectedSubcategory,
            'brand' => $selectedBrand,
            'supplier' => $selectedSupplier,
        ] as $field => $value) {
            if ($value !== '') {
                $clauses[] = $caseFold . '(COALESCE(' . $field . ', \'\')) = ' . $caseFold . '(?)';
                $params[] = $value;
            }
        }
        $requestedStock = $query['stock'] ?? [];
        if (!is_array($requestedStock)) {
            $requestedStock = $requestedStock === '' ? [] : [$requestedStock];
        }
        $requestedStock = array_map('strval', $requestedStock);
        $stockSql = [
            'available' => "stock_state IN ('in_stock', 'low_stock')",
            'on_order' => "stock_state = 'unknown'",
            'out' => "stock_state = 'out_of_stock'",
        ];
        $selectedStock = array_values(array_filter(
            array_keys($stockSql),
            static fn(string $value): bool => in_array($value, $requestedStock, true)
        ));
        if ($selectedStock) {
            $stockClauses = [];
            foreach ($selectedStock as $stock) {
                $stockClauses[] = $stockSql[$stock];
            }
            $clauses[] = '(' . implode(' OR ', $stockClauses) . ')';
        }
        if ($selectedDelivery === '__blank__') {
            $clauses[] = "TRIM(COALESCE(delivery_cost, '')) = ''";
        } elseif ($selectedDelivery !== '') {
            $clauses[] = $caseFold . '(TRIM(COALESCE(delivery_cost, \'\'))) = ' . $caseFold . '(?)';
            $params[] = $selectedDelivery;
        }
        $isNew = in_array($first($query['is_new'] ?? ''), ['1', 'true'], true);
        if ($isNew) {
            $clauses[] = 'is_new = 1';
        }
        $priceMinRaw = trim($first($query['price_min'] ?? ''));
        $priceMaxRaw = trim($first($query['price_max'] ?? ''));
        $priceMin = $priceMinRaw !== '' ? $this->parsePrice($priceMinRaw) : null;
        $priceMax = $priceMaxRaw !== '' ? $this->parsePrice($priceMaxRaw) : null;
        if ($priceMinRaw !== '' && $priceMin === null) {
            $filterErrors[] = 'Введите корректную минимальную цену.';
        }
        if ($priceMaxRaw !== '' && $priceMax === null) {
            $filterErrors[] = 'Введите корректную максимальную цену.';
        }
        if ($priceMin !== null) {
            $clauses[] = $priceValue . ' >= ?';
            $params[] = $priceMin;
        }
        if ($priceMax !== null) {
            $clauses[] = $priceValue . ' <= ?';
            $params[] = $priceMax;
        }
        if ($priceMin !== null && $priceMax !== null && $priceMin > $priceMax) {
            $filterErrors[] = 'Минимальная цена не может быть больше максимальной.';
        }
        $where = $clauses ? ' WHERE ' . implode(' AND ', $clauses) : '';
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM site_products' . $where);
        $count->execute($params);
        $total = (int)$count->fetchColumn();

        $sort = $first($query['sort'] ?? 'shuffle');
        $sortValues = ['shuffle', 'newest', 'price_asc', 'price_desc', 'name'];
        if (!in_array($sort, $sortValues, true)) {
            $sort = 'shuffle';
        }
        $requestedSize = $first($query['page_size'] ?? '20');
        if (!in_array($requestedSize, ['20', '100', 'all'], true)) {
            $requestedSize = '20';
        }
        $all = $requestedSize === 'all';
        $pageSize = $all ? max(1, $total) : (int)$requestedSize;
        $pages = $all ? 1 : max(1, (int)ceil($total / $pageSize));
        $page = $all ? 1 : min($pages, max(1, (int)$first($query['page'] ?? 1)));
        $offset = ($page - 1) * $pageSize;

        if ($sort === 'shuffle') {
            // Shuffle the complete filtered result before pagination. A stable
            // source order is required because PythonRandom uses that order.
            $statement = $this->pdo->prepare('SELECT * FROM site_products' . $where . ' ORDER BY id ASC');
            $statement->execute($params);
            $products = array_map([$this->repository, 'serializeProduct'], $statement->fetchAll());
            $random = new PythonRandom(202612);
            $random->shuffle($products);
            if (!$all) {
                $products = array_slice($products, $offset, $pageSize);
            }
        } else {
            $orders = [
                'newest' => 'is_new DESC, created_at DESC, id DESC',
                'price_asc' => 'CASE WHEN ' . $priceValue . ' IS NULL THEN 1 ELSE 0 END, ' . $priceValue . ' ASC, ' . $caseFold . '(COALESCE(name, \'\')) ASC, id DESC',
                'price_desc' => 'CASE WHEN ' . $priceValue . ' IS NULL THEN 1 ELSE 0 END, ' . $priceValue . ' DESC, ' . $caseFold . '(COALESCE(name, \'\')) ASC, id DESC',
                'name' => $caseFold . '(COALESCE(name, \'\')) ASC, id ASC',
            ];
            $sql = 'SELECT * FROM site_products' . $where . ' ORDER BY ' . $orders[$sort];
            if (!$all) {
                $sql .= ' LIMIT ' . $pageSize . ' OFFSET ' . $offset;
            }
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            $products = array_map([$this->repository, 'serializeProduct'], $statement->fetchAll());
        }

        return [
            'products' => $products,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'page_size' => $requestedSize,
            'price_type' => $priceType,
            'filter_errors' => $filterErrors,
            'search' => $search,
            'selected_category' => $selectedCategory,
            'selected_subcategory' => $selectedSubcategory,
            'selected_brand' => $selectedBrand,
            'selected_supplier' => $selectedSupplier,
            'selected_delivery' => $selectedDelivery,
            'selected_stock' => $selectedStock,
            'price_min_raw' => $priceMinRaw,
            'price_max_raw' => $priceMaxRaw,
            'sort' => $sort,
            'is_new' => $isNew,
        ];
    }

    public function facets(): array
    {
        return $this->repository->facets(true);
    }

    /** Category and subcategory counts used by the preview catalog menu. */
    public function catalogMenu(): array
    {
        $rows = $this->pdo->query("SELECT category, subcategory, COUNT(*) AS count FROM site_products WHERE category <> '' GROUP BY category, subcategory")->fetchAll();
        $categories = [];
        foreach ($rows as $row) {
            $name = (string)$row['category'];
            if (!isset($categories[$name])) {
                $categories[$name] = ['name' => $name, 'count' => 0, 'subcategories' => []];
            }
            $categories[$name]['count'] += (int)$row['count'];
            if ((string)$row['subcategory'] !== '') {
                $categories[$name]['subcategories'][] = [
                    'name' => (string)$row['subcategory'],
                    'count' => (int)$row['count'],
                ];
            }
        }
        $result = array_values($categories);
        usort($result, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        foreach ($result as &$category) {
            usort($category['subcategories'], static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        }
        unset($category);
        return $result;
    }

    /** Delivery choices are labels, not a second order-delivery calculation. */
    public function deliveryOptions(): array
    {
        $rows = $this->pdo->query("SELECT TRIM(COALESCE(delivery_cost, '')) AS name, COUNT(*) AS count FROM site_products GROUP BY TRIM(COALESCE(delivery_cost, ''))")->fetchAll();
        $options = [];
        foreach ($rows as $row) {
            $name = trim((string)$row['name']);
            $condition = $this->deliveryCondition(['delivery_cost' => $name]);
            if ($name === '') {
                $label = SiteContent::text('catalog.filters.not_specified');
                $value = '__blank__';
                $rank = 2;
            } elseif ($condition['kind'] === 'fixed') {
                $label = SiteContent::text('catalog.filters.delivery_paid');
                $value = $name;
                $rank = 1;
            } elseif ($condition['kind'] === 'conditional') {
                $label = SiteContent::text('catalog.filters.delivery_free_from');
                $value = $name;
                $rank = 1;
            } else {
                $label = in_array($condition['kind'], ['manager', 'unknown'], true)
                    ? SiteContent::text('common.delivery_manager')
                    : $name;
                $value = $name;
                // Python puts the concise "Бесплатно" choice first, then all
                // other non-empty conditions, and the blank choice last.
                $rank = $this->lower($label) === 'бесплатно' ? 0 : 1;
            }
            $options[] = ['value' => $value, 'name' => $label, 'count' => (int)$row['count'], 'rank' => $rank];
        }
        usort($options, static function (array $a, array $b): int {
            if ($a['rank'] !== $b['rank']) {
                return $a['rank'] <=> $b['rank'];
            }
            return strcasecmp($a['name'], $b['name']);
        });
        return array_map(static function (array $option): array {
            unset($option['rank']);
            return $option;
        }, $options);
    }

    public function find(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM site_products WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row ? $this->repository->serializeProduct($row) : null;
    }

    public function priceType(?string $requested = null): string
    {
        $requested = $requested ?? (string)($_REQUEST['price_type'] ?? 'retail');
        if (!isset(self::PRICE_FIELDS[$requested])) {
            $requested = 'retail';
        }
        if ($requested !== 'retail') {
            $column = self::PRICE_FIELDS[$requested];
            $statement = $this->pdo->query('SELECT 1 FROM site_products WHERE ' . $column . ' IS NOT NULL LIMIT 1');
            if (!$statement->fetchColumn()) {
                return 'retail';
            }
        }
        return $requested;
    }

    private function requestedCartToken(): ?string
    {
        $token = $_REQUEST['cart'] ?? ($_GET['cart'] ?? ($_POST['cart'] ?? ''));
        return is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token) ? $token : null;
    }

    /** Return the token used in storefront URLs, creating one for a new visit. */
    public function cartToken(): string
    {
        if ($this->cartToken !== null) {
            return $this->cartToken;
        }
        $requested = $this->requestedCartToken();
        $token = $requested ?? bin2hex(random_bytes(16));
        if ($requested === null) {
            // Migrate the legacy session cart before caching the new token;
            // cart() still has to read the session during this migration.
            $existing = $this->cart();
            if ($existing) {
                $this->saveTokenCart($token, $existing);
            }
        }
        $this->cartToken = $token;
        return $token;
    }

    private function loadTokenCart(string $token): array
    {
        $statement = $this->pdo->prepare('SELECT items_json FROM cart_sessions WHERE token = ?');
        $statement->execute([$token]);
        $raw = $statement->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return $this->normalizeCart(is_array($decoded) ? $decoded : []);
    }

    private function saveTokenCart(string $token, array $cart): void
    {
        $normalized = $this->normalizeCart($cart);
        if (!$normalized) {
            $this->pdo->prepare('DELETE FROM cart_sessions WHERE token = ?')->execute([$token]);
            return;
        }
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $statement = $this->pdo->prepare('INSERT INTO cart_sessions (token, items_json) VALUES (?, ?) ON CONFLICT(token) DO UPDATE SET items_json = excluded.items_json, updated_at = CURRENT_TIMESTAMP');
        } else {
            $statement = $this->pdo->prepare('INSERT INTO cart_sessions (token, items_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE items_json = VALUES(items_json), updated_at = CURRENT_TIMESTAMP');
        }
        $statement->execute([$token, $json]);
    }

    private function normalizeCart(array $raw): array
    {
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

    public function cart(): array
    {
        $token = $this->requestedCartToken() ?? $this->cartToken;
        if ($token !== null) {
            return $this->loadTokenCart($token);
        }
        $raw = $_SESSION['cart'] ?? [];
        return $this->normalizeCart(is_array($raw) ? $raw : []);
    }

    public function saveCart(array $cart): void
    {
        $normalized = $this->normalizeCart($cart);
        $token = $this->requestedCartToken();
        if ($token !== null) {
            $this->saveTokenCart($token, $normalized);
            return;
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
        $statement = $this->pdo->prepare('SELECT * FROM site_products WHERE id IN (' . $placeholders . ')');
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
        $calculatedItems = [];
        $notes = [];
        $pending = false;
        $cost = 0.0;

        foreach ($items as $item) {
            $condition = $this->deliveryCondition($item);
            $amount = 0.0;
            $itemPending = false;

            if (in_array($condition['kind'], ['manager', 'unknown'], true)) {
                $itemPending = true;
            } elseif ($condition['kind'] === 'fixed') {
                // A fixed condition belongs to this order line, not to the
                // whole cart. Different paid lines can therefore coexist.
                $amount = round((float)$condition['amount'], 2);
            } elseif ($condition['kind'] === 'conditional') {
                // "Free from" remains an order-subtotal rule. The resulting
                // free/pending decision is still stored on this line.
                if ($subtotal + 0.000001 < (float)$condition['threshold']) {
                    $itemPending = true;
                }
            }

            $item['delivery_amount'] = $itemPending ? null : $amount;
            $item['delivery_note'] = $condition['note'];
            $item['delivery_pending'] = $itemPending;
            $item['delivery_condition'] = $condition;
            $calculatedItems[] = $item;

            if ($itemPending) {
                $pending = true;
            } else {
                $cost += (float)$item['delivery_amount'];
            }
            if ($condition['note'] !== '' && !in_array($condition['kind'], ['none', 'free'], true) && !in_array($condition['note'], $notes, true)) {
                $notes[] = $condition['note'];
            }
        }

        $cost = round($cost, 2);
        return [
            'status' => $pending ? 'preorder' : 'order',
            'subtotal' => $subtotal,
            'cost' => $pending ? null : $cost,
            'total' => $pending ? $subtotal : round($subtotal + $cost, 2),
            'note' => implode(' · ', array_unique($notes)),
            'requires_manager' => $pending,
            'items' => $calculatedItems,
        ];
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

    public function pickupPoint(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM pickup_points WHERE id = ?');
        $statement->execute([$id]);
        $point = $statement->fetch();
        if ($point) {
            $point['id'] = (int)$point['id'];
        }
        return $point ?: null;
    }

    private function pickupValues(array $input, ?array $current = null): array
    {
        $fields = ['code', 'name', 'address', 'schedule', 'phone', 'phone_href', 'map_url', 'map_embed_url'];
        $unknown = array_values(array_diff(array_keys($input), $fields));
        if ($unknown) {
            sort($unknown, SORT_STRING);
            throw new CmsException('Неизвестные поля пункта выдачи: ' . implode(', ', $unknown));
        }
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = (string)($current[$field] ?? '');
            if (array_key_exists($field, $input)) {
                if (!is_string($input[$field])) {
                    throw new CmsException('Поле ' . $field . ' должно быть текстом');
                }
                $values[$field] = trim($input[$field]);
            }
        }
        foreach (['code', 'name', 'address'] as $field) {
            if ($values[$field] === '') {
                throw new CmsException('Заполните поле ' . $field);
            }
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $values['code'])) {
            throw new CmsException('Код пункта должен содержать латинские буквы, цифры, дефис или подчёркивание');
        }
        foreach (['name', 'address', 'schedule', 'phone', 'phone_href'] as $field) {
            if (strlen($values[$field]) > 2000) {
                throw new CmsException('Поле ' . $field . ' слишком длинное');
            }
        }
        $phoneChanged = $current !== null && array_key_exists('phone', $input) && $values['phone'] !== trim((string)($current['phone'] ?? ''));
        $hrefChanged = $current !== null && array_key_exists('phone_href', $input) && $values['phone_href'] !== trim((string)($current['phone_href'] ?? ''));
        $digits = preg_replace('/\D/', '', $values['phone']);
        if ($phoneChanged && !$hrefChanged) {
            $values['phone_href'] = $digits !== '' ? '+' . $digits : '';
        } elseif ($values['phone'] !== '' && $values['phone_href'] === '') {
            $values['phone_href'] = $digits !== '' ? '+' . $digits : '';
        }
        foreach (['map_url', 'map_embed_url'] as $field) {
            $value = $values[$field];
            $parts = $value === '' ? [] : parse_url($value);
            $valid = $value === '' || ($parts !== false && isset($parts['scheme'], $parts['host']) && in_array($parts['scheme'], ['http', 'https'], true));
            if (strlen($value) > 4000 || !$valid) {
                throw new CmsException('Поле ' . $field . ' должно содержать корректную HTTP(S) ссылку');
            }
        }
        return $values;
    }

    public function createPickupPoint(array $input): array
    {
        $values = $this->pickupValues($input);
        $fields = array_keys($values);
        try {
            $statement = $this->pdo->prepare('INSERT INTO pickup_points (' . implode(', ', $fields) . ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')');
            $statement->execute(array_values($values));
        } catch (PDOException $error) {
            if ((string)$error->getCode() === '23000') {
                throw new CmsException('Пункт с таким кодом уже существует', 409);
            }
            throw $error;
        }
        return $this->pickupPoint((int)$this->pdo->lastInsertId());
    }

    public function updatePickupPoint(int $id, array $input): array
    {
        $current = $this->pickupPoint($id);
        if ($current === null) {
            throw new CmsException('Пункт выдачи не найден', 404);
        }
        $values = $this->pickupValues($input, $current);
        $fields = array_keys($values);
        $assignments = implode(', ', array_map(static fn(string $field): string => $field . ' = ?', $fields));
        try {
            $statement = $this->pdo->prepare('UPDATE pickup_points SET ' . $assignments . ' WHERE id = ?');
            $statement->execute(array_merge(array_values($values), [$id]));
        } catch (PDOException $error) {
            if ((string)$error->getCode() === '23000') {
                throw new CmsException('Пункт с таким кодом уже существует', 409);
            }
            throw $error;
        }
        return $this->pickupPoint($id);
    }

    public function deletePickupPoint(int $id): void
    {
        if ($this->pickupPoint($id) === null) {
            throw new CmsException('Пункт выдачи не найден', 404);
        }
        $statement = $this->pdo->prepare('SELECT 1 FROM orders WHERE pickup_point_id = ? OR confirmed_pickup_point_id = ? LIMIT 1');
        $statement->execute([$id, $id]);
        if ($statement->fetchColumn()) {
            throw new CmsException('Нельзя удалить пункт, к которому привязаны заказы', 409);
        }
        $this->pdo->prepare('DELETE FROM pickup_points WHERE id = ?')->execute([$id]);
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
        $items = $delivery['items'];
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
            $itemStatement = $this->pdo->prepare('INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, line_total, delivery_cost, delivery_note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($items as $item) {
                $itemStatement->execute([
                    $orderId, $item['id'], $item['sku'], $item['name'], $item['quantity'],
                    $item['unit_price'], $item['line_total'], $item['delivery_amount'], $item['delivery_note'],
                ]);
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

    public function orderItems(int $orderId, bool $includeImporter = false): array
    {
        if ($includeImporter) {
            // The administrator needs the current product data, but an order
            // line must remain usable when its product was deleted or its SKU
            // was changed. Python falls back to the SKU in that case.
            $statement = $this->pdo->prepare(
                "SELECT oi.*, COALESCE(NULLIF(TRIM(product_by_id.importer), ''), NULLIF(TRIM(product_by_sku.importer), ''), '') AS importer, " .
                "COALESCE(NULLIF(TRIM(product_by_id.image_url), ''), NULLIF(TRIM(product_by_sku.image_url), ''), '') AS image_url " .
                'FROM order_items oi LEFT JOIN products product_by_id ON product_by_id.id = oi.product_id ' .
                'LEFT JOIN products product_by_sku ON product_by_sku.sku = oi.sku WHERE oi.order_id = ? ORDER BY oi.id'
            );
        } else {
            // The public/API representation deliberately contains only the
            // stored order-line columns, just like the Python reference.
            $statement = $this->pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
        }
        $statement->execute([$orderId]);
        $items = $statement->fetchAll();
        foreach ($items as &$item) {
            foreach (['id', 'order_id', 'product_id', 'quantity'] as $field) {
                if (array_key_exists($field, $item) && $item[$field] !== null) {
                    $item[$field] = (int)$item[$field];
                }
            }
            foreach (['unit_price', 'line_total', 'delivery_cost'] as $field) {
                if (array_key_exists($field, $item) && $item[$field] !== null) {
                    $item[$field] = (float)$item[$field];
                }
            }
            $item['delivery_amount'] = $item['delivery_cost'] ?? null;
            $item['delivery_note'] = (string)($item['delivery_note'] ?? '');
            $item['delivery_pending'] = $item['delivery_amount'] === null || $item['delivery_amount'] === '';
        }
        unset($item);
        return $items;
    }

    /** Calculate the aggregate from line snapshots, never from one order charge. */
    private function storedDelivery(array $items, float $subtotal): array
    {
        $pending = false;
        $cost = 0.0;
        $notes = [];
        foreach ($items as $item) {
            if (array_key_exists('delivery_amount', $item)) {
                $amount = $item['delivery_amount'];
            } elseif (array_key_exists('delivery_cost', $item)) {
                $amount = $item['delivery_cost'];
            } else {
                // Rows created by older integrations had no delivery field.
                $amount = 0.0;
            }
            $note = trim((string)($item['delivery_note'] ?? ''));
            if ($note !== '' && strpos($this->lower($note), 'бесплатн') !== 0 && !in_array($note, $notes, true)) {
                $notes[] = $note;
            }
            if ($amount === null || $amount === '') {
                $pending = true;
                continue;
            }
            $cost += (float)$amount;
        }
        $cost = round($cost, 2);
        return [
            'pending' => $pending,
            'cost' => $pending ? null : $cost,
            'total' => $pending ? $subtotal : round($subtotal + $cost, 2),
            'note' => implode(' · ', $notes),
        ];
    }

    public function orderWithItems(int $id, bool $includeImporter = false): ?array
    {
        $order = $this->order($id);
        if ($order === null) {
            return null;
        }
        $legacyDeliveryCost = $order['delivery_cost'] ?? null;
        $legacyOrderType = $order['order_type'] ?? 'order';
        $order['items'] = $this->orderItems($id, $includeImporter);
        foreach ($order['items'] as $index => &$item) {
            // Backfill only the legacy shape. New orders always have a line
            // snapshot; a genuinely pending preorder must remain pending.
            if (($item['delivery_cost'] ?? null) === null && ($legacyDeliveryCost !== null || $legacyOrderType === 'order')) {
                $item['delivery_cost'] = $index === 0
                    ? ($legacyDeliveryCost !== null ? (float)$legacyDeliveryCost : 0.0)
                    : 0.0;
                $item['delivery_amount'] = $item['delivery_cost'];
                $item['delivery_pending'] = false;
            }
        }
        unset($item);
        $order['items_total'] = round(array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $order['items'])), 2);
        if ($order['items']) {
            $delivery = $this->storedDelivery($order['items'], $order['items_total']);
            $order['delivery_cost'] = $delivery['cost'];
            $order['delivery_note'] = $delivery['note'];
            $order['total'] = $delivery['total'];
            $order['delivery_pending'] = $delivery['pending'];
        } else {
            // Do not erase totals on old orders which have no item rows.
            $order['delivery_pending'] = $legacyOrderType === 'preorder' && $legacyDeliveryCost === null;
        }
        $order['items_total'] = (float)$order['items_total'];
        $order['delivery_cost'] = $order['delivery_cost'] === null ? null : (float)$order['delivery_cost'];
        $order['total'] = (float)$order['total'];
        $order['can_finalize'] = $legacyOrderType === 'preorder'
            && !$order['delivery_pending']
            && $order['delivery_cost'] !== null
            && empty($order['confirmed_at']);
        $order['masked_contacts'] = [];
        foreach ($order['contact_channels'] as $channel) {
            $order['masked_contacts'][$channel] = self::maskContact((string)($order['contact_details'][$channel] ?? ''));
        }
        // This flag describes delivery readiness. Bearer-token authorization
        // is enforced separately by authorizedOrder().
        $order['can_send_link'] = !$order['delivery_pending'];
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
        $existing['items'] = $this->orderItems($id);
        $existing['items_total'] = round(array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $existing['items'])), 2);
        $storedDelivery = $this->storedDelivery($existing['items'], $existing['items_total']);
        if (!empty($existing['confirmed_at'])) {
            throw new CmsException('Заказ уже подтверждён. Повторная отправка не требуется.', 409);
        }
        $isPreorder = $existing['order_type'] === 'preorder';
        if (!$isPreorder && !$allowOrdinary) {
            throw new CmsException('Для этого заказа не требуется повторное оформление.', 404);
        }
        if ($isPreorder && $storedDelivery['pending']) {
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
        $items = $existing['items'];
        [$point, $errors] = $this->validateCheckout($form, $items);
        if ($errors) {
            throw new CmsException('Проверьте поля формы.', 400, ['errors' => $errors, 'form' => $form]);
        }
        $total = $storedDelivery['total'];
        $confirmedAt = gmdate('Y-m-d H:i:s');
        $details = [];
        foreach ($form['contact_channels'] as $channel) {
            $details[$channel] = $form['contact_details'][$channel] ?? '';
        }
        $sql = 'UPDATE orders SET customer_name = ?, customer_phone = ?, customer_email = ?, pickup_point_id = ?, comment = ?, status = ?, order_type = ?, total = ?, delivery_cost = ?, delivery_note = ?, contact_channels = ?, contact_details = ?, confirmed_at = ?, confirmed_pickup_point_id = ?, confirmed_pickup_name = ?, confirmed_pickup_address = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND confirmed_at IS NULL';
        if ($isPreorder) {
            $sql .= " AND order_type = 'preorder'";
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            $form['customer_name'], $form['customer_phone'], $form['customer_email'], $point['id'], $form['comment'],
            $isPreorder ? 'new' : $existing['status'], 'order', $total,
            $storedDelivery['cost'], $storedDelivery['note'],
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

    public function orders(?string $status = null, bool $includeImporter = false): array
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
        $result = [];
        foreach ($ids as $id) {
            $order = $this->orderWithItems($id, $includeImporter);
            // pickup_code is needed by the customer confirmation form, but
            // the reference list API exposes only pickup_name/address.
            unset($order['pickup_code']);
            if ($includeImporter) {
                // link_url is an admin-render field, not part of the JSON API.
                $order['link_url'] = $order['can_send_link'] && !empty($order['customer_token'])
                    ? $this->orderLink($order)
                    : '';
            }
            $result[] = $order;
        }
        return $result;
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

        $items = $this->orderItems($id);
        $modeInput = $input['delivery_mode'] ?? null;
        $costInput = $input['delivery_cost'] ?? null;
        $itemDelivery = is_array($modeInput) || is_array($costInput);
        $legacyDelivery = !$itemDelivery && (array_key_exists('delivery_cost', $input) || array_key_exists('delivery_mode', $input));

        if ($itemDelivery) {
            $modes = is_array($modeInput) ? $modeInput : [];
            $costs = is_array($costInput) ? $costInput : [];
            foreach ($items as &$item) {
                $itemId = (int)$item['id'];
                $hasMode = array_key_exists($itemId, $modes);
                $hasCost = array_key_exists($itemId, $costs);
                $currentAmount = $item['delivery_amount'];
                if (!$hasMode && !$hasCost) {
                    // The form submits every line, but preserving an omitted
                    // line makes partial API updates safe as well.
                    continue;
                }
                $mode = $hasMode ? (string)$modes[$itemId] : ($hasCost ? 'amount' : ($currentAmount !== null && (float)$currentAmount == 0.0 ? 'free' : 'amount'));
                if ($mode === 'free') {
                    $item['delivery_amount'] = 0.0;
                } else {
                    $raw = $hasCost ? trim((string)$costs[$itemId]) : ($currentAmount === null ? '' : (string)$currentAmount);
                    if ($raw === '') {
                        $item['delivery_amount'] = null;
                    } else {
                        $amount = $this->parsePrice($raw);
                        if ($amount === null) {
                            throw new CmsException('Сумма доставки должна быть неотрицательным числом.', 400);
                        }
                        $item['delivery_amount'] = $amount;
                    }
                }
                $item['delivery_pending'] = $item['delivery_amount'] === null;
            }
            unset($item);
        } elseif ($legacyDelivery) {
            // Backward compatibility for the old order-level form. Its single
            // amount is kept on the first line; all other lines become free.
            // The new form uses delivery_mode[item_id] arrays instead.
            $mode = (string)($input['delivery_mode'] ?? '');
            $raw = trim((string)($input['delivery_cost'] ?? ''));
            if ($mode === 'free') {
                $legacyAmount = 0.0;
            } elseif ($raw === '') {
                $legacyAmount = $order['order_type'] === 'preorder' ? null : 0.0;
            } else {
                $legacyAmount = $this->parsePrice($raw);
                if ($legacyAmount === null) {
                    throw new CmsException('Сумма доставки должна быть неотрицательным числом.', 400);
                }
            }
            foreach ($items as $index => &$item) {
                $item['delivery_amount'] = $index === 0 ? $legacyAmount : 0.0;
                $item['delivery_pending'] = $item['delivery_amount'] === null;
                if ($index > 0) {
                    $item['delivery_note'] = '';
                }
            }
            unset($item);
        }

        $itemsTotal = round(array_sum(array_map(static fn(array $item): float => (float)$item['line_total'], $items)), 2);
        $delivery = $this->storedDelivery($items, $itemsTotal);
        if ($delivery['pending'] && !array_key_exists('status', $input) && $order['order_type'] === 'order') {
            // Clearing a delivery on an ordinary order starts the approval
            // workflow. An explicit manager status always remains authoritative.
            $status = 'preorder';
        }
        // Keep the existing preorder until the buyer finalizes it. A status
        // change alone must not turn an approved preorder into a new order.
        $orderType = $delivery['pending'] ? 'preorder' : $order['order_type'];

        $this->pdo->beginTransaction();
        try {
            if ($itemDelivery || $legacyDelivery) {
                $statement = $this->pdo->prepare('UPDATE order_items SET delivery_cost = ?, delivery_note = ? WHERE id = ? AND order_id = ?');
                foreach ($items as $item) {
                    $statement->execute([$item['delivery_amount'], (string)($item['delivery_note'] ?? ''), $item['id'], $id]);
                }
            }
            $statement = $this->pdo->prepare('UPDATE orders SET status = ?, order_type = ?, delivery_cost = ?, delivery_note = ?, total = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $statement->execute([$status, $orderType, $delivery['cost'], $delivery['note'], $delivery['total'], $id]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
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
        return Product::lower($value);
    }
}
