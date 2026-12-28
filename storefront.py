"""Local storefront prototype and order management for the catalog CMS.

This module is intentionally separate from the existing catalog API.  It adds a
small customer-facing shop at /store/ and an order list at /admin/orders while
keeping the original admin catalog available at /.

The storefront is a local prototype, not a production-ready payment or
authentication system.  Customer data is stored in the local SQLite database.
"""
from __future__ import annotations

import json
import math
import re
import secrets
from datetime import datetime

from flask import Blueprint, abort, g, jsonify, redirect, render_template, request, session, url_for

from database import get_db, rows


store = Blueprint("store", __name__, url_prefix="/store")
admin = Blueprint("admin", __name__, url_prefix="/admin")
orders_api = Blueprint("orders_api", __name__, url_prefix="/api")

ORDER_STATUSES = {
    "new": "Новый",
    "confirmed": "Подтверждён",
    "completed": "Завершён",
    "cancelled": "Отменён",
}

INFO_PAGES = {
    "about": {
        "title": "О магазине",
        "paragraphs": [
            "СТРОЙМАРКЕТ — каталог строительных материалов и товаров для ремонта.",
            "Это локальный прототип витрины, собранный на базе каталога CMS.",
        ],
    },
    "delivery": {
        "title": "Самовывоз",
        "paragraphs": [
            "Самовывоз бесплатный. Готовность заказа и место получения подтверждает менеджер.",
            "Доступны пункты выдачи в Мире и Кореличах.",
        ],
    },
    "payment": {
        "title": "Оплата",
        "paragraphs": [
            "Оформление заказа не означает списание средств.",
            "Способ оплаты и итоговую стоимость менеджер подтверждает после оформления заказа.",
        ],
    },
    "contacts": {
        "title": "Контакты и пункты выдачи",
        "paragraphs": [
            "Пункты самовывоза расположены в Мире и Кореличах.",
            "Перед поездкой уточните готовность заказа у менеджера.",
        ],
    },
    "offers": {
        "title": "Акции и распродажи",
        "paragraphs": [
            "Действующие скидки и акции подтверждает менеджер перед оформлением заказа.",
            "В загруженных данных не рассчитана скидка по полям оптовой и рекомендованной цены.",
        ],
    },
    "news": {
        "title": "Новости",
        "paragraphs": [
            "Новости локального каталога и изменения в загруженных товарах публикуются здесь.",
            "Актуальные условия доставки и самовывоза уточняйте у менеджера.",
        ],
    },
    "partners": {
        "title": "Партнёры",
        "paragraphs": [
            "В каталоге загружены товары поставщиков ТД Комплект и Ю-Пласт.",
            "Производители и бренды указаны в карточках товаров.",
        ],
    },
    "certificates": {
        "title": "Сертификаты",
        "paragraphs": [
            "Сертификаты и паспорта на товары предоставляются по запросу у менеджера.",
            "Уточните нужный документ перед оплатой или доставкой.",
        ],
    },
    "price-list": {
        "title": "Прайс",
        "paragraphs": [
            "Прайс формируется из товаров, загруженных в локальную CMS.",
            "Нажмите «Скачать прайс», чтобы получить CSV-файл с текущими данными.",
        ],
    },
    "hits": {
        "title": "Хиты продаж",
        "paragraphs": [
            "Подборку популярных товаров подтвердит менеджер.",
            "В загруженных данных нет отдельного признака хитов продаж.",
        ],
    },
    "compare": {
        "title": "Сравнение товаров",
        "paragraphs": [
            "Раздел сравнения пока является информационной заглушкой локального прототипа.",
            "Характеристики товаров доступны в их карточках.",
        ],
    },
    "favorites": {
        "title": "Избранное",
        "paragraphs": [
            "Раздел избранного пока является информационной заглушкой локального прототипа.",
            "Товары можно добавить в корзину и оформить заказ.",
        ],
    },
    "returns": {
        "title": "Возврат товаров",
        "paragraphs": [
            "Условия возврата согласовываются с менеджером после подтверждения заказа.",
        ],
    },
    "privacy": {
        "title": "Конфиденциальность",
        "paragraphs": [
            "В локальном прототипе контактные данные заказа хранятся только в локальной базе CMS.",
        ],
    },
    "terms": {
        "title": "Условия использования",
        "paragraphs": [
            "Это демонстрационная витрина. Цены, наличие и условия получения подтверждаются менеджером.",
        ],
    },
}


