from __future__ import annotations

import tempfile
import unittest
from pathlib import Path

from app import create_app


class StorefrontDeliveryTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.app = create_app(
            {
                "TESTING": True,
                "DATABASE": str(Path(self.temp_dir.name) / "delivery-test.db"),
                "MAX_PRODUCTS": 5000,
            }
        )
        self.client = self.app.test_client()

    def tearDown(self):
        self.temp_dir.cleanup()

    def make_product(self, delivery_cost, price=100, delivery_time=None):
        payload = {
            "sku": "DEL-1",
            "name": "Товар с доставкой",
            "retail_price": price,
            "delivery_cost": delivery_cost,
        }
        if delivery_time is not None:
            payload["delivery_time"] = delivery_time
        response = self.client.post(
            "/api/products",
            json=payload,
        )
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        return response.get_json()["id"]

    def add_to_cart(self, product_id, quantity=1):
        response = self.client.post(
            f"/store/cart/add/{product_id}", data={"quantity": quantity}
        )
        self.assertEqual(response.status_code, 302)
        return self.client.get("/store/cart")

    def submit_order(self):
        response = self.client.post(
            "/store/checkout",
            data={
                "customer_name": "Иван Тестовый",
                "customer_phone": "+375 29 123-45-67",
                "contact_channels": ["sms"],
                "pickup_point": "mir",
            },
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        orders = self.client.get("/api/orders").get_json()["orders"]
        self.assertEqual(len(orders), 1)
        return response, orders[0]

    def test_product_delivery_display_formats_date_and_highlights_amount(self):
        product_id = self.make_product(
            "бесплатно от суммы 300 руб.",
            delivery_time="2026-12-23T00:00:00",
        )
        for path in ("/store/", f"/store/product/{product_id}"):
            body = self.client.get(path).get_data(as_text=True)
            delivery_line = body.split('<p class="product-delivery">', 1)[1].split("</p>", 1)[0]
            self.assertIn("23-12-2026", delivery_line)
            self.assertNotIn("00:00:00", delivery_line)
            self.assertNotIn("23.12.2026", delivery_line)
            self.assertNotIn("2026-12-23T00:00:00", delivery_line)
            self.assertIn("Бесплатно от суммы", delivery_line)
            self.assertNotIn("бесплатно от суммы", delivery_line)
            self.assertIn('<strong class="delivery-amount">300 руб.</strong>', delivery_line)

    def test_manager_delivery_cost_wording_is_explicit(self):
        product_id = self.make_product(
            "уточняйте у менеджера",
            delivery_time="5 дн",
        )
        for path in ("/store/", f"/store/product/{product_id}"):
            body = self.client.get(path).get_data(as_text=True)
            delivery_line = body.split('<p class="product-delivery">', 1)[1].split("</p>", 1)[0]
            self.assertIn("Стоимость доставки уточняйте у менеджера", delivery_line)
            self.assertNotIn("5 дн · уточняйте у менеджера", delivery_line)
        catalog = self.client.get("/store/").get_data(as_text=True)
        self.assertIn("Стоимость доставки уточняйте у менеджера", catalog)
        self.assertNotIn("Стоимость доставки уточняйте у менеджера (1)", catalog)

    def test_fixed_delivery_is_a_separate_line_and_is_added_to_total(self):
        product_id = self.make_product("20 руб.")
        cart = self.add_to_cart(product_id)
        body = cart.get_data(as_text=True)
        self.assertIn("Доставка:", body)
        self.assertIn("20.00 BYN", body)
        self.assertIn("120.00 BYN", body)
        self.assertIn("20 руб.", body)

        _response, order = self.submit_order()
        self.assertEqual(order["order_type"], "order")
        self.assertEqual(order["delivery_cost"], 20.0)
        self.assertEqual(order["items_total"], 100.0)
        self.assertEqual(order["total"], 120.0)

    def test_free_delivery_is_displayed_as_free(self):
        product_id = self.make_product("Бесплатно")
        cart = self.add_to_cart(product_id)
        self.assertIn("Бесплатно", cart.get_data(as_text=True))

        _response, order = self.submit_order()
        self.assertEqual(order["delivery_cost"], 0.0)
        self.assertEqual(order["total"], 100.0)

    def test_free_from_threshold_is_checked_against_goods_subtotal(self):
        product_id = self.make_product("бесплатно от суммы 300 руб.", price=350)
        cart = self.add_to_cart(product_id)
        self.assertIn("Бесплатно", cart.get_data(as_text=True))
        _response, order = self.submit_order()
        self.assertEqual(order["order_type"], "order")
        self.assertEqual(order["delivery_cost"], 0.0)
        self.assertEqual(order["total"], 350.0)

    def test_unmet_free_from_threshold_creates_preorder(self):
        product_id = self.make_product("бесплатно от суммы 300 руб.", price=200)
        cart = self.add_to_cart(product_id)
        self.assertIn("Предзаказ", cart.get_data(as_text=True))
        self.assertIn("Товары без доставки", cart.get_data(as_text=True))
        _response, order = self.submit_order()
        self.assertEqual(order["order_type"], "preorder")
        self.assertEqual(order["status"], "preorder")
        self.assertIsNone(order["delivery_cost"])
        self.assertEqual(order["total"], 200.0)

    def test_manager_delivery_amount_allows_buyer_to_finalize_same_preorder(self):
        product_id = self.make_product("уточняйте у менеджера")
        self.add_to_cart(product_id)
        response, order = self.submit_order()
        self.assertEqual(order["order_type"], "preorder")
        self.assertIsNone(order["delivery_cost"])
        success = self.client.get(response.headers["Location"])
        self.assertIn("Предзаказ отправлен менеджеру", success.get_data(as_text=True))

        admin_response = self.client.post(
            f"/admin/orders/{order['id']}/status",
            data={"delivery_cost": "25"},
        )
        self.assertEqual(admin_response.status_code, 302)
        approved = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertEqual(approved["delivery_cost"], 25.0)
        self.assertEqual(approved["total"], 125.0)
        self.assertTrue(approved["can_finalize"])
        admin_page = self.client.get("/admin/orders").get_data(as_text=True)
        self.assertNotIn("Условия из файла:", admin_page)
        self.assertNotIn("Покупатель может подтвердить заказ по секретной ссылке", admin_page)

        success = self.client.get(
            f"/store/order/success?order_id={order['id']}&token={order['customer_token']}"
        )
        self.assertIn("Оформить заказ и отправить менеджеру", success.get_data(as_text=True))
        final_response = self.client.post(
            f"/store/preorder/{order['id']}/finalize",
            data={
                "customer_token": order["customer_token"],
                "customer_name": "Иван Тестовый",
                "customer_phone": "+375 29 123-45-67",
                "pickup_point": "mir",
            },
        )
        self.assertEqual(final_response.status_code, 302, final_response.get_data(as_text=True))
        finalized = self.client.get(f"/api/orders/{order['id']}").get_json()
        self.assertEqual(finalized["order_type"], "order")
        self.assertEqual(finalized["status"], "new")
        self.assertEqual(finalized["total"], 125.0)
        self.assertEqual(len(self.client.get("/api/orders").get_json()["orders"]), 1)


if __name__ == "__main__":
    unittest.main()
