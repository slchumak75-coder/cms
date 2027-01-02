-- Hoster.by Lite: MySQL 5.7+ / 8.0+ compatible schema.
-- Create and select a database in the hosting panel before importing this file.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sku VARCHAR(191) NOT NULL,
    name VARCHAR(512) NOT NULL,
    supplier VARCHAR(191) NOT NULL DEFAULT '',
    category VARCHAR(191) NOT NULL DEFAULT '',
    subcategory VARCHAR(191) NOT NULL DEFAULT '',
    brand VARCHAR(191) NOT NULL DEFAULT '',
    country VARCHAR(191) NOT NULL DEFAULT '',
    manufacturer VARCHAR(255) NOT NULL DEFAULT '',
    importer VARCHAR(255) NOT NULL DEFAULT '',
    description MEDIUMTEXT NULL,
    short_description MEDIUMTEXT NULL,
    characteristics MEDIUMTEXT NULL,
    image_url TEXT NULL,
    barcode VARCHAR(191) NOT NULL DEFAULT '',
    unit VARCHAR(50) NOT NULL DEFAULT 'шт.',
    min_quantity INT NOT NULL DEFAULT 1,
    retail_price DECIMAL(14,2) NULL,
    wholesale_price DECIMAL(14,2) NULL,
    recommended_price DECIMAL(14,2) NULL,
    stock_state VARCHAR(32) NOT NULL DEFAULT 'unknown',
    stock_note TEXT NULL,
    stock_days INT NULL,
    is_new TINYINT(1) NOT NULL DEFAULT 0,
    delivery_time VARCHAR(255) NOT NULL DEFAULT '',
    delivery_cost VARCHAR(255) NOT NULL DEFAULT '',
    warranty_months INT NULL,
    length VARCHAR(255) NOT NULL DEFAULT '',
    width VARCHAR(255) NOT NULL DEFAULT '',
    height VARCHAR(255) NOT NULL DEFAULT '',
    weight VARCHAR(255) NOT NULL DEFAULT '',
    source_file VARCHAR(255) NOT NULL DEFAULT '',
    source_row INT NULL,
    raw_json LONGTEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_sku (sku),
    KEY idx_products_category (category),
    KEY idx_products_subcategory (subcategory),
    KEY idx_products_supplier (supplier),
    KEY idx_products_brand (brand),
    KEY idx_products_stock_state (stock_state),
    KEY idx_products_updated_at (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS imports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    filename VARCHAR(255) NOT NULL,
    supplier VARCHAR(191) NOT NULL DEFAULT '',
    rows_read INT NOT NULL DEFAULT 0,
    valid_rows INT NOT NULL DEFAULT 0,
    created_count INT NOT NULL DEFAULT 0,
    updated_count INT NOT NULL DEFAULT 0,
    skipped_count INT NOT NULL DEFAULT 0,
    status VARCHAR(40) NOT NULL DEFAULT 'completed',
    errors_json LONGTEXT NULL,
    products_linked TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_imports_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public storefront snapshot. The working catalog remains in products.
CREATE TABLE IF NOT EXISTS site_products (
    id BIGINT UNSIGNED NOT NULL,
    sku VARCHAR(191) NOT NULL,
    name VARCHAR(512) NOT NULL,
    supplier VARCHAR(191) NOT NULL DEFAULT '',
    category VARCHAR(191) NOT NULL DEFAULT '',
    subcategory VARCHAR(191) NOT NULL DEFAULT '',
    brand VARCHAR(191) NOT NULL DEFAULT '',
    country VARCHAR(191) NOT NULL DEFAULT '',
    manufacturer VARCHAR(255) NOT NULL DEFAULT '',
    importer VARCHAR(255) NOT NULL DEFAULT '',
    description MEDIUMTEXT NULL,
    short_description MEDIUMTEXT NULL,
    characteristics MEDIUMTEXT NULL,
    image_url TEXT NULL,
    barcode VARCHAR(191) NOT NULL DEFAULT '',
    unit VARCHAR(50) NOT NULL DEFAULT 'шт.',
    min_quantity INT NOT NULL DEFAULT 1,
    retail_price DECIMAL(14,2) NULL,
    wholesale_price DECIMAL(14,2) NULL,
    recommended_price DECIMAL(14,2) NULL,
    stock_state VARCHAR(32) NOT NULL DEFAULT 'unknown',
    stock_note TEXT NULL,
    stock_days INT NULL,
    is_new TINYINT(1) NOT NULL DEFAULT 0,
    delivery_time VARCHAR(255) NOT NULL DEFAULT '',
    delivery_cost VARCHAR(255) NOT NULL DEFAULT '',
    warranty_months INT NULL,
    length VARCHAR(255) NOT NULL DEFAULT '',
    width VARCHAR(255) NOT NULL DEFAULT '',
    height VARCHAR(255) NOT NULL DEFAULT '',
    weight VARCHAR(255) NOT NULL DEFAULT '',
    source_file VARCHAR(255) NOT NULL DEFAULT '',
    source_row INT NULL,
    raw_json LONGTEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    published_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_site_products_category (category),
    KEY idx_site_products_subcategory (subcategory),
    KEY idx_site_products_supplier (supplier),
    KEY idx_site_products_brand (brand),
    KEY idx_site_products_stock_state (stock_state),
    KEY idx_site_products_updated_at (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_images (
    product_id BIGINT UNSIGNED NOT NULL,
    mime_type VARCHAR(255) NOT NULL,
    data LONGBLOB NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id),
    CONSTRAINT fk_product_images_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_product_images (
    product_id BIGINT UNSIGNED NOT NULL,
    mime_type VARCHAR(255) NOT NULL,
    data LONGBLOB NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id),
    CONSTRAINT fk_site_product_images_product FOREIGN KEY (product_id) REFERENCES site_products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cookie-independent storefront cart tokens.
CREATE TABLE IF NOT EXISTS cart_sessions (
    token CHAR(32) NOT NULL,
    items_json TEXT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-import membership and the exact remove/upsert plan.
CREATE TABLE IF NOT EXISTS import_products (
    import_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (import_id, product_id),
    KEY idx_import_products_product (product_id),
    CONSTRAINT fk_import_products_import FOREIGN KEY (import_id) REFERENCES imports(id) ON DELETE CASCADE,
    CONSTRAINT fk_import_products_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    `key` VARCHAR(100) NOT NULL,
    `value` TEXT NOT NULL,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (`key`, `value`) VALUES ('max_products', '5000')
ON DUPLICATE KEY UPDATE `value` = '5000';

-- Full PHP storefront: pickup points and orders are separate from the catalog.
CREATE TABLE IF NOT EXISTS pickup_points (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(100) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    address TEXT NOT NULL,
    schedule TEXT NOT NULL,
    phone VARCHAR(100) NOT NULL DEFAULT '',
    phone_href VARCHAR(100) NOT NULL DEFAULT '',
    map_url TEXT NULL,
    map_embed_url TEXT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_number VARCHAR(100) NOT NULL UNIQUE,
    customer_name VARCHAR(120) NOT NULL,
    customer_phone VARCHAR(100) NOT NULL,
    customer_email VARCHAR(255) NOT NULL DEFAULT '',
    pickup_point_id BIGINT UNSIGNED NOT NULL,
    comment TEXT NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'new',
    total DECIMAL(14,2) NOT NULL DEFAULT 0,
    delivery_cost DECIMAL(14,2) NULL,
    delivery_note TEXT NOT NULL,
    order_type VARCHAR(32) NOT NULL DEFAULT 'order',
    customer_token CHAR(64) NOT NULL DEFAULT '',
    contact_channels TEXT NOT NULL,
    contact_details TEXT NOT NULL,
    payment_method VARCHAR(32) NOT NULL DEFAULT '',
    confirmed_at TIMESTAMP NULL,
    confirmed_pickup_point_id BIGINT UNSIGNED NULL,
    confirmed_pickup_name VARCHAR(255) NOT NULL DEFAULT '',
    confirmed_pickup_address TEXT NULL,
    link_sent_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY idx_orders_customer_token (customer_token),
    KEY idx_orders_status (status),
    KEY idx_orders_created_at (created_at),
    CONSTRAINT fk_orders_pickup_point FOREIGN KEY (pickup_point_id) REFERENCES pickup_points(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NULL,
    sku VARCHAR(191) NOT NULL,
    name VARCHAR(512) NOT NULL,
    quantity INT NOT NULL,
    unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
    line_total DECIMAL(14,2) NOT NULL DEFAULT 0,
    delivery_cost DECIMAL(14,2) NULL,
    delivery_note TEXT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_order_items_order (order_id),
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
