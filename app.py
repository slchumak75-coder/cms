"""Flask application and JSON API for the product catalog CMS."""
from __future__ import annotations

import csv
import io
import json
import os
import secrets
from pathlib import Path
from typing import Any
from zipfile import BadZipFile

from flask import (
    Blueprint,
    Flask,
    Response,
    current_app,
    jsonify,
    redirect,
    render_template,
    request,
    url_for,
)
from openpyxl.utils.exceptions import InvalidFileException

from cms_paths import DATA_ROOT, RESOURCE_ROOT
from database import close_db, get_db, init_db, rows as fetch_rows, scalar
from date_utils import format_date
from importer import (
    CapacityError,
    ImportValidationError,
    PRODUCT_FIELDS,
    import_workbook,
    normalize_payload,
    product_from_row,
)
from catalog_publication import (
    PublicationError,
    clear_catalog,
    mark_staged,
    publication_status,
    publish_catalog,
    sync_product_to_site,
)
from storefront import admin as admin_blueprint
from storefront import orders_api as orders_api_blueprint
from storefront import store as store_blueprint
from site_admin import site_api as site_api_blueprint
from site_content import get_site_content
from security import (
    admin_authenticated,
    admin_csrf_field,
    admin_csrf_token,
    csrf_field,
    csrf_protect,
    csrf_token,
)


ROOT = RESOURCE_ROOT
api = Blueprint("api", __name__, url_prefix="/api")

STOCK_LABELS = {
    "in_stock": "В наличии",
    "low_stock": "В наличии, мало",
    "out_of_stock": "Нет в наличии",
    "unknown": "Не указано",
}

# Labels intentionally match the source XLSX headers wherever possible.  This
# makes CSV exports useful as a starting point for a subsequent XLSX import.
EXPORT_FIELDS = (
    ("sku", "Артикул"),
    ("name", "Наименование"),
    ("supplier", "Поставщик"),
    ("category", "Название категории"),
    ("subcategory", "Название подкотегории"),
    ("barcode", "Штрихкод"),
    ("brand", "Бренд"),
    ("country", "Страна изготовитель"),
    ("manufacturer", "Производитель"),
    ("importer", "Импортер"),
    ("retail_price", "Розничная цена"),
    ("wholesale_price", "Оптовая цена"),
    ("recommended_price", "Рекомендованная цена"),
    ("stock_state", "Статус наличия"),
    ("stock_note", "Остаток товара"),
    ("stock_days", "Остаток товара в днях"),
    ("is_new", "Новинка"),
    ("unit", "Единица измерения"),
    ("min_quantity", "Минимальное количество"),
    ("image_url", "Ссылка на картинку"),
    ("description", "Описание"),
    ("short_description", "Краткая характеристика"),
    ("characteristics", "Полная характеристика"),
    ("delivery_time", "Срок доставки"),
    ("delivery_cost", "Стоимость доставки"),
    ("warranty_months", "Срок гарантии в месяцах"),
    ("length", "Длина товара"),
    ("width", "Ширина товара"),
    ("height", "Высота товара"),
    ("weight", "Вес брутто"),
    ("source_file", "Исходный файл"),
    ("source_row", "Исходная строка"),
)

# The template contains only columns recognized by importer.py.  Internal
# audit columns such as stock_state/source_file are deliberately excluded.
TEMPLATE_FIELDS = tuple(
    (field, label)
    for field, label in EXPORT_FIELDS
    if field not in {"stock_state", "source_file", "source_row"}
)

SORT_OPTIONS = {
    "updated_at_desc": "updated_at DESC, id DESC",
    "updated_at_asc": "updated_at ASC, id ASC",
    "name_asc": "name COLLATE NOCASE ASC, id ASC",
    "name_desc": "name COLLATE NOCASE DESC, id DESC",
    "price_asc": "retail_price IS NULL, retail_price ASC, id ASC",
    "price_desc": "retail_price IS NULL, retail_price DESC, id DESC",
    "sku_asc": "sku COLLATE NOCASE ASC, id ASC",
    "category_asc": "category COLLATE NOCASE ASC, name COLLATE NOCASE ASC, id ASC",
}


def _error(message: str, status: int = 400, details: dict[str, Any] | None = None):
    payload: dict[str, Any] = {"error": message}
    if details:
        payload["details"] = details
    return jsonify(payload), status


