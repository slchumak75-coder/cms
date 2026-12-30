<?php
declare(strict_types=1);

/** Creates the additional PHP storefront tables without touching another app's DB. */
final class Schema
{
    private static array $ensured = [];

    public static function ensure(PDO $pdo): void
    {
        $key = spl_object_hash($pdo);
        if (isset(self::$ensured[$key])) {
            return;
        }
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            self::sqlite($pdo);
        } else {
            self::mysql($pdo);
        }
        self::seed($pdo);
        self::$ensured[$key] = true;
    }

    private static function sqlite(PDO $pdo): void
    {
        $columns = ['id INTEGER PRIMARY KEY AUTOINCREMENT'];
        foreach (Product::FIELDS as $field) {
            $columns[] = $field . ' TEXT' . ($field === 'sku' ? ' UNIQUE' : '');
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
                errors_json TEXT NOT NULL DEFAULT '[]', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL
        );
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
                pickup_point_id INTEGER NOT NULL, comment TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'new', total REAL NOT NULL DEFAULT 0,
                delivery_cost REAL NULL, delivery_note TEXT NOT NULL DEFAULT '',
                order_type TEXT NOT NULL DEFAULT 'order', customer_token TEXT NOT NULL DEFAULT '' UNIQUE,
                contact_channels TEXT NOT NULL DEFAULT '[]', contact_details TEXT NOT NULL DEFAULT '{}',
                payment_method TEXT NOT NULL DEFAULT 'store', confirmed_at TEXT NULL,
                confirmed_pickup_point_id INTEGER NULL, confirmed_pickup_name TEXT NOT NULL DEFAULT '',
                confirmed_pickup_address TEXT NOT NULL DEFAULT '', link_sent_at TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL
        );
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS order_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL,
                product_id INTEGER NULL, sku TEXT NOT NULL, name TEXT NOT NULL,
                quantity INTEGER NOT NULL, unit_price REAL NOT NULL DEFAULT 0,
                line_total REAL NOT NULL DEFAULT 0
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
                KEY idx_products_category (category), KEY idx_products_stock_state (stock_state)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS imports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, filename VARCHAR(255) NOT NULL,
                supplier VARCHAR(191) NOT NULL DEFAULT '', rows_read INT NOT NULL DEFAULT 0,
                valid_rows INT NOT NULL DEFAULT 0, created_count INT NOT NULL DEFAULT 0,
                updated_count INT NOT NULL DEFAULT 0, skipped_count INT NOT NULL DEFAULT 0,
                status VARCHAR(40) NOT NULL DEFAULT 'completed', errors_json LONGTEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id)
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
                customer_token CHAR(64) NOT NULL UNIQUE, contact_channels TEXT NOT NULL,
                contact_details TEXT NOT NULL, payment_method VARCHAR(32) NOT NULL DEFAULT 'store',
                confirmed_at TIMESTAMP NULL, confirmed_pickup_point_id BIGINT UNSIGNED NULL,
                confirmed_pickup_name VARCHAR(255) NOT NULL DEFAULT '',
                confirmed_pickup_address TEXT NOT NULL, link_sent_at TIMESTAMP NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id), KEY idx_orders_status (status), KEY idx_orders_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS order_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, order_id BIGINT UNSIGNED NOT NULL,
                product_id BIGINT UNSIGNED NULL, sku VARCHAR(191) NOT NULL, name VARCHAR(512) NOT NULL,
                quantity INT NOT NULL, unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
                line_total DECIMAL(14,2) NOT NULL DEFAULT 0, PRIMARY KEY (id),
                KEY idx_order_items_order (order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
    }

    private static function seed(PDO $pdo): void
    {
        $points = [
            ['mir', 'Мир', 'Гродненская область, г. п. Мир, ул. Красноармейская, 36а', 'Ежедневно: 08:30–18:30', '+375 15 963-63-85', '+37515963385', 'https://yandex.by/maps/org/stroitelny_magazin/107359312058/', ''],
            ['korelichi', 'Кореличи', 'Гродненская область, г. п. Кореличи, ул. Школьная, 20', 'Ежедневно: 08:30–18:30', '+375 15 967-10-57', '+37515967105', 'https://yandex.by/maps/org/stroymarket/188974079429/', ''],
        ];
        $find = $pdo->prepare('SELECT id FROM pickup_points WHERE code = ?');
        $insert = $pdo->prepare('INSERT INTO pickup_points (code, name, address, schedule, phone, phone_href, map_url, map_embed_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($points as $point) {
            $find->execute([$point[0]]);
            if (!$find->fetch()) {
                $insert->execute($point);
            }
        }
        $setting = $pdo->prepare('SELECT value FROM settings WHERE `key` = ?');
        $setting->execute(['max_products']);
        if (!$setting->fetch()) {
            $pdo->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?)')->execute(['max_products', '5000']);
        }
    }
}
