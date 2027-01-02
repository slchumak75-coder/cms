"""SQLite persistence for the catalog CMS.

The database is deliberately local and file-based: it is easy to back up and
works without an external database server.  All customer data lives in data/,
which is ignored by git.
"""
from __future__ import annotations

import secrets
import sqlite3
from pathlib import Path
from typing import Any

from flask import current_app, g


SCHEMA = """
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
    description TEXT NOT NULL DEFAULT '',
    short_description TEXT NOT NULL DEFAULT '',
    characteristics TEXT NOT NULL DEFAULT '',
    image_url TEXT NOT NULL DEFAULT '',
    barcode TEXT NOT NULL DEFAULT '',
    unit TEXT NOT NULL DEFAULT 'шт.',
    min_quantity INTEGER NOT NULL DEFAULT 1,
    retail_price REAL,
    wholesale_price REAL,
    recommended_price REAL,
    stock_state TEXT NOT NULL DEFAULT 'unknown',
    stock_note TEXT NOT NULL DEFAULT '',
    stock_days INTEGER,
    is_new INTEGER NOT NULL DEFAULT 0,
    delivery_time TEXT NOT NULL DEFAULT '',
    delivery_cost TEXT NOT NULL DEFAULT '',
    warranty_months INTEGER,
    length TEXT NOT NULL DEFAULT '',
    width TEXT NOT NULL DEFAULT '',
    height TEXT NOT NULL DEFAULT '',
    weight TEXT NOT NULL DEFAULT '',
    source_file TEXT NOT NULL DEFAULT '',
    source_row INTEGER,
    raw_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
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
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Public storefront snapshot.  It intentionally has no foreign key to
-- products: clearing the site must never delete the CMS catalog or orders.
-- ids are copied from products so existing storefront URLs remain stable.
CREATE TABLE IF NOT EXISTS site_products (
    id INTEGER PRIMARY KEY,
    sku TEXT NOT NULL,
    name TEXT NOT NULL,
    supplier TEXT NOT NULL DEFAULT '',
    category TEXT NOT NULL DEFAULT '',
    subcategory TEXT NOT NULL DEFAULT '',
    brand TEXT NOT NULL DEFAULT '',
    country TEXT NOT NULL DEFAULT '',
    manufacturer TEXT NOT NULL DEFAULT '',
    importer TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    short_description TEXT NOT NULL DEFAULT '',
    characteristics TEXT NOT NULL DEFAULT '',
    image_url TEXT NOT NULL DEFAULT '',
    barcode TEXT NOT NULL DEFAULT '',
    unit TEXT NOT NULL DEFAULT 'шт.',
    min_quantity INTEGER NOT NULL DEFAULT 1,
    retail_price REAL,
    wholesale_price REAL,
    recommended_price REAL,
    stock_state TEXT NOT NULL DEFAULT 'unknown',
    stock_note TEXT NOT NULL DEFAULT '',
    stock_days INTEGER,
    is_new INTEGER NOT NULL DEFAULT 0,
    delivery_time TEXT NOT NULL DEFAULT '',
    delivery_cost TEXT NOT NULL DEFAULT '',
    warranty_months INTEGER,
    length TEXT NOT NULL DEFAULT '',
    width TEXT NOT NULL DEFAULT '',
    height TEXT NOT NULL DEFAULT '',
    weight TEXT NOT NULL DEFAULT '',
    source_file TEXT NOT NULL DEFAULT '',
    source_row INTEGER,
    raw_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    published_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_site_products_category ON site_products(category);
CREATE INDEX IF NOT EXISTS idx_site_products_subcategory ON site_products(subcategory);
CREATE INDEX IF NOT EXISTS idx_site_products_supplier ON site_products(supplier);
CREATE INDEX IF NOT EXISTS idx_site_products_brand ON site_products(brand);
CREATE INDEX IF NOT EXISTS idx_site_products_stock_state ON site_products(stock_state);
CREATE INDEX IF NOT EXISTS idx_site_products_updated_at ON site_products(updated_at);

-- Images belong to the published snapshot as well.  Otherwise an XLSX import
-- could replace a CMS blob immediately while an old site card still points to
-- the same /api/products/<id>/image URL.
CREATE TABLE IF NOT EXISTS site_product_images (
    product_id INTEGER PRIMARY KEY REFERENCES site_products(id) ON DELETE CASCADE,
    mime_type TEXT NOT NULL,
    data BLOB NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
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
    errors_json TEXT NOT NULL DEFAULT '[]',
    -- 1 means import_products is authoritative, including for an empty import.
    -- Legacy rows remain 0 until they can be linked without guessing from a
    -- non-unique filename.
    products_linked INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Exact membership of each workbook in the CMS catalog.  A product can belong
-- to several imports, while a publish operation selects only one workbook.
CREATE TABLE IF NOT EXISTS import_products (
    import_id INTEGER NOT NULL REFERENCES imports(id) ON DELETE CASCADE,
    product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    PRIMARY KEY (import_id, product_id)
);

CREATE INDEX IF NOT EXISTS idx_import_products_product ON import_products(product_id);

CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS pickup_points (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    address TEXT NOT NULL,
    schedule TEXT NOT NULL DEFAULT '',
    phone TEXT NOT NULL DEFAULT '',
    phone_href TEXT NOT NULL DEFAULT '',
    map_url TEXT NOT NULL DEFAULT '',
    map_embed_url TEXT NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_number TEXT NOT NULL UNIQUE,
    customer_name TEXT NOT NULL,
    customer_phone TEXT NOT NULL,
    customer_email TEXT NOT NULL DEFAULT '',
    pickup_point_id INTEGER NOT NULL REFERENCES pickup_points(id),
    comment TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'new',
    total REAL NOT NULL DEFAULT 0,
    delivery_cost REAL,
    delivery_note TEXT NOT NULL DEFAULT '',
    order_type TEXT NOT NULL DEFAULT 'order',
    customer_token TEXT NOT NULL DEFAULT '',
    contact_channels TEXT NOT NULL DEFAULT '["sms"]',
    contact_details TEXT NOT NULL DEFAULT '{}',
    payment_method TEXT NOT NULL DEFAULT '',
    confirmed_at TEXT NULL,
    confirmed_pickup_point_id INTEGER NULL,
    confirmed_pickup_name TEXT NOT NULL DEFAULT '',
    confirmed_pickup_address TEXT NOT NULL DEFAULT '',
    link_sent_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS order_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    product_id INTEGER REFERENCES products(id) ON DELETE SET NULL,
    sku TEXT NOT NULL,
    name TEXT NOT NULL,
    quantity INTEGER NOT NULL,
    unit_price REAL NOT NULL DEFAULT 0,
    line_total REAL NOT NULL DEFAULT 0,
    delivery_cost REAL,
    delivery_note TEXT NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS cart_sessions (
    token TEXT PRIMARY KEY,
    items_json TEXT NOT NULL DEFAULT '{}',
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_orders_created_at ON orders(created_at);
CREATE INDEX IF NOT EXISTS idx_orders_status ON orders(status);
CREATE INDEX IF NOT EXISTS idx_order_items_order ON order_items(order_id);
"""


