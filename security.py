"""Small, dependency-free security helpers for the local CMS prototype."""
from __future__ import annotations

import hashlib
import hmac
import re
import secrets

from flask import abort, current_app, jsonify, request, session
from markupsafe import Markup, escape
from werkzeug.security import check_password_hash


SAFE_METHODS = {"GET", "HEAD", "OPTIONS", "TRACE"}


def csrf_token() -> str:
    """Return the session-bound token used by forms and the admin JS client."""
    token = session.get("_csrf_token")
    if not isinstance(token, str) or len(token) < 32:
        token = secrets.token_urlsafe(32)
        session["_csrf_token"] = token
    return token


def _csrf_token_for_purpose(purpose: str, value: str) -> str:
    key = str(current_app.config["SECRET_KEY"]).encode("utf-8")
    return hmac.new(
        key, purpose.encode("ascii") + b":" + value.encode("utf-8"), hashlib.sha256
    ).hexdigest()


def csrf_token_for_cart(cart_token: str) -> str:
    """Derive a CSRF token for the cookie-independent storefront cart flow."""
    return _csrf_token_for_purpose("storefront-cart", cart_token)


def csrf_token_for_order(order_token: str) -> str:
    """Derive a CSRF token for a bearer-protected order form."""
    return _csrf_token_for_purpose("storefront-order", order_token)


def csrf_field_for_token(token: str) -> Markup:
    return Markup(
        '<input type="hidden" name="csrf_token" value="{}">'.format(escape(token))
    )


def csrf_field() -> Markup:
    """Render a hidden input without requiring a template macro."""
    return csrf_field_for_token(csrf_token())


def admin_csrf_token() -> str:
    """Return the admin form token appropriate for the deployment mode.

    The signed, cookie-independent nonce is only for the explicitly
    unauthenticated local preview.  Production admin auth keeps the
    session-bound token so the public login page cannot issue admin tokens.
    """
    if current_app.config.get("ADMIN_AUTH_REQUIRED", True):
        return csrf_token()
    nonce = secrets.token_hex(16)
    signature = _csrf_token_for_purpose("admin-form", nonce)
    return f"{nonce}.{signature}"


def admin_csrf_field() -> Markup:
    """Render the admin form token using the standard csrf_token field name."""
    return csrf_field_for_token(admin_csrf_token())


def admin_csrf_token_valid(token: str) -> bool:
    """Validate a preview nonce without reading or creating a session."""
    if current_app.config.get("ADMIN_AUTH_REQUIRED", True):
        return False
    if not isinstance(token, str):
        return False
    match = re.fullmatch(r"([0-9a-f]{32})\.([0-9a-f]{64})", token)
    if match is None:
        return False
    nonce, supplied_signature = match.groups()
    expected = _csrf_token_for_purpose("admin-form", nonce)
    return hmac.compare_digest(supplied_signature, expected)


def csrf_protect():
    """Reject unsafe requests without a valid session-bound CSRF token.

    API clients can use the X-CSRF-Token header instead of a form field.  The
    token is deliberately not accepted from a JSON body alone: browser forms
    and the admin JavaScript both have an explicit, predictable channel for it.
    """
    if not current_app.config.get("CSRF_ENABLED", True):
        return None
    if request.method in SAFE_METHODS:
        return None

    supplied = request.headers.get("X-CSRF-Token", "") or request.form.get(
        "csrf_token", ""
    )
    expected_tokens = [session.get("_csrf_token", "")]
    cart_token = request.values.get("cart", "")
    if (
        request.blueprint == "store"
        and len(cart_token) == 32
        and all(character in "0123456789abcdef" for character in cart_token)
    ):
        expected_tokens.append(csrf_token_for_cart(cart_token))
    order_token = (
        request.form.get("customer_token")
        or request.args.get("token")
        or request.args.get("customer_token")
        or ""
    )
    # A customer token is a credential for the two order-confirmation
    # endpoints, not a general CSRF bypass for every storefront form.
    order_confirmation_endpoint = request.endpoint in {
        "store.confirm_order",
        "store.finalize_preorder",
    }
    if request.blueprint == "store" and order_confirmation_endpoint and order_token:
        expected_tokens.append(csrf_token_for_order(order_token))
    valid = any(
        expected
        and supplied
        and hmac.compare_digest(
            str(supplied).encode("utf-8"), str(expected).encode("utf-8")
        )
        for expected in expected_tokens
    )
    # In the explicitly unauthenticated preview, admin pages also render a
    # signed nonce token.  It keeps forms and the admin JS client usable in
    # an iframe where Lax cookies are not sent on POST, without accepting
    # that token on public storefront endpoints or in authenticated deploys.
    is_admin_request = (
        request.blueprint in {"admin", "orders_api", "site_api", "api"}
        or request.endpoint == "index"
    )
    if valid or (
        is_admin_request and admin_csrf_token_valid(str(supplied))
    ):
        return None

    if request.path.startswith("/api/"):
        return jsonify({"error": "Недействительный CSRF-токен"}), 400
    abort(400, description="Недействительный CSRF-токен. Обновите страницу и попробуйте снова.")


def admin_authenticated() -> bool:
    return session.get("admin_authenticated") is True


def admin_password_valid(candidate: str) -> bool:
    """Check either a Werkzeug password hash or an environment password."""
    if not candidate:
        return False
    password_hash = current_app.config.get("ADMIN_PASSWORD_HASH", "")
    if password_hash:
        try:
            return check_password_hash(password_hash, candidate)
        except (ValueError, TypeError):
            return False
    password = current_app.config.get("ADMIN_PASSWORD", "")
    return bool(password) and hmac.compare_digest(
        str(candidate).encode("utf-8"), str(password).encode("utf-8")
    )
