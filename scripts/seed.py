"""Load the two supplier workbooks supplied with this repository.

Run from the repository root with: .venv/bin/python scripts/seed.py
The database is only seeded when it contains no products.
"""
from __future__ import annotations

import json
import sys
from pathlib import Path
from typing import Any


SOURCE_ROOT = Path(__file__).resolve().parents[1]
if str(SOURCE_ROOT) not in sys.path:
    # Allow both `python scripts/seed.py` and `python -m scripts.seed`.
    sys.path.insert(0, str(SOURCE_ROOT))

from cms_paths import RESOURCE_ROOT
from database import scalar
from importer import import_workbook
from catalog_publication import publish_catalog


ROOT = RESOURCE_ROOT

SEED_FILES = (
    "ООО_ТД_Комплект_(окончательно).xlsx",
    "Ю-Пласт общий загрузочный файл.xlsx",
)


def seed_if_empty(app) -> dict[str, Any]:
    """Seed an empty database, returning a JSON-serializable report."""
    with app.app_context():
        existing = scalar("SELECT COUNT(*) FROM products")
        if existing:
            return {"imported": 0, "total": existing, "files": []}
        reports = []
        for filename in SEED_FILES:
            path = ROOT / filename
            if not path.exists():
                continue
            with path.open("rb") as handle:
                reports.append(
                    import_workbook(
                        handle,
                        filename,
                        max_products=app.config["MAX_PRODUCTS"],
                    )
                )
        # The bundled initial catalog is the starting public shop.  Later
        # uploads through /api/import remain reviewable until publish_catalog.
        if reports:
            publish_catalog(scope="all")
        return {
            "imported": len(reports),
            "total": scalar("SELECT COUNT(*) FROM products"),
            "files": reports,
        }


if __name__ == "__main__":
    # Importing app also initializes the SQLite schema.
    from app import app

    result = seed_if_empty(app)
    # Keep direct Windows script output ASCII-safe as well.
    print(json.dumps(result, ensure_ascii=True, indent=2))
