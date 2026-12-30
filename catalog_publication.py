"""Keep the CMS catalog separate from the products visible on the storefront.

``products`` remains the CMS source of truth.  ``site_products`` is a snapshot
used by the public storefront.  This makes an XLSX import a reviewable CMS
operation instead of an immediate, unreviewed change to the public shop.

The snapshot deliberately has no foreign key to ``products``: clearing the
site must not cascade into the CMS catalog or into order items.  Product ids
are copied from the CMS so existing storefront URLs and cart links remain
stable across normal publish operations.
"""
from __future__ import annotations

import json
from datetime import datetime, timezone
from typing import Any

from database import get_db
from importer import PRODUCT_FIELDS


PUBLICATION_SETTINGS_KEY = "catalog_publication"
# The id is the CMS product id.  Keeping it stable is important for existing
# product URLs, cart tokens and order item references.
SITE_PRODUCT_COLUMNS = (
    "id",
    *PRODUCT_FIELDS,
    "created_at",
    "updated_at",
)


def _utc_now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def _default_status() -> dict[str, Any]:
    return {
        # A new, empty database keeps the original direct-CRUD behaviour until
        # the first XLSX import opts into the review workflow.  Existing
        # databases are migrated into staged mode by initialize_publication().
        "mode": "auto",
        "last_published_at": None,
        "last_published_count": 0,
        "last_cleared_at": None,
        "last_cleared_count": 0,
    }


def _load_status(db) -> dict[str, Any] | None:
    row = db.execute(
        "SELECT value FROM settings WHERE key = ?", (PUBLICATION_SETTINGS_KEY,)
    ).fetchone()
    if row is None:
        return None
    try:
        value = json.loads(row["value"] or "{}")
    except (TypeError, json.JSONDecodeError):
        return None
    if not isinstance(value, dict):
        return None
    status = _default_status()
    status.update(value)
    return status


def _save_status(db, status: dict[str, Any]) -> None:
    db.execute(
        """
        INSERT INTO settings(key, value) VALUES(?, ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value
        """,
        (PUBLICATION_SETTINGS_KEY, json.dumps(status, ensure_ascii=False)),
    )


def _is_cms_image_url(product_id: int, value: Any) -> bool:
    prefix = f"/api/products/{product_id}/image"
    value = str(value or "")
    return value == prefix or value.startswith(prefix + "?")


def _copy_site_image(db, product) -> None:
    """Copy one embedded CMS image into the published snapshot, if present."""
    product_id = product["id"]
    image = db.execute(
        "SELECT mime_type, data, updated_at FROM product_images WHERE product_id = ?",
        (product_id,),
    ).fetchone()
    if image is None or not _is_cms_image_url(product_id, product["image_url"]):
        db.execute("DELETE FROM site_product_images WHERE product_id = ?", (product_id,))
        return
    db.execute(
        """
        INSERT INTO site_product_images(product_id, mime_type, data, updated_at)
        VALUES (?, ?, ?, ?)
        ON CONFLICT(product_id) DO UPDATE SET
            mime_type = excluded.mime_type,
            data = excluded.data,
            updated_at = excluded.updated_at
        """,
        (product_id, image["mime_type"], image["data"], image["updated_at"]),
    )
    # Keep the CMS image URL unchanged for the admin.  The public snapshot gets
    # an explicit site=1 URL so the image endpoint can select its own blob.
    db.execute(
        "UPDATE site_products SET image_url = ? WHERE id = ?",
        (f"/api/products/{product_id}/image?site=1", product_id),
    )


def _replace_site_products(db, published_at: str) -> int:
    """Replace the public snapshot atomically with the current CMS catalog."""
    columns = ", ".join(SITE_PRODUCT_COLUMNS)
    # Use the same explicit column list for both operations.  In particular,
    # do not use SELECT * here: the snapshot has additional image/publication
    # columns and its schema must remain stable as product fields evolve.
    db.execute("DELETE FROM site_product_images")
    db.execute("DELETE FROM site_products")
    db.execute(
        f"""
        INSERT INTO site_products ({columns}, published_at)
        SELECT {columns}, ? FROM products
        """,
        (published_at,),
    )
    for product in db.execute("SELECT id, image_url FROM products").fetchall():
        _copy_site_image(db, product)
    return db.execute("SELECT COUNT(*) FROM site_products").fetchone()[0]


def _upsert_site_product(db, row) -> None:
    columns = SITE_PRODUCT_COLUMNS
    values = [row[column] for column in columns]
    placeholders = ", ".join("?" for _ in columns)
    assignments = ", ".join(
        f"{column} = excluded.{column}" for column in columns if column != "id"
    )
    db.execute(
        f"""
        INSERT INTO site_products ({', '.join(columns)}, published_at)
        VALUES ({placeholders}, CURRENT_TIMESTAMP)
        ON CONFLICT(id) DO UPDATE SET
            {assignments},
            published_at = CURRENT_TIMESTAMP
        """,
        values,
    )
    _copy_site_image(db, row)