def _serialize_product(row: Any) -> dict[str, Any]:
    product = dict(row)
    try:
        product["raw_json"] = json.loads(product.get("raw_json") or "{}")
    except (TypeError, json.JSONDecodeError):
        product["raw_json"] = {}
    product["stock_label"] = STOCK_LABELS.get(product.get("stock_state"), "Не указано")
    return product


def _product_by_id(product_id: int):
    row = get_db().execute("SELECT * FROM products WHERE id = ?", (product_id,)).fetchone()
    if row is None:
        return None
    return _serialize_product(row)


def _product_where(args: Any) -> tuple[str, list[Any]]:
    clauses: list[str] = []
    params: list[Any] = []
    search = (args.get("search") or "").strip()
    for term in search.split():
        folded = term.casefold()
        clauses.append(
            """(
                instr(CASEFOLD(COALESCE(name, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(sku, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(brand, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(category, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(description, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(characteristics, '')), ?) > 0
            )"""
        )
        params.extend([folded] * 6)

    exact_filters = (
        ("category", "category"),
        ("subcategory", "subcategory"),
        ("supplier", "supplier"),
        ("brand", "brand"),
        ("stock", "stock_state"),
    )
    for argument, column in exact_filters:
        value = (args.get(argument) or "").strip()
        if value:
            clauses.append(f"CASEFOLD(COALESCE({column}, '')) = CASEFOLD(?)")
            params.append(value)
    where = " WHERE " + " AND ".join(clauses) if clauses else ""
    return where, params


