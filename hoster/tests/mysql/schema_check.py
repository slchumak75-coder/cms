#!/usr/bin/env python3
"""Check hoster/database/schema.sql against a REAL MySQL server.

Uses a plain TCP client (PyMySQL), so it does not depend on PHP. It verifies what
the PHP-in-WebAssembly tests cannot: the production MySQL DDL loads, the tables,
the utf8mb4_unicode_ci collation (case-insensitive Cyrillic search), the
product_images foreign key with ON DELETE CASCADE, and the settings seed.

Environment (all optional, defaults target a local MySQL on 127.0.0.1:3306):
  CMS_TEST_DB_HOST, CMS_TEST_DB_PORT, CMS_TEST_DB_USER, CMS_TEST_DB_PASSWORD
  CMS_TEST_DB_NAME   (default cms_catalog_schema_test; dropped and recreated!)

Run from the repository root:
  python3 hoster/tests/mysql/schema_check.py
Exit code 0 = all checks passed.
"""
from __future__ import annotations

import os
import re
import sys
from pathlib import Path

import pymysql

ROOT = Path(__file__).resolve().parents[3]
SCHEMA = ROOT / "hoster" / "database" / "schema.sql"
DB_NAME = os.environ.get("CMS_TEST_DB_NAME", "cms_catalog_schema_test")
if not re.fullmatch(r"[A-Za-z0-9_]+", DB_NAME):
    sys.exit("CMS_TEST_DB_NAME must match [A-Za-z0-9_]+")

HOST = os.environ.get("CMS_TEST_DB_HOST", "127.0.0.1")
PORT = int(os.environ.get("CMS_TEST_DB_PORT", "3306"))
USER = os.environ.get("CMS_TEST_DB_USER", "root")
PASSWORD = os.environ.get("CMS_TEST_DB_PASSWORD", "")

passed = 0
failures: list[str] = []


def check(name: str, condition: bool, detail: str = "") -> None:
    global passed
    if condition:
        passed += 1
        print(f"PASS  {name}")
    else:
        failures.append(f"{name}: {detail}")
        print(f"FAIL  {name}: {detail}")


def split_statements(sql: str) -> list[str]:
    lines = [line for line in sql.splitlines() if not line.lstrip().startswith("--")]
    statements, current = [], []
    for line in lines:
        current.append(line)
        if line.rstrip().endswith(";"):
            statements.append("\n".join(current).strip().rstrip(";"))
            current = []
    if "\n".join(current).strip():
        statements.append("\n".join(current).strip())
    return [s for s in statements if s]


def main() -> int:
    server = pymysql.connect(host=HOST, port=PORT, user=USER, password=PASSWORD, charset="utf8mb4", autocommit=True)
    with server.cursor() as cur:
        cur.execute(f"DROP DATABASE IF EXISTS `{DB_NAME}`")
        cur.execute(f"CREATE DATABASE `{DB_NAME}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        cur.execute("SELECT VERSION()")
        print(f"MySQL server version: {cur.fetchone()[0]}")
    server.close()

    db = pymysql.connect(host=HOST, port=PORT, user=USER, password=PASSWORD, database=DB_NAME,
                         charset="utf8mb4", autocommit=True)
    cur = db.cursor()
    statements = split_statements(SCHEMA.read_text(encoding="utf-8"))
    for statement in statements:
        cur.execute(statement)
    check("schema.sql executes without errors", True)

    # Running the schema a second time must be safe (IF NOT EXISTS, upsert settings).
    for statement in statements:
        cur.execute(statement)
    check("schema.sql is idempotent (second run)", True)

    cur.execute("SHOW TABLES")
    tables = {row[0] for row in cur.fetchall()}
    check("4 tables created", {"products", "product_images", "imports", "settings"} <= tables, f"tables={sorted(tables)}")

    cur.execute("SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s", (DB_NAME,))
    collations = dict(cur.fetchall())
    check("all tables use utf8mb4_unicode_ci", all(c == "utf8mb4_unicode_ci" for c in collations.values()), str(collations))

    cur.execute("SELECT `value` FROM settings WHERE `key` = 'max_products'")
    row = cur.fetchone()
    check("settings.max_products = 5000", row is not None and row[0] == "5000", str(row))

    cur.execute(
        "INSERT INTO products (sku, name, brand, category, stock_state) VALUES (%s, %s, %s, %s, %s)",
        ("TEST-DRILL-1", "Дрель ударная", "BOSCH", "Электроинструменты", "in_stock"),
    )
    product_id = cur.lastrowid
    cur.execute("SELECT id FROM products WHERE name LIKE %s", ("%ДРЕЛЬ%",))
    check("LIKE is case-insensitive for Cyrillic (utf8mb4_unicode_ci)", cur.fetchone() is not None,
          "uppercase LIKE did not match lowercase stored name")
    cur.execute("SELECT id FROM products WHERE name LIKE %s", ("%дрел%",))
    check("LIKE matches Cyrillic substring 'дрел'", cur.fetchone() is not None, "no match")

    cur.execute("INSERT INTO product_images (product_id, mime_type, data) VALUES (%s, %s, %s)",
                (product_id, "image/png", b"\x89PNG\r\n\x1a\n"))
    cur.execute("DELETE FROM products WHERE id = %s", (product_id,))
    cur.execute("SELECT COUNT(*) FROM product_images WHERE product_id = %s", (product_id,))
    check("deleting a product cascades to product_images", cur.fetchone()[0] == 0, "image row survived delete")

    cur.execute(
        "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS "
        "WHERE CONSTRAINT_SCHEMA = %s AND TABLE_NAME = 'product_images' AND DELETE_RULE = 'CASCADE'",
        (DB_NAME,),
    )
    check("FK product_images -> products has ON DELETE CASCADE", cur.fetchone()[0] == 1, "constraint missing")

    cur.execute("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_sku' AND NON_UNIQUE = 0", (DB_NAME,))
    check("products.sku UNIQUE (uq_products_sku)", cur.fetchone()[0] >= 1, "index missing")
    try:
        cur.execute("INSERT INTO products (sku, name) VALUES ('DUP-1', 'a')")
        cur.execute("INSERT INTO products (sku, name) VALUES ('DUP-1', 'b')")
        check("duplicate sku is rejected", False, "second insert succeeded")
    except pymysql.err.IntegrityError as error:
        check("duplicate sku is rejected (SQLSTATE 23000)", error.args[0] == 1062, str(error))

    cur.close()
    db.close()
    print(f"\n{passed} passed, {len(failures)} failed")
    if failures:
        print("\n".join(" - " + f for f in failures))
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