PRICE_FIELDS = {
    "retail": "retail_price",
    "wholesale": "wholesale_price",
    "recommended": "recommended_price",
}
PRICE_TYPE_OPTIONS = (
    ("retail", "Розничная"),
    ("wholesale", "Оптовая"),
    ("recommended", "Рекомендованная"),
)
SORT_OPTIONS = (
    ("newest", "Сначала новые"),
    ("price_asc", "Сначала дешевле"),
    ("price_desc", "Сначала дороже"),
    ("name", "По названию"),
)
STOCK_OPTIONS = (
    ("available", "В наличии / доступно для заказа"),
    ("on_order", "Под заказ"),
    ("out", "Нет в наличии"),
)
# These three choices deliberately partition the source stock states.  The
# supplier leaves the state blank for some products; those are shown as
# "on order" because their availability must be confirmed by a manager.
STOCK_SQL = {
    "available": "stock_state IN ('in_stock', 'low_stock')",
    "on_order": "stock_state = 'unknown'",
    "out": "stock_state = 'out_of_stock'",
}


def _positive_int(value, default: int = 1) -> int:
    try:
        number = int(value)
    except (TypeError, ValueError):
        return default
    return max(1, number)


def _request_price_type() -> str:
    cached = getattr(g, "_store_price_type", None)
    if cached:
        return cached
    value = request.values.get("price_type", "retail")
    if value not in PRICE_FIELDS:
        value = "retail"
    if value != "retail":
        # Some supplier workbooks have no wholesale/recommended values at all.
        # Do not offer a price type that cannot produce a real price.
        column = PRICE_FIELDS[value]
        has_prices = get_db().execute(
            f"SELECT 1 FROM products WHERE {column} IS NOT NULL LIMIT 1"
        ).fetchone()
        if has_prices is None:
            value = "retail"
    g._store_price_type = value
    return value


def _parse_price(value: str) -> float | None:
    value = value.strip()
    if not value:
        return None
    try:
        number = float(value.replace(" ", "").replace("\xa0", "").replace(",", "."))
    except ValueError:
        return None
    if not math.isfinite(number) or number < 0:
        return None
    return number


def _request_cart_token() -> str | None:
    """Return the cookie-independent cart token from the current URL/form."""
    token = request.values.get("cart", "")
    if isinstance(token, str) and re.fullmatch(r"[a-f0-9]{32}", token):
        return token
    return None


def _normalize_cart(raw) -> dict[int, int]:
    if not isinstance(raw, dict):
        return {}
    result: dict[int, int] = {}
    for key, value in raw.items():
        try:
            product_id = int(key)
            quantity = int(value)
        except (TypeError, ValueError):
            continue
        if product_id > 0 and quantity > 0:
            result[product_id] = min(quantity, 999)
    return result


def _load_token_cart(token: str) -> dict[int, int]:
    row = get_db().execute(
        "SELECT items_json FROM cart_sessions WHERE token = ?", (token,)
    ).fetchone()
    if row is None:
        return {}
    try:
        raw = json.loads(row["items_json"] or "{}")
    except (TypeError, json.JSONDecodeError):
        raw = {}
    return _normalize_cart(raw)


def _save_token_cart(token: str, cart: dict[int, int]) -> None:
    db = get_db()
    if cart:
        payload = json.dumps(
            {str(product_id): quantity for product_id, quantity in cart.items()},
            ensure_ascii=False,
        )
        db.execute(
            """INSERT INTO cart_sessions(token, items_json, updated_at)
               VALUES (?, ?, CURRENT_TIMESTAMP)
               ON CONFLICT(token) DO UPDATE SET
                   items_json = excluded.items_json,
                   updated_at = CURRENT_TIMESTAMP""",
            (token, payload),
        )
    else:
        db.execute("DELETE FROM cart_sessions WHERE token = ?", (token,))
    db.commit()


