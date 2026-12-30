"""XLSX import and normalization for the two supplier workbook layouts.

The importer intentionally accepts both files in this repository, as well as
future files with the same Cyrillic headers.  It keeps the original values in
raw_json so a future agent can audit or change the normalization rules without
losing the source data.
"""
from __future__ import annotations

import io
import json
import re
from datetime import date, datetime
from pathlib import Path
from typing import Any, BinaryIO

import openpyxl

from database import get_db
from xlsx_images import read_embedded_images


MAX_ERRORS_IN_RESPONSE = 50
STOCK_STATES = {"in_stock", "low_stock", "out_of_stock", "unknown"}

# Database columns which are populated by an import or by the product form.
PRODUCT_FIELDS = (
    "sku",
    "name",
    "supplier",
    "category",
    "subcategory",
    "brand",
    "country",
    "manufacturer",
    "importer",
    "description",
    "short_description",
    "characteristics",
    "image_url",
    "barcode",
    "unit",
    "min_quantity",
    "retail_price",
    "wholesale_price",
    "recommended_price",
    "stock_state",
    "stock_note",
    "stock_days",
    "is_new",
    "delivery_time",
    "delivery_cost",
    "warranty_months",
    "length",
    "width",
    "height",
    "weight",
    "source_file",
    "source_row",
    "raw_json",
)

TEXT_FIELDS = {
    "sku",
    "name",
    "supplier",
    "category",
    "subcategory",
    "brand",
    "country",
    "manufacturer",
    "importer",
    "description",
    "short_description",
    "characteristics",
    "image_url",
    "barcode",
    "unit",
    "stock_note",
    "delivery_time",
    "delivery_cost",
    "length",
    "width",
    "height",
    "weight",
    "source_file",
}
PRICE_FIELDS = {"retail_price", "wholesale_price", "recommended_price"}
INTEGER_FIELDS = {"min_quantity", "stock_days", "warranty_months", "source_row"}


class ImportValidationError(ValueError):
    """The workbook does not have a recognizable product table."""


class CapacityError(ValueError):
    """An import would exceed the configured product limit."""

    def __init__(self, message: str, details: dict[str, Any] | None = None):
        super().__init__(message)
        self.details = details or {}


def _normalize_header(value: Any) -> str:
    text = clean_text(value).casefold().replace("ё", "е")
    text = re.sub(r"[^a-z0-9а-я]+", " ", text)
    return re.sub(r"\s+", " ", text).strip()


# Raw header -> internal field.  Both supplier files are covered, including
# their slightly different names for the same field.
_HEADER_MAP_RAW = {
    "Поставщик": "supplier",
    "Срок доставки": "delivery_time",
    "Дата ближайшей поставки": "delivery_time",
    "Стоимость доставки": "delivery_cost",
    "Название категории": "category",
    "Название подкотегории": "subcategory",
    "Штрихкод": "barcode",
    "Артикул": "sku",
    "Ссылка на картинку": "image_url",
    "Наименование": "name",
    "Единица измерения": "unit",
    "Минимальное количество": "min_quantity",
    "Минимальное количество для продажи": "min_quantity",
    "Оптовая цена": "wholesale_price",
    "Розничная цена": "retail_price",
    "Рекомендованная цена": "recommended_price",
    "Остаток товара": "stock_note",
    "Остаток товара в днях": "stock_days",
    "Новинка": "is_new",
    "Бренд": "brand",
    "Страна изготовитель": "country",
    "Производитель": "manufacturer",
    "Импортер": "importer",
    "Описание": "description",
    "Краткая характеристика": "short_description",
    "Полная характеристика": "characteristics",
    "Срок гарантии в месяцах": "warranty_months",
    "Длина товара": "length",
    "Ширина товара": "width",
    "Высота товара": "height",
    "Вес брутто": "weight",
    "Вес брутто в кг": "weight",
}
# HEADER_MAP is initialized after clean_text below; keeping this assignment
# there avoids depending on a function before its definition during import.
HEADER_MAP: dict[str, str] = {}


def clean_text(value: Any) -> str:
    """Convert Excel values to safe, readable text without losing line breaks."""
    if value is None:
        return ""
    if isinstance(value, bool):
        return "Да" if value else "Нет"
    if isinstance(value, (datetime, date)):
        return value.isoformat()
    if isinstance(value, float) and value.is_integer():
        value = int(value)
    text = str(value)
    # openpyxl can expose Excel's escaped control sequences literally.
    text = text.replace("_x000D_", "\n").replace("_x000A_", "\n")
    text = text.replace("_x0009_", "\t").replace("\r\n", "\n").replace("\r", "\n")
    text = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f]", "", text)
    return text.strip()


