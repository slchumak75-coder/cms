from __future__ import annotations

import re
import tempfile
import unittest
from html import unescape
from pathlib import Path

from app import create_app
from security import csrf_token_for_order


class StorefrontOrderSecurityTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.app = create_app(
            {
                "TESTING": True,
                "DATABASE": str(Path(self.temp_dir.name) / "order-security.db"),
                "MAX_PRODUCTS": 5000,
                "PUBLIC_BASE_URL": "https://shop.example",
                # Individual tests enable these controls explicitly.
                "ADMIN_AUTH_REQUIRED": False,
                "CSRF_ENABLED": False,
            }
        )
        self.client = self.app.test_client()
        self.product_id = self.make_product()

    def tearDown(self):
        self.temp_dir.cleanup()

    def make_product(self, delivery_cost=""):
        self.product_counter = getattr(self, "product_counter", 0) + 1
        response = self.client.post(
            "/api/products",
            json={
                "sku": f"SEC-{self.product_counter}",
                "name": "Товар для проверки заказа",
                "retail_price": 100,
                "delivery_cost": delivery_cost,
            },
        )
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        return response.get_json()["id"]

    def add_to_cart(self, product_id=None):
        response = self.client.post(
            f"/store/cart/add/{product_id or self.product_id}", data={"quantity": 1}
        )
        self.assertEqual(response.status_code, 302)

    def place_order(self, channels=None, **overrides):
        data = {
            "customer_name": "Иван Тестовый",
            "customer_phone": "+375 29 999-88-77",
            "customer_email": "buyer@example.com",
            "pickup_point": "mir",
            "contact_channels": channels if channels is not None else ["sms"],
        }
        data.update(overrides)
        response = self.client.post("/store/checkout", data=data)
        return response

    def only_order(self):
        orders = self.client.get("/api/orders").get_json()["orders"]
        self.assertEqual(len(orders), 1)
        return orders[0]

    @staticmethod
    def csrf_from(response):
        match = re.search(r'name="csrf_token" value="([^"]+)"', response.get_data(as_text=True))
        if match is None:
            raise AssertionError("CSRF input not found")
        return match.group(1)

    def order_csrf(self, order):
        # The ordinary-order confirmation form is no longer rendered on success;
        # the protected server endpoint still accepts its bearer-derived token.
        with self.app.app_context():
            return csrf_token_for_order(order["customer_token"])

    def test_channels_are_saved_and_success_masks_contacts(self):
        self.add_to_cart()
        checkout = self.client.get("/store/checkout").get_data(as_text=True)
        self.assertIn("После согласования доставки менеджер отправит Вам ссылку.", checkout)
        self.assertNotIn("менеджер скопирует ссылку и отправит её вручную", checkout)
        self.assertNotIn("Пустое поле канала использует основной телефон или email выше.", checkout)
        response = self.place_order(
            channels=["email", "viber", "telegram", "sms"],
            contact_email="link@example.com",
            contact_viber="+375 29 111-22-33",
            contact_telegram="@buyer_secret",
            contact_sms="+375 29 444-55-66",
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        order = self.only_order()
        self.assertGreaterEqual(len(order["customer_token"]), 32)
        self.assertEqual(
            order["contact_channels"], ["email", "viber", "telegram", "sms"]
        )
        self.assertEqual(order["contact_details"]["telegram"], "@buyer_secret")

        success = self.client.get(response.headers["Location"])
        self.assertEqual(success.status_code, 200)
        body = success.get_data(as_text=True)
        self.assertIn("Товар для проверки заказа", body)
        self.assertIn("100.00 BYN", body)
        self.assertIn("Ссылка будет передана вручную", body)
        self.assertNotIn("Это защищённая страница покупателя", body)
        self.assertNotIn("Товары:", body)
        self.assertNotIn("Подтверждение получения", body)
        self.assertNotIn("Подтвердить заказ", body)
        self.assertNotIn('class="checkout-form order-confirm-form"', body)
        self.assertIn("l***@example.com", body)
        self.assertNotIn("link@example.com", body)
        self.assertNotIn("buyer@example.com", body)
        self.assertNotIn("@buyer_secret", body)
        self.assertNotIn("+375 29 999-88-77", body)
        self.assertNotIn("+375 29 111-22-33", body)
        self.assertNotIn("+375 29 444-55-66", body)

        order_id = order["id"]
        self.assertEqual(
            self.client.get(f"/store/order/success?order_id={order_id}").status_code,
            404,
        )
        self.assertEqual(
            self.client.get(
                f"/store/order/success?order_id={order_id}&token=wrong"
            ).status_code,
            404,
        )

    def test_checkout_uses_main_contacts_and_payment_method(self):
        self.add_to_cart()
        checkout = self.client.get("/store/checkout").get_data(as_text=True)
        self.assertNotIn('class="contact-channel-inputs"', checkout)
        for field in ("contact_email", "contact_viber", "contact_telegram", "contact_sms"):
            self.assertNotIn(f'name="{field}"', checkout)
        self.assertEqual(checkout.count('name="payment_method"'), 2)
        self.assertIn('value="erip"', checkout)
        self.assertIn('value="store"', checkout)
        self.assertIn("ЕРИП", checkout)
        self.assertIn("В магазине", checkout)

        response = self.place_order(
            channels=["email", "viber", "telegram", "sms"],
            payment_method="erip",
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        order = self.only_order()
        self.assertEqual(order["payment_method"], "erip")
        self.assertEqual(order["contact_details"]["email"], "buyer@example.com")
        self.assertEqual(order["contact_details"]["sms"], "+375 29 999-88-77")
        self.assertEqual(order["contact_details"]["telegram"], "+375 29 999-88-77")

        success = self.client.get(response.headers["Location"]).get_data(as_text=True)
        self.assertIn("Способ оплаты", success)
        self.assertIn("ЕРИП", success)
        admin = self.client.get("/admin/orders").get_data(as_text=True)
        self.assertIn("Способ оплаты", admin)
        self.assertIn("ЕРИП", admin)
        customer_block = admin.split('<p class="admin-customer-primary">', 1)[1].split(
            "</p>", 1
        )[0]
        self.assertNotIn("buyer@example.com", customer_block)
        self.assertIn('data-copy-value="+375 29 999-88-77"', customer_block)
        self.assertIn('data-copy-value="buyer@example.com"', admin)
        self.assertIn('class="admin-contact-email">buyer@example.com</span>', admin)
        for channel in ("Viber", "Telegram", "SMS"):
            self.assertIn(channel, admin)
            self.assertNotIn(f"{channel}: +375", admin)

    def test_admin_phone_channels_do_not_repeat_or_show_email(self):
        self.add_to_cart()
        response = self.place_order(channels=["viber"])
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        admin = self.client.get("/admin/orders").get_data(as_text=True)
        self.assertIn("Viber", admin)
        self.assertNotIn("Viber: +375", admin)
        self.assertNotIn("buyer@example.com", admin)
        self.assertNotIn('data-copy-value="buyer@example.com"', admin)
        self.assertIn('data-copy-value="+375 29 999-88-77"', admin)

    def test_channel_and_channel_contact_are_required(self):
        self.add_to_cart()
        response = self.place_order(channels=[])
        self.assertEqual(response.status_code, 400)
        self.assertIn("Выберите хотя бы один способ", response.get_data(as_text=True))
        self.assertEqual(self.client.get("/api/orders").get_json()["orders"], [])

        response = self.place_order(
            channels=["telegram"], contact_telegram="not a username"
        )
        self.assertEqual(response.status_code, 400)
        self.assertIn("username Telegram", response.get_data(as_text=True))
        self.assertEqual(self.client.get("/api/orders").get_json()["orders"], [])

    def test_confirmation_fixes_time_and_pickup_and_rejects_repeat(self):
        self.add_to_cart()
        response = self.place_order()
        self.assertEqual(response.status_code, 302)
        order = self.only_order()
        confirmed = self.client.post(
            f"/store/order/{order['id']}/confirm",
            data={"customer_token": order["customer_token"], "pickup_point": "mir"},
        )
        self.assertEqual(confirmed.status_code, 302, confirmed.get_data(as_text=True))
        first = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertIsNotNone(first["confirmed_at"])
        self.assertEqual(first["confirmed_pickup_point_id"], first["pickup_point_id"])
        self.assertIn("Красноармейская, 36а", first["confirmed_pickup_address"])
        confirmed_page = self.client.get(
            f"/store/order/success?order_id={order['id']}&token={order['customer_token']}"
        )
        self.assertEqual(confirmed_page.status_code, 200)
        confirmed_body = confirmed_page.get_data(as_text=True)
        self.assertNotIn(first["confirmed_at"], confirmed_body)
        self.assertRegex(confirmed_body, r"\d{2}-\d{2}-\d{4} \d{2}:\d{2}:\d{2}")

        repeated = self.client.post(
            f"/store/order/{order['id']}/confirm",
            data={"customer_token": order["customer_token"], "pickup_point": "korelichi"},
        )
        self.assertEqual(repeated.status_code, 409)
        second = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertEqual(second["confirmed_at"], first["confirmed_at"])
        self.assertEqual(second["confirmed_pickup_address"], first["confirmed_pickup_address"])
        self.assertEqual(len(self.client.get("/api/orders").get_json()["orders"]), 1)
        self.assertEqual(
            self.client.post(
                f"/store/order/{order['id']}/confirm",
                data={"customer_token": "bad", "pickup_point": "korelichi"},
            ).status_code,
            404,
        )

    def test_preorder_link_waits_for_delivery_and_finalize_is_not_duplicated(self):
        product_id = self.make_product("уточняйте у менеджера")
        self.add_to_cart(product_id)
        response = self.place_order()
        self.assertEqual(response.status_code, 302)
        order = self.only_order()
        self.assertEqual(order["order_type"], "preorder")
        self.assertEqual(
            self.client.post(
                f"/admin/orders/{order['id']}/send-link",
                data={"channel": "sms", "action": "mark_sent"},
            ).status_code,
            400,
        )
        approved = self.client.post(
            f"/admin/orders/{order['id']}/status", data={"delivery_cost": "25"}
        )
        self.assertEqual(approved.status_code, 302)
        approval_page = self.client.get(response.headers["Location"])
        self.assertEqual(approval_page.status_code, 200)
        self.assertIn("Товары:", approval_page.get_data(as_text=True))
        self.assertIn(
            "Пустое поле канала использует основной телефон или email выше.",
            approval_page.get_data(as_text=True),
        )
        bad_token = self.client.post(
            f"/store/preorder/{order['id']}/finalize",
            data={"customer_token": "wrong"},
        )
        self.assertEqual(bad_token.status_code, 404)
        self.assertEqual(
            self.client.get(f"/api/orders/{order['id']}").get_json()["order_type"],
            "preorder",
        )
        finalized = self.client.post(
            f"/store/preorder/{order['id']}/finalize",
            data={"customer_token": order["customer_token"]},
        )
        self.assertEqual(finalized.status_code, 302, finalized.get_data(as_text=True))
        first = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertEqual(first["order_type"], "order")
        self.assertEqual(first["total"], 125.0)
        self.assertIsNotNone(first["confirmed_at"])
        repeated = self.client.post(
            f"/store/preorder/{order['id']}/finalize",
            data={"customer_token": order["customer_token"]},
        )
        self.assertEqual(repeated.status_code, 409)
        self.assertEqual(len(self.client.get("/api/orders").get_json()["orders"]), 1)

    def test_manual_link_uses_public_absolute_url_and_records_sending(self):
        self.add_to_cart()
        response = self.place_order()
        order = self.only_order()
        sent = self.client.post(
            f"/admin/orders/{order['id']}/mark-sent",
            data={"action": "mark_sent"},
        )
        self.assertEqual(sent.status_code, 200, sent.get_data(as_text=True))
        body = sent.get_data(as_text=True)
        self.assertIn("https://shop.example/store/order/success", body)
        self.assertIn(order["customer_token"], body)
        self.assertIn("Скопировать", body)
        self.assertIn("Отправлена вручную", body)
        self.assertNotIn("admin-link-preview", body)
        self.assertNotIn("Отправить / получить ссылку", body)
        self.assertNotIn(order["created_at"], body)
        self.assertRegex(body, r"\d{2}-\d{2}-\d{4} \d{2}:\d{2}:\d{2}")
        updated = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertIsNotNone(updated["link_sent_at"])
        self.assertNotIn(updated["link_sent_at"], body)

    def test_automatic_link_sending_is_removed(self):
        self.add_to_cart()
        self.place_order(channels=["email"])
        order = self.only_order()
        order_id = order["id"]

        page = self.client.get("/admin/orders").get_data(as_text=True)
        self.assertIn(f'data-copy-target="order-link-{order_id}"', page)
        self.assertNotIn('name="action" value="send"', page)
        self.assertNotIn("admin-link-preview", page)

        for legacy_path in ("send", "link", "send-link"):
            response = self.client.post(
                f"/admin/orders/{order_id}/{legacy_path}",
                data={"channel": "email", "action": "send"},
            )
            self.assertEqual(response.status_code, 400 if legacy_path == "send-link" else 404)
        response = self.client.post(
            f"/admin/orders/{order_id}/send-link", data={"channel": "email"}
        )
        self.assertEqual(response.status_code, 400)
        unchanged = self.client.get(f"/api/orders/{order_id}").get_json()
        self.assertIsNone(unchanged["link_sent_at"])

        # The old manual URL remains compatible, but cannot trigger sending.
        legacy_manual = self.client.post(
            f"/admin/orders/{order_id}/send-link",
            data={"channel": "email", "action": "mark_sent"},
        )
        self.assertEqual(legacy_manual.status_code, 200)
        marked = self.client.get(f"/api/orders/{order_id}").get_json()
        self.assertIsNotNone(marked["link_sent_at"])

    def test_csrf_is_enforced_for_checkout_and_confirmation(self):
        self.add_to_cart()
        self.app.config["CSRF_ENABLED"] = True
        checkout = self.client.get("/store/checkout")
        token = self.csrf_from(checkout)
        data = {
            "customer_name": "Иван Тестовый",
            "customer_phone": "+375 29 999-88-77",
            "pickup_point": "mir",
            "contact_channels": ["sms"],
        }
        self.assertEqual(self.client.post("/store/checkout", data=data).status_code, 400)
        data["csrf_token"] = token
        response = self.client.post("/store/checkout", data=data)
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        order = self.only_order()
        success = self.client.get(response.headers["Location"])
        self.assertEqual(success.status_code, 200)
        csrf = self.order_csrf(order)
        confirm_data = {
            "customer_token": order["customer_token"],
            "pickup_point": "mir",
        }
        self.assertEqual(
            self.client.post(f"/store/order/{order['id']}/confirm", data=confirm_data).status_code,
            400,
        )
        confirm_data["csrf_token"] = csrf
        self.assertEqual(
            self.client.post(f"/store/order/{order['id']}/confirm", data=confirm_data).status_code,
            302,
        )

    def test_csrf_also_works_without_cookies(self):
        self.app.config["CSRF_ENABLED"] = True

        def get(path):
            return self.app.test_client().get(path)

        def post(path, data):
            return self.app.test_client().post(path, data=data)

        catalog = get("/store/")
        html = catalog.get_data(as_text=True)
        action = unescape(re.findall(r'<form method="post" action="([^"]+)"', html)[0])
        csrf = self.csrf_from(catalog)
        response = post(action, {"quantity": "1", "csrf_token": csrf})
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))

        cart = get(response.headers["Location"])
        checkout_url = unescape(
            re.findall(r'href="([^"]*checkout[^"]*)"', cart.get_data(as_text=True))[0]
        )
        checkout = get(checkout_url)
        html = checkout.get_data(as_text=True)
        action = unescape(
            re.findall(r'<form class="checkout-form" method="post" action="([^"]+)"', html)[0]
        )
        csrf = self.csrf_from(checkout)
        response = post(
            action,
            {
                "customer_name": "Иван Тестовый",
                "customer_phone": "+375 29 999-88-77",
                "pickup_point": "mir",
                "contact_channels": ["sms"],
                "csrf_token": csrf,
            },
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        order = self.only_order()

        success = get(response.headers["Location"])
        self.assertEqual(success.status_code, 200)
        self.assertNotIn("Подтвердить заказ", success.get_data(as_text=True))
        response = post(
            f"/store/order/{order['id']}/confirm",
            {
                "customer_token": order["customer_token"],
                "pickup_point": "mir",
                "csrf_token": self.order_csrf(order),
            },
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))

    def test_order_csrf_token_is_scoped_to_order_confirmation(self):
        self.add_to_cart()
        response = self.place_order()
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        order = self.only_order()
        self.app.config["CSRF_ENABLED"] = True

        # A fresh client has no session token. The bearer-derived token is
        # valid for confirmation, but must not authorize unrelated forms.
        fresh = self.app.test_client()
        token = self.order_csrf(order)
        rejected = fresh.post(
            "/store/cart/add/999999",
            data={"customer_token": order["customer_token"], "csrf_token": token},
        )
        self.assertEqual(rejected.status_code, 400)
        rejected = fresh.post(
            "/store/checkout",
            data={"customer_token": order["customer_token"], "csrf_token": token},
        )
        self.assertEqual(rejected.status_code, 400)
        accepted = fresh.post(
            "/store/order/999999/confirm",
            data={"customer_token": order["customer_token"], "csrf_token": token},
        )
        self.assertEqual(accepted.status_code, 404)

    def test_admin_auth_and_admin_csrf(self):
        self.add_to_cart()
        response = self.place_order()
        order = self.only_order()
        self.app.config.update(
            ADMIN_AUTH_REQUIRED=True, ADMIN_PASSWORD="secret", CSRF_ENABLED=True
        )
        client = self.app.test_client()
        self.assertEqual(client.get("/admin/orders").status_code, 302)
        self.assertEqual(client.get("/api/orders").status_code, 401)
        login = client.get("/admin/login")
        self.assertEqual(login.status_code, 200)
        csrf = self.csrf_from(login)
        self.assertEqual(
            client.post(
                "/admin/login", data={"password": "wrong", "csrf_token": csrf}
            ).status_code,
            401,
        )
        logged_in = client.post(
            "/admin/login", data={"password": "secret", "csrf_token": csrf}
        )
        self.assertEqual(logged_in.status_code, 302, logged_in.get_data(as_text=True))
        self.assertEqual(client.get("/admin/orders").status_code, 200)
        self.assertEqual(client.get("/api/orders").status_code, 200)
        self.assertEqual(
            client.post(
                f"/admin/orders/{order['id']}/status", data={"status": "confirmed"}
            ).status_code,
            400,
        )
        admin = client.get("/admin/orders")
        csrf = self.csrf_from(admin)
        self.assertEqual(
            client.post(
                f"/admin/orders/{order['id']}/status",
                data={"status": "confirmed", "csrf_token": csrf},
            ).status_code,
            302,
        )

    def test_admin_status_form_works_without_session_cookie(self):
        self.add_to_cart()
        response = self.place_order()
        self.assertEqual(response.status_code, 302)
        order = self.only_order()
        self.app.config.update(ADMIN_AUTH_REQUIRED=False, CSRF_ENABLED=True)

        # Render the form in one client, then submit with a fresh client that
        # has no session cookie, as happens in a cross-site preview iframe.
        page_client = self.app.test_client()
        admin = page_client.get("/admin/orders")
        self.assertEqual(admin.status_code, 200)
        match = re.search(
            r'name="csrf_token" value="([0-9a-f]{32}\.[0-9a-f]{64})"',
            admin.get_data(as_text=True),
        )
        self.assertIsNotNone(match)
        token = match.group(1)

        post_client = self.app.test_client()
        response = post_client.post(
            f"/admin/orders/{order['id']}/status",
            data={
                "status": order["status"],
                "delivery_cost": "17",
                "csrf_token": token,
            },
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        saved = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertEqual(saved["delivery_cost"], 17)

        marked = post_client.post(
            f"/admin/orders/{order['id']}/mark-sent",
            data={"action": "mark_sent", "csrf_token": token},
        )
        self.assertEqual(marked.status_code, 200, marked.get_data(as_text=True))
        self.assertIsNotNone(
            self.client.get(f"/api/orders/{order['id']}").get_json()["link_sent_at"]
        )

        invalid = self.app.test_client().post(
            f"/admin/orders/{order['id']}/status",
            data={"status": order["status"], "csrf_token": "invalid"},
        )
        self.assertEqual(invalid.status_code, 400)


if __name__ == "__main__":
    unittest.main()