def _cart(token: str | None = None) -> dict[int, int]:
    token = token or _request_cart_token()
    if token:
        return _load_token_cart(token)
    # Session fallback keeps the original local/test flow working when a
    # caller does not supply a cart token (for example, an API test client).
    return _normalize_cart(session.get("cart", {}))


def _save_cart(cart: dict[int, int], token: str | None = None) -> None:
    token = token or _request_cart_token()
    if token:
        _save_token_cart(token, cart)
        return
    session["cart"] = {str(product_id): quantity for product_id, quantity in cart.items()}
    session.modified = True


def _cart_count(token: str | None = None) -> int:
    return sum(_cart(token).values())


def _cart_items(token: str | None = None, price_type: str | None = None) -> list[dict]:
    price_type = price_type or _request_price_type()
    if price_type not in PRICE_FIELDS:
        price_type = "retail"
    price_column = PRICE_FIELDS[price_type]
    cart = _cart(token)
    if not cart:
        return []
    placeholders = ", ".join("?" for _ in cart)
    product_rows = get_db().execute(
        f"SELECT * FROM products WHERE id IN ({placeholders})", tuple(cart)
    ).fetchall()
    by_id = {row["id"]: row for row in product_rows}
    items: list[dict] = []
    valid_cart: dict[int, int] = {}
    for product_id, quantity in cart.items():
        row = by_id.get(product_id)
        if row is None:
            continue
        item = dict(row)
        item["quantity"] = quantity
        item["price_type"] = price_type
        selected_price = row[price_column]
        item["price_fallback"] = selected_price is None and price_type != "retail"
        if item["price_fallback"]:
            selected_price = row["retail_price"]
        item["price_available"] = selected_price is not None
        item["unit_price"] = float(selected_price or 0)
        item["line_total"] = round(item["unit_price"] * quantity, 2)
        items.append(item)
        valid_cart[product_id] = quantity
    if len(valid_cart) != len(cart):
        _save_cart(valid_cart, token)
    return items


def _cart_total(items: list[dict]) -> float:
    return round(sum(item["line_total"] for item in items), 2)


def _catalog_name(product: dict) -> str:
    """Remove a trailing SKU from card names without changing source data."""
    name = str(product.get("name") or "")
    sku = str(product.get("sku") or "").strip()
    if not sku:
        return name
    suffix = re.compile(rf"\s*\({re.escape(sku)}\)\s*$", re.IGNORECASE)
    return suffix.sub("", name).rstrip() or name


def _delivery_text(product: dict) -> str:
    parts = [
        str(product.get(field) or "").strip()
        for field in ("delivery_time", "delivery_cost")
    ]
    return " · ".join(part for part in parts if part) or "уточняется у менеджера"


def _catalog_tree() -> list[dict]:
    """Build the header menu from the categories actually present in SQLite."""
    grouped = rows(
        """SELECT category, subcategory, COUNT(*) AS count FROM products
           WHERE category <> '' GROUP BY category, subcategory"""
    )
    categories: dict[str, dict] = {}
    for row in grouped:
        category = categories.setdefault(
            row["category"],
            {"name": row["category"], "count": 0, "subcategories": []},
        )
        category["count"] += row["count"]
        if row["subcategory"]:
            category["subcategories"].append(
                {"name": row["subcategory"], "count": row["count"]}
            )
    result = sorted(categories.values(), key=lambda item: item["name"].casefold())
    for category in result:
        category["subcategories"].sort(key=lambda item: item["name"].casefold())
    return result


def _present_product(row, price_type: str = "retail") -> dict:
    product = dict(row)
    product["card_name"] = _catalog_name(product)
    product["delivery_text"] = _delivery_text(product)
    price_type = price_type if price_type in PRICE_FIELDS else "retail"
    product["price_type"] = price_type
    display_price = product.get(PRICE_FIELDS[price_type])
    product["price_fallback"] = display_price is None and price_type != "retail"
    if product["price_fallback"]:
        display_price = product.get("retail_price")
    product["display_price"] = display_price
    product["price_available"] = display_price is not None
    return product


