"""Authenticated API for site content and the separate pickup-point entity."""
from __future__ import annotations

import re
import sqlite3
from urllib.parse import urlsplit

from flask import Blueprint, jsonify, request

from database import get_db
from site_content import (
    SECTION_LABELS,
    SITE_FIELD_DEFINITIONS,
    get_site_content,
    normalize_content,
    save_site_content,
)


site_api = Blueprint("site_api", __name__, url_prefix="/api")

PICKUP_FIELDS = (
    "code", "name", "address", "schedule", "phone", "phone_href",
    "map_url", "map_embed_url",
)


def _error(message: str, status: int = 400):
    return jsonify({"error": message}), status


def _json_object():
    data = request.get_json(silent=True)
    if not isinstance(data, dict):
        return None
    return data


@site_api.get("/site-content")
def site_content():
    return jsonify({
        "content": get_site_content(),
        "fields": SITE_FIELD_DEFINITIONS,
        "sections": SECTION_LABELS,
    })


@site_api.put("/site-content")
def update_site_content():
    data = _json_object()
    if data is None:
        return _error("Ожидается JSON с содержимым сайта")
    incoming = data.get("content", data.get("values"))
    if not isinstance(incoming, dict):
        return _error("Передайте содержимое сайта в поле content")
    current = get_site_content()
    # A partial API update is merged with the saved content.  The editor sends
    # the complete object, while this also makes the endpoint convenient for
    # integrations and regression tests.
    merged_texts = dict(current["texts"])
    if "texts" in incoming:
        if not isinstance(incoming["texts"], dict):
            return _error("texts должно быть объектом")
        merged_texts.update(incoming["texts"])
    merged_pages = dict(current["info_pages"])
    if "info_pages" in incoming:
        if not isinstance(incoming["info_pages"], dict):
            return _error("info_pages должно быть объектом")
        merged_pages.update(incoming["info_pages"])
    merged = {
        "texts": merged_texts,
        "info_pages": merged_pages,
    }
    try:
        content = normalize_content(merged, base=current)
        save_site_content(get_db(), content)
    except ValueError as error:
        return _error(str(error))
    return jsonify({"content": content})


def _valid_map_url(value: str) -> bool:
    if not value:
        return True
    try:
        parsed = urlsplit(value)
    except ValueError:
        return False
    return parsed.scheme in {"http", "https"} and bool(parsed.netloc)


def _pickup_values(data: dict, current: dict | None = None) -> dict[str, str]:
    allowed = set(PICKUP_FIELDS)
    unknown = set(data) - allowed
    if unknown:
        raise ValueError(f"Неизвестные поля пункта выдачи: {', '.join(sorted(unknown))}")
    values = {
        field: str((current or {}).get(field, "") or "")
        for field in PICKUP_FIELDS
    }
    for field in PICKUP_FIELDS:
        if field in data:
            value = data[field]
            if not isinstance(value, str):
                raise ValueError(f"Поле {field} должно быть текстом")
            values[field] = value.strip()
    for field in ("code", "name", "address"):
        if not values[field]:
            raise ValueError(f"Заполните поле {field}")
    if not re.fullmatch(r"[a-z0-9][a-z0-9_-]{0,63}", values["code"]):
        raise ValueError("Код пункта должен содержать латинские буквы, цифры, дефис или подчёркивание")
    for field in ("name", "address", "schedule", "phone", "phone_href"):
        if len(values[field]) > 2000:
            raise ValueError(f"Поле {field} слишком длинное")
    phone_changed = bool(
        current is not None
        and "phone" in data
        and values["phone"] != str(current.get("phone", "") or "").strip()
    )
    href_changed = bool(
        current is not None
        and "phone_href" in data
        and values["phone_href"] != str(current.get("phone_href", "") or "").strip()
    )
    if phone_changed and not href_changed:
        digits = re.sub(r"\D", "", values["phone"])
        values["phone_href"] = ("+" + digits if digits else "") if values["phone"] else ""
    elif values["phone"] and not values["phone_href"]:
        digits = re.sub(r"\D", "", values["phone"])
        values["phone_href"] = "+" + digits if digits else ""
    for field in ("map_url", "map_embed_url"):
        if len(values[field]) > 4000 or not _valid_map_url(values[field]):
            raise ValueError(f"Поле {field} должно содержать корректную HTTP(S) ссылку")
    return values


def _point_row(point_id: int):
    return get_db().execute(
        "SELECT * FROM pickup_points WHERE id = ?", (point_id,)
    ).fetchone()


@site_api.get("/pickup-points")
def pickup_points():
    result = get_db().execute("SELECT * FROM pickup_points ORDER BY id").fetchall()
    return jsonify({"pickup_points": [dict(row) for row in result]})


@site_api.post("/pickup-points")
def create_pickup_point():
    data = _json_object()
    if data is None:
        return _error("Ожидается JSON с данными пункта выдачи")
    try:
        values = _pickup_values(data)
    except ValueError as error:
        return _error(str(error))
    db = get_db()
    try:
        cursor = db.execute(
            """INSERT INTO pickup_points
               (code, name, address, schedule, phone, phone_href, map_url, map_embed_url)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?)""",
            tuple(values[field] for field in PICKUP_FIELDS),
        )
        db.commit()
    except sqlite3.IntegrityError:
        db.rollback()
        return _error("Пункт с таким кодом уже существует", 409)
    return jsonify(dict(_point_row(cursor.lastrowid))), 201


@site_api.put("/pickup-points/<int:point_id>")
def update_pickup_point(point_id: int):
    current = _point_row(point_id)
    if current is None:
        return _error("Пункт выдачи не найден", 404)
    data = _json_object()
    if data is None:
        return _error("Ожидается JSON с данными пункта выдачи")
    try:
        values = _pickup_values(data, dict(current))
    except ValueError as error:
        return _error(str(error))
    db = get_db()
    try:
        db.execute(
            """UPDATE pickup_points SET code = ?, name = ?, address = ?,
               schedule = ?, phone = ?, phone_href = ?, map_url = ?,
               map_embed_url = ? WHERE id = ?""",
            (*[values[field] for field in PICKUP_FIELDS], point_id),
        )
        db.commit()
    except sqlite3.IntegrityError:
        db.rollback()
        return _error("Пункт с таким кодом уже существует", 409)
    return jsonify(dict(_point_row(point_id)))


@site_api.delete("/pickup-points/<int:point_id>")
def delete_pickup_point(point_id: int):
    if _point_row(point_id) is None:
        return _error("Пункт выдачи не найден", 404)
    db = get_db()
    referenced = db.execute(
        """SELECT 1 FROM orders
           WHERE pickup_point_id = ? OR confirmed_pickup_point_id = ?
           LIMIT 1""",
        (point_id, point_id),
    ).fetchone()
    if referenced is not None:
        return _error("Нельзя удалить пункт, к которому привязаны заказы", 409)
    db.execute("DELETE FROM pickup_points WHERE id = ?", (point_id,))
    db.commit()
    return jsonify({"ok": True, "id": point_id})