def get_db() -> sqlite3.Connection:
    """Return one connection per Flask request/application context."""
    if "db" not in g:
        database = Path(current_app.config["DATABASE"])
        database.parent.mkdir(parents=True, exist_ok=True)
        connection = sqlite3.connect(database, timeout=30)
        connection.row_factory = sqlite3.Row
        connection.execute("PRAGMA foreign_keys = ON")
        connection.execute("PRAGMA journal_mode = WAL")
        # SQLite's built-in lower()/LIKE only folds ASCII.  CASEFOLD makes
        # searching Cyrillic product names and brands behave as users expect.
        connection.create_function(
            "CASEFOLD", 1, lambda value: str(value or "").casefold(), deterministic=True
        )
        g.db = connection
    return g.db


def close_db(_error: BaseException | None = None) -> None:
    connection = g.pop("db", None)
    if connection is not None:
        connection.close()


def _ensure_order_columns(db: sqlite3.Connection) -> None:
    """Add delivery/preorder fields to databases created by older versions."""
    columns = {row[1] for row in db.execute("PRAGMA table_info(orders)")}
    additions = {
        "delivery_cost": "REAL",
        "delivery_note": "TEXT NOT NULL DEFAULT ''",
        "order_type": "TEXT NOT NULL DEFAULT 'order'",
        "customer_token": "TEXT NOT NULL DEFAULT ''",
        "contact_channels": "TEXT NOT NULL DEFAULT '[\"sms\"]'",
        "contact_details": "TEXT NOT NULL DEFAULT '{}'",
        "payment_method": "TEXT NOT NULL DEFAULT ''",
        "confirmed_at": "TEXT NULL",
        "confirmed_pickup_point_id": "INTEGER NULL",
        "confirmed_pickup_name": "TEXT NOT NULL DEFAULT ''",
        "confirmed_pickup_address": "TEXT NOT NULL DEFAULT ''",
        "link_sent_at": "TEXT NULL",
    }
    for column, definition in additions.items():
        if column not in columns:
            db.execute(f"ALTER TABLE orders ADD COLUMN {column} {definition}")
    # Existing orders were placed before delivery approval was introduced.
    db.execute(
        "UPDATE orders SET delivery_cost = 0 "
        "WHERE order_type = 'order' AND delivery_cost IS NULL"
    )
    for row in db.execute("SELECT id FROM orders WHERE customer_token = ''").fetchall():
        db.execute(
            "UPDATE orders SET customer_token = ? WHERE id = ?",
            (secrets.token_hex(32), row["id"]),
        )
    db.execute(
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_orders_customer_token "
        "ON orders(customer_token)"
    )
    _ensure_order_item_delivery_columns(db)


