from __future__ import annotations

import re
import tempfile
import unittest
from html import unescape
from pathlib import Path

from app import create_app


class StorefrontTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.app = create_app(
            {
                "TESTING": True,
                "DATABASE": str(Path(self.temp_dir.name) / "store-test.db"),
                "MAX_PRODUCTS": 5000,
            }
        )
        self.client = self.app.test_client()
        created = self.client.post(
            "/api/products",
            json={
                "sku": "SHOP-1",
                "name": "Тестовый строительный товар",
                "category": "Инструмент",
                "retail_price": "10,50",
                "stock_note": "В наличии. Много",
            },
        )
        self.assertEqual(created.status_code, 201, created.get_data(as_text=True))
        self.product_id = created.get_json()["id"]

    def tearDown(self):
        self.temp_dir.cleanup()

    def add_to_cart(self, quantity=2):
        return self.client.post(
            f"/store/cart/add/{self.product_id}", data={"quantity": str(quantity)}
        )

    def test_catalog_cart_checkout_and_admin_order(self):
        catalog = self.client.get("/store/")
        self.assertEqual(catalog.status_code, 200)
        self.assertIn("Тестовый строительный товар", catalog.get_data(as_text=True))

        response = self.add_to_cart(quantity=2)
        self.assertEqual(response.status_code, 302)
        cart = self.client.get("/store/cart")
        self.assertEqual(cart.status_code, 200)
        self.assertIn("21.00", cart.get_data(as_text=True))

        checkout = self.client.get("/store/checkout")
        self.assertEqual(checkout.status_code, 200)
        self.assertIn("Мир", checkout.get_data(as_text=True))
        self.assertIn("Кореличи", checkout.get_data(as_text=True))

        response = self.client.post(
            "/store/checkout",
            data={
                "customer_name": "Иван Тестовый",
                "customer_phone": "+375 29 123-45-67",
                "customer_email": "ivan@example.com",
                "contact_channels": ["sms"],
                "pickup_point": "mir",
                "comment": "Позвонить перед выдачей",
            },
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))

        orders = self.client.get("/api/orders").get_json()["orders"]
        self.assertEqual(len(orders), 1)
        order = orders[0]
        self.assertEqual(order["customer_name"], "Иван Тестовый")
        self.assertEqual(order["pickup_name"], "Мир")
        self.assertEqual(order["status"], "new")
        self.assertEqual(order["total"], 21.0)
        self.assertEqual(order["items"][0]["sku"], "SHOP-1")
        self.assertEqual(order["items"][0]["quantity"], 2)

        success = self.client.get(response.headers["Location"])
        self.assertEqual(success.status_code, 200)
        self.assertIn(order["order_number"], success.get_data(as_text=True))
        admin = self.client.get("/admin/orders")
        self.assertEqual(admin.status_code, 200)
        self.assertIn("Иван Тестовый", admin.get_data(as_text=True))
        self.assertIn("Мир", admin.get_data(as_text=True))

        status_response = self.client.post(
            f"/admin/orders/{order['id']}/status", data={"status": "confirmed"}
        )
        self.assertEqual(status_response.status_code, 302)
        updated = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertEqual(updated["status"], "confirmed")
        self.assertIn("Корзина пуста", self.client.get("/store/cart").get_data(as_text=True))

    def test_cart_has_back_to_store_link(self):
        empty_cart = self.client.get("/store/cart").get_data(as_text=True)
        self.assertIn("← Вернуться в магазин", empty_cart)

        self.assertEqual(self.add_to_cart().status_code, 302)
        cart = self.client.get("/store/cart").get_data(as_text=True)
        match = re.search(r'<a href="([^"]+)">← Вернуться в магазин</a>', cart)
        self.assertIsNotNone(match)
        href = unescape(match.group(1))
        self.assertTrue(href.startswith("/store/?"), href)
        self.assertIn("cart=", href)

    def test_checkout_validation_keeps_cart_and_creates_no_order(self):
        self.assertEqual(self.add_to_cart().status_code, 302)
        response = self.client.post(
            "/store/checkout",
            data={
                "customer_name": "",
                "customer_phone": "123",
                "pickup_point": "unknown",
            },
        )
        self.assertEqual(response.status_code, 400)
        self.assertEqual(self.client.get("/api/orders").get_json()["orders"], [])
        self.assertIn("Тестовый строительный товар", self.client.get("/store/cart").get_data(as_text=True))

    def test_cart_token_and_order_confirmation_work_without_cookies(self):
        catalog = self.app.test_client().get("/store/")
        action = unescape(re.findall(r'<form method="post" action="([^"]+)"', catalog.get_data(as_text=True))[0])
        self.assertIn("cart=", action)

        add_response = self.app.test_client().post(action, data={"quantity": "2"})
        self.assertEqual(add_response.status_code, 302)
        cart_url = add_response.headers["Location"]
        self.assertIn("cart=", cart_url)
        cart = self.app.test_client().get(cart_url)
        self.assertNotIn("Корзина пуста", cart.get_data(as_text=True))

        checkout_url = unescape(
            re.findall(r'href="([^"]*checkout[^"]*)"', cart.get_data(as_text=True))[0]
        )
        checkout = self.app.test_client().get(checkout_url)
        checkout_action = unescape(
            re.findall(
                r'<form class="checkout-form" method="post" action="([^"]+)"',
                checkout.get_data(as_text=True),
            )[0]
        )
        order_response = self.app.test_client().post(
            checkout_action,
            data={
                "customer_name": "Тест Без Кук",
                "customer_phone": "+375 29 123-45-67",
                "contact_channels": ["sms"],
                "pickup_point": "korelichi",
            },
        )
        self.assertEqual(order_response.status_code, 302, order_response.get_data(as_text=True))
        success_url = order_response.headers["Location"]
        self.assertIn("order_id=", success_url)
        success = self.app.test_client().get(success_url)
        self.assertEqual(success.status_code, 200)
        orders = self.app.test_client().get("/api/orders").get_json()["orders"]
        self.assertEqual(len(orders), 1)
        self.assertIn(orders[0]["order_number"], success.get_data(as_text=True))

    def test_catalog_hides_sku_and_shows_delivery(self):
        catalog = self.client.get("/store/").get_data(as_text=True)
        self.assertIn("Доставка: уточняется у менеджера", catalog)

        updated = self.client.put(
            f"/api/products/{self.product_id}",
            json={
                "name": "Тестовый строительный товар (SHOP-1)",
                "delivery_time": "3 дн",
                "delivery_cost": "20 руб.",
                "image_url": "https://example.com/test-product.jpg",
            },
        )
        self.assertEqual(updated.status_code, 200)
        catalog = self.client.get("/store/").get_data(as_text=True)
        self.assertNotIn("Арт. SHOP-1", catalog)
        self.assertNotIn("(SHOP-1)", catalog)
        self.assertIn("Тестовый строительный товар", catalog)
        self.assertIn("Доставка: 3 дн · ", catalog)
        self.assertIn('<strong class="delivery-amount">20 руб.</strong>', catalog)

        detail = self.client.get(f"/store/product/{self.product_id}").get_data(as_text=True)
        self.assertIn("Арт. SHOP-1", detail)
        self.assertIn("(SHOP-1)", detail)
        self.assertIn("Доставка: 3 дн · ", detail)
        self.assertIn('<strong class="delivery-amount">20 руб.</strong>', detail)

    def test_product_image_opens_lightbox(self):
        updated = self.client.put(
            f"/api/products/{self.product_id}",
            json={"image_url": "https://example.com/test-product.jpg"},
        )
        self.assertEqual(updated.status_code, 200)
        detail = self.client.get(f"/store/product/{self.product_id}").get_data(as_text=True)
        self.assertIn('class="product-detail-image-zoom"', detail)
        self.assertIn('data-product-image-zoom', detail)
        self.assertIn('href="https://example.com/test-product.jpg"', detail)
        self.assertIn('<dialog class="product-image-lightbox"', detail)
        self.assertIn('data-product-image-lightbox', detail)
        self.assertIn('data-product-image-close', detail)
        self.assertIn('aria-modal="true"', detail)
        self.assertIn('Увеличить изображение товара', detail)
        self.assertIn('Закрыть увеличенное изображение', detail)

        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        self.assertIn('cursor: zoom-in', css)
        self.assertIn('.product-image-lightbox::backdrop', css)
        script = (Path(__file__).resolve().parents[1] / "static" / "store.js").read_text(encoding="utf-8")
        self.assertIn('productImageDialog.showModal()', script)
        self.assertIn("data-product-image-close", script)

    def test_product_actions_are_buttons_and_manager_note_is_removed(self):
        body = self.client.get(f"/store/product/{self.product_id}").get_data(as_text=True)
        self.assertIn('class="product-cart-link store-button"', body)
        self.assertIn("Перейти в корзину", body)
        self.assertNotIn("Перейти в корзину →", body)
        self.assertNotIn("Срок получения подтвердит менеджер.", body)
        self.assertNotIn("Количество, стоимость и срок получения", body)

        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        form_css = css.split(".add-to-cart-form {", 1)[1].split("}", 1)[0]
        self.assertIn("justify-content: space-between", form_css)
        self.assertIn("width: 100%", form_css)
        cart_css = css.split(".product-cart-link {", 1)[1].split("}", 1)[0]
        self.assertIn("display: inline-flex", cart_css)
        self.assertIn("align-self: end", cart_css)
        back_css = css.split(".product-back-catalog {", 1)[1].split("}", 1)[0]
        self.assertIn("background: var(--store-navy)", back_css)
        self.assertIn("color: #fff", back_css)

    def test_pickup_points_include_yandex_maps(self):
        expected_maps = (
            "https://yandex.by/map-widget/v1/org/stroitelny_magazin/107359312058/?ll=26.454361%2C53.456744&z=16",
            "https://yandex.by/map-widget/v1/org/stroymarket/188974079429/?ll=26.146320%2C53.573627&z=16",
        )
        for path in ("/store/info/contacts", "/store/info/delivery"):
            response = self.client.get(path)
            self.assertEqual(response.status_code, 200)
            body = unescape(response.get_data(as_text=True))
            for map_url in expected_maps:
                self.assertIn(map_url, body)
            self.assertIn("Открыть в Яндекс Картах", body)


if __name__ == "__main__":
    unittest.main()
