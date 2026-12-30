#!/usr/bin/env python3
"""End-to-end HTTP check of a RUNNING Python CMS (storefront + admin orders).

Stdlib only. It behaves like a browser: keeps cookies, reads CSRF tokens and
form values from the HTML, and walks the real order flow:
  catalog -> product -> add to cart -> checkout -> place order -> success page
  -> admin login -> admin orders list contains the new order.

Usage (server must already run, see AGENTS.md):
  CMS_ADMIN_PASSWORD=... python3 tests/live_http_check.py http://127.0.0.1:5000

The admin password is read from the environment CMS_ADMIN_PASSWORD (never pass
it on the command line or store it in files). Creates real orders in the target
database: use a throwaway database (CMS_DATABASE=/tmp/...) for this check.
Exit code 0 = all checks passed.
"""
from __future__ import annotations

import http.cookiejar
import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
from html import unescape

BASE = (sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:5000").rstrip("/")
ADMIN_PASSWORD = os.environ.get("CMS_ADMIN_PASSWORD", "")

jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), urllib.request.ProxyHandler({}))
passed = 0
failures: list[str] = []


def request(method: str, path: str, data: dict | None = None, follow: bool = True):
    url = BASE + path
    body = None
    headers = {}
    if data is not None:
        body = urllib.parse.urlencode(data, doseq=True).encode("utf-8")
        headers["Content-Type"] = "application/x-www-form-urlencoded"
    req = urllib.request.Request(url, data=body, method=method, headers=headers)

    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *args, **kwargs):
            return None

    if follow:
        response_opener = opener
    else:
        response_opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(jar), urllib.request.ProxyHandler({}), NoRedirect
        )
    try:
        with response_opener.open(req, timeout=20) as response:
            return response.status, response.geturl(), response.read().decode("utf-8", errors="replace"), response.headers
    except urllib.error.HTTPError as error:
        return error.code, url, error.read().decode("utf-8", errors="replace"), error.headers


def check(name: str, condition: bool, detail: str = "") -> bool:
    global passed
    if condition:
        passed += 1
        print(f"PASS  {name}")
    else:
        failures.append(f"{name}: {detail}")
        print(f"FAIL  {name}: {detail}")
    return condition


def csrf_from(html: str) -> str:
    match = re.search(r'name="csrf_token"\s+value="([^"]+)"', html)
    return unescape(match.group(1)) if match else ""


def main() -> int:
    status, _, body, _ = request("GET", "/api/health")
    check("GET /api/health -> 200 ok", status == 200 and '"ok"' in body, f"{status} {body[:120]}")

    status, _, body, _ = request("GET", "/store/")
    check("GET /store/ -> catalog page", status == 200 and "store-catalog-main" in body, f"status {status}")

    product_ids = list(dict.fromkeys(re.findall(r'href="/store/product/(\d+)[?"]', body)))
    check("catalog lists product links", len(product_ids) > 0, "no /store/product/<id> links")
    if not product_ids:
        return finish()
    added = False
    cart_query = ""
    for product_id in product_ids[:15]:
        status, _, body, _ = request("GET", f"/store/product/{product_id}")
        csrf = csrf_from(body)
        if status != 200 or not csrf:
            continue
        # The form action carries the cart token (?cart=...) that the CSRF token is bound to.
        action = re.search(r'action="(/store/cart/add/\d+[^"]*)"', body)
        action_path = unescape(action.group(1)) if action else f"/store/cart/add/{product_id}"
        status, _, _, _ = request("POST", action_path, {"csrf_token": csrf, "quantity": "2"})
        if status in (200, 302):
            added = True
            token = re.search(r"cart=([a-f0-9]{32})", action_path)
            cart_query = f"?cart={token.group(1)}" if token else ""
            break  # first in-stock product (out-of-stock products answer 409)
    check("add an in-stock product to cart -> 200/302", added, "no product could be added")
    if not added:
        return finish()

    status, _, body, _ = request("GET", "/store/checkout" + cart_query)
    check("GET /store/checkout -> form", status == 200 and 'name="customer_name"' in body, f"status {status}")
    if status != 200:
        return finish()
    csrf = csrf_from(body)
    payment_values = re.findall(r'name="payment_method"\s+value="([^"]+)"', body)
    pickup_values = re.findall(r'name="pickup_point"\s+value="([^"]+)"', body)
    check("checkout offers payment methods and pickup points", bool(payment_values) and bool(pickup_values),
          f"payments={payment_values} pickup={pickup_values}")
    if not (payment_values and pickup_values):
        return finish()

    order_form = {
        "csrf_token": csrf,
        "customer_name": "Тест Live",
        "customer_phone": "+375 29 123-45-67",
        "customer_email": "live-check@example.com",
        "payment_method": payment_values[0],
        "pickup_point": pickup_values[0],
        "comment": "live_http_check",
        # At least one contact channel is required; email needs contact_email.
        "contact_channels": "email",
        "contact_email": "live-check@example.com",
    }
    status, final_url, body, _ = request("POST", "/store/checkout" + cart_query, order_form)
    created = "/order/success" in final_url or "order/success" in body or status == 200 and "Заказ" in body
    check("POST /store/checkout -> order placed (success page)", created and status in (200, 302),
          f"status {status} url {final_url}")

    if not ADMIN_PASSWORD:
        check("admin login (CMS_ADMIN_PASSWORD set)", False, "CMS_ADMIN_PASSWORD is empty")
        return finish()
    status, _, login_page, _ = request("GET", "/admin/login")
    csrf = csrf_from(login_page)
    status, final_url, body, _ = request("POST", "/admin/login",
                                         {"password": ADMIN_PASSWORD, "csrf_token": csrf}, follow=True)
    status, _, orders_body, _ = request("GET", "/admin/orders")
    check("admin login -> orders page", status == 200 and "/admin/login" not in final_url, f"status {status} url {final_url}")
    check("new order is visible in admin orders", "Тест Live" in orders_body, "customer name not found in /admin/orders")
    return finish()


def finish() -> int:
    print(f"\n{passed} passed, {len(failures)} failed")
    if failures:
        print("\n".join(" - " + f for f in failures))
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
