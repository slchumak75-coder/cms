"""Local storefront prototype and order management for the catalog CMS.

This module is intentionally separate from the existing catalog API.  It adds a
small customer-facing shop at /store/ and an order list at /admin/orders while
keeping the original admin catalog available at /.

The storefront is a local prototype, not a production-ready payment or
messaging-provider integration. Customer data is stored in the local SQLite
database; bearer links and administrative forms have explicit security checks.
"""
from __future__ import annotations

import hmac
import json
import math
import re
import secrets
from datetime import datetime, timezone
from random import Random
from urllib.parse import urlencode, urlsplit

from flask import (
    Blueprint,
    abort,
    current_app,
    flash,
    g,
    jsonify,
    redirect,
    render_template,
    request,
    session,
    url_for,
)
from markupsafe import Markup, escape

from database import get_db, rows
from date_utils import format_date
from site_content import DEFAULT_INFO_PAGES, get_site_content
from security import (
    admin_authenticated,
    admin_password_valid,
    csrf_field_for_token,
    csrf_token,
    csrf_token_for_cart,
    csrf_token_for_order,
)


store = Blueprint("store", __name__, url_prefix="/store")
admin = Blueprint("admin", __name__, url_prefix="/admin")
orders_api = Blueprint("orders_api", __name__, url_prefix="/api")

CONTACT_CHANNEL_OPTIONS = (
    ("email", "Email"),
    ("viber", "Viber"),
    ("telegram", "Telegram"),
    ("sms", "SMS"),
)
CONTACT_CHANNEL_LABELS = dict(CONTACT_CHANNEL_OPTIONS)
CONTACT_CHANNEL_REQUEST_FIELDS = (
    "contact_channels",
    "contact_channels[]",
    "channels",
    "channels[]",
    "contact_channel",
    "send_via",
    "send_channel",
    "channel",
)
PAYMENT_METHOD_OPTIONS = (
    ("erip", "ЕРИП"),
    ("store", "В магазине"),
)
PAYMENT_METHOD_DEFAULT = "store"
PAYMENT_METHOD_VALUES = {value for value, _label in PAYMENT_METHOD_OPTIONS}


def _cms_text(key: str, fallback: str) -> str:
    return get_site_content()["texts"].get(key, fallback)


def _public_channel_options() -> tuple[tuple[str, str], ...]:
    texts = get_site_content()["texts"]
    return tuple(
        (channel, texts.get(f"channels.{channel}_label", label))
        for channel, label in CONTACT_CHANNEL_OPTIONS
    )


def _public_payment_options() -> tuple[tuple[str, str], ...]:
    return tuple(
        (value, _cms_text(f"checkout.payment_{value}", label))
        for value, label in PAYMENT_METHOD_OPTIONS
    )


def _payment_method_label(value) -> str:
    for option, fallback in PAYMENT_METHOD_OPTIONS:
        if value == option:
            return _cms_text(f"checkout.payment_{option}", fallback)
    return _cms_text("checkout.payment_unspecified", "Не указан")


def _utc_now() -> str:
    """Store an unambiguous UTC timestamp for buyer confirmation/sending."""
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def _format_elapsed(seconds: int) -> str:
    """Format elapsed seconds as total hours, minutes and seconds."""
    seconds = max(0, int(seconds))
    hours, remainder = divmod(seconds, 3600)
    minutes, seconds = divmod(remainder, 60)
    return f"{hours:02d}:{minutes:02d}:{seconds:02d}"


def _new_customer_token() -> str:
    # 64 hexadecimal characters: long enough for a bearer link, while keeping
    # the value convenient to copy into SMS and messaging apps.
    return secrets.token_hex(32)


def _parse_contact_channels(value) -> list[str]:
    """Accept form lists, comma-separated values and the old JSON column."""
    if value is None:
        return []
    if isinstance(value, str):
        text = value.strip()
        if not text:
            return []
        if text.startswith("["):
            try:
                value = json.loads(text)
            except (TypeError, json.JSONDecodeError):
                value = []
        else:
            value = re.split(r"[,;\s]+", text)
    if isinstance(value, dict):
        value = list(value)
    if not isinstance(value, (list, tuple, set)):
        value = [value]
    result: list[str] = []
    for item in value:
        channel = str(item or "").strip().lower()
        if channel in CONTACT_CHANNEL_LABELS and channel not in result:
            result.append(channel)
    return result


def _contact_channel_input_values() -> list[str]:
    values: list[str] = []
    for field in CONTACT_CHANNEL_REQUEST_FIELDS:
        values.extend(request.form.getlist(field))
    return values


def _requested_contact_channels() -> list[str]:
    channels: list[str] = []
    for value in _contact_channel_input_values():
        for channel in _parse_contact_channels(value):
            if channel not in channels:
                channels.append(channel)
    return channels


def _has_unknown_contact_channels() -> bool:
    for value in _contact_channel_input_values():
        text = str(value or "").strip()
        candidates = re.split(r"[,;\s]+", text) if text else []
        if text.startswith("["):
            try:
                decoded = json.loads(text)
                candidates = list(decoded) if isinstance(decoded, (list, dict)) else [text]
            except (TypeError, json.JSONDecodeError):
                candidates = [text]
        elif text.startswith("{"):
            try:
                decoded = json.loads(text)
                candidates = list(decoded) if isinstance(decoded, dict) else [text]
            except (TypeError, json.JSONDecodeError):
                candidates = [text]
        for candidate in candidates:
            channel = str(candidate or "").strip().lower()
            if channel and channel not in CONTACT_CHANNEL_LABELS:
                return True
    return False


def _order_contacts(order: dict) -> tuple[list[str], dict[str, str]]:
    """Read both the list column and the per-channel contact JSON column."""
    raw_channels = order.get("contact_channels", "[]")
    if isinstance(raw_channels, str) and raw_channels.strip().startswith("{"):
        try:
            raw_channels = json.loads(raw_channels)
        except (TypeError, json.JSONDecodeError):
            raw_channels = []
    if isinstance(raw_channels, dict):
        channels = [key for key in raw_channels if key in CONTACT_CHANNEL_LABELS]
        details = {key: str(value or "") for key, value in raw_channels.items()}
    else:
        channels = _parse_contact_channels(raw_channels)
        raw_details = order.get("contact_details") or {}
        if isinstance(raw_details, dict):
            details = raw_details
        else:
            try:
                details = json.loads(raw_details)
            except (TypeError, json.JSONDecodeError):
                details = {}
        if not isinstance(details, dict):
            details = {}
        details = {key: str(value or "") for key, value in details.items()}
    # Orders created before per-channel contacts were introduced still have a
    # usable phone/email.  Never invent a Telegram username in that case.
    for channel in channels:
        if details.get(channel):
            continue
        if channel == "email":
            details[channel] = str(order.get("customer_email") or "")
        elif channel in {"sms", "viber", "telegram"}:
            details[channel] = str(order.get("customer_phone") or "")
    return channels, details


def _mask_contact(value: str) -> str:
    """Keep a contact recognisable to its owner without disclosing it."""
    value = str(value or "").strip()
    if not value:
        return ""
    if value.startswith("@"):
        return "@" + "*" * max(3, min(12, len(value) - 1))
    if "@" in value:
        local, domain = value.rsplit("@", 1)
        return (local[:1] or "*") + "***@" + domain
    digits = re.sub(r"\D", "", value)
    if len(digits) >= 7:
        return value[:3] + " *** " + value[-2:]
    return (value[:1] or "*") + "***"