def _store_page(template: str, **context):
    request_token = _request_cart_token()
    token = request_token or secrets.token_hex(16)
    if request_token is None:
        # Migrate a session cart when a page is first rendered without a token.
        # Keep the session fallback as well for non-browser test clients.
        existing = _cart()
        if existing:
            _save_token_cart(token, existing)

    def store_url(endpoint: str, _preserve_price_type: bool = True, **values):
        if endpoint.startswith("store."):
            values.setdefault("cart", token)
            if _preserve_price_type and "price_type" in request.values:
                values["price_type"] = _request_price_type()
        return url_for(endpoint, **values)

    def catalog_url(page_number: int) -> str:
        # Preserve every active filter, including repeated stock checkboxes.
        values = {
            key: items if len(items) > 1 else items[0]
            for key, items in request.args.lists()
        }
        values.pop("page", None)
        values["page"] = page_number
        return store_url("store.index", **values)

    catalog_query = {}
    if request.endpoint == "store.index":
        catalog_query = {
            key: values
            for key, values in request.args.lists()
            if key not in {"search", "page", "cart"}
        }
        if "price_type" in catalog_query:
            catalog_query["price_type"] = [_request_price_type()]
    if "catalog_menu" not in context:
        context["catalog_menu"] = _catalog_tree()
    context.setdefault("price_type", _request_price_type())

    # Override url_for only inside storefront templates. Every store link and
    # form action then carries the token, even if the browser blocks cookies.
    return render_template(
        template,
        cart_count=_cart_count(token),
        url_for=store_url,
        catalog_url=catalog_url,
        catalog_query=catalog_query,
        **context,
    )


def _store_redirect(endpoint: str, **values):
    token = _request_cart_token()
    if token:
        values.setdefault("cart", token)
    if "price_type" in request.values:
        values["price_type"] = _request_price_type()
    return redirect(url_for(endpoint, **values))


