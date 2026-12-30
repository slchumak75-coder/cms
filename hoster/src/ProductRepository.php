<?php
declare(strict_types=1);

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
        $raw = json_decode((string)($row['raw_json'] ?? '{}'), true);
        $row['raw_json'] = is_array($raw) ? $raw : [];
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
        foreach (['id', 'rows_read', 'valid_rows', 'created_count', 'updated_count', 'skipped_count'] as $field) {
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

    private function namedCounts(string $column, int $limit): array
    {
        // $column is selected only from the fixed calls above.
        $sql = "SELECT {$column} AS name, COUNT(*) AS count FROM products WHERE {$column} <> '' GROUP BY {$column} ORDER BY count DESC, {$column} ASC";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        $result = [];
        foreach ($this->pdo->query($sql)->fetchAll() as $row) {
            $result[] = ['name' => $row['name'], 'count' => (int)$row['count']];
        }
        return $result;
    }

    public function facets(): array
    {
        return [
            'categories' => $this->namedCounts('category', 0),
            'subcategories' => $this->namedCounts('subcategory', 0),
            'suppliers' => $this->namedCounts('supplier', 0),
            'brands' => $this->namedCounts('brand', 0),
        ];
    }

    public function products(array $query, bool $paginate = true): array
    {
        $clauses = [];
        $params = [];
        $search = trim((string)($query['search'] ?? ''));
        $terms = $search !== '' ? preg_split('/\s+/u', $search) : [];
        foreach ($terms ?: [] as $term) {
            $clauses[] = '(name LIKE ? OR sku LIKE ? OR brand LIKE ? OR category LIKE ? OR description LIKE ? OR characteristics LIKE ?)';
            $like = '%' . $term . '%';
            for ($i = 0; $i < 6; $i++) {
                $params[] = $like;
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
                $clauses[] = $column . ' = ?';
                $params[] = $value;
            }
        }
        $where = $clauses ? ' WHERE ' . implode(' AND ', $clauses) : '';
        $countStatement = $this->pdo->prepare('SELECT COUNT(*) FROM products' . $where);
        $countStatement->execute($params);
        $total = (int)$countStatement->fetchColumn();

        $sort = (string)($query['sort'] ?? 'updated_at_desc');
        $order = self::SORT_OPTIONS[$sort] ?? self::SORT_OPTIONS['updated_at_desc'];
        $sql = 'SELECT * FROM products' . $where . ' ORDER BY ' . $order;
        $page = 1;
        $pageSize = 25;
        $pages = 1;
        if ($paginate) {
            $page = max(1, (int)($query['page'] ?? 1));
            $pageSize = min(100, max(1, (int)($query['page_size'] ?? 25)));
            $pages = max(1, (int)ceil($total / $pageSize));
            $page = min($page, $pages);
            $offset = ($page - 1) * $pageSize;
            // Both values are validated integers, never request strings.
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
            throw new CmsException('Артикул и наименование обязательны.');
        }
        if ($this->count() >= $this->maxProducts) {
            throw new CmsException('Достигнут лимит ' . $this->maxProducts . ' товаров.', 409);
        }
        $check = $this->pdo->prepare('SELECT id FROM products WHERE sku = ?');
        $check->execute([$product['sku']]);
        if ($check->fetch()) {
            throw new CmsException('Товар с таким артикулом уже существует.', 409);
        }
        $fields = Product::FIELDS;
        $sql = 'INSERT INTO products (' . implode(', ', $fields) . ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')';
        $statement = $this->pdo->prepare($sql);
        $statement->execute(array_map(static fn($field) => $product[$field] ?? null, $fields));
        return $this->find((int)$this->pdo->lastInsertId());
    }

    public function update(int $id, array $data): ?array
    {
        $existing = $this->find($id);
        if ($existing === null) {
            throw new CmsException('Товар не найден.', 404);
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
            throw new CmsException('Товар с таким артикулом уже существует.', 409);
        }
        $assignments = implode(', ', array_map(static fn($field) => $field . ' = ?', Product::FIELDS));
        $statement = $this->pdo->prepare('UPDATE products SET ' . $assignments . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $values = array_map(static fn($field) => $merged[$field] ?? null, Product::FIELDS);
        $values[] = $id;
        $statement->execute($values);
        return $this->find($id);
    }

    /** Embedded XLSX image bytes for /api/products/<id>/image, if any. */
    public function getProductImage(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT mime_type, data FROM product_images WHERE product_id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return ['mime_type' => (string)$row['mime_type'], 'data' => (string)$row['data']];
    }

    public function delete(int $id): bool
    {
        // Best effort: old databases created before product_images existed
        // must still delete products. Fresh schemas also have ON DELETE CASCADE.
        try {
            $imageStatement = $this->pdo->prepare('DELETE FROM product_images WHERE product_id = ?');
            $imageStatement->execute([$id]);
        } catch (PDOException $error) {
            // Table not created yet — nothing to clean up.
        }
        $statement = $this->pdo->prepare('DELETE FROM products WHERE id = ?');
        $statement->execute([$id]);
        return $statement->rowCount() > 0;
    }

    public function imports(): array
    {
        $rows = $this->pdo->query('SELECT * FROM imports ORDER BY id DESC LIMIT 50')->fetchAll();
        return array_map([$this, 'serializeImport'], $rows);
    }
}