HEADER_MAP.update(
    {_normalize_header(key): value for key, value in _HEADER_MAP_RAW.items()}
)


def _single_line(value: Any) -> str:
    return re.sub(r"\s+", " ", clean_text(value)).strip()


def parse_decimal(value: Any) -> float | None:
    """Parse prices such as '1 234,56 руб.' and plain Excel numbers."""
    if value is None or isinstance(value, bool):
        return None
    if isinstance(value, (int, float)):
        return float(value) if value == value else None
    text = clean_text(value).replace("\u00a0", " ").replace(" ", "")
    text = text.replace(",", ".")
    match = re.search(r"-?\d+(?:\.\d+)?", text)
    if not match:
        return None
    try:
        return float(match.group(0))
    except ValueError:
        return None


def parse_integer(value: Any, default: int | None = None) -> int | None:
    number = parse_decimal(value)
    if number is None:
        return default
    return int(number)


def parse_boolean(value: Any) -> int:
    if isinstance(value, bool):
        return int(value)
    text = clean_text(value).casefold()
    return int(text in {"1", "да", "yes", "true", "новинка", "новое"})


def parse_stock_state(value: Any, stock_days: Any = None) -> str:
    text = clean_text(value).casefold()
    if "нет в наличии" in text or "отсутств" in text:
        return "out_of_stock"
    if "в наличии" in text and "мало" in text:
        return "low_stock"
    if "в наличии" in text or "много" in text:
        return "in_stock"
    days = parse_decimal(stock_days)
    if days is not None:
        return "in_stock" if days > 0 else "out_of_stock"
    return "unknown"


def _json_value(value: Any) -> Any:
    if value is None or isinstance(value, (str, int, float, bool)):
        return value
    if isinstance(value, (datetime, date)):
        return value.isoformat()
    return clean_text(value)


def _default_product() -> dict[str, Any]:
    product: dict[str, Any] = {field: "" for field in PRODUCT_FIELDS}
    product.update(
        {
            "unit": "шт.",
            "min_quantity": 1,
            "retail_price": None,
            "wholesale_price": None,
            "recommended_price": None,
            "stock_state": "unknown",
            "stock_days": None,
            "is_new": 0,
            "warranty_months": None,
            "source_row": None,
            "raw_json": "{}",
        }
    )
    return product


def product_from_row(
    values: dict[str, Any], filename: str, source_row: int, raw: dict[str, Any]
) -> dict[str, Any]:
    """Map one canonical row to the database shape."""
    product = _default_product()
    for field, value in values.items():
        if field not in PRODUCT_FIELDS:
            continue
        if field in TEXT_FIELDS:
            product[field] = _single_line(value) if field in {"sku", "name"} else clean_text(value)
        elif field in PRICE_FIELDS:
            product[field] = parse_decimal(value)
        elif field in INTEGER_FIELDS:
            product[field] = parse_integer(value)
        elif field == "is_new":
            product[field] = parse_boolean(value)

    product["sku"] = _single_line(values.get("sku"))
    product["name"] = _single_line(values.get("name"))
    if not product["sku"] or not product["name"]:
        raise ImportValidationError("Не заполнены артикул и/или наименование")
    product["unit"] = product["unit"] or "шт."
    product["min_quantity"] = product["min_quantity"] or 1
    product["stock_state"] = parse_stock_state(
        values.get("stock_note"), values.get("stock_days")
    )
    # A date-only delivery column is useful even when the other file has no
    # delivery-time column at all.
    if not product["delivery_time"] and values.get("delivery_time"):
        product["delivery_time"] = clean_text(values.get("delivery_time"))
    product["source_file"] = filename
    product["source_row"] = source_row
    product["raw_json"] = json.dumps(raw, ensure_ascii=False)
    return product


