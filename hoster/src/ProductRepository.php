<?php
declare(strict_types=1);

require_once __DIR__ . '/SiteCatalog.php';

final class ProductRepository
{
    private PDO $pdo;
    private int $maxProducts;

    private const STOCK_LABELS = [
        'in_stock' => 'В наличии',
        'low_stock' => 'В наличии, мало',
        'out_of_stock' => 'Нет в наличии',
        'unknown' => 'Не указано',
    ];

    private const SORT_OPTIONS = [
        'updated_at_desc' => 'updated_at DESC, id DESC',
        'updated_at_asc' => 'updated_at ASC, id ASC',
        'name_asc' => 'name ASC, id ASC',
        'name_desc' => 'name DESC, id DESC',
        'price_asc' => 'retail_price IS NULL, retail_price ASC, id ASC',
        'price_desc' => 'retail_price IS NULL, retail_price DESC, id DESC',
        'sku_asc' => 'sku ASC, id ASC',
        'category_asc' => 'category ASC, name ASC, id ASC',
    ];

    public function __construct(PDO $pdo, int $maxProducts = 5000)
    {
        $this->pdo = $pdo;
        $this->maxProducts = $maxProducts;
    }

    public function count(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
    }

    public function serializeProduct(array $row): array
    {
        $rawText = trim((string)($row['raw_json'] ?? '{}'));
        if ($rawText === '') {
            $rawText = '{}';
        }
        $raw = json_decode($rawText);
        // Keep JSON objects as objects (including an empty {}), while JSON
        // arrays remain arrays. This matches json.loads() in the Python API.
        $row['raw_json'] = json_last_error() === JSON_ERROR_NONE ? $raw : (object)[];
        $row['stock_label'] = self::STOCK_LABELS[$row['stock_state'] ?? 'unknown'] ?? 'Не указано';
        foreach (Product::PRICE_FIELDS as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== null) {
                $row[$field] = (float)$row[$field];
            }
        }
        foreach (['id', 'min_quantity', 'stock_days', 'is_new', 'warranty_months', 'source_row'] as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== null) {
                $row[$field] = (int)$row[$field];
            }
        }
        return $row;
    }

    public function serializeImport(array $row): array
    {
        $errors = json_decode((string)($row['errors_json'] ?? '[]'), true);
        unset($row['errors_json']);
        $row['errors'] = is_array($errors) ? $errors : [];
        foreach (['id', 'rows_read', 'valid_rows', 'created_count', 'updated_count', 'skipped_count', 'products_linked'] as $field) {
            if (isset($row[$field])) {
                $row[$field] = (int)$row[$field];
            }
        }
        return $row;
    }

    public function dashboard(): array
    {
        $total = $this->count();
        $categories = $this->namedCounts('category', 0);
        $suppliers = $this->namedCounts('supplier', 0);
        $brands = $this->namedCounts('brand', 12);
        $stock = array_fill_keys(array_keys(self::STOCK_LABELS), 0);
        $stockRows = $this->pdo->query('SELECT stock_state, COUNT(*) AS count FROM products GROUP BY stock_state')->fetchAll();
        foreach ($stockRows as $row) {
            if (array_key_exists($row['stock_state'], $stock)) {
                $stock[$row['stock_state']] = (int)$row['count'];
            }
        }
        $recentImports = array_map([$this, 'serializeImport'], $this->pdo->query('SELECT * FROM imports ORDER BY id DESC LIMIT 6')->fetchAll());
        $recentProducts = $this->pdo->query('SELECT id, sku, name, category, retail_price, updated_at FROM products ORDER BY id DESC LIMIT 6')->fetchAll();
        foreach ($recentProducts as &$product) {
            $product['id'] = (int)$product['id'];
            $product['retail_price'] = $product['retail_price'] === null ? null : (float)$product['retail_price'];
        }
        unset($product);

        return [
            'total' => $total,
            'max_products' => $this->maxProducts,
            'capacity_percent' => $this->maxProducts > 0 ? round(($total / $this->maxProducts) * 100, 1) : 0,
            'categories_count' => (int)$this->pdo->query("SELECT COUNT(DISTINCT category) FROM products WHERE category <> ''")->fetchColumn(),
            'suppliers_count' => (int)$this->pdo->query("SELECT COUNT(DISTINCT supplier) FROM products WHERE supplier <> ''")->fetchColumn(),
            'brands_count' => (int)$this->pdo->query("SELECT COUNT(DISTINCT brand) FROM products WHERE brand <> ''")->fetchColumn(),
            'categories' => $categories,
            'suppliers' => $suppliers,
            'brands' => $brands,
            'stock' => $stock,
            'quality' => [
                'missing_price' => (int)$this->pdo->query('SELECT COUNT(*) FROM products WHERE retail_price IS NULL')->fetchColumn(),
                'missing_image' => (int)$this->pdo->query("SELECT COUNT(*) FROM products WHERE image_url = ''")->fetchColumn(),
                'missing_description' => (int)$this->pdo->query("SELECT COUNT(*) FROM products WHERE description = '' AND short_description = '' AND characteristics = ''")->fetchColumn(),
            ],
            'recent_imports' => $recentImports,
            'recent_products' => $recentProducts,
        ];
    }

    private function namedCounts(string $column, int $limit, string $table = 'products'): array
    {
        // $column and $table are selected only from fixed internal calls.
        // SQLite uses NOCASE for the same ordering as the Python version;
        // MySQL's configured collation already provides case-insensitive order.
        $collation = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? ' COLLATE NOCASE' : '';
        $sql = "SELECT {$column} AS name, COUNT(*) AS count FROM {$table} WHERE {$column} <> '' GROUP BY {$column} ORDER BY count DESC, {$column}{$collation} ASC";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        $result = [];
        foreach ($this->pdo->query($sql)->fetchAll() as $row) {
            $result[] = ['name' => $row['name'], 'count' => (int)$row['count']];
        }
        return $result;
    }

    public function facets(bool $siteOnly = false): array
    {
        $table = $siteOnly ? 'site_products' : 'products';
        return [
            'categories' => $this->namedCounts('category', 0, $table),
            'subcategories' => $this->namedCounts('subcategory', 0, $table),
            'suppliers' => $this->namedCounts('supplier', 0, $table),
            'brands' => $this->namedCounts('brand', 0, $table),
        ];
    }

    public function products(array $query, bool $paginate = true, string $source = 'products'): array
    {
        if (!in_array($source, ['products', 'site_products'], true)) {
            throw new InvalidArgumentException('Unknown product source');
        }
        $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $fold = $driver === 'sqlite' ? 'CASEFOLD' : 'LOWER';
        $clauses = [];
        $params = [];
        $search = trim((string)($query['search'] ?? ''));
        $terms = $search !== '' ? preg_split('/\s+/u', $search) : [];
        foreach ($terms ?: [] as $term) {
            $folded = Product::lower($term);
            $clauses[] = '(instr(' . $fold . '(COALESCE(name, \'\')), ?) > 0 OR ' .
                'instr(' . $fold . '(COALESCE(sku, \'\')), ?) > 0 OR ' .
                'instr(' . $fold . '(COALESCE(brand, \'\')), ?) > 0 OR ' .
                'instr(' . $fold . '(COALESCE(category, \'\')), ?) > 0 OR ' .
                'instr(' . $fold . '(COALESCE(description, \'\')), ?) > 0 OR ' .
                'instr(' . $fold . '(COALESCE(characteristics, \'\')), ?) > 0)';
            for ($i = 0; $i < 6; $i++) {
                $params[] = $folded;
            }
        }
        $filters = [
            'category' => 'category',
            'subcategory' => 'subcategory',
            'supplier' => 'supplier',
            'brand' => 'brand',
            'stock' => 'stock_state',
        ];
        foreach ($filters as $argument => $column) {
            $value = trim((string)($query[$argument] ?? ''));
            if ($value !== '') {
                $clauses[] = $fold . '(COALESCE(' . $column . ', \'\')) = ' . $fold . '(?)';
                $params[] = $value;
            }
        }
        $where = $clauses ? ' WHERE ' . implode(' AND ', $clauses) : '';
        $countStatement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $source . $where);
        $countStatement->execute($params);
        $total = (int)$countStatement->fetchColumn();

        $sort = (string)($query['sort'] ?? 'updated_at_desc');
        $sortOptions = self::SORT_OPTIONS;
        if ($driver === 'sqlite') {
            $sortOptions['name_asc'] = 'name COLLATE NOCASE ASC, id ASC';
            $sortOptions['name_desc'] = 'name COLLATE NOCASE DESC, id DESC';
            $sortOptions['sku_asc'] = 'sku COLLATE NOCASE ASC, id ASC';
            $sortOptions['category_asc'] = 'category COLLATE NOCASE ASC, name COLLATE NOCASE ASC, id ASC';
        }
        $order = $sortOptions[$sort] ?? $sortOptions['updated_at_desc'];
        $columns = array_merge(['id'], Product::FIELDS, ['created_at', 'updated_at']);
        if ($source === 'site_products') {
            $columns[] = 'published_at';
        }
        $sql = 'SELECT ' . implode(', ', $columns) . ' FROM ' . $source . $where . ' ORDER BY ' . $order;
        $page = 1;
        $pageSize = 25;
        $pages = 1;
        if ($paginate) {
            $page = max(1, $this->integerArgument($query['page'] ?? 1, 1));
            $pageSize = min(100, max(1, $this->integerArgument($query['page_size'] ?? 25, 25)));
            $pages = max(1, (int)ceil($total / $pageSize));
            $page = min($page, $pages);
            $offset = ($page - 1) * $pageSize;
            $sql .= ' LIMIT ' . $pageSize . ' OFFSET ' . $offset;
        } else {
            $sql .= ' LIMIT ' . $this->maxProducts;
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $products = array_map([$this, 'serializeProduct'], $statement->fetchAll());
        return [
            'products' => $products,
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'pages' => $pages,
        ];
    }

    private function integerArgument($value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) || is_bool($value)) {
            return (int)$value;
        }
        if (is_string($value) && preg_match('/^\s*[+-]?\d+\s*$/u', $value)) {
            return (int)$value;
        }
        return $default;
    }

    public function find(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM products WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row ? $this->serializeProduct($row) : null;
    }

    public function create(array $data): array
    {
        $product = Product::normalize($data);
        if (trim((string)$product['sku']) === '' || trim((string)$product['name']) === '') {
            throw new CmsException('Артикул и наименование обязательны');
        }
        if ($this->count() >= $this->maxProducts) {
            throw new CmsException('Достигнут лимит ' . $this->maxProducts . ' товаров.', 409);
        }
        $check = $this->pdo->prepare('SELECT id FROM products WHERE sku = ?');
        $check->execute([$product['sku']]);
        if ($check->fetch()) {
            throw new CmsException('Товар с таким артикулом уже существует', 409);
        }
        $fields = Product::FIELDS;
        $sql = 'INSERT INTO products (' . implode(', ', $fields) . ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')';
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute(array_map(static fn($field) => $product[$field] ?? null, $fields));
            $productId = (int)$this->pdo->lastInsertId();
            // Direct CRUD is synchronized only in auto mode, exactly like
            // sync_product_to_site() in the Python application.
            (new SiteCatalog($this->pdo))->syncManualProduct($productId);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return $this->find($productId);
    }

    public function update(int $id, array $data): ?array
    {
        $existing = $this->find($id);
        if ($existing === null) {
            throw new CmsException('Товар не найден', 404);
        }
        $normalized = Product::normalize($data, true);
        // find() decodes raw_json for the API; restore its database representation
        // before using the existing row as the merge source.
        $existing['raw_json'] = json_encode($existing['raw_json'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $merged = [];
        foreach (Product::FIELDS as $field) {
            $merged[$field] = array_key_exists($field, $normalized) ? $normalized[$field] : $existing[$field];
        }
        if (trim((string)$merged['sku']) === '' || trim((string)$merged['name']) === '') {
            throw new CmsException('Артикул и наименование не могут быть пустыми.');
        }
        $duplicate = $this->pdo->prepare('SELECT id FROM products WHERE sku = ? AND id <> ?');
        $duplicate->execute([$merged['sku'], $id]);
        if ($duplicate->fetch()) {
            throw new CmsException('Товар с таким артикулом уже существует', 409);
        }
        $assignments = implode(', ', array_map(static fn($field) => $field . ' = ?', Product::FIELDS));
        $values = array_map(static fn($field) => $merged[$field] ?? null, Product::FIELDS);
        $values[] = $id;
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $statement = $this->pdo->prepare('UPDATE products SET ' . $assignments . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $statement->execute($values);
            // In review mode the public snapshot changes only on publish.
            (new SiteCatalog($this->pdo))->syncManualProduct($id);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return $this->find($id);
    }

    public function delete(int $id): bool
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $statement = $this->pdo->prepare('DELETE FROM products WHERE id = ?');
            $statement->execute([$id]);
            $deleted = $statement->rowCount() > 0;
            if ($deleted) {
                (new SiteCatalog($this->pdo))->deleteSiteProduct($id);
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $deleted;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function imports(): array
    {
        $rows = $this->pdo->query('SELECT * FROM imports ORDER BY id DESC LIMIT 50')->fetchAll();
        return array_map([$this, 'serializeImport'], $rows);
    }
}
