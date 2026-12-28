"""Local storefront prototype and order management for the catalog CMS.

This module is intentionally separate from the existing catalog API.  It adds a
small customer-facing shop at /store/ and an order list at /admin/orders while
keeping the original admin catalog available at /.

The storefront is a local prototype, not a production-ready payment or
authentication system.  Customer data is stored in the local SQLite database.
"""
from __future__ import annotations

import json
import re
import secrets
from datetime import datetime

from flask import Blueprint, abort, jsonify, redirect, render_template, request, session, url_for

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


def _positive_int(value, default: int = 1) -> int:
    try:
        number = int(value)
    except (TypeError, ValueError):
        return default
    return max(1, number)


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


def _cart_items(token: str | None = None) -> list[dict]:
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
        item["line_total"] = round(float(row["retail_price"] or 0) * quantity, 2)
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


def _present_product(row) -> dict:
    product = dict(row)
    product["card_name"] = _catalog_name(product)
    product["delivery_text"] = _delivery_text(product)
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

    def store_url(endpoint: str, **values):
        if endpoint.startswith("store."):
            values.setdefault("cart", token)
        return url_for(endpoint, **values)

    # Override url_for only inside storefront templates. Every store link and
    # form action then carries the token, even if the browser blocks cookies.
    return render_template(
        template, cart_count=_cart_count(token), url_for=store_url, **context
    )


def _store_redirect(endpoint: str, **values):
    token = _request_cart_token()
    if token:
        values.setdefault("cart", token)
    return redirect(url_for(endpoint, **values))


def _store_products(args) -> dict:
    search = (args.get("search") or "").strip()
    selected_category = (args.get("category") or "").strip()
    clauses: list[str] = []
    params: list = []
    for term in search.split():
        folded = term.casefold()
        clauses.append(
            """(
                instr(CASEFOLD(COALESCE(name, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(sku, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(brand, '')), ?) > 0 OR
                instr(CASEFOLD(COALESCE(category, '')), ?) > 0
            )"""
        )
        params.extend([folded] * 4)
    if selected_category:
        clauses.append("CASEFOLD(COALESCE(category, '')) = CASEFOLD(?)")
        params.append(selected_category)
    where = " WHERE " + " AND ".join(clauses) if clauses else ""
    db = get_db()
    total = db.execute(f"SELECT COUNT(*) FROM products{where}", params).fetchone()[0]
    page = _positive_int(args.get("page"), 1)
    page_size = 24
    pages = max(1, (total + page_size - 1) // page_size)
    page = min(page, pages)
    product_rows = db.execute(
        f"SELECT * FROM products{where} ORDER BY id DESC LIMIT ? OFFSET ?",
        (*params, page_size, (page - 1) * page_size),
    ).fetchall()
    category_rows = rows(
        """SELECT category AS name, COUNT(*) AS count FROM products
           WHERE category <> '' GROUP BY category
           ORDER BY count DESC, category COLLATE NOCASE"""
    )
    return {
        "products": [_present_product(row) for row in product_rows],
        "categories": [dict(row) for row in category_rows],
        "total": total,
        "page": page,
        "pages": pages,
        "search": search,
        "selected_category": selected_category,
    }


@store.get("/")
def index():
    return _store_page("store/index.html", **_store_products(request.args))


@store.get("/product/<int:product_id>")
def product(product_id: int):
    row = get_db().execute("SELECT * FROM products WHERE id = ?", (product_id,)).fetchone()
    if row is None:
        abort(404)
    return _store_page("store/product.html", product=_present_product(row))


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
    }


@store.get("/checkout")
def checkout():
    items = _cart_items()
    if not items:
        return _store_redirect("store.cart")
    return _store_page("store/checkout.html", **_checkout_context(items))


@store.post("/checkout")
def place_order():
    items = _cart_items()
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
                        float(item["retail_price"] or 0),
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
