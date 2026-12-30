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

-- Embedded XLSX images (suppliers such as Ю-Пласт put PNG files inside the
-- workbook instead of URLs). Mirrors the Python/SQLite product_images table:
-- importer.php stores the bytes here and points products.image_url at
-- /api/products/<id>/image. Re-importing this schema on an existing database
-- only adds the missing table (IF NOT EXISTS).
CREATE TABLE IF NOT EXISTS product_images (
    product_id BIGINT UNSIGNED NOT NULL,
    mime_type VARCHAR(64) NOT NULL,
    data MEDIUMBLOB NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id),
    CONSTRAINT fk_product_images_product
        FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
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
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_imports_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    `key` VARCHAR(100) NOT NULL,
    `value` TEXT NOT NULL,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (`key`, `value`) VALUES ('max_products', '5000')
ON DUPLICATE KEY UPDATE `value` = '5000';