def normalize_payload(data: dict[str, Any]) -> dict[str, Any]:
    """Normalize JSON/form values used by the add and edit endpoints."""
    result: dict[str, Any] = {}
    for field in PRODUCT_FIELDS:
        if field not in data:
            continue
        value = data[field]
        if field in TEXT_FIELDS:
            result[field] = _single_line(value) if field in {"sku", "name"} else clean_text(value)
        elif field in PRICE_FIELDS:
            result[field] = parse_decimal(value)
        elif field in INTEGER_FIELDS:
            result[field] = parse_integer(value)
        elif field == "is_new":
            result[field] = parse_boolean(value)
        elif field == "stock_state":
            state = clean_text(value).casefold()
            result[field] = state if state in STOCK_STATES else "unknown"
        elif field == "raw_json":
            if isinstance(value, (dict, list)):
                result[field] = json.dumps(value, ensure_ascii=False)
            else:
                result[field] = clean_text(value) or "{}"
    if "stock_state" not in result and "stock_note" in result:
        result["stock_state"] = parse_stock_state(result["stock_note"])
    return result


def _find_header(rows: list[tuple[Any, ...]]) -> tuple[int, list[str | None]]:
    for index, row in enumerate(rows[:50]):
        normalized = [_normalize_header(value) for value in row]
        fields = [HEADER_MAP.get(value) for value in normalized]
        if "sku" in fields and "name" in fields:
            return index, fields
    raise ImportValidationError(
        "Не найдена строка заголовков. Нужны колонки «Артикул» и «Наименование»."
    )


def read_workbook(
    source: BinaryIO | str, filename: str
) -> tuple[list[dict[str, Any]], dict[str, Any]]:
    """Read the first recognizable worksheet and return products plus stats."""
    if isinstance(source, (str, Path)):
        source_bytes = Path(source).read_bytes()
    else:
        if hasattr(source, "seek"):
            source.seek(0)
        source_bytes = source.read()
    workbook = openpyxl.load_workbook(io.BytesIO(source_bytes), read_only=True, data_only=True)
    try:
        selected_rows: list[tuple[Any, ...]] | None = None
        header_index = -1
        header_fields: list[str | None] = []
        sheet_name = ""
        for worksheet in workbook.worksheets:
            candidate_rows = list(worksheet.iter_rows(values_only=True))
            try:
                candidate_header, candidate_fields = _find_header(candidate_rows)
            except ImportValidationError:
                continue
            selected_rows = candidate_rows
            header_index = candidate_header
            header_fields = candidate_fields
            sheet_name = worksheet.title
            break
        if selected_rows is None:
            raise ImportValidationError(
                "Не найдена строка заголовков. Нужны колонки «Артикул» и «Наименование»."
            )

        image_column = (
            header_fields.index("image_url") if "image_url" in header_fields else None
        )
        embedded_images = read_embedded_images(
            source_bytes, sheet_name, image_column
        )

        raw_headers = [
            clean_text(value) or f"Колонка {index + 1}"
            for index, value in enumerate(selected_rows[header_index])
        ]
        records: list[dict[str, Any]] = []
        errors: list[dict[str, Any]] = []
        seen_skus: set[str] = set()
        rows_read = 0
        blank_rows = 0
        skipped_count = 0

        for row_number, row in enumerate(selected_rows[header_index + 1 :], header_index + 2):
            if not any(value not in (None, "") for value in row):
                blank_rows += 1
                continue
            rows_read += 1
            values: dict[str, Any] = {}
            raw: dict[str, Any] = {}
            for index, field in enumerate(header_fields):
                value = row[index] if index < len(row) else None
                if field:
                    values[field] = value
                if value not in (None, ""):
                    raw[raw_headers[index]] = _json_value(value)

            sku = _single_line(values.get("sku"))
            name = _single_line(values.get("name"))
            if not sku or not name:
                skipped_count += 1
                if len(errors) < MAX_ERRORS_IN_RESPONSE:
                    errors.append(
                        {"row": row_number, "message": "Пустой артикул или наименование"}
                    )
                continue
            if sku in seen_skus:
                skipped_count += 1
                if len(errors) < MAX_ERRORS_IN_RESPONSE:
                    errors.append(
                        {"row": row_number, "message": f"Дублирующийся артикул: {sku}"}
                    )
                continue
            seen_skus.add(sku)
            try:
                record = product_from_row(values, filename, row_number, raw)
                embedded_image = embedded_images.get(row_number)
                if embedded_image is not None and not record["image_url"]:
                    record["_embedded_image"] = embedded_image
                records.append(record)
            except (ImportValidationError, ValueError, TypeError) as error:
                skipped_count += 1
                if len(errors) < MAX_ERRORS_IN_RESPONSE:
                    errors.append({"row": row_number, "message": str(error)})

        stats = {
            "filename": filename,
            "sheet": sheet_name,
            "header_row": header_index + 1,
            "rows_read": rows_read,
            "blank_rows": blank_rows,
            "valid_rows": len(records),
            "skipped_count": skipped_count,
            "embedded_images": sum(
                1 for record in records if "_embedded_image" in record
            ),
            "errors": errors,
        }
        return records, stats
    finally:
        workbook.close()