def _ensure_order_item_delivery_columns(db: sqlite3.Connection) -> None:
    """Add line delivery snapshots without changing later manager edits.

    Older orders had only one amount on the order.  Keep that amount on the
    first line and make the remaining lines free, so their old total remains
    unchanged while the admin can show delivery for every position.
    """
    columns = {row[1] for row in db.execute("PRAGMA table_info(order_items)")}
    cost_added = "delivery_cost" not in columns
    note_added = "delivery_note" not in columns
    if cost_added:
        db.execute("ALTER TABLE order_items ADD COLUMN delivery_cost REAL")
    if note_added:
        db.execute(
            "ALTER TABLE order_items ADD COLUMN delivery_note TEXT NOT NULL DEFAULT ''"
        )
    if not cost_added:
        return

    order_rows = db.execute(
        "SELECT id, delivery_cost, delivery_note, order_type FROM orders ORDER BY id"
    ).fetchall()
    for order in order_rows:
        item_rows = db.execute(
            "SELECT id FROM order_items WHERE order_id = ? ORDER BY id", (order["id"],)
        ).fetchall()
        legacy_amount = order["delivery_cost"]
        if legacy_amount is None and order["order_type"] == "order":
            legacy_amount = 0.0
        legacy_note = str(order["delivery_note"] or "")
        for index, item in enumerate(item_rows):
            amount = legacy_amount if index == 0 else 0.0
            note = legacy_note if index == 0 else ""
            db.execute(
                "UPDATE order_items SET delivery_cost = ?, delivery_note = ? WHERE id = ?",
                (amount, note, item["id"]),
            )


def _ensure_pickup_columns(db: sqlite3.Connection) -> None:
    """Migrate pickup contact/map fields without changing existing orders."""
    from site_content import DEFAULT_PICKUP_POINTS

    columns = {row[1] for row in db.execute("PRAGMA table_info(pickup_points)")}
    additions = {
        "phone": "TEXT NOT NULL DEFAULT ''",
        "phone_href": "TEXT NOT NULL DEFAULT ''",
        "map_url": "TEXT NOT NULL DEFAULT ''",
        "map_embed_url": "TEXT NOT NULL DEFAULT ''",
    }
    added = False
    for column, definition in additions.items():
        if column not in columns:
            db.execute(f"ALTER TABLE pickup_points ADD COLUMN {column} {definition}")
            added = True
    if added:
        # Only fill values introduced by this migration.  A deliberately blank
        # value on a later database must stay blank after a restart.
        for point in DEFAULT_PICKUP_POINTS:
            db.execute(
                """UPDATE pickup_points SET
                   phone = CASE WHEN phone = '' THEN ? ELSE phone END,
                   phone_href = CASE WHEN phone_href = '' THEN ? ELSE phone_href END,
                   map_url = CASE WHEN map_url = '' THEN ? ELSE map_url END,
                   map_embed_url = CASE WHEN map_embed_url = '' THEN ? ELSE map_embed_url END
                   WHERE code = ?""",
                (
                    point["phone"], point["phone_href"], point["map_url"],
                    point["map_embed_url"], point["code"],
                ),
            )


