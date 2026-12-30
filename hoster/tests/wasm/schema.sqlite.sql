-- TEST-ONLY SQLite mirror of hoster/database/schema.sql.
-- Used by hoster/tests/wasm/run-http-sqlite.mjs (PHP WebAssembly, no MySQL server).
-- The production schema is MySQL: database/schema.sql. Keep the column lists in sync.
CREATE TABLE IF NOT EXISTS products (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    sku TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    supplier TEXT NOT NULL DEFAULT '',
    category TEXT NOT NULL DEFAULT '',
    subcategory TEXT NOT NULL DEFAULT '',
    brand TEXT NOT NULL DEFAULT '',
    country TEXT NOT NULL DEFAULT '',
    manufacturer TEXT NOT NULL DEFAULT '',
    importer TEXT NOT NULL DEFAULT '',
    description TEXT NULL,
    short_description TEXT NULL,
    characteristics TEXT NULL,
    image_url TEXT NULL,
    barcode TEXT NOT NULL DEFAULT '',
    unit TEXT NOT NULL DEFAULT 'шт.',
    min_quantity INTEGER NOT NULL DEFAULT 1,
    retail_price REAL NULL,
    wholesale_price REAL NULL,
    recommended_price REAL NULL,
    stock_state TEXT NOT NULL DEFAULT 'unknown',
    stock_note TEXT NULL,
    stock_days INTEGER NULL,
    is_new INTEGER NOT NULL DEFAULT 0,
    delivery_time TEXT NOT NULL DEFAULT '',
    delivery_cost TEXT NOT NULL DEFAULT '',
    warranty_months INTEGER NULL,
    length TEXT NOT NULL DEFAULT '',
    width TEXT NOT NULL DEFAULT '',
    height TEXT NOT NULL DEFAULT '',
    weight TEXT NOT NULL DEFAULT '',
    source_file TEXT NOT NULL DEFAULT '',
    source_row INTEGER NULL,
    raw_json TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_products_category ON products(category);
CREATE INDEX IF NOT EXISTS idx_products_subcategory ON products(subcategory);
CREATE INDEX IF NOT EXISTS idx_products_supplier ON products(supplier);
CREATE INDEX IF NOT EXISTS idx_products_brand ON products(brand);
CREATE INDEX IF NOT EXISTS idx_products_stock_state ON products(stock_state);
CREATE INDEX IF NOT EXISTS idx_products_updated_at ON products(updated_at);
CREATE TABLE IF NOT EXISTS product_images (
    product_id INTEGER PRIMARY KEY REFERENCES products(id) ON DELETE CASCADE,
    mime_type TEXT NOT NULL,
    data BLOB NOT NULL,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS imports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    filename TEXT NOT NULL,
    supplier TEXT NOT NULL DEFAULT '',
    rows_read INTEGER NOT NULL DEFAULT 0,
    valid_rows INTEGER NOT NULL DEFAULT 0,
    created_count INTEGER NOT NULL DEFAULT 0,
    updated_count INTEGER NOT NULL DEFAULT 0,
    skipped_count INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'completed',
    errors_json TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);
INSERT OR REPLACE INTO settings (key, value) VALUES ('max_products', '5000');