def import_workbook(
    source: BinaryIO | str, filename: str, max_products: int = 5000
) -> dict[str, Any]:
    """Import a workbook transactionally, upserting by the unique SKU."""
    records, stats = read_workbook(source, filename)
    db = get_db()
    existing_rows = db.execute("SELECT id, sku FROM products").fetchall()
    existing_skus = {row["sku"] for row in existing_rows}
    existing_ids = {row["sku"]: row["id"] for row in existing_rows}
    new_skus = {record["sku"] for record in records if record["sku"] not in existing_skus}
    projected_count = len(existing_skus) + len(new_skus)
    if projected_count > max_products:
        raise CapacityError(
            f"Импорт превысит лимит {max_products} товаров: будет {projected_count}.",
            {
                "current": len(existing_skus),
                "new": len(new_skus),
                "projected": projected_count,
                "max_products": max_products,
            },
        )

    created_count = 0
    updated_count = 0
    images_imported = 0
    imported_product_ids: list[int] = []
    try:
        for product in records:
            values = [product.get(field) for field in PRODUCT_FIELDS]
            if product["sku"] in existing_skus:
                assignments = ", ".join(
                    f"{field} = ?" for field in PRODUCT_FIELDS if field != "sku"
                )
                update_values = [
                    product.get(field) for field in PRODUCT_FIELDS if field != "sku"
                ]
                db.execute(
                    f"UPDATE products SET {assignments}, updated_at = CURRENT_TIMESTAMP WHERE sku = ?",
                    (*update_values, product["sku"]),
                )
                product_id = existing_ids[product["sku"]]
                updated_count += 1
            else:
                placeholders = ", ".join("?" for _ in PRODUCT_FIELDS)
                cursor = db.execute(
                    f"INSERT INTO products ({', '.join(PRODUCT_FIELDS)}) VALUES ({placeholders})",
                    values,
                )
                product_id = cursor.lastrowid
                existing_skus.add(product["sku"])
                existing_ids[product["sku"]] = product_id
                created_count += 1

            imported_product_ids.append(product_id)
            embedded_image = product.get("_embedded_image")
            if embedded_image is not None:
                db.execute(
                    """
                    INSERT INTO product_images(product_id, mime_type, data, updated_at)
                    VALUES (?, ?, ?, CURRENT_TIMESTAMP)
                    ON CONFLICT(product_id) DO UPDATE SET
                        mime_type = excluded.mime_type,
                        data = excluded.data,
                        updated_at = CURRENT_TIMESTAMP
                    """,
                    (product_id, embedded_image["mime_type"], embedded_image["data"]),
                )
                image_url = f"/api/products/{product_id}/image"
                db.execute(
                    "UPDATE products SET image_url = ? WHERE id = ?",
                    (image_url, product_id),
                )
                images_imported += 1

        supplier = records[0]["supplier"] if records else ""
        status = "completed_with_errors" if stats["skipped_count"] else "completed"
        cursor = db.execute(
            """
            INSERT INTO imports (
                filename, supplier, rows_read, valid_rows, created_count,
                updated_count, skipped_count, status, errors_json, products_linked
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            """,
            (
                filename,
                supplier,
                stats["rows_read"],
                stats["valid_rows"],
                created_count,
                updated_count,
                stats["skipped_count"],
                status,
                json.dumps(stats["errors"], ensure_ascii=False),
            ),
        )
        import_id = cursor.lastrowid
        db.executemany(
            "INSERT OR IGNORE INTO import_products(import_id, product_id) VALUES (?, ?)",
            [(import_id, product_id) for product_id in imported_product_ids],
        )
        db.commit()
    except Exception:
        db.rollback()
        raise

    stats.update(
        {
            "import_id": import_id,
            "created_count": created_count,
            "updated_count": updated_count,
            "images_imported": images_imported,
            "status": status,
            "projected_count": projected_count,
        }
    )
    return stats