def init_db() -> None:
    from site_content import DEFAULT_PICKUP_POINTS, ensure_site_content

    db = get_db()
    site_table_existed = db.execute(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'site_products'"
    ).fetchone() is not None
    import_links_existed = db.execute(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'import_products'"
    ).fetchone() is not None
    db.executescript(SCHEMA)
    import_columns = {row[1] for row in db.execute("PRAGMA table_info(imports)")}
    if "products_linked" not in import_columns:
        # Existing databases need an explicit unknown state.  Guessing links
        # from source_file is unsafe when the same filename was uploaded twice.
        db.execute(
            "ALTER TABLE imports ADD COLUMN products_linked INTEGER NOT NULL DEFAULT 0"
        )
    if not import_links_existed:
        # Backfill only an unambiguous legacy filename and only when every
        # valid row can be accounted for.  Duplicate filenames stay unknown;
        # publishing one of them must ask for a fresh import, not mix suppliers.
        db.execute(
            """
            INSERT OR IGNORE INTO import_products(import_id, product_id)
            SELECT i.id, p.id
            FROM imports i
            JOIN products p ON p.source_file = i.filename
            WHERE i.products_linked = 0
              AND (SELECT COUNT(*) FROM imports other
                   WHERE other.filename = i.filename) = 1
            """
        )
        db.execute(
            """
            UPDATE imports
            SET products_linked = 1
            WHERE products_linked = 0
              AND (
                valid_rows = 0
                OR (
                  (SELECT COUNT(*) FROM imports other
                   WHERE other.filename = imports.filename) = 1
                  AND (SELECT COUNT(*) FROM import_products ip
                       WHERE ip.import_id = imports.id) = valid_rows
                )
              )
            """
        )
    _ensure_order_columns(db)
    _ensure_pickup_columns(db)
    db.execute(
        "INSERT OR IGNORE INTO settings(key, value) VALUES('max_products', ?)",
        (str(current_app.config["MAX_PRODUCTS"]),),
    )
    # SQLite consumes an AUTOINCREMENT value even for an INSERT OR IGNORE
    # that finds an existing row.  Use a NOT EXISTS SELECT so restarting the
    # reference app does not make the next pickup-point ID depend on restarts.
    for point in DEFAULT_PICKUP_POINTS:
        db.execute(
            """INSERT OR IGNORE INTO pickup_points
               (code, name, address, schedule, phone, phone_href, map_url, map_embed_url)
               SELECT ?, ?, ?, ?, ?, ?, ?, ?
               WHERE NOT EXISTS (SELECT 1 FROM pickup_points WHERE code = ?)""",
            (
                point["code"], point["name"], point["address"], point["schedule"],
                point["phone"], point["phone_href"], point["map_url"],
                point["map_embed_url"], point["code"],
            ),
        )
    ensure_site_content(db)
    # Import lazily to keep the base schema module independent of the importer
    # during module initialization.  The snapshot is made only on the first
    # creation of site_products, never on a restart after “Очистить сайт”.
    from catalog_publication import initialize_publication

    initialize_publication(db, snapshot_existing=not site_table_existed)
    db.commit()


def scalar(sql: str, params: tuple[Any, ...] = ()) -> Any:
    return get_db().execute(sql, params).fetchone()[0]


def rows(sql: str, params: tuple[Any, ...] = ()) -> list[sqlite3.Row]:
    return get_db().execute(sql, params).fetchall()