def _order_link(order: dict, channel: str | None = None) -> str:
    """Build an absolute bearer URL, preferably from the public deployment URL."""
    token = str(order.get("customer_token") or "")
    path = url_for("store.order_success", order_id=order["id"], token=token)
    base = str(current_app.config.get("PUBLIC_BASE_URL") or "").rstrip("/")
    url = base + path if base else url_for(
        "store.order_success", order_id=order["id"], token=token, _external=True
    )
    short = str(current_app.config.get("SMS_SHORT_URL") or "")
    if channel == "sms" and short:
        # A shortener is opt-in.  Placeholders avoid guessing how a provider's
        # URL API works; without them the full, working URL is always used.
        from urllib.parse import quote

        try:
            if "{token}" in short or "{order_id}" in short:
                return short.format(token=quote(token, safe=""), order_id=order["id"])
            if "{url}" in short:
                return short.format(url=quote(url, safe=""))
        except (KeyError, ValueError):
            # A malformed optional shortener must not break the order page.
            pass
    return url


ORDER_STATUSES = {
    "preorder": "Предзаказ",
    "new": "Новый",
    "confirmed": "Подтверждён",
    "completed": "Завершён",
    "cancelled": "Отменён",
}
# Kept as a compatibility alias; routes read the CMS value at request time.
INFO_PAGES = DEFAULT_INFO_PAGES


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
    ("shuffle", "Перемешать"),
    ("newest", "Сначала новые"),
    ("price_asc", "Сначала дешевле"),
    ("price_desc", "Сначала дороже"),
    ("name", "По названию"),
)
DEFAULT_SORT = "shuffle"
SHUFFLE_SEED = 202612
STOCK_OPTIONS = (
    ("available", "В наличии"),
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
            f"SELECT 1 FROM site_products WHERE {column} IS NOT NULL LIMIT 1"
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
        f"SELECT * FROM site_products WHERE id IN ({placeholders})", tuple(cart)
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


def _delivery_number(value: str) -> float | None:
    match = re.search(r"\d+(?:[.,]\d+)?", value.replace("\xa0", " "))
    return _parse_price(match.group(0)) if match else None


def _delivery_condition(product: dict) -> dict:
    """Interpret the delivery text imported from the supplier workbook."""
    note = str(product.get("delivery_cost") or "").strip()
    folded = note.casefold()
    condition = {"kind": "none", "note": note, "amount": 0.0, "threshold": None}
    if not note:
        return condition

    number = _delivery_number(note)
    has_free_from = "бесплатн" in folded and re.search(r"(?:^|\s)от(?:\s|$)", folded)
    if has_free_from and number is not None:
        condition.update(kind="conditional", amount=None, threshold=number)
        return condition
    if any(word in folded for word in ("менеджер", "уточн", "соглас")):
        condition.update(kind="manager", amount=None)
        return condition
    if folded.startswith("бесплатн") and number is None:
        condition["kind"] = "free"
        return condition
    if number is not None:
        condition.update(kind="fixed", amount=number)
        return condition
    condition.update(kind="unknown", amount=None)
    return condition


def _cart_delivery(items: list[dict]) -> dict:
    """Calculate delivery for each order line, then aggregate the lines.

    A fixed amount belongs to its product, not to the whole cart.  Thus one
    line can be free while another has its own paid amount.  Unclear terms and
    an unmet free-from threshold still require manager approval.
    """
    subtotal = _cart_total(items)
    calculated_items = []
    notes = []
    pending = False
    cost = 0.0

    for item in items:
        condition = _delivery_condition(item)
        amount = 0.0
        item_pending = False
        if condition["kind"] in {"manager", "unknown"}:
            item_pending = True
        elif condition["kind"] == "fixed":
            amount = round(float(condition["amount"]), 2)
        elif condition["kind"] == "conditional":
            # The supplier's free-from rule is based on the goods subtotal;
            # the resulting decision is still stored on this line.
            if subtotal + 0.000001 < float(condition["threshold"]):
                item_pending = True

        calculated = dict(item)
        calculated["delivery_amount"] = None if item_pending else amount
        calculated["delivery_note"] = condition["note"]
        calculated["delivery_pending"] = item_pending
        calculated["delivery_condition"] = condition
        calculated_items.append(calculated)

        if item_pending:
            pending = True
        else:
            cost += amount
        note = condition["note"]
        if (
            note
            and condition["kind"] not in {"none", "free"}
            and note not in notes
        ):
            notes.append(note)

    cost = round(cost, 2)
    return {
        "status": "preorder" if pending else "order",
        "subtotal": subtotal,
        "cost": None if pending else cost,
        "total": subtotal if pending else round(subtotal + cost, 2),
        "note": " · ".join(notes),
        "requires_manager": pending,
        "items": calculated_items,
    }


def _stored_delivery(items: list[dict], subtotal: float) -> dict:
    """Aggregate delivery snapshots, never a single order-level charge."""
    pending = False
    cost = 0.0
    notes = []
    for item in items:
        if "delivery_amount" in item:
            amount = item["delivery_amount"]
        elif "delivery_cost" in item:
            amount = item["delivery_cost"]
        else:
            # Rows created by older integrations had no delivery snapshot.
            amount = 0.0
        note = str(item.get("delivery_note") or "").strip()
        if (
            note
            and not note.casefold().startswith("бесплатн")
            and note not in notes
        ):
            notes.append(note)
        if amount is None or amount == "":
            pending = True
            continue
        cost += float(amount)
    cost = round(cost, 2)
    return {
        "pending": pending,
        "cost": None if pending else cost,
        "total": subtotal if pending else round(subtotal + cost, 2),
        "note": " · ".join(notes),
    }


def _catalog_name(product: dict) -> str:
    """Remove a trailing SKU from card names without changing source data."""
    name = str(product.get("name") or "")
    sku = str(product.get("sku") or "").strip()
    if not sku:
        return name
    suffix = re.compile(rf"\s*\({re.escape(sku)}\)\s*$", re.IGNORECASE)
    return suffix.sub("", name).rstrip() or name


def _format_delivery_time(value) -> str:
    # Excel date cells are often stored as midnight timestamps; they are
    # date-only values, not a request to display 00:00:00 to the buyer.
    return format_date(value, include_midnight=False)


def _format_delivery_cost(value) -> str:
    text = str(value or "").strip()
    folded = text.casefold()
    if any(word in folded for word in ("менеджер", "уточн", "соглас")):
        return _cms_text("common.delivery_manager", "Стоимость доставки уточняйте у менеджера")
    if folded.startswith("бесплатно"):
        return text[0].upper() + text[1:]
    return text


def _delivery_filter_name(value: str) -> str:
    """Use concise buyer-facing labels without exposing imported amounts."""
    condition = _delivery_condition({"delivery_cost": value})
    if condition["kind"] == "fixed":
        return _cms_text("catalog.filters.delivery_paid", "Платно")
    if condition["kind"] == "conditional":
        return _cms_text(
            "catalog.filters.delivery_free_from", "Бесплатно от суммы"
        )
    return _format_delivery_cost(value)


def _delivery_text(product: dict) -> str:
    parts = [
        _format_delivery_time(product.get("delivery_time")),
        _format_delivery_cost(product.get("delivery_cost")),
    ]
    return " · ".join(part for part in parts if part) or _cms_text(
        "common.delivery_fallback", "уточняется у менеджера"
    )


_DELIVERY_AMOUNT_RE = re.compile(r"\d+(?:[.,]\d+)?\s*руб\.?", re.IGNORECASE)


def _delivery_html(product: dict) -> Markup:
    """Format delivery text and emphasize only its ruble amounts.

    Database values are escaped before the small, fixed highlight markup is
    added, so imported text cannot inject HTML into the storefront.
    """
    text = _delivery_text(product)
    rendered: list[str] = []
    cursor = 0
    for match in _DELIVERY_AMOUNT_RE.finditer(text):
        rendered.append(str(escape(text[cursor:match.start()])))
        rendered.append(
            '<strong class="delivery-amount">'
            + str(escape(match.group(0)))
            + "</strong>"
        )
        cursor = match.end()
    rendered.append(str(escape(text[cursor:])))
    return Markup("".join(rendered))


def _catalog_tree() -> list[dict]:
    """Build the header menu from the categories actually present in SQLite."""
    grouped = rows(
        """SELECT category, subcategory, COUNT(*) AS count FROM site_products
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
    product["delivery_html"] = _delivery_html(product)
    price_type = price_type if price_type in PRICE_FIELDS else "retail"
    product["price_type"] = price_type
    display_price = product.get(PRICE_FIELDS[price_type])
    product["price_fallback"] = display_price is None and price_type != "retail"
    if product["price_fallback"]:
        display_price = product.get("retail_price")
    product["display_price"] = display_price
    product["price_available"] = display_price is not None
    return product


def _safe_catalog_return_to(value: str | None) -> str | None:
    """Allow only local catalog URLs when returning from a product card."""
    if not value:
        return None
    try:
        parsed = urlsplit(value)
    except ValueError:
        return None
    if parsed.scheme or parsed.netloc or parsed.path not in {"/store", "/store/"}:
        return None
    if "\\" in value or any(ord(char) < 32 for char in value):
        return None
    return value


def _store_page(template: str, **context):
    request_token = _request_cart_token()
    token = request_token or secrets.token_hex(16)
    if request_token is None:
        # Migrate a session cart when a page is first rendered without a token.
        # Keep the session fallback as well for non-browser test clients.
        existing = _cart()
        if existing:
            _save_token_cart(token, existing)

    def current_catalog_return_to(product_id=None):
        if request.endpoint != "store.index":
            return None
        target = request.path
        query_items = [
            (key, value)
            for key, values in request.args.lists()
            for value in values
        ]
        if query_items:
            # Re-encode decoded values once.  Using request.query_string here
            # would encode an already percent-encoded browser query twice when
            # the product URL is generated.
            target += "?" + urlencode(query_items)
        if product_id:
            target += f"#product-{product_id}"
        return target

    def store_url(endpoint: str, _preserve_price_type: bool = True, **values):
        if endpoint.startswith("store."):
            values.setdefault("cart", token)
            if _preserve_price_type and "price_type" in request.values:
                values["price_type"] = _request_price_type()
            if endpoint == "store.product" and "return_to" not in values:
                return_to = current_catalog_return_to(values.get("product_id"))
                if return_to:
                    values["return_to"] = return_to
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

    if template == "store/product.html" and not context.get("return_to"):
        context["return_to"] = store_url("store.index")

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
    site_content = get_site_content()
    context.setdefault("site_content", site_content)
    context.setdefault("t", lambda key: site_content["texts"].get(key, key))
    context.setdefault("footer_points", _pickup_points())
    context.setdefault("price_type", _request_price_type())
    if not session.get("cart"):
        # The URL cart token (or the order bearer token on success) lets a guest
        # who blocks cookies submit the same form securely; the HMAC key never
        # leaves the server.
        order = context.get("order") or {}
        order_token = order.get("customer_token", "")
        if order_token:
            context["csrf_field"] = lambda: csrf_field_for_token(
                csrf_token_for_order(order_token)
            )
        else:
            context["csrf_field"] = lambda: csrf_field_for_token(
                csrf_token_for_cart(token)
            )

    # Override url_for only inside storefront templates. Every store link and
    # form action then carries the token, even if the browser blocks cookies.
    return render_template(
        template,
        cart_count=_cart_count(token),
        cart_token=token,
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
    texts = get_site_content()["texts"]
    search = (args.get("search") or "").strip()
    selected_category = (args.get("category") or "").strip()
    selected_subcategory = (args.get("subcategory") or "").strip()
    selected_brand = (args.get("brand") or "").strip()
    selected_supplier = (args.get("supplier") or "").strip()
    selected_delivery = (args.get("delivery") or "").strip()
    price_type = _request_price_type()
    price_column = PRICE_FIELDS[price_type]
    price_value_sql = (
        price_column
        if price_type == "retail"
        else f"COALESCE({price_column}, retail_price)"
    )
    sort = args.get("sort", DEFAULT_SORT)
    if sort not in {value for value, _label in SORT_OPTIONS}:
        sort = DEFAULT_SORT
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
    # The storefront search is intentionally about the product itself.  Broad
    # category matches (for example, "сверление" in a diamond-disc
    # subcategory) must not push unrelated products into a name search.
    search_columns = ("name", "sku")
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
    if selected_delivery == "__blank__":
        clauses.append("TRIM(COALESCE(delivery_cost, '')) = ''")
    elif selected_delivery:
        clauses.append("CASEFOLD(TRIM(COALESCE(delivery_cost, ''))) = CASEFOLD(?)")
        params.append(selected_delivery)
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

    if sort == "shuffle":
        # Fetch a stable source order, then shuffle the complete result set in
        # Python so pagination never duplicates or loses products.
        order_by = "id ASC"
    elif sort == "price_asc":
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
    total = db.execute(f"SELECT COUNT(*) FROM site_products{where}", params).fetchone()[0]
    page_size_raw = args.get("page_size", "20")
    if page_size_raw not in {"20", "100", "all"}:
        page_size_raw = "20"

    if sort == "shuffle":
        product_rows = db.execute(
            f"SELECT * FROM site_products{where} ORDER BY {order_by}", params
        ).fetchall()
        Random(SHUFFLE_SEED).shuffle(product_rows)

    if page_size_raw == "all":
        # "All" intentionally disables pagination and returns the full result set.
        page = 1
        pages = 1
        if sort != "shuffle":
            product_rows = db.execute(
                f"SELECT * FROM site_products{where} ORDER BY {order_by}", params
            ).fetchall()
    else:
        page_size = int(page_size_raw)
        page = _positive_int(args.get("page"), 1)
        pages = max(1, (total + page_size - 1) // page_size)
        page = min(page, pages)
        if sort == "shuffle":
            start = (page - 1) * page_size
            product_rows = product_rows[start:start + page_size]
        else:
            product_rows = db.execute(
                f"SELECT * FROM site_products{where} ORDER BY {order_by} LIMIT ? OFFSET ?",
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
        """SELECT brand AS name, COUNT(*) AS count FROM site_products
           WHERE brand <> '' GROUP BY brand ORDER BY count DESC, brand COLLATE NOCASE"""
    )
    supplier_rows = rows(
        """SELECT supplier AS name, COUNT(*) AS count FROM site_products
           WHERE supplier <> '' GROUP BY supplier ORDER BY count DESC, supplier COLLATE NOCASE"""
    )
    delivery_rows = rows(
        """SELECT TRIM(COALESCE(delivery_cost, '')) AS name, COUNT(*) AS count
           FROM site_products GROUP BY TRIM(COALESCE(delivery_cost, ''))"""
    )
    delivery_options = [
        {
            "value": row["name"] or "__blank__",
            "name": _delivery_filter_name(row["name"]) if row["name"] else texts.get("catalog.filters.not_specified", "Не указано"),
            "count": row["count"],
        }
        for row in delivery_rows
    ]
    delivery_options.sort(
        key=lambda option: (
            2 if option["value"] == "__blank__"
            else 0 if option["name"].casefold() == "бесплатно" else 1,
            option["name"].casefold(),
        )
    )
    price_type_counts = {
        value: db.execute(
            f"SELECT COUNT(*) FROM site_products WHERE {column} IS NOT NULL"
        ).fetchone()[0]
        for value, column in PRICE_FIELDS.items()
    }
    all_price_type_options = tuple(
        (value, texts.get(f"catalog.price_type.{value}", label))
        for value, label in PRICE_TYPE_OPTIONS
    )
    available_price_types = tuple(
        option for option in all_price_type_options if price_type_counts[option[0]]
    )
    sort_options = tuple(
        (value, texts.get(f"catalog.sort.{value}", label))
        for value, label in SORT_OPTIONS
    )
    stock_options = tuple(
        (value, texts.get(f"catalog.stock.{value}", label))
        for value, label in STOCK_OPTIONS
    )
    return {
        "products": [_present_product(row, price_type) for row in product_rows],
        "catalog_menu": catalog_menu,
        "categories": categories,
        "subcategories": subcategories,
        "brands": [dict(row) for row in brand_rows],
        "suppliers": [dict(row) for row in supplier_rows],
        "delivery_options": delivery_options,
        "total": total,
        "page": page,
        "pages": pages,
        "page_size": page_size_raw,
        "page_size_options": (
            ("20", "20"), ("100", "100"),
            ("all", texts.get("catalog.page_size.all", "Все")),
        ),
        "search": search,
        "selected_category": selected_category,
        "selected_subcategory": selected_subcategory,
        "selected_brand": selected_brand,
        "selected_supplier": selected_supplier,
        "selected_delivery": selected_delivery,
        "selected_stock": selected_stock,
        "price_min_raw": price_min_raw,
        "price_max_raw": price_max_raw,
        "price_type": price_type,
        "price_type_options": available_price_types or all_price_type_options[:1],
        "sort": sort,
        "sort_options": sort_options,
        "stock_options": stock_options,
        "is_new": is_new,
        "filter_errors": filter_errors,
    }


@store.get("/")
def index():
    return _store_page("store/index.html", **_store_products(request.args))


@store.get("/product/<int:product_id>")
def product(product_id: int):
    row = get_db().execute("SELECT * FROM site_products WHERE id = ?", (product_id,)).fetchone()
    if row is None:
        abort(404)
    return _store_page(
        "store/product.html",
        product=_present_product(row, _request_price_type()),
        return_to=_safe_catalog_return_to(request.args.get("return_to")),
    )


@store.post("/cart/add/<int:product_id>")
def add_to_cart(product_id: int):
    product = _product_by_id(product_id)
    if product is None:
        abort(404)
    if product["stock_state"] == "out_of_stock":
        abort(409)
    quantity = _positive_int(request.form.get("quantity"), 1)
    cart = _cart()
    cart[product_id] = min(999, cart.get(product_id, 0) + quantity)
    _save_cart(cart)
    return _store_redirect("store.cart")


def _product_by_id(product_id: int):
    return get_db().execute(
        "SELECT id, stock_state FROM site_products WHERE id = ?", (product_id,)
    ).fetchone()


def _order_product_id(item: dict) -> int | None:
    """Map a public snapshot row back to the CMS row for order history.

    Normally both ids are identical.  The fallback by SKU also keeps orders
    valid if a published snapshot outlives a CMS deletion or an id mapping was
    imported from an older database.  order_items stores its own sku/name, so
    a missing CMS row is safe and does not block checkout.
    """
    db = get_db()
    # ids are copied from products and AUTOINCREMENT prevents their reuse, so
    # the id remains a reliable mapping even if an administrator edits a SKU
    # while the older public snapshot is still visible.
    row = db.execute(
        "SELECT id FROM products WHERE id = ?", (item.get("id"),)
    ).fetchone()
    if row is not None:
        return row["id"]
    # Fallback for an older/imported snapshot whose ids were not shared.
    row = db.execute(
        "SELECT id FROM products WHERE sku = ?", (item.get("sku"),)
    ).fetchone()
    return row["id"] if row is not None else None


@store.get("/cart")
def cart():
    items = _cart_items()
    delivery = _cart_delivery(items)
    items = delivery["items"]
    return _store_page(
        "store/cart.html",
        items=items,
        delivery=delivery,
        subtotal=delivery["subtotal"],
        total=delivery["total"],
    )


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


def _pickup_points():
    # Pickup points remain a separate entity.  Contact and map fields live on
    # pickup_points itself, rather than being duplicated in site settings.
    return [dict(row) for row in rows("SELECT * FROM pickup_points ORDER BY id")]

def _checkout_form_data() -> dict:
    def first_value(*names: str) -> str:
        for name in names:
            value = request.form.get(name, "").strip()
            if value:
                return value
        return ""

    channel_fields = CONTACT_CHANNEL_REQUEST_FIELDS
    form = {
        "customer_name": request.form.get("customer_name", "").strip(),
        "customer_phone": first_value("customer_phone", "phone"),
        "customer_email": first_value("customer_email", "email"),
        "pickup_point": request.form.get("pickup_point", "").strip(),
        "comment": request.form.get("comment", "").strip(),
        "payment_method": first_value("payment_method", "payment") or PAYMENT_METHOD_DEFAULT,
        "contact_channels": _requested_contact_channels(),
        "_channels_supplied": any(field in request.form for field in channel_fields),
        "_unknown_channels": _has_unknown_contact_channels(),
    }
    for key, aliases in {
        "contact_email": ("contact_email", "email_for_link"),
        "contact_viber": ("contact_viber", "viber"),
        "contact_telegram": ("contact_telegram", "telegram"),
        "contact_sms": ("contact_sms", "sms"),
        "contact_phone": ("contact_phone", "phone_for_link"),
    }.items():
        form[key] = first_value(*aliases)
    generic_contact = request.form.get("contact", "").strip()
    if not form["customer_email"] and form["contact_email"]:
        form["customer_email"] = form["contact_email"]
    if not form["customer_phone"]:
        # A phone dedicated to SMS/Viber is also a valid general contact phone.
        for value in (
            form["contact_phone"],
            form["contact_sms"],
            form["contact_viber"],
            form["contact_telegram"],
            generic_contact,
        ):
            if _valid_phone(value):
                form["customer_phone"] = value
                break

    details = {
        "email": form["contact_email"] or form["customer_email"] or generic_contact,
        "viber": form["contact_viber"]
        or form["contact_phone"]
        or form["customer_phone"]
        or generic_contact,
        "telegram": form["contact_telegram"]
        or form["contact_phone"]
        or form["customer_phone"]
        or generic_contact,
        "sms": form["contact_sms"]
        or form["contact_phone"]
        or form["customer_phone"]
        or generic_contact,
    }
    form["contact_details"] = {
        channel: value.strip() for channel, value in details.items() if value.strip()
    }
    return form


def _valid_phone(value: str) -> bool:
    digits = re.sub(r"\D", "", value)
    return bool(
        re.fullmatch(r"[+0-9()\s-]{7,40}", value) and len(digits) >= 7
    )


def _validate_checkout_form(
    form: dict, points: list[dict], require_channels: bool = True
):
    errors: list[str] = []
    if len(form["customer_name"]) < 2 or len(form["customer_name"]) > 120:
        errors.append("Укажите имя покупателя.")
    if not _valid_phone(form["customer_phone"]):
        errors.append("Укажите корректный телефон.")
    if form["customer_email"] and not re.fullmatch(
        r"[^\s@]+@[^\s@]+\.[^\s@]+", form["customer_email"]
    ):
        errors.append("Проверьте адрес электронной почты.")
    if (form.get("payment_method") or PAYMENT_METHOD_DEFAULT) not in PAYMENT_METHOD_VALUES:
        errors.append("Выберите способ оплаты: ЕРИП или в магазине.")

    channels = form.get("contact_channels", [])
    if form.get("_unknown_channels"):
        errors.append("Неизвестный способ отправки ссылки.")
    if require_channels and not channels:
        errors.append("Выберите хотя бы один способ отправки ссылки.")
    for channel in channels:
        value = form.get("contact_details", {}).get(channel, "")
        label = CONTACT_CHANNEL_LABELS[channel]
        if not value:
            errors.append(f"Укажите контакт для отправки через {label}.")
        elif channel == "email":
            if not re.fullmatch(r"[^\s@]+@[^\s@]+\.[^\s@]+", value):
                errors.append("Проверьте email для отправки ссылки.")
        elif channel in {"sms", "viber"}:
            if not _valid_phone(value):
                errors.append(f"Укажите корректный телефон для {label}.")
        elif channel == "telegram":
            is_username = bool(re.fullmatch(r"@[A-Za-z0-9_]{3,32}", value))
            if not is_username and not _valid_phone(value):
                errors.append("Укажите телефон или username Telegram (например, @nickname).")

    point = next((item for item in points if item["code"] == form["pickup_point"]), None)
    if point is None:
        errors.append("Выберите пункт выдачи.")
    if len(form["comment"]) > 2000:
        errors.append("Комментарий слишком длинный.")
    return point, errors


def _checkout_context(
    items: list[dict],
    form: dict | None = None,
    errors: list[str] | None = None,
    delivery: dict | None = None,
):
    delivery = delivery or _cart_delivery(items)
    items = delivery["items"]
    form = form or {}
    selected_channels = form.get("contact_channels")
    if selected_channels is None:
        selected_channels = []
    return {
        "items": items,
        "subtotal": delivery["subtotal"],
        "delivery": delivery,
        "total": delivery["total"],
        "points": _pickup_points(),
        "form": form,
        "errors": errors or [],
        "price_type": _request_price_type(),
        "channel_options": _public_channel_options(),
        "selected_channels": selected_channels,
        "payment_options": _public_payment_options(),
        "selected_payment_method": form.get("payment_method") or PAYMENT_METHOD_DEFAULT,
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
    form = _checkout_form_data()
    delivery = _cart_delivery(items)
    items = delivery["items"]
    errors: list[str] = []
    if _request_price_type() != "retail" and any(
        not item.get("price_available", True) for item in items
    ):
        errors.append("У некоторых товаров не указана выбранная цена. Удалите их из корзины или выберите другой тип цены.")
    point, form_errors = _validate_checkout_form(form, points)
    errors.extend(form_errors)
    if errors:
        return _store_page(
            "store/checkout.html",
            **_checkout_context(items, form=form, errors=errors, delivery=delivery),
        ), 400

    db = get_db()
    order_number = f"SM-{datetime.now():%Y%m%d}-{secrets.token_hex(3).upper()}"
    customer_token = _new_customer_token()
    contact_channels = form["contact_channels"]
    contact_details = {
        channel: form["contact_details"].get(channel, "")
        for channel in contact_channels
    }
    is_preorder = delivery["status"] == "preorder"
    total = delivery["total"]
    try:
        with db:
            cursor = db.execute(
                """INSERT INTO orders
                   (order_number, customer_name, customer_phone, customer_email,
                    pickup_point_id, comment, status, total, delivery_cost,
                    delivery_note, order_type, customer_token, contact_channels,
                    contact_details, payment_method)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                (
                    order_number,
                    form["customer_name"],
                    form["customer_phone"],
                    form["customer_email"],
                    point["id"],
                    form["comment"],
                    "preorder" if is_preorder else "new",
                    total,
                    None if is_preorder else delivery["cost"],
                    delivery["note"],
                    "preorder" if is_preorder else "order",
                    customer_token,
                    json.dumps(contact_channels, ensure_ascii=False),
                    json.dumps(contact_details, ensure_ascii=False),
                    form["payment_method"],
                ),
            )
            order_id = int(cursor.lastrowid)
            for item in items:
                db.execute(
                    """INSERT INTO order_items
                       (order_id, product_id, sku, name, quantity, unit_price, line_total,
                        delivery_cost, delivery_note)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                    (
                        order_id,
                        _order_product_id(item),
                        item["sku"],
                        item["name"],
                        item["quantity"],
                        item["unit_price"],
                        item["line_total"],
                        item["delivery_amount"],
                        item["delivery_note"],
                    ),
                )
    except Exception:
        db.rollback()
        raise
    _save_cart({}, _request_cart_token())
    session.pop("cart", None)
    session["last_order_id"] = order_id
    return _store_redirect(
        "store.order_success", order_id=order_id, token=customer_token
    )


def _customer_order_row(order_id: int):
    return get_db().execute(
        """SELECT o.*, p.name AS pickup_name, p.address AS pickup_address
           FROM orders o JOIN pickup_points p ON p.id = o.pickup_point_id
           WHERE o.id = ?""",
        (order_id,),
    ).fetchone()


def _valid_customer_token(order, supplied: str) -> bool:
    expected = str(order["customer_token"] or "")
    supplied = str(supplied or "")
    return bool(
        len(expected) >= 32
        and supplied
        and hmac.compare_digest(
            supplied.encode("utf-8"), expected.encode("utf-8")
        )
    )


def _authorized_customer_order(order_id: int, supplied: str):
    order = _customer_order_row(order_id)
    if order is None or not _valid_customer_token(order, supplied):
        # Do not reveal whether an order id exists when the bearer token is bad.
        abort(404)
    return order


def _order_success_page(
    order_id: int,
    form: dict | None = None,
    errors: list[str] | None = None,
    notice: str | None = None,
):
    order_row = _customer_order_row(order_id)
    if order_row is None:
        abort(404)
    order = _order_with_items(order_row)
    items = order["items"]
    points = _pickup_points()
    order["pickup_code"] = next(
        (point["code"] for point in points if point["id"] == order["pickup_point_id"]),
        "",
    )
    channels = order["contact_channels"]
    form = form or {}
    selected_channels = (
        form.get("contact_channels") if form.get("_channels_supplied") else channels
    )
    return _store_page(
        "store/success.html",
        order=order,
        items=items,
        points=points,
        form=form,
        errors=errors or [],
        notice=notice,
        channel_options=_public_channel_options(),
        selected_channels=selected_channels,
    )


@store.get("/order/success")
def order_success():
    # A session's last_order_id is only a redirect convenience, never an
    # authorization mechanism.  The bearer token is required on every GET.
    order_id = request.args.get("order_id")
    token = request.args.get("token") or request.args.get("customer_token") or ""
    try:
        order_id = int(order_id)
    except (TypeError, ValueError):
        abort(404)
    if order_id <= 0:
        abort(404)
    _authorized_customer_order(order_id, token)
    return _order_success_page(order_id)


def _prepare_saved_order_form(form: dict, order, points: list[dict]):
    """Fill omitted fields from the authorized order, not from the session."""
    order = dict(order)
    existing_channels, existing_details = _order_contacts(order)
    if not form["_channels_supplied"]:
        form["contact_channels"] = existing_channels
    if not any(request.form.get(field, "").strip() for field in ("payment_method", "payment")):
        form["payment_method"] = str(order.get("payment_method") or PAYMENT_METHOD_DEFAULT)
    channel_fields = {
        "email": ("contact_email", "email_for_link", "customer_email", "email", "contact"),
        "viber": (
            "contact_viber", "viber", "contact_phone", "phone_for_link",
            "customer_phone", "phone", "contact",
        ),
        "telegram": (
            "contact_telegram", "telegram", "contact_phone", "phone_for_link",
            "customer_phone", "phone", "contact",
        ),
        "sms": (
            "contact_sms", "sms", "contact_phone", "phone_for_link",
            "customer_phone", "phone", "contact",
        ),
    }
    for channel in form["contact_channels"]:
        # Blank inputs mean “keep the saved contact”, including when the
        # checkboxes are submitted again by the finalize form.
        if not any(request.form.get(field, "").strip() for field in channel_fields[channel]):
            form["contact_details"][channel] = (
                existing_details.get(channel)
                or form["contact_details"].get(channel, "")
            )

    if not form["pickup_point"]:
        form["pickup_point"] = next(
            (point["code"] for point in points if point["id"] == order["pickup_point_id"]),
            "",
        )
    if "comment" not in request.form:
        form["comment"] = str(order.get("comment") or "")
    # Compact confirmation forms need only the token.  Finalize forms may edit
    # these values; omitted values remain unchanged.
    general_fields = {
        "customer_phone": ("customer_phone", "phone"),
        "customer_email": (
            "customer_email", "email", "contact_email", "email_for_link",
        ),
    }
    if "customer_name" not in request.form:
        form["customer_name"] = str(order.get("customer_name") or "")
    for key, aliases in general_fields.items():
        has_general_input = any(
            request.form.get(alias, "").strip() for alias in aliases
        )
        if key == "customer_phone" and not has_general_input:
            # A dedicated valid phone may have been used as the fallback in
            # _checkout_form_data(); do not overwrite that new value.
            has_general_input = any(
                _valid_phone(request.form.get(field, ""))
                for field in (
                    "contact_phone", "phone_for_link", "contact_sms", "sms",
                    "contact_viber", "viber", "contact_telegram", "telegram", "contact",
                )
            )
        if not has_general_input:
            form[key] = str(order.get(key) or "")
    return form


def _confirmation_values(order, point: dict, form: dict) -> tuple:
    confirmed_at = _utc_now()
    return (
        form["customer_name"],
        form["customer_phone"],
        form["customer_email"],
        point["id"],
        form["comment"],
        json.dumps(form["contact_channels"], ensure_ascii=False),
        json.dumps(
            {
                channel: form["contact_details"].get(channel, "")
                for channel in form["contact_channels"]
            },
            ensure_ascii=False,
        ),
        confirmed_at,
        point["id"],
        point["name"],
        point["address"],
        order["id"],
    )


@store.post("/order/<int:order_id>/finalize")
@store.post("/preorder/<int:order_id>/finalize")
def finalize_preorder(order_id: int):
    db = get_db()
    order = db.execute("SELECT * FROM orders WHERE id = ?", (order_id,)).fetchone()
    if order is None:
        abort(404)
    token = (
        request.form.get("customer_token")
        or request.form.get("token")
        or request.args.get("token")
        or request.args.get("customer_token")
        or ""
    )
    _authorized_customer_order(order_id, token)
    if order["confirmed_at"]:
        return _order_success_page(
            order_id, notice="Заказ уже подтверждён. Повторная отправка не требуется."
        ), 409
    if order["order_type"] != "preorder":
        abort(404)
    order_with_items = _order_with_items(order)
    if order_with_items["delivery_pending"] or order_with_items["delivery_cost"] is None:
        return _order_success_page(
            order_id, errors=["Стоимость доставки ещё не согласована менеджером."]
        ), 400

    items = order_with_items["items"]
    points = _pickup_points()
    form = _prepare_saved_order_form(_checkout_form_data(), order, points)
    point, errors = _validate_checkout_form(form, points)
    if errors:
        return _order_success_page(order_id, form=form, errors=errors), 400

    total = order_with_items["total"]
    values = _confirmation_values(order, point, form)
    with db:
        cursor = db.execute(
            """UPDATE orders SET customer_name = ?, customer_phone = ?,
               customer_email = ?, pickup_point_id = ?, comment = ?, status = 'new',
               order_type = 'order', total = ?, contact_channels = ?,
               contact_details = ?, confirmed_at = ?, confirmed_pickup_point_id = ?,
               confirmed_pickup_name = ?, confirmed_pickup_address = ?,
               updated_at = CURRENT_TIMESTAMP
               WHERE id = ? AND order_type = 'preorder' AND confirmed_at IS NULL""",
            (
                values[0], values[1], values[2], values[3], values[4], total,
                values[5], values[6], values[7], values[8], values[9], values[10],
                values[11],
            ),
        )
        if cursor.rowcount != 1:
            db.rollback()
            return _order_success_page(
                order_id, notice="Заказ уже подтверждён. Повторная отправка не требуется."
            ), 409
    session["last_order_id"] = order_id
    return _store_redirect(
        "store.order_success", order_id=order_id, token=order["customer_token"]
    )


@store.post("/preorder/<int:order_id>/confirm")
@store.post("/order/<int:order_id>/confirm")
def confirm_order(order_id: int):
    """Confirm an ordinary order, or finalize an approved preorder."""
    db = get_db()
    order = db.execute("SELECT * FROM orders WHERE id = ?", (order_id,)).fetchone()
    if order is None:
        abort(404)
    token = (
        request.form.get("customer_token")
        or request.form.get("token")
        or request.args.get("token")
        or request.args.get("customer_token")
        or ""
    )
    _authorized_customer_order(order_id, token)
    if order["confirmed_at"]:
        return _order_success_page(
            order_id, notice="Заказ уже подтверждён. Повторная отправка не требуется."
        ), 409
    if order["order_type"] == "preorder":
        return finalize_preorder(order_id)

    points = _pickup_points()
    form = _prepare_saved_order_form(_checkout_form_data(), order, points)
    point, errors = _validate_checkout_form(form, points)
    if errors:
        return _order_success_page(order_id, form=form, errors=errors), 400
    values = _confirmation_values(order, point, form)
    with db:
        cursor = db.execute(
            """UPDATE orders SET customer_name = ?, customer_phone = ?,
               customer_email = ?, pickup_point_id = ?, comment = ?,
               contact_channels = ?, contact_details = ?, confirmed_at = ?,
               confirmed_pickup_point_id = ?, confirmed_pickup_name = ?,
               confirmed_pickup_address = ?, updated_at = CURRENT_TIMESTAMP
               WHERE id = ? AND confirmed_at IS NULL""",
            values,
        )
        if cursor.rowcount != 1:
            db.rollback()
            return _order_success_page(
                order_id, notice="Заказ уже подтверждён. Повторная отправка не требуется."
            ), 409
    session["last_order_id"] = order_id
    return _store_redirect(
        "store.order_success", order_id=order_id, token=order["customer_token"]
    )


@store.get("/info/<page>")
def info(page: str):
    pages = get_site_content()["info_pages"]
    if page not in pages:
        abort(404)
    content = pages[page]
    return _store_page(
        "store/info.html",
        page=page,
        title=content["title"],
        paragraphs=content["paragraphs"],
        points=_pickup_points() if page in {"contacts", "delivery"} else [],
        price_export=page == "price-list",
    )


def _order_with_items(row, include_importer: bool = False) -> dict:
    order = dict(row)
    order["payment_method_label"] = _payment_method_label(order.get("payment_method"))
    if include_importer:
        item_rows = rows(
            """SELECT oi.*, COALESCE(
                   NULLIF(TRIM(product_by_id.importer), ''),
                   NULLIF(TRIM(product_by_sku.importer), ''),
                   ''
               ) AS importer, COALESCE(
                   NULLIF(TRIM(product_by_id.image_url), ''),
                   NULLIF(TRIM(product_by_sku.image_url), ''),
                   ''
               ) AS image_url
               FROM order_items oi
               LEFT JOIN products product_by_id ON product_by_id.id = oi.product_id
               LEFT JOIN products product_by_sku ON product_by_sku.sku = oi.sku
               WHERE oi.order_id = ? ORDER BY oi.id""",
            (order["id"],),
        )
    else:
        item_rows = rows(
            "SELECT * FROM order_items WHERE order_id = ? ORDER BY id",
            (order["id"],),
        )
    order["items"] = []
    legacy_delivery_cost = order.get("delivery_cost")
    legacy_order_type = order.get("order_type")
    for index, item_row in enumerate(item_rows):
        item = dict(item_row)
        # Some older fixtures/integrations inserted an item without a line
        # snapshot.  Inherit the old order amount only for that legacy shape;
        # a genuinely pending preorder has a NULL order amount and stays pending.
        if item.get("delivery_cost") is None and (
            legacy_delivery_cost is not None or legacy_order_type == "order"
        ):
            item["delivery_cost"] = (
                (legacy_delivery_cost if legacy_delivery_cost is not None else 0.0)
                if index == 0
                else 0.0
            )
        # Keep both names: the database column is delivery_cost, while the
        # templates and API use delivery_amount for a numeric line snapshot.
        item["delivery_amount"] = item.get("delivery_cost")
        item["delivery_note"] = str(item.get("delivery_note") or "")
        item["delivery_pending"] = (
            item["delivery_amount"] is None or item["delivery_amount"] == ""
        )
        order["items"].append(item)
    order["items_total"] = round(
        sum(float(item["line_total"] or 0) for item in order["items"]), 2
    )
    if order["items"]:
        stored_delivery = _stored_delivery(order["items"], order["items_total"])
        order["delivery_cost"] = stored_delivery["cost"]
        order["delivery_note"] = stored_delivery["note"]
        order["total"] = stored_delivery["total"]
        order["delivery_pending"] = stored_delivery["pending"]
    else:
        # Do not erase totals on old orders which have no item rows.
        order["delivery_pending"] = (
            legacy_order_type == "preorder" and legacy_delivery_cost is None
        )
    order["can_finalize"] = (
        legacy_order_type == "preorder"
        and not order["delivery_pending"]
        and order["delivery_cost"] is not None
        and not order.get("confirmed_at")
    )
    channels, details = _order_contacts(order)
    order["contact_channels"] = channels
    order["contact_details"] = details
    order["masked_contacts"] = {
        channel: _mask_contact(details.get(channel, "")) for channel in channels
    }
    order["can_send_link"] = not order["delivery_pending"]
    return order


def _as_utc(value: datetime) -> datetime:
    """Treat naive SQLite timestamps as UTC and normalize aware values."""
    if value.tzinfo is None:
        return value.replace(tzinfo=timezone.utc)
    return value.astimezone(timezone.utc)


def _parse_order_datetime(value) -> datetime | None:
    if value is None:
        return None
    if isinstance(value, datetime):
        return _as_utc(value)
    text = str(value).strip()
    if not text:
        return None
    if text.endswith(("Z", "z")):
        text = text[:-1] + "+00:00"
    try:
        return _as_utc(datetime.fromisoformat(text))
    except ValueError:
        return None


def _order_status_statistics() -> dict:
    """Calculate all-time counts and sums for each visible order status."""
    statistics = {
        status: {"count": 0, "total": 0.0} for status in ORDER_STATUSES
    }
    for row in rows("SELECT status, total FROM orders"):
        status = row["status"]
        if status not in statistics:
            continue
        statistics[status]["count"] += 1
        statistics[status]["total"] += float(row["total"] or 0)
    for values in statistics.values():
        values["total"] = round(values["total"], 2)
    return statistics


def _all_orders(
    status: str | None = None, include_importer: bool = False
) -> list[dict]:
    query = """SELECT o.*, p.name AS pickup_name, p.address AS pickup_address
               FROM orders o JOIN pickup_points p ON p.id = o.pickup_point_id"""
    params: tuple[str, ...] = ()
    if status is not None:
        query += " WHERE o.status = ?"
        params = (status,)
    query += " ORDER BY o.id DESC"
    return [
        _order_with_items(row, include_importer=include_importer)
        for row in rows(query, params)
    ]


def _render_admin_orders(
    http_status: int = 200, selected_status: str | None = None
):
    if selected_status is not None and selected_status not in ORDER_STATUSES:
        abort(400, description="Неизвестный статус заказа.")
    order_list = _all_orders(selected_status, include_importer=True)
    now_ms = datetime.now(timezone.utc).timestamp() * 1000
    for order in order_list:
        order["link_url"] = (
            _order_link(order) if order["can_send_link"] and order["customer_token"] else ""
        )
        created_at = _parse_order_datetime(order.get("created_at"))
        created_at_ms = (
            int(created_at.timestamp() * 1000) if created_at is not None else None
        )
        order["created_at_ms"] = created_at_ms if created_at_ms is not None else ""
        if created_at_ms is None:
            order["elapsed_display"] = "—"
        else:
            elapsed_seconds = max(0, int((now_ms - created_at_ms) / 1000))
            order["elapsed_display"] = _format_elapsed(elapsed_seconds)
    rendered = render_template(
        "admin/orders.html",
        orders=order_list,
        statuses=ORDER_STATUSES,
        status_stats=_order_status_statistics(),
        selected_status=selected_status,
        channel_options=CONTACT_CHANNEL_OPTIONS,
    )
    if http_status == 200:
        return rendered
    return rendered, http_status


@admin.route("/login", methods=["GET", "POST"])
def login():
    if not current_app.config.get("ADMIN_AUTH_REQUIRED", True) or admin_authenticated():
        return redirect(url_for("admin.orders"))
    next_url = request.values.get("next", "")
    if (
        not next_url.startswith("/")
        or next_url.startswith("//")
        or "\\" in next_url
    ):
        next_url = url_for("admin.orders")
    error = None
    configured = bool(
        current_app.config.get("ADMIN_PASSWORD_HASH")
        or current_app.config.get("ADMIN_PASSWORD")
    )
    if request.method == "POST":
        if not configured:
            error = "Админ-пароль не настроен. Задайте CMS_ADMIN_PASSWORD или CMS_ADMIN_PASSWORD_HASH."
            status = 503
        elif admin_password_valid(request.form.get("password", "")):
            session.clear()
            session["admin_authenticated"] = True
            # A fresh CSRF token after authentication also rotates the session
            # state that was present on the login form.
            session["_csrf_token"] = csrf_token()
            return redirect(next_url)
        else:
            error = "Неверный пароль администратора."
            status = 401
        return render_template(
            "admin/login.html", error=error, next_url=next_url, configured=configured
        ), status
    return render_template(
        "admin/login.html", error=None, next_url=next_url, configured=configured
    )


@admin.post("/logout")
def logout():
    session.clear()
    return redirect(url_for("admin.login"))


@admin.get("/orders")
def orders():
    return _render_admin_orders(selected_status=request.args.get("status") or None)


@admin.post("/orders/<int:order_id>/mark-sent")
@admin.post("/orders/<int:order_id>/send-link")  # Legacy URL; manual marking only.
def mark_order_link_sent(order_id: int):
    """Record that the manager copied and sent the link manually.

    Automatic email/messenger sending is intentionally not available.  The
    legacy /send-link URL is retained only so old manual forms keep working;
    any attempt to request automatic sending is rejected.
    """
    if request.form.get("action") != "mark_sent":
        abort(
            400,
            description="Автоматическая отправка отключена. Скопируйте ссылку и отправьте её вручную.",
        )

    row = _customer_order_row(order_id)
    if row is None:
        abort(404)
    order = _order_with_items(row)
    if not order["can_send_link"]:
        abort(400, description="Сначала согласуйте стоимость доставки.")
    if not order["customer_token"]:
        abort(400, description="Для заказа не создан секретный токен.")

    db = get_db()
    db.execute(
        "UPDATE orders SET link_sent_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
        (_utc_now(), order_id),
    )
    db.commit()
    return _render_admin_orders()


@admin.post("/orders/<int:order_id>/status")
def update_order_status(order_id: int):
    db = get_db()
    order = db.execute("SELECT * FROM orders WHERE id = ?", (order_id,)).fetchone()
    if order is None:
        abort(404)
    status_supplied = bool(request.form.get("status"))
    status = request.form.get("status") or order["status"]
    if status not in ORDER_STATUSES:
        abort(400)

    # New forms use delivery_mode[item_id] / delivery_cost[item_id].  The
    # original single-field form remains supported for old bookmarks and API
    # clients.  delivery_update=0 lets the current JS change only the status.
    item_delivery = any(
        key.startswith("delivery_mode[") or key.startswith("delivery_cost[")
        for key in request.form.keys()
    )
    legacy_delivery = not item_delivery and (
        "delivery_cost" in request.form or "delivery_mode" in request.form
    )
    if request.form.get("delivery_update") == "0":
        legacy_delivery = False
    order_with_items = _order_with_items(order)
    items = order_with_items["items"]

    if item_delivery:
        for item in items:
            item_id = item["id"]
            mode_key = f"delivery_mode[{item_id}]"
            cost_key = f"delivery_cost[{item_id}]"
            has_mode = mode_key in request.form
            has_cost = cost_key in request.form
            if not has_mode and not has_cost:
                continue
            mode = request.form.get(mode_key) if has_mode else "amount"
            current_amount = item.get("delivery_amount")
            if mode == "free":
                amount = 0.0
            else:
                if has_cost:
                    raw = request.form.get(cost_key, "")
                else:
                    raw = "" if current_amount is None else str(current_amount)
                if not raw.strip():
                    amount = None
                else:
                    amount = _parse_price(raw.strip())
                    if amount is None:
                        abort(400)
            item["delivery_amount"] = amount
            item["delivery_pending"] = amount is None
    elif legacy_delivery:
        # Backward compatibility for the old order-level form.  It approves
        # unresolved lines without erasing an already known amount on another
        # product.  With no pending lines it changes only the first line, which
        # also preserves the old single-item behavior.
        mode = request.form.get("delivery_mode") or ""
        raw = request.form.get("delivery_cost")
        if mode == "free":
            legacy_amount = 0.0
        elif raw is None or not raw.strip():
            legacy_amount = None if order["order_type"] == "preorder" else 0.0
        else:
            legacy_amount = _parse_price(raw.strip())
            if legacy_amount is None:
                abort(400)
        pending_items = [
            item
            for item in items
            if item.get("delivery_amount") is None
            or item.get("delivery_amount") == ""
        ]
        targets = pending_items or items[:1]
        for item in targets:
            item["delivery_amount"] = legacy_amount
            item["delivery_pending"] = legacy_amount is None

    items_total = round(
        sum(float(item["line_total"] or 0) for item in items), 2
    )
    if items:
        stored = _stored_delivery(items, items_total)
        pending = stored["pending"]
        delivery_cost = stored["cost"]
        delivery_note = stored["note"]
        total = stored["total"]
    elif legacy_delivery:
        # Keep the old endpoint useful for an order with no item rows.
        pending = legacy_amount is None
        delivery_cost = legacy_amount
        delivery_note = order["delivery_note"]
        total = round(float(legacy_amount or 0), 2)
    else:
        pending = order_with_items["delivery_pending"]
        delivery_cost = order["delivery_cost"]
        delivery_note = order["delivery_note"]
        total = order["total"]

    order_type = "preorder" if pending else order["order_type"]
    if pending and not status_supplied and order["order_type"] == "order":
        status = "preorder"

    with db:
        if item_delivery or legacy_delivery:
            for item in items:
                db.execute(
                    "UPDATE order_items SET delivery_cost = ?, delivery_note = ? "
                    "WHERE id = ? AND order_id = ?",
                    (
                        item.get("delivery_amount"),
                        str(item.get("delivery_note") or ""),
                        item["id"],
                        order_id,
                    ),
                )
        db.execute(
            """UPDATE orders SET status = ?, order_type = ?, delivery_cost = ?,
               delivery_note = ?, total = ?, updated_at = CURRENT_TIMESTAMP
               WHERE id = ?""",
            (status, order_type, delivery_cost, delivery_note, total, order_id),
        )
    db.commit()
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