def initialize_publication(db, snapshot_existing: bool) -> None:
    """Initialize publication metadata without republishing a cleared site.

    ``snapshot_existing`` is true only when the site table did not exist before
    this version ran.  In that case the old single-table catalog is copied once
    as the initial public snapshot.  On later starts an empty snapshot is kept
    empty, which is essential after the administrator clicks “Очистить сайт”.
    """
    status = _load_status(db)
    if snapshot_existing:
        product_count = db.execute("SELECT COUNT(*) FROM products").fetchone()[0]
        published_at = _utc_now()
        if product_count:
            _replace_site_products(db, published_at)
        status = _default_status()
        status.update(
            {
                # Existing installations start in review mode.  A brand new
                # empty installation retains the legacy direct-CRUD mode so
                # existing product-form workflows keep working.
                "mode": "staged" if product_count else "auto",
                "last_published_at": published_at if product_count else None,
                "last_published_count": product_count,
            }
        )
        _save_status(db, status)
        return

    if status is None:
        site_count = db.execute("SELECT COUNT(*) FROM site_products").fetchone()[0]
        product_count = db.execute("SELECT COUNT(*) FROM products").fetchone()[0]
        status = _default_status()
        if site_count:
            status.update(
                mode="staged",
                last_published_count=site_count,
            )
        elif product_count:
            # Do not silently make a possibly cleared site visible again just
            # because an old database has no publication metadata.
            status["mode"] = "staged"
        _save_status(db, status)


def publication_status() -> dict[str, Any]:
    """Return current CMS/site counts and the last publication events."""
    db = get_db()
    status = _load_status(db) or _default_status()
    cms_count = db.execute("SELECT COUNT(*) FROM products").fetchone()[0]
    site_count = db.execute("SELECT COUNT(*) FROM site_products").fetchone()[0]
    return {
        "ok": True,
        "mode": status.get("mode", "staged"),
        "cms_count": cms_count,
        "site_count": site_count,
        # published_count is a convenient current-state alias for clients.
        "published_count": site_count,
        "last_published_at": status.get("last_published_at"),
        "last_published_count": status.get("last_published_count", 0),
        "last_cleared_at": status.get("last_cleared_at"),
        "last_cleared_count": status.get("last_cleared_count", 0),
    }


def mark_staged() -> None:
    """Opt the CMS into review mode without changing the public snapshot."""
    db = get_db()
    status = _load_status(db) or _default_status()
    status["mode"] = "staged"
    _save_status(db, status)
    db.commit()


def sync_product_to_site(product_id: int, commit: bool = True) -> bool:
    """Preserve the legacy direct-CRUD behavior in auto mode only.

    XLSX imports and all operations after they enter review mode deliberately
    do not call this helper.  Thus a CMS edit cannot leak to the storefront
    before the administrator presses “Выгрузить на сайт”.
    """
    db = get_db()
    status = _load_status(db) or _default_status()
    if status.get("mode", "auto") != "auto":
        return False
    row = db.execute("SELECT * FROM products WHERE id = ?", (product_id,)).fetchone()
    if row is None:
        db.execute("DELETE FROM site_product_images WHERE product_id = ?", (product_id,))
        db.execute("DELETE FROM site_products WHERE id = ?", (product_id,))
    else:
        _upsert_site_product(db, row)
    if commit:
        db.commit()
    return True


def publish_catalog() -> dict[str, Any]:
    """Publish the complete current CMS catalog to the storefront."""
    db = get_db()
    published_at = _utc_now()
    try:
        count = _replace_site_products(db, published_at)
        status = _load_status(db) or _default_status()
        status.update(
            {
                "mode": "staged",
                "last_published_at": published_at,
                "last_published_count": count,
            }
        )
        _save_status(db, status)
        db.commit()
    except Exception:
        db.rollback()
        raise
    result = publication_status()
    result["published_count"] = count
    return result


def clear_catalog() -> dict[str, Any]:
    """Remove every public product while preserving CMS data and orders."""
    db = get_db()
    cleared_count = db.execute("SELECT COUNT(*) FROM site_products").fetchone()[0]
    cleared_at = _utc_now()
    try:
        db.execute("DELETE FROM site_product_images")
        db.execute("DELETE FROM site_products")
        # Carts contain product ids, not independent products.  They cannot
        # remain useful after the public catalog is cleared; orders are in
        # separate tables and are intentionally untouched.
        db.execute("DELETE FROM cart_sessions")
        status = _load_status(db) or _default_status()
        status.update(
            {
                "mode": "staged",
                "last_cleared_at": cleared_at,
                "last_cleared_count": cleared_count,
            }
        )
        _save_status(db, status)
        db.commit()
    except Exception:
        db.rollback()
        raise
    result = publication_status()
    result["cleared_count"] = cleared_count
    return result
