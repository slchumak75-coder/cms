<?php
declare(strict_types=1);

require_once __DIR__ . '/Unicode.php';

/** Creates the additional PHP storefront tables without touching another app's DB. */
final class Schema
{
    private static ?WeakMap $ensured = null;

    public static function ensure(PDO $pdo): void
    {
        if (self::$ensured === null) {
            self::$ensured = new WeakMap();
        }
        if (isset(self::$ensured[$pdo])) {
            return;
        }
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $siteTableExisted = self::tableExists($pdo, 'site_products');
        $importLinksTableExisted = self::tableExists($pdo, 'import_products');
        if ($driver === 'sqlite') {
            self::registerSqliteFunctions($pdo);
            self::sqlite($pdo);
        } else {
            self::mysql($pdo);
        }
        self::ensureImportProductData($pdo, $driver, $importLinksTableExisted);
        self::ensureSiteColumns($pdo, $driver);
        self::ensureOrderColumns($pdo, $driver);
        self::ensureOrderItemDeliveryColumns($pdo, $driver);
        self::ensurePickupColumns($pdo, $driver);
        self::seed($pdo);
        if (!class_exists('SiteContent')) {
            require_once __DIR__ . '/SiteContent.php';
        }
        SiteContent::ensureStored($pdo);
        if (!class_exists('SiteCatalog')) {
            require_once __DIR__ . '/SiteCatalog.php';
        }
        (new SiteCatalog($pdo))->initializeSnapshot($siteTableExisted);
        self::$ensured[$pdo] = true;
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $statement = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $statement->execute([$table]);
            return (bool)$statement->fetchColumn();
        }
        $statement = $pdo->prepare('SHOW TABLES LIKE ?');
        $statement->execute([$table]);
        return (bool)$statement->fetchColumn();
    }

    /** Register the Unicode fold used by both the API and isolated tests. */
    private static function registerSqliteFunctions(PDO $pdo): void
    {
        if (!method_exists($pdo, 'sqliteCreateFunction')) {
            return;
        }
        $pdo->sqliteCreateFunction('CASEFOLD', static function ($value): string {
            return Unicode::casefold((string)($value ?? ''));
        }, 1);
    }

    private static function sqlite(PDO $pdo): void
    {
        $columns = ['id INTEGER PRIMARY KEY AUTOINCREMENT'];
        foreach (Product::FIELDS as $field) {
            if (in_array($field, Product::TEXT_FIELDS, true)) {
                $definition = in_array($field, ['sku', 'name'], true) ? 'TEXT NOT NULL' : ($field === 'unit' ? "TEXT NOT NULL DEFAULT 'шт.'" : "TEXT NOT NULL DEFAULT ''");
            } elseif ($field === 'min_quantity') {
                $definition = 'INTEGER NOT NULL DEFAULT 1';
            } elseif (in_array($field, Product::PRICE_FIELDS, true)) {
                $definition = 'REAL';
            } elseif (in_array($field, ['stock_days', 'warranty_months', 'source_row'], true)) {
                $definition = 'INTEGER';
            } elseif ($field === 'is_new') {
                $definition = 'INTEGER NOT NULL DEFAULT 0';
            } elseif ($field === 'stock_state') {
                $definition = "TEXT NOT NULL DEFAULT 'unknown'";
            } else {
                $definition = "TEXT NOT NULL DEFAULT '{}'";
            }
            $columns[] = $field . ' ' . $definition . ($field === 'sku' ? ' UNIQUE' : '');
        }
        $columns[] = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $columns[] = 'updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $pdo->exec('CREATE TABLE IF NOT EXISTS products (' . implode(', ', $columns) . ')');
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS imports (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                filename TEXT NOT NULL, supplier TEXT NOT NULL DEFAULT '',
                rows_read INTEGER NOT NULL DEFAULT 0, valid_rows INTEGER NOT NULL DEFAULT 0,
                created_count INTEGER NOT NULL DEFAULT 0, updated_count INTEGER NOT NULL DEFAULT 0,
                skipped_count INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'completed',
                errors_json TEXT NOT NULL DEFAULT '[]', products_linked INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL
        );
        // The storefront has its own snapshot. It is deliberately not a
        // foreign-key view of products: imports must not change it before the
        // administrator confirms publication.
        $siteColumns = ['id INTEGER PRIMARY KEY'];
        foreach (Product::FIELDS as $field) {
            if (in_array($field, Product::TEXT_FIELDS, true)) {
                $definition = in_array($field, ['sku', 'name'], true) ? 'TEXT NOT NULL' : ($field === 'unit' ? "TEXT NOT NULL DEFAULT 'шт.'" : "TEXT NOT NULL DEFAULT ''");
            } elseif ($field === 'min_quantity') {
                $definition = 'INTEGER NOT NULL DEFAULT 1';
            } elseif (in_array($field, Product::PRICE_FIELDS, true)) {
                $definition = 'REAL';
            } elseif (in_array($field, ['stock_days', 'warranty_months', 'source_row'], true)) {
                $definition = 'INTEGER';
            } elseif ($field === 'is_new') {
                $definition = 'INTEGER NOT NULL DEFAULT 0';
            } elseif ($field === 'stock_state') {
                $definition = "TEXT NOT NULL DEFAULT 'unknown'";
            } else {
                $definition = "TEXT NOT NULL DEFAULT '{}'";
            }
            $siteColumns[] = $field . ' ' . $definition;
        }
        $siteColumns[] = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $siteColumns[] = 'updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $siteColumns[] = 'published_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $pdo->exec('CREATE TABLE IF NOT EXISTS site_products (' . implode(', ', $siteColumns) . ')');
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS cart_sessions (
                token TEXT PRIMARY KEY,
                items_json TEXT NOT NULL DEFAULT '{}',
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL
        );
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS import_products (
                import_id INTEGER NOT NULL REFERENCES imports(id) ON DELETE CASCADE,
                product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
                PRIMARY KEY (import_id, product_id)
            )
            SQL
        );
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS product_images (
                product_id INTEGER PRIMARY KEY REFERENCES products(id) ON DELETE CASCADE,
                mime_type TEXT NOT NULL, data BLOB NOT NULL,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL
        );
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS site_product_images (
                product_id INTEGER PRIMARY KEY REFERENCES site_products(id) ON DELETE CASCADE,
                mime_type TEXT NOT NULL, data BLOB NOT NULL,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL
        );
        foreach (['category', 'subcategory', 'supplier', 'brand', 'stock_state', 'updated_at'] as $indexColumn) {
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_' . $indexColumn . ' ON products(' . $indexColumn . ')');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_site_products_' . $indexColumn . ' ON site_products(' . $indexColumn . ')');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_import_products_product ON import_products(product_id)');
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS settings (
                `key` TEXT PRIMARY KEY, value TEXT NOT NULL
            )
            SQL
        );
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS pickup_points (
                id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL, address TEXT NOT NULL, schedule TEXT NOT NULL DEFAULT '',
                phone TEXT NOT NULL DEFAULT '', phone_href TEXT NOT NULL DEFAULT '',
                map_url TEXT NOT NULL DEFAULT '', map_embed_url TEXT NOT NULL DEFAULT ''
            )
            SQL
        );
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_number TEXT NOT NULL UNIQUE, customer_name TEXT NOT NULL,
                customer_phone TEXT NOT NULL, customer_email TEXT NOT NULL DEFAULT '',
                pickup_point_id INTEGER NOT NULL REFERENCES pickup_points(id), comment TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'new', total REAL NOT NULL DEFAULT 0,
                delivery_cost REAL NULL, delivery_note TEXT NOT NULL DEFAULT '',
                order_type TEXT NOT NULL DEFAULT 'order', customer_token TEXT NOT NULL DEFAULT '',
                contact_channels TEXT NOT NULL DEFAULT '["sms"]', contact_details TEXT NOT NULL DEFAULT '{}',
                payment_method TEXT NOT NULL DEFAULT '', confirmed_at TEXT NULL,
                confirmed_pickup_point_id INTEGER NULL, confirmed_pickup_name TEXT NOT NULL DEFAULT '',
                confirmed_pickup_address TEXT NOT NULL DEFAULT '', link_sent_at TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL
        );
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS order_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
                product_id INTEGER NULL REFERENCES products(id) ON DELETE SET NULL, sku TEXT NOT NULL, name TEXT NOT NULL,
                quantity INTEGER NOT NULL, unit_price REAL NOT NULL DEFAULT 0,
                line_total REAL NOT NULL DEFAULT 0,
                delivery_cost REAL NULL, delivery_note TEXT NOT NULL DEFAULT ''
            )
            SQL
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_status ON orders(status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_created_at ON orders(created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_order_items_order ON order_items(order_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_category ON products(category)');
    }

    private static function mysql(PDO $pdo): void
    {
        $statements = [
            "CREATE TABLE IF NOT EXISTS products (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                sku VARCHAR(191) NOT NULL, name VARCHAR(512) NOT NULL,
                supplier VARCHAR(191) NOT NULL DEFAULT '', category VARCHAR(191) NOT NULL DEFAULT '',
                subcategory VARCHAR(191) NOT NULL DEFAULT '', brand VARCHAR(191) NOT NULL DEFAULT '',
                country VARCHAR(191) NOT NULL DEFAULT '', manufacturer VARCHAR(255) NOT NULL DEFAULT '',
                importer VARCHAR(255) NOT NULL DEFAULT '', description MEDIUMTEXT NULL,
                short_description MEDIUMTEXT NULL, characteristics MEDIUMTEXT NULL, image_url TEXT NULL,
                barcode VARCHAR(191) NOT NULL DEFAULT '', unit VARCHAR(50) NOT NULL DEFAULT 'шт.',
                min_quantity INT NOT NULL DEFAULT 1, retail_price DECIMAL(14,2) NULL,
                wholesale_price DECIMAL(14,2) NULL, recommended_price DECIMAL(14,2) NULL,
                stock_state VARCHAR(32) NOT NULL DEFAULT 'unknown', stock_note TEXT NULL,
                stock_days INT NULL, is_new TINYINT(1) NOT NULL DEFAULT 0,
                delivery_time VARCHAR(255) NOT NULL DEFAULT '', delivery_cost VARCHAR(255) NOT NULL DEFAULT '',
                warranty_months INT NULL, length VARCHAR(255) NOT NULL DEFAULT '',
                width VARCHAR(255) NOT NULL DEFAULT '', height VARCHAR(255) NOT NULL DEFAULT '',
                weight VARCHAR(255) NOT NULL DEFAULT '', source_file VARCHAR(255) NOT NULL DEFAULT '',
                source_row INT NULL, raw_json LONGTEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id), UNIQUE KEY uq_products_sku (sku),
                KEY idx_products_category (category), KEY idx_products_subcategory (subcategory),
                KEY idx_products_supplier (supplier), KEY idx_products_brand (brand),
                KEY idx_products_stock_state (stock_state), KEY idx_products_updated_at (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS imports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, filename VARCHAR(255) NOT NULL,
                supplier VARCHAR(191) NOT NULL DEFAULT '', rows_read INT NOT NULL DEFAULT 0,
                valid_rows INT NOT NULL DEFAULT 0, created_count INT NOT NULL DEFAULT 0,
                updated_count INT NOT NULL DEFAULT 0, skipped_count INT NOT NULL DEFAULT 0,
                status VARCHAR(40) NOT NULL DEFAULT 'completed', errors_json LONGTEXT NULL,
                products_linked TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS site_products (
                id BIGINT UNSIGNED NOT NULL,
                sku VARCHAR(191) NOT NULL, name VARCHAR(512) NOT NULL,
                supplier VARCHAR(191) NOT NULL DEFAULT '', category VARCHAR(191) NOT NULL DEFAULT '',
                subcategory VARCHAR(191) NOT NULL DEFAULT '', brand VARCHAR(191) NOT NULL DEFAULT '',
                country VARCHAR(191) NOT NULL DEFAULT '', manufacturer VARCHAR(255) NOT NULL DEFAULT '',
                importer VARCHAR(255) NOT NULL DEFAULT '', description MEDIUMTEXT NULL,
                short_description MEDIUMTEXT NULL, characteristics MEDIUMTEXT NULL, image_url TEXT NULL,
                barcode VARCHAR(191) NOT NULL DEFAULT '', unit VARCHAR(50) NOT NULL DEFAULT 'шт.',
                min_quantity INT NOT NULL DEFAULT 1, retail_price DECIMAL(14,2) NULL,
                wholesale_price DECIMAL(14,2) NULL, recommended_price DECIMAL(14,2) NULL,
                stock_state VARCHAR(32) NOT NULL DEFAULT 'unknown', stock_note TEXT NULL,
                stock_days INT NULL, is_new TINYINT(1) NOT NULL DEFAULT 0,
                delivery_time VARCHAR(255) NOT NULL DEFAULT '', delivery_cost VARCHAR(255) NOT NULL DEFAULT '',
                warranty_months INT NULL, length VARCHAR(255) NOT NULL DEFAULT '',
                width VARCHAR(255) NOT NULL DEFAULT '', height VARCHAR(255) NOT NULL DEFAULT '',
                weight VARCHAR(255) NOT NULL DEFAULT '', source_file VARCHAR(255) NOT NULL DEFAULT '',
                source_row INT NULL, raw_json LONGTEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                published_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id), KEY idx_site_products_category (category),
                KEY idx_site_products_subcategory (subcategory), KEY idx_site_products_supplier (supplier),
                KEY idx_site_products_brand (brand), KEY idx_site_products_stock_state (stock_state),
                KEY idx_site_products_updated_at (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS product_images (
                product_id BIGINT UNSIGNED NOT NULL, mime_type VARCHAR(255) NOT NULL,
                data LONGBLOB NOT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (product_id), CONSTRAINT fk_product_images_product
                FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS site_product_images (
                product_id BIGINT UNSIGNED NOT NULL, mime_type VARCHAR(255) NOT NULL,
                data LONGBLOB NOT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (product_id), CONSTRAINT fk_site_product_images_product
                FOREIGN KEY (product_id) REFERENCES site_products(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS cart_sessions (
                token CHAR(32) NOT NULL, items_json TEXT NOT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS import_products (
                import_id BIGINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (import_id, product_id), KEY idx_import_products_product (product_id),
                CONSTRAINT fk_import_products_import FOREIGN KEY (import_id) REFERENCES imports(id) ON DELETE CASCADE,
                CONSTRAINT fk_import_products_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS settings (
                `key` VARCHAR(100) NOT NULL, value TEXT NOT NULL, PRIMARY KEY (`key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS pickup_points (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, code VARCHAR(100) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL, address TEXT NOT NULL, schedule TEXT NOT NULL,
                phone VARCHAR(100) NOT NULL DEFAULT '', phone_href VARCHAR(100) NOT NULL DEFAULT '',
                map_url TEXT NULL, map_embed_url TEXT NULL, PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS orders (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_number VARCHAR(100) NOT NULL UNIQUE,
                customer_name VARCHAR(120) NOT NULL, customer_phone VARCHAR(100) NOT NULL,
                customer_email VARCHAR(255) NOT NULL DEFAULT '', pickup_point_id BIGINT UNSIGNED NOT NULL,
                comment TEXT NOT NULL, status VARCHAR(32) NOT NULL DEFAULT 'new',
                total DECIMAL(14,2) NOT NULL DEFAULT 0, delivery_cost DECIMAL(14,2) NULL,
                delivery_note TEXT NOT NULL, order_type VARCHAR(32) NOT NULL DEFAULT 'order',
                customer_token CHAR(64) NOT NULL DEFAULT '', contact_channels TEXT NOT NULL,
                contact_details TEXT NOT NULL, payment_method VARCHAR(32) NOT NULL DEFAULT '',
                confirmed_at TIMESTAMP NULL, confirmed_pickup_point_id BIGINT UNSIGNED NULL,
                confirmed_pickup_name VARCHAR(255) NOT NULL DEFAULT '',
                confirmed_pickup_address TEXT NOT NULL, link_sent_at TIMESTAMP NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id), UNIQUE KEY idx_orders_customer_token (customer_token),
                KEY idx_orders_status (status), KEY idx_orders_created_at (created_at),
                CONSTRAINT fk_orders_pickup_point FOREIGN KEY (pickup_point_id) REFERENCES pickup_points(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS order_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_id BIGINT UNSIGNED NOT NULL,
                product_id BIGINT UNSIGNED NULL, sku VARCHAR(191) NOT NULL, name VARCHAR(512) NOT NULL,
                quantity INT NOT NULL, unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
                line_total DECIMAL(14,2) NOT NULL DEFAULT 0,
                delivery_cost DECIMAL(14,2) NULL, delivery_note TEXT NOT NULL,
                PRIMARY KEY (id), KEY idx_order_items_order (order_id),
                CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
                CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
    }

    /** Migrate the order fields introduced after the first PHP release. */
    private static function ensureOrderColumns(PDO $pdo, string $driver): void
    {
        $columns = self::columns($pdo, 'orders', $driver);
        $additions = $driver === 'sqlite' ? [
            'delivery_cost' => 'REAL',
            'delivery_note' => "TEXT NOT NULL DEFAULT ''",
            'order_type' => "TEXT NOT NULL DEFAULT 'order'",
            'customer_token' => "TEXT NOT NULL DEFAULT ''",
            'contact_channels' => "TEXT NOT NULL DEFAULT '[\"sms\"]'",
            'contact_details' => "TEXT NOT NULL DEFAULT '{}'",
            'payment_method' => "TEXT NOT NULL DEFAULT ''",
            'confirmed_at' => 'TEXT NULL',
            'confirmed_pickup_point_id' => 'INTEGER NULL',
            'confirmed_pickup_name' => "TEXT NOT NULL DEFAULT ''",
            'confirmed_pickup_address' => "TEXT NOT NULL DEFAULT ''",
            'link_sent_at' => 'TEXT NULL',
        ] : [
            'delivery_cost' => 'DECIMAL(14,2) NULL',
            'delivery_note' => "TEXT NOT NULL DEFAULT ''",
            'order_type' => "VARCHAR(32) NOT NULL DEFAULT 'order'",
            'customer_token' => "CHAR(64) NOT NULL DEFAULT ''",
            'contact_channels' => 'TEXT NOT NULL',
            'contact_details' => 'TEXT NOT NULL',
            'payment_method' => "VARCHAR(32) NOT NULL DEFAULT ''",
            'confirmed_at' => 'TIMESTAMP NULL',
            'confirmed_pickup_point_id' => 'BIGINT UNSIGNED NULL',
            'confirmed_pickup_name' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'confirmed_pickup_address' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'link_sent_at' => 'TIMESTAMP NULL',
        ];
        foreach ($additions as $name => $definition) {
            if (!in_array($name, $columns, true)) {
                $pdo->exec('ALTER TABLE orders ADD COLUMN ' . $name . ' ' . $definition);
            }
        }
        $pdo->exec("UPDATE orders SET delivery_cost = 0 WHERE order_type = 'order' AND delivery_cost IS NULL");
        $emptyTokens = $pdo->query("SELECT id FROM orders WHERE customer_token = ''")->fetchAll();
        $tokenUpdate = $pdo->prepare('UPDATE orders SET customer_token = ? WHERE id = ?');
        foreach ($emptyTokens as $order) {
            $tokenUpdate->execute([bin2hex(random_bytes(32)), (int)$order['id']]);
        }
        if ($driver === 'sqlite') {
            $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_orders_customer_token ON orders(customer_token)');
            return;
        }
        $hasUniqueToken = false;
        foreach ($pdo->query('SHOW INDEX FROM orders')->fetchAll() as $index) {
            if ((string)$index['Column_name'] === 'customer_token' && (string)$index['Non_unique'] === '0') {
                $hasUniqueToken = true;
                break;
            }
        }
        if (!$hasUniqueToken) {
            $pdo->exec('ALTER TABLE orders ADD UNIQUE KEY idx_orders_customer_token (customer_token)');
        }
    }

    /** Add pickup contact/map fields without rewriting intentional blank edits. */
    private static function ensurePickupColumns(PDO $pdo, string $driver): void
    {
        $columns = self::columns($pdo, 'pickup_points', $driver);
        $additions = $driver === 'sqlite' ? [
            'phone' => "TEXT NOT NULL DEFAULT ''",
            'phone_href' => "TEXT NOT NULL DEFAULT ''",
            'map_url' => "TEXT NOT NULL DEFAULT ''",
            'map_embed_url' => "TEXT NOT NULL DEFAULT ''",
        ] : [
            'phone' => "VARCHAR(100) NOT NULL DEFAULT ''",
            'phone_href' => "VARCHAR(100) NOT NULL DEFAULT ''",
            'map_url' => 'TEXT NULL',
            'map_embed_url' => 'TEXT NULL',
        ];
        $added = false;
        foreach ($additions as $name => $definition) {
            if (!in_array($name, $columns, true)) {
                $pdo->exec('ALTER TABLE pickup_points ADD COLUMN ' . $name . ' ' . $definition);
                $added = true;
            }
        }
        if (!$added) {
            return;
        }
        $update = $pdo->prepare(
            'UPDATE pickup_points SET phone = CASE WHEN phone = ? THEN ? ELSE phone END, ' .
            'phone_href = CASE WHEN phone_href = ? THEN ? ELSE phone_href END, ' .
            'map_url = CASE WHEN map_url = ? THEN ? ELSE map_url END, ' .
            'map_embed_url = CASE WHEN map_embed_url = ? THEN ? ELSE map_embed_url END WHERE code = ?'
        );
        foreach (self::pickupDefaults() as $point) {
            $update->execute([
                '', $point['phone'], '', $point['phone_href'], '', $point['map_url'],
                '', $point['map_embed_url'], $point['code'],
            ]);
        }
    }

    /**
     * Add the delivery snapshot to each order line and preserve old totals.
     *
     * Before per-line delivery was introduced, an order had one delivery_cost.
     * On upgrade that value is kept on the first line and the other lines are
     * free. This is only a compatibility backfill: new orders always store an
     * independent delivery_cost for every line, and managers can change each
     * line separately afterwards.
     */
    private static function ensureOrderItemDeliveryColumns(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $columns = [];
            foreach ($pdo->query('PRAGMA table_info(order_items)')->fetchAll() as $column) {
                $columns[] = $column['name'];
            }
            $costAdded = false;
            if (!in_array('delivery_cost', $columns, true)) {
                $pdo->exec('ALTER TABLE order_items ADD COLUMN delivery_cost REAL NULL');
                $costAdded = true;
            }
            if (!in_array('delivery_note', $columns, true)) {
                $pdo->exec("ALTER TABLE order_items ADD COLUMN delivery_note TEXT NOT NULL DEFAULT ''");
            }
        } else {
            $columns = [];
            foreach ($pdo->query('SHOW COLUMNS FROM order_items')->fetchAll() as $column) {
                $columns[] = $column['Field'];
            }
            $costAdded = false;
            if (!in_array('delivery_cost', $columns, true)) {
                $pdo->exec('ALTER TABLE order_items ADD COLUMN delivery_cost DECIMAL(14,2) NULL AFTER line_total');
                $costAdded = true;
            }
            if (!in_array('delivery_note', $columns, true)) {
                $pdo->exec('ALTER TABLE order_items ADD COLUMN delivery_note TEXT NOT NULL AFTER delivery_cost');
            }
        }
        // Python backfills only when delivery_cost itself is new.  Adding a
        // missing note column to an already migrated order must not erase its
        // independently edited line amounts.
        if (!$costAdded) {
            return;
        }

        $orders = $pdo->query('SELECT id, delivery_cost, delivery_note, order_type FROM orders')->fetchAll();
        $itemQuery = $pdo->prepare('SELECT id FROM order_items WHERE order_id = ? ORDER BY id');
        $update = $pdo->prepare('UPDATE order_items SET delivery_cost = ?, delivery_note = ? WHERE id = ?');
        foreach ($orders as $order) {
            $itemQuery->execute([$order['id']]);
            $items = $itemQuery->fetchAll();
            foreach ($items as $index => $item) {
                // Null means that the manager still has to approve this line.
                $legacyCost = $order['delivery_cost'];
                if ($legacyCost === null && $order['order_type'] === 'order') {
                    $legacyCost = 0.0;
                }
                $cost = $index === 0 ? $legacyCost : 0.0;
                $note = $index === 0 ? (string)($order['delivery_note'] ?? '') : '';
                $update->execute([$cost === null ? null : (float)$cost, $note, $item['id']]);
            }
        }
    }

    private static function columns(PDO $pdo, string $table, string $driver): array
    {
        if ($driver === 'sqlite') {
            return array_map(
                static fn(array $column): string => (string)$column['name'],
                $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll()
            );
        }
        return array_map(
            static fn(array $column): string => (string)$column['Field'],
            $pdo->query('SHOW COLUMNS FROM ' . $table)->fetchAll()
        );
    }

    /** Add Python's explicit import membership flag and safe legacy backfill. */
    private static function ensureImportProductData(PDO $pdo, string $driver, bool $importLinksTableExisted): void
    {
        $importColumns = self::columns($pdo, 'imports', $driver);
        if (!in_array('products_linked', $importColumns, true)) {
            $definition = $driver === 'sqlite'
                ? 'INTEGER NOT NULL DEFAULT 0'
                : 'TINYINT(1) NOT NULL DEFAULT 0';
            $pdo->exec('ALTER TABLE imports ADD COLUMN products_linked ' . $definition);
        }
        // Python backfills only when the membership table itself is new.  An
        // existing table is authoritative, even if its flag column was just
        // added; this avoids inventing membership from a repeated filename.
        if ($importLinksTableExisted) {
            return;
        }

        $ignore = $driver === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $insertLink = $pdo->prepare($ignore . ' INTO import_products (import_id, product_id) VALUES (?, ?)');
        $imports = $pdo->query('SELECT * FROM imports ORDER BY id')->fetchAll();
        $productQuery = $pdo->prepare('SELECT * FROM products WHERE source_file = ?');
        $countQuery = $pdo->prepare('SELECT COUNT(*) FROM import_products WHERE import_id = ?');
        $update = $pdo->prepare('UPDATE imports SET products_linked = 1 WHERE id = ?');
        foreach ($imports as $import) {
            $filename = (string)$import['filename'];
            $duplicate = $pdo->prepare('SELECT COUNT(*) FROM imports WHERE filename = ?');
            $duplicate->execute([$filename]);
            $uniqueFilename = (int)$duplicate->fetchColumn() === 1;
            if ($uniqueFilename) {
                $productQuery->execute([$filename]);
                foreach ($productQuery->fetchAll() as $product) {
                    $insertLink->execute([(int)$import['id'], (int)$product['id']]);
                }
            }
            $countQuery->execute([(int)$import['id']]);
            $linkedCount = (int)$countQuery->fetchColumn();
            if ((int)$import['valid_rows'] === 0 || ($uniqueFilename && $linkedCount === (int)$import['valid_rows'])) {
                $update->execute([(int)$import['id']]);
            }
        }
    }

    /** Add the snapshot timestamp introduced by the Python schema. */
    private static function ensureSiteColumns(PDO $pdo, string $driver): void
    {
        if (!in_array('published_at', self::columns($pdo, 'site_products', $driver), true)) {
            $definition = $driver === 'sqlite' ? 'TEXT NULL' : 'TIMESTAMP NULL';
            $pdo->exec('ALTER TABLE site_products ADD COLUMN published_at ' . $definition);
            $pdo->exec('UPDATE site_products SET published_at = CURRENT_TIMESTAMP WHERE published_at IS NULL');
        }
    }

    private static function pickupDefaults(): array
    {
        return [
            ['code' => 'mir', 'name' => 'Мир', 'address' => 'Гродненская область, г. п. Мир, ул. Красноармейская, 36а', 'schedule' => 'Ежедневно: 08:30–18:30', 'phone' => '+375 15 963-63-85', 'phone_href' => '+37515963385', 'map_url' => 'https://yandex.by/maps/org/stroitelny_magazin/107359312058/', 'map_embed_url' => 'https://yandex.by/map-widget/v1/org/stroitelny_magazin/107359312058/?ll=26.454361%2C53.456744&z=16'],
            ['code' => 'korelichi', 'name' => 'Кореличи', 'address' => 'Гродненская область, г. п. Кореличи, ул. Школьная, 20', 'schedule' => 'Ежедневно: 08:30–18:30', 'phone' => '+375 15 967-10-57', 'phone_href' => '+37515967105', 'map_url' => 'https://yandex.by/maps/org/stroymarket/188974079429/', 'map_embed_url' => 'https://yandex.by/map-widget/v1/org/stroymarket/188974079429/?ll=26.146320%2C53.573627&z=16'],
        ];
    }

    private static function seed(PDO $pdo): void
    {
        // Schema::ensure() runs on every PHP request.  Do not execute an
        // ignored INSERT for an existing default: SQLite consumes an
        // AUTOINCREMENT value even when INSERT OR IGNORE ignores the row.
        // Check first, while retaining INSERT IGNORE as a race-safe fallback.
        $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $insert = $pdo->prepare($ignore . ' INTO pickup_points (code, name, address, schedule, phone, phone_href, map_url, map_embed_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $exists = $pdo->prepare('SELECT 1 FROM pickup_points WHERE code = ?');
        foreach (self::pickupDefaults() as $point) {
            $exists->execute([$point['code']]);
            if ($exists->fetchColumn()) {
                continue;
            }
            $insert->execute(array_values($point));
        }
        $setting = $pdo->prepare('SELECT value FROM settings WHERE `key` = ?');
        $setting->execute(['max_products']);
        if (!$setting->fetch()) {
            $pdo->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?)')->execute(['max_products', '5000']);
        }
    }
}