def _store_products(args) -> dict:
    search = (args.get("search") or "").strip()
    selected_category = (args.get("category") or "").strip()
    selected_subcategory = (args.get("subcategory") or "").strip()
    selected_brand = (args.get("brand") or "").strip()
    selected_supplier = (args.get("supplier") or "").strip()
    price_type = _request_price_type()
    price_column = PRICE_FIELDS[price_type]
    price_value_sql = (
        price_column
        if price_type == "retail"
        else f"COALESCE({price_column}, retail_price)"
    )
    sort = args.get("sort", "newest")
    if sort not in {value for value, _label in SORT_OPTIONS}:
        sort = "newest"
    is_new = args.get("is_new", "") in {"1", "true"}
    requested_stock = set(args.getlist("stock"))
    selected_stock = [value for value, _label in STOCK_OPTIONS if value in requested_stock]

    price_min_raw = (args.get("price_min") or "").strip()
    price_max_raw = (args.get("price_max") or "").strip()
    price_min = _parse_price(price_min_raw)
    price_max = _parse_price(price_max_raw)
    filter_errors: list[str] = []
    if price_min_raw and price_min is None:
        filter_errors.append("Введите корректную минимальную цену.")
    if price_max_raw and price_max is None:
        filter_errors.append("Введите корректную максимальную цену.")
    if price_min is not None and price_max is not None and price_min > price_max:
        filter_errors.append("Минимальная цена не может быть больше максимальной.")

    clauses: list[str] = []
    params: list = []
    search_columns = ("name", "sku", "brand", "category", "subcategory", "supplier")
    for term in search.split():
        folded = term.casefold()
        clauses.append(
            "("
            + " OR ".join(
                f"instr(CASEFOLD(COALESCE({column}, '')), ?) > 0"
                for column in search_columns
            )
            + ")"
        )
        params.extend([folded] * len(search_columns))
    for column, value in (
        ("category", selected_category),
        ("subcategory", selected_subcategory),
        ("brand", selected_brand),
        ("supplier", selected_supplier),
    ):
        if value:
            clauses.append(f"CASEFOLD(COALESCE({column}, '')) = CASEFOLD(?)")
            params.append(value)
    if selected_stock:
        clauses.append(
            "(" + " OR ".join(STOCK_SQL[value] for value in selected_stock) + ")"
        )
    if is_new:
        clauses.append("is_new = 1")
    if price_min is not None:
        clauses.append(f"{price_value_sql} >= ?")
        params.append(price_min)
    if price_max is not None:
        clauses.append(f"{price_value_sql} <= ?")
        params.append(price_max)
    where = " WHERE " + " AND ".join(clauses) if clauses else ""

    if sort == "price_asc":
        order_by = (
            f"CASE WHEN {price_value_sql} IS NULL THEN 1 ELSE 0 END, "
            f"{price_value_sql} ASC, CASEFOLD(COALESCE(name, '')) ASC, id DESC"
        )
    elif sort == "price_desc":
        order_by = (
            f"CASE WHEN {price_value_sql} IS NULL THEN 1 ELSE 0 END, "
            f"{price_value_sql} DESC, CASEFOLD(COALESCE(name, '')) ASC, id DESC"
        )
    elif sort == "name":
        order_by = "CASEFOLD(COALESCE(name, '')) ASC, id ASC"
    else:
        order_by = "is_new DESC, created_at DESC, id DESC"

    db = get_db()
    total = db.execute(f"SELECT COUNT(*) FROM products{where}", params).fetchone()[0]
    page = _positive_int(args.get("page"), 1)
    page_size = 24
    pages = max(1, (total + page_size - 1) // page_size)
    page = min(page, pages)
    product_rows = db.execute(
        f"SELECT * FROM products{where} ORDER BY {order_by} LIMIT ? OFFSET ?",
        (*params, page_size, (page - 1) * page_size),
    ).fetchall()

    catalog_menu = _catalog_tree()
    categories = [
        {"name": category["name"], "count": category["count"]}
        for category in catalog_menu
    ]
    subcategories = [
        {
            "name": subcategory["name"],
            "category": category["name"],
            "count": subcategory["count"],
        }
        for category in catalog_menu
        for subcategory in category["subcategories"]
    ]
    brand_rows = rows(
        """SELECT brand AS name, COUNT(*) AS count FROM products
           WHERE brand <> '' GROUP BY brand ORDER BY count DESC, brand COLLATE NOCASE"""
    )
    supplier_rows = rows(
        """SELECT supplier AS name, COUNT(*) AS count FROM products
           WHERE supplier <> '' GROUP BY supplier ORDER BY count DESC, supplier COLLATE NOCASE"""
    )
    price_type_counts = {
        value: db.execute(
            f"SELECT COUNT(*) FROM products WHERE {column} IS NOT NULL"
        ).fetchone()[0]
        for value, column in PRICE_FIELDS.items()
    }
    available_price_types = tuple(
        option for option in PRICE_TYPE_OPTIONS if price_type_counts[option[0]]
    )
    return {
        "products": [_present_product(row, price_type) for row in product_rows],
        "catalog_menu": catalog_menu,
        "categories": categories,
        "subcategories": subcategories,
        "brands": [dict(row) for row in brand_rows],
        "suppliers": [dict(row) for row in supplier_rows],
        "total": total,
        "page": page,
        "pages": pages,
        "search": search,
        "selected_category": selected_category,
        "selected_subcategory": selected_subcategory,
        "selected_brand": selected_brand,
        "selected_supplier": selected_supplier,
        "selected_stock": selected_stock,
        "price_min_raw": price_min_raw,
        "price_max_raw": price_max_raw,
        "price_type": price_type,
        "price_type_options": available_price_types or PRICE_TYPE_OPTIONS[:1],
        "sort": sort,
        "sort_options": SORT_OPTIONS,
        "stock_options": STOCK_OPTIONS,
        "is_new": is_new,
        "filter_errors": filter_errors,
    }


@store.get("/")
def index():
    return _store_page("store/index.html", **_store_products(request.args))


@store.get("/product/<int:product_id>")
def product(product_id: int):
    row = get_db().execute("SELECT * FROM products WHERE id = ?", (product_id,)).fetchone()
    if row is None:
        abort(404)
    return _store_page(
        "store/product.html", product=_present_product(row, _request_price_type())
    )


@store.post("/cart/add/<int:product_id>")
def add_to_cart(product_id: int):
    if _product_by_id(product_id) is None:
        abort(404)
    quantity = _positive_int(request.form.get("quantity"), 1)
    cart = _cart()
    cart[product_id] = min(999, cart.get(product_id, 0) + quantity)
    _save_cart(cart)
    return _store_redirect("store.cart")


def _product_by_id(product_id: int):
    return get_db().execute("SELECT id FROM products WHERE id = ?", (product_id,)).fetchone()


@store.get("/cart")
def cart():
    items = _cart_items()
    return _store_page("store/cart.html", items=items, total=_cart_total(items))


@store.post("/cart/change/<int:product_id>")
def change_cart(product_id: int):
    cart = _cart()
    try:
        quantity = int(request.form.get("quantity", "1"))
    except (TypeError, ValueError):
        quantity = 1
    if "remove" in request.form or quantity <= 0:
        cart.pop(product_id, None)
    elif product_id in cart:
        cart[product_id] = min(quantity, 999)
    _save_cart(cart)
    return _store_redirect("store.cart")


@store.post("/cart/clear")
def clear_cart():
    _save_cart({})
    return _store_redirect("store.cart")


PICKUP_MAPS = {
    "mir": {
        "map_url": "https://yandex.by/maps/org/stroitelny_magazin/107359312058/",
        "map_embed_url": "https://yandex.by/map-widget/v1/org/stroitelny_magazin/107359312058/?ll=26.454361%2C53.456744&z=16",
    },
    "korelichi": {
        "map_url": "https://yandex.by/maps/org/stroymarket/188974079429/",
        "map_embed_url": "https://yandex.by/map-widget/v1/org/stroymarket/188974079429/?ll=26.146320%2C53.573627&z=16",
    },
}


def _pickup_points():
    points = [dict(row) for row in rows("SELECT * FROM pickup_points ORDER BY id")]
    for point in points:
        maps = PICKUP_MAPS.get(point["code"], {})
        point["map_url"] = maps.get("map_url", "")
        point["map_embed_url"] = maps.get("map_embed_url", "")
    return points


def _checkout_context(items: list[dict], form: dict | None = None, errors: list[str] | None = None):
    return {
        "items": items,
        "total": _cart_total(items),
        "points": _pickup_points(),
        "form": form or {},
        "errors": errors or [],
        "price_type": _request_price_type(),
    }


@store.get("/checkout")
def checkout():
    items = _cart_items()
    if not items:
        return _store_redirect("store.cart")
    return _store_page("store/checkout.html", **_checkout_context(items))


@store.post("/checkout")
def place_order():
    items = _cart_items(price_type=_request_price_type())
    if not items:
        return _store_redirect("store.cart")
    points = _pickup_points()
    form = {
        "customer_name": request.form.get("customer_name", "").strip(),
        "customer_phone": request.form.get("customer_phone", "").strip(),
        "customer_email": request.form.get("customer_email", "").strip(),
        "pickup_point": request.form.get("pickup_point", "").strip(),
        "comment": request.form.get("comment", "").strip(),
    }
    errors: list[str] = []
    if _request_price_type() != "retail" and any(
        not item.get("price_available", True) for item in items
    ):
        errors.append("У некоторых товаров не указана выбранная цена. Удалите их из корзины или выберите другой тип цены.")
    if len(form["customer_name"]) < 2 or len(form["customer_name"]) > 120:
        errors.append("Укажите имя покупателя.")
    phone_digits = re.sub(r"\D", "", form["customer_phone"])
    if not re.fullmatch(r"[+0-9()\s-]{7,40}", form["customer_phone"]) or len(phone_digits) < 7:
        errors.append("Укажите корректный телефон.")
    if form["customer_email"] and not re.fullmatch(r"[^\s@]+@[^\s@]+\.[^\s@]+", form["customer_email"]):
        errors.append("Проверьте адрес электронной почты.")
    point = next((item for item in points if item["code"] == form["pickup_point"]), None)
    if point is None:
        errors.append("Выберите пункт выдачи.")
    if len(form["comment"]) > 2000:
        errors.append("Комментарий слишком длинный.")
    if errors:
        return _store_page(
            "store/checkout.html", **_checkout_context(items, form=form, errors=errors)
        ), 400

    db = get_db()
    order_number = f"SM-{datetime.now():%Y%m%d}-{secrets.token_hex(3).upper()}"
    total = _cart_total(items)
    try:
        with db:
            cursor = db.execute(
                """INSERT INTO orders
                   (order_number, customer_name, customer_phone, customer_email,
                    pickup_point_id, comment, status, total)
                   VALUES (?, ?, ?, ?, ?, ?, 'new', ?)""",
                (
                    order_number,
                    form["customer_name"],
                    form["customer_phone"],
                    form["customer_email"],
                    point["id"],
                    form["comment"],
                    total,
                ),
            )
            order_id = int(cursor.lastrowid)
            for item in items:
                db.execute(
                    """INSERT INTO order_items
                       (order_id, product_id, sku, name, quantity, unit_price, line_total)
                       VALUES (?, ?, ?, ?, ?, ?, ?)""",
                    (
                        order_id,
                        item["id"],
                        item["sku"],
                        item["name"],
                        item["quantity"],
                        item["unit_price"],
                        item["line_total"],
                    ),
                )
    except Exception:
        db.rollback()
        raise
    _save_cart({}, _request_cart_token())
    session.pop("cart", None)
    session["last_order_id"] = order_id
    return _store_redirect("store.order_success", order_id=order_id)


@store.get("/order/success")
def order_success():
    order_id = request.args.get("order_id") or session.get("last_order_id")
    try:
        order_id = int(order_id)
    except (TypeError, ValueError):
        abort(404)
    if order_id <= 0:
        abort(404)
    order = get_db().execute(
        """SELECT o.*, p.name AS pickup_name, p.address AS pickup_address
           FROM orders o JOIN pickup_points p ON p.id = o.pickup_point_id
           WHERE o.id = ?""",
        (order_id,),
    ).fetchone()
    if order is None:
        abort(404)
    items = rows("SELECT * FROM order_items WHERE order_id = ? ORDER BY id", (order_id,))
    return _store_page(
        "store/success.html", order=dict(order), items=[dict(item) for item in items]
    )


@store.get("/info/<page>")
def info(page: str):
    if page not in INFO_PAGES:
        abort(404)
    content = INFO_PAGES[page]
    return _store_page(
        "store/info.html",
        page=page,
        title=content["title"],
        paragraphs=content["paragraphs"],
        points=_pickup_points() if page in {"contacts", "delivery"} else [],
        price_export=page == "price-list",
    )


def _order_with_items(row) -> dict:
    order = dict(row)
    order["items"] = [
        dict(item)
        for item in rows("SELECT * FROM order_items WHERE order_id = ? ORDER BY id", (order["id"],))
    ]
    return order


def _all_orders() -> list[dict]:
    order_rows = rows(
        """SELECT o.*, p.name AS pickup_name, p.address AS pickup_address
           FROM orders o JOIN pickup_points p ON p.id = o.pickup_point_id
           ORDER BY o.id DESC"""
    )
    return [_order_with_items(row) for row in order_rows]


@admin.get("/orders")
def orders():
    return render_template("admin/orders.html", orders=_all_orders(), statuses=ORDER_STATUSES)


@admin.post("/orders/<int:order_id>/status")
def update_order_status(order_id: int):
    status = request.form.get("status", "")
    if status not in ORDER_STATUSES:
        abort(400)
    db = get_db()
    cursor = db.execute(
        "UPDATE orders SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        (status, order_id),
    )
    db.commit()
    if cursor.rowcount == 0:
        abort(404)
    return redirect(url_for("admin.orders"))


@orders_api.get("/orders")
def list_orders():
    return jsonify({"orders": _all_orders()})


@orders_api.get("/orders/<int:order_id>")
def get_order(order_id: int):
    row = get_db().execute(
        """SELECT o.*, p.name AS pickup_name, p.address AS pickup_address
           FROM orders o JOIN pickup_points p ON p.id = o.pickup_point_id
           WHERE o.id = ?""",
        (order_id,),
    ).fetchone()
    if row is None:
        return jsonify({"error": "Заказ не найден"}), 404
    return jsonify(_order_with_items(row))