def _query_products(
    args: Any, paginate: bool = True, source: str = "products"
) -> dict[str, Any]:
    if source not in {"products", "site_products"}:
        raise ValueError("Unknown product source")
    where, params = _product_where(args)
    db = get_db()
    total = db.execute(f"SELECT COUNT(*) FROM {source}{where}", params).fetchone()[0]
    order = SORT_OPTIONS.get(args.get("sort", "updated_at_desc"), SORT_OPTIONS["updated_at_desc"])
    sql = f"SELECT * FROM {source}{where} ORDER BY {order}"

    page = 1
    page_size = 25
    pages = 1
    if paginate:
        try:
            page = max(1, int(args.get("page", 1)))
        except (TypeError, ValueError):
            page = 1
        try:
            page_size = min(100, max(1, int(args.get("page_size", 25))))
        except (TypeError, ValueError):
            page_size = 25
        pages = max(1, (total + page_size - 1) // page_size)
        page = min(page, pages)
        sql += " LIMIT ? OFFSET ?"
        query_params = [*params, page_size, (page - 1) * page_size]
    else:
        # Exports are still bounded by the same capacity as the CMS.
        sql += " LIMIT ?"
        query_params = [*params, current_app.config["MAX_PRODUCTS"]]

    result = db.execute(sql, query_params).fetchall()
    response: dict[str, Any] = {
        "products": [_serialize_product(row) for row in result],
        "total": total,
        "page": page,
        "page_size": page_size,
        "pages": pages,
    }
    return response


def _facets() -> dict[str, list[dict[str, Any]]]:
    result: dict[str, list[dict[str, Any]]] = {}
    for key, column in (
        ("categories", "category"),
        ("subcategories", "subcategory"),
        ("suppliers", "supplier"),
        ("brands", "brand"),
    ):
        result[key] = [
            {"name": row[0], "count": row[1]}
            for row in fetch_rows(
                f"""SELECT {column}, COUNT(*) AS count FROM products
                    WHERE {column} <> ''
                    GROUP BY {column}
                    ORDER BY count DESC, {column} COLLATE NOCASE"""
            )
        ]
    return result


@api.get("/health")
def health():
    return jsonify({"ok": True, "database": "sqlite", "max_products": current_app.config["MAX_PRODUCTS"]})


@api.get("/dashboard")
def dashboard():
    db = get_db()
    total = db.execute("SELECT COUNT(*) FROM products").fetchone()[0]
    max_products = current_app.config["MAX_PRODUCTS"]
    category_rows = fetch_rows(
        """SELECT category, COUNT(*) AS count FROM products
           WHERE category <> '' GROUP BY category
           ORDER BY count DESC, category COLLATE NOCASE"""
    )
    supplier_rows = fetch_rows(
        """SELECT supplier, COUNT(*) AS count FROM products
           WHERE supplier <> '' GROUP BY supplier
           ORDER BY count DESC, supplier COLLATE NOCASE"""
    )
    brand_rows = fetch_rows(
        """SELECT brand, COUNT(*) AS count FROM products
           WHERE brand <> '' GROUP BY brand
           ORDER BY count DESC, brand COLLATE NOCASE LIMIT 12"""
    )
    stock_rows = fetch_rows("SELECT stock_state, COUNT(*) AS count FROM products GROUP BY stock_state")
    stock = {key: 0 for key in STOCK_LABELS}
    for row in stock_rows:
        stock[row[0]] = row[1]
    recent_imports = fetch_rows("SELECT * FROM imports ORDER BY id DESC LIMIT 6")
    recent_products = fetch_rows(
        "SELECT id, sku, name, category, retail_price, updated_at FROM products ORDER BY id DESC LIMIT 6"
    )
    quality = {
        "missing_price": scalar("SELECT COUNT(*) FROM products WHERE retail_price IS NULL"),
        "missing_image": scalar("SELECT COUNT(*) FROM products WHERE image_url = ''"),
        "missing_description": scalar(
            "SELECT COUNT(*) FROM products WHERE description = '' AND short_description = '' AND characteristics = ''"
        ),
    }
    return jsonify(
        {
            "total": total,
            "max_products": max_products,
            "capacity_percent": round((total / max_products) * 100, 1) if max_products else 0,
            "categories_count": scalar("SELECT COUNT(DISTINCT category) FROM products WHERE category <> ''"),
            "suppliers_count": scalar("SELECT COUNT(DISTINCT supplier) FROM products WHERE supplier <> ''"),
            "brands_count": scalar("SELECT COUNT(DISTINCT brand) FROM products WHERE brand <> ''"),
            "categories": [{"name": row[0], "count": row[1]} for row in category_rows],
            "suppliers": [{"name": row[0], "count": row[1]} for row in supplier_rows],
            "brands": [{"name": row[0], "count": row[1]} for row in brand_rows],
            "stock": stock,
            "quality": quality,
            "recent_imports": [_serialize_import(row) for row in recent_imports],
            "recent_products": [dict(row) for row in recent_products],
        }
    )


@api.get("/facets")
def facets():
    return jsonify(_facets())


@api.get("/products")
def products():
    return jsonify(_query_products(request.args))


@api.get("/search-suggestions")
def search_suggestions():
    """Return lightweight product-name suggestions for the storefront search."""
    query = (request.args.get("search") or "").strip()
    if not query:
        return jsonify({"products": []})
    folded = query.casefold()
    result = fetch_rows(
        """
        SELECT id, name, sku, category FROM site_products
        WHERE instr(CASEFOLD(COALESCE(name, '')), ?) > 0
           OR instr(CASEFOLD(COALESCE(sku, '')), ?) > 0
        ORDER BY
          CASE WHEN instr(CASEFOLD(COALESCE(name, '')), ?) = 1 THEN 0 ELSE 1 END,
          name COLLATE NOCASE ASC, id ASC
        LIMIT 8
        """,
        (folded, folded, folded),
    )
    return jsonify({"products": [dict(row) for row in result]})


@api.get("/products/<int:product_id>")
def product_detail(product_id: int):
    product = _product_by_id(product_id)
    if product is None:
        return _error("Товар не найден", 404)
    return jsonify(product)


@api.get("/products/<int:product_id>/image")
def product_image(product_id: int):
    """Serve a CMS image or its separately published storefront snapshot."""
    db = get_db()
    if request.args.get("site") == "1":
        image = db.execute(
            "SELECT mime_type, data FROM site_product_images WHERE product_id = ?",
            (product_id,),
        ).fetchone()
    else:
        image = db.execute(
            "SELECT mime_type, data FROM product_images WHERE product_id = ?",
            (product_id,),
        ).fetchone()
    if image is None:
        return _error("Изображение не найдено", 404)
    response = Response(image["data"], mimetype=image["mime_type"])
    response.headers["X-Content-Type-Options"] = "nosniff"
    response.headers["Cache-Control"] = "no-cache"
    return response


@api.post("/products")
def create_product():
    data = request.get_json(silent=True)
    if not isinstance(data, dict):
        return _error("Ожидается JSON с данными товара")
    normalized = normalize_payload(data)
    if not normalized.get("sku") or not normalized.get("name"):
        return _error("Артикул и наименование обязательны")
    db = get_db()
    if db.execute("SELECT 1 FROM products WHERE sku = ?", (normalized["sku"],)).fetchone():
        return _error("Товар с таким артикулом уже существует", 409)
    if scalar("SELECT COUNT(*) FROM products") >= current_app.config["MAX_PRODUCTS"]:
        return _error(f"Достигнут лимит {current_app.config['MAX_PRODUCTS']} товаров", 409)

    # Start with the same defaults as an XLSX row, then overlay form values.
    base = product_from_row(
        {"sku": normalized.get("sku", ""), "name": normalized.get("name", "")},
        "",
        None,
        {},
    )
    base.update(normalized)
    values = [base.get(field) for field in PRODUCT_FIELDS]
    placeholders = ", ".join("?" for _ in PRODUCT_FIELDS)
    try:
        cursor = db.execute(
            f"INSERT INTO products ({', '.join(PRODUCT_FIELDS)}) VALUES ({placeholders})", values
        )
        # Direct product forms retain their original immediate behavior in
        # auto mode.  XLSX imports never call this helper and remain staged.
        sync_product_to_site(cursor.lastrowid, commit=False)
        db.commit()
    except Exception as error:
        db.rollback()
        return _error(f"Не удалось создать товар: {error}", 400)
    return jsonify(_product_by_id(cursor.lastrowid)), 201


@api.put("/products/<int:product_id>")
def update_product(product_id: int):
    data = request.get_json(silent=True)
    if not isinstance(data, dict):
        return _error("Ожидается JSON с данными товара")
    db = get_db()
    existing = db.execute("SELECT * FROM products WHERE id = ?", (product_id,)).fetchone()
    if existing is None:
        return _error("Товар не найден", 404)
    normalized = normalize_payload(data)
    if "sku" in normalized and not normalized["sku"]:
        return _error("Артикул не может быть пустым")
    if "name" in normalized and not normalized["name"]:
        return _error("Наименование не может быть пустым")
    new_sku = normalized.get("sku", existing["sku"])
    duplicate = db.execute(
        "SELECT id FROM products WHERE sku = ? AND id <> ?", (new_sku, product_id)
    ).fetchone()
    if duplicate:
        return _error("Товар с таким артикулом уже существует", 409)

    merged = {field: existing[field] for field in PRODUCT_FIELDS}
    merged.update(normalized)
    assignments = ", ".join(f"{field} = ?" for field in PRODUCT_FIELDS)
    try:
        db.execute(
            f"UPDATE products SET {assignments}, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            (*[merged.get(field) for field in PRODUCT_FIELDS], product_id),
        )
        sync_product_to_site(product_id, commit=False)
        db.commit()
    except Exception as error:
        db.rollback()
        return _error(f"Не удалось сохранить товар: {error}", 400)
    return jsonify(_product_by_id(product_id))


@api.delete("/products/<int:product_id>")
def delete_product(product_id: int):
    db = get_db()
    cursor = db.execute("DELETE FROM products WHERE id = ?", (product_id,))
    if cursor.rowcount:
        # In legacy auto mode deletion is immediate too.  Once review mode is
        # active the public snapshot is changed only by the explicit publish
        # button, while the CMS row has already been removed as requested.
        sync_product_to_site(product_id, commit=False)
    db.commit()
    if cursor.rowcount == 0:
        return _error("Товар не найден", 404)
    return jsonify({"ok": True, "id": product_id})


def _serialize_import(row: Any) -> dict[str, Any]:
    item = dict(row)
    try:
        item["errors"] = json.loads(item.pop("errors_json") or "[]")
    except (TypeError, json.JSONDecodeError):
        item["errors"] = []
    return item


@api.get("/imports")
def imports():
    result = fetch_rows("SELECT * FROM imports ORDER BY id DESC LIMIT 50")
    return jsonify({"imports": [_serialize_import(row) for row in result]})


@api.post("/import")
def import_file():
    uploaded = request.files.get("file")
    if uploaded is None or not uploaded.filename:
        return _error("Выберите XLSX-файл")
    filename = Path(uploaded.filename).name
    if not filename.lower().endswith(".xlsx"):
        return _error("Поддерживаются только файлы .xlsx")
    try:
        result = import_workbook(
            uploaded.stream, filename, max_products=current_app.config["MAX_PRODUCTS"]
        )
    except CapacityError as error:
        return _error(str(error), 409, error.details)
    except (ImportValidationError, InvalidFileException, BadZipFile, OSError, ValueError) as error:
        return _error(f"Не удалось прочитать XLSX: {error}")
    except Exception as error:  # keep the API JSON-shaped for malformed files
        current_app.logger.exception("XLSX import failed")
        return _error(f"Не удалось прочитать XLSX: {error}", 400)
    # The workbook has now been saved only in the CMS.  The public snapshot is
    # intentionally left untouched until the separate publish action.
    mark_staged()
    return jsonify(result), 201


@api.get("/publication")
@api.get("/site/publication")
def publication():
    return jsonify(publication_status())


@api.post("/publish")
@api.post("/site/publish")
def publish_site():
    payload = request.get_json(silent=True)
    if payload is None:
        if request.form:
            payload = request.form.to_dict()
        elif request.data:
            return _error("Некорректный JSON с параметрами публикации")
        else:
            payload = {}
    if not isinstance(payload, dict):
        return _error("Ожидается JSON с параметрами публикации")
    raw_import_id = payload.get("import_id", request.args.get("import_id"))
    import_id = None
    if raw_import_id not in (None, ""):
        try:
            import_id = int(raw_import_id)
        except (TypeError, ValueError):
            return _error("Некорректный номер импорта")
        if import_id <= 0:
            return _error("Некорректный номер импорта")
    try:
        # Full-catalog publication is reserved for initial seeding.  The
        # admin API always publishes the selected/latest workbook instead.
        return jsonify(publish_catalog(import_id=import_id))
    except PublicationError as error:
        return _error(str(error), 400)
    except Exception as error:
        current_app.logger.exception("Catalog publication failed")
        return _error(f"Не удалось выгрузить каталог на сайт: {error}", 500)


@api.post("/clear-site")
@api.post("/site/clear")
def clear_site():
    try:
        return jsonify(clear_catalog())
    except Exception as error:
        current_app.logger.exception("Site catalog clearing failed")
        return _error(f"Не удалось очистить товары на сайте: {error}", 500)


@api.get("/export")
def export_products():
    source = "site_products" if request.args.get("published") == "1" else "products"
    result = _query_products(request.args, paginate=False, source=source)
    format_name = request.args.get("format", "csv").lower()
    if format_name == "json":
        return Response(
            json.dumps(result["products"], ensure_ascii=False, indent=2),
            mimetype="application/json; charset=utf-8",
            headers={"Content-Disposition": "attachment; filename=products.json"},
        )
    output = io.StringIO()
    writer = csv.writer(output)
    writer.writerow([label for _field, label in EXPORT_FIELDS])
    for product in result["products"]:
        writer.writerow(
            [
                product.get(field) if product.get(field) is not None else ""
                for field, _label in EXPORT_FIELDS
            ]
        )
    return Response(
        "\ufeff" + output.getvalue(),
        mimetype="text/csv; charset=utf-8",
        headers={"Content-Disposition": "attachment; filename=products.csv"},
    )


@api.get("/template")
def import_template():
    output = io.StringIO()
    writer = csv.writer(output)
    writer.writerow([label for _field, label in TEMPLATE_FIELDS])
    return Response(
        "\ufeff" + output.getvalue(),
        mimetype="text/csv; charset=utf-8",
        headers={"Content-Disposition": "attachment; filename=import-template.csv"},
    )


def create_app(test_config: dict[str, Any] | None = None):
    app = Flask(
        __name__,
        root_path=str(ROOT),
        template_folder=str(ROOT / "templates"),
        static_folder=str(ROOT / "static"),
        static_url_path="/static",
    )
    app.config.from_mapping(
        DATABASE=os.environ.get("CMS_DATABASE", str(DATA_ROOT / "data" / "cms.db")),
        MAX_PRODUCTS=int(os.environ.get("CMS_MAX_PRODUCTS", "5000")),
        MAX_CONTENT_LENGTH=50 * 1024 * 1024,
        SECRET_KEY=os.environ.get("CMS_SECRET_KEY") or secrets.token_hex(32),
        SESSION_COOKIE_HTTPONLY=True,
        SESSION_COOKIE_SAMESITE="Lax",
        SESSION_COOKIE_SECURE=os.environ.get("CMS_SESSION_COOKIE_SECURE", "0") == "1",
        ADMIN_AUTH_REQUIRED=os.environ.get("CMS_ADMIN_AUTH_REQUIRED", "1") == "1",
        ADMIN_PASSWORD_HASH=os.environ.get("CMS_ADMIN_PASSWORD_HASH", ""),
        ADMIN_PASSWORD=os.environ.get("CMS_ADMIN_PASSWORD", ""),
        CSRF_ENABLED=os.environ.get("CMS_CSRF_ENABLED", "1") == "1",
        PUBLIC_BASE_URL=os.environ.get("PUBLIC_BASE_URL", "").rstrip("/"),
        SMS_SHORT_URL=os.environ.get("SMS_SHORT_URL", ""),
    )
    if test_config:
        app.config.update(test_config)
        # Tests intentionally use the local, unauthenticated prototype unless
        # they explicitly enable a security control.
        if "ADMIN_AUTH_REQUIRED" not in test_config:
            app.config["ADMIN_AUTH_REQUIRED"] = False
        if "CSRF_ENABLED" not in test_config:
            app.config["CSRF_ENABLED"] = False
    app.config["MAX_PRODUCTS"] = int(app.config["MAX_PRODUCTS"])
    app.json.ensure_ascii = False
    app.jinja_env.filters["format_date"] = format_date
    app.register_blueprint(api)
    app.register_blueprint(store_blueprint)
    app.register_blueprint(admin_blueprint)
    app.register_blueprint(orders_api_blueprint)
    app.register_blueprint(site_api_blueprint)

    @app.context_processor
    def security_template_helpers():
        return {
            "csrf_token": csrf_token,
            "csrf_field": csrf_field,
            "admin_csrf_token": admin_csrf_token,
            "admin_csrf_field": admin_csrf_field,
        }

    @app.context_processor
    def cms_site_template_helpers():
        # A new/empty storefront template receives the same CMS context as the
        # existing templates; it does not need to hard-code any site text.
        content = get_site_content()
        return {
            "site_content": content,
            "t": lambda key: content["texts"].get(key, key),
        }

    @app.before_request
    def protect_admin_and_csrf():
        """Protect administrative data and every state-changing form/API call."""
        public_api_endpoints = {
            "api.health",
            "api.search_suggestions",
            "api.products",
            "api.product_detail",
            "api.product_image",
        }
        is_public_catalog_read = (
            request.blueprint == "api"
            and request.endpoint in public_api_endpoints
            and request.method in {"GET", "HEAD", "OPTIONS", "TRACE"}
        )
        if is_public_catalog_read and request.endpoint in {
            "api.products",
            "api.product_detail",
            "api.product_image",
        }:
            # Before the first import the original prototype exposed its CMS
            # reads publicly.  Once review mode starts, those endpoints contain
            # unpublished CMS data and must require the administrator.  The
            # explicit site=1 image URL is the exception: it serves only the
            # published snapshot, never a CMS draft.
            is_published_image = (
                request.endpoint == "api.product_image"
                and request.args.get("site") == "1"
            )
            if not is_published_image:
                is_public_catalog_read = publication_status()["mode"] == "auto"
        is_admin_request = (
            request.blueprint in {"admin", "orders_api", "site_api"}
            or request.endpoint == "index"
            or (request.blueprint == "api" and not is_public_catalog_read)
        )
        is_login = request.endpoint == "admin.login"
        if (
            current_app.config.get("ADMIN_AUTH_REQUIRED", True)
            and is_admin_request
            and not is_login
            and not admin_authenticated()
        ):
            if request.blueprint in {"api", "orders_api", "site_api"}:
                return jsonify({"error": "Требуется авторизация администратора"}), 401
            return redirect(url_for("admin.login", next=request.path))
        return csrf_protect()

    app.teardown_appcontext(close_db)

    @app.get("/")
    def index():
        return render_template("index.html")

    @app.errorhandler(413)
    def too_large(exception):
        return _error("Файл слишком большой. Максимум 50 МБ.", 413)

    with app.app_context():
        init_db()
    return app


app = create_app()


if __name__ == "__main__":
    from scripts.seed import seed_if_empty

    seed_result = seed_if_empty(app)
    if seed_result.get("imported"):
        # Windows consoles may use cp1252; keep frozen EXE output ASCII-safe.
        print(json.dumps(seed_result, ensure_ascii=True))
    app.run(
        host="0.0.0.0",
        port=int(os.environ.get("PORT", "5000")),
        debug=False,
        use_reloader=False,
    )
