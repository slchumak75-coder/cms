from __future__ import annotations

import tempfile
import unittest
from pathlib import Path

from app import create_app


class CatalogUiTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.app = create_app(
            {
                "TESTING": True,
                "DATABASE": str(Path(self.temp_dir.name) / "catalog-ui.db"),
                "MAX_PRODUCTS": 5000,
            }
        )
        self.client = self.app.test_client()
        self.products = {}
        self.add_product(
            "A-1",
            "Альфа инструмент",
            category="Инструмент",
            subcategory="Электро",
            brand="BOSCH",
            supplier="Поставщик А",
            retail_price=10,
            wholesale_price=8,
            recommended_price=12,
            stock_state="in_stock",
        )
        self.add_product(
            "A-2",
            "Бета инструмент",
            category="Инструмент",
            subcategory="Электро",
            brand="MAKITA",
            supplier="Поставщик А",
            retail_price=20,
            wholesale_price=15,
            recommended_price=25,
            stock_state="low_stock",
            is_new=1,
        )
        self.add_product(
            "A-3",
            "Гамма сантехника",
            category="Сантехника",
            subcategory="Смесители",
            brand="GROHE",
            supplier="Поставщик Б",
            retail_price=5,
            wholesale_price=4,
            recommended_price=6,
            stock_state="out_of_stock",
        )
        self.add_product(
            "A-4",
            "Дельта инструмент",
            category="Инструмент",
            subcategory="Ручной",
            brand="UNKNOWN",
            supplier="Поставщик Б",
            retail_price=30,
            wholesale_price=25,
            recommended_price=35,
            stock_state="unknown",
        )

    def tearDown(self):
        self.temp_dir.cleanup()

    def add_product(self, sku, name, **fields):
        payload = {"sku": sku, "name": name, **fields}
        response = self.client.post("/api/products", json=payload)
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        self.products[sku] = response.get_json()["id"]

    def catalog(self, query=""):
        response = self.client.get("/store/" + query)
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))
        return response.get_data(as_text=True)

    def test_header_menu_and_filter_controls_are_rendered(self):
        body = self.catalog()
        self.assertIn("shop-header", body)
        self.assertIn("shop-catalog-menu", body)
        self.assertIn("shop-catalog-subcategories", body)
        self.assertIn("Инструмент", body)
        self.assertIn("Электро", body)
        self.assertIn("catalog-filter-form", body)
        self.assertIn("Цена, BYN", body)
        self.assertIn("Наличие", body)
        self.assertIn("Тип цены", body)
        for label in (
            "Акции", "Новости", "О компании", "Доставка", "Партнёры",
            "Контакты", "Сертификаты", "Прайс", "7969", "Сравнить", "Избранное",
            "Акции %", "Хиты продаж",
        ):
            self.assertIn(label, body)
        for label in ("Сначала новые", "Сначала дешевле", "Сначала дороже", "По названию"):
            self.assertIn(label, body)

    def test_catalog_filters_stock_new_and_sorting(self):
        body = self.catalog(
            "?category=Инструмент&subcategory=Электро&stock=available"
            "&price_min=9&price_max=16&price_type=wholesale&sort=price_desc"
        )
        self.assertIn("Найдено: 1", body)
        self.assertIn("Бета инструмент", body)
        self.assertNotIn("Альфа инструмент", body)
        self.assertNotIn("Гамма сантехника", body)
        self.assertNotIn("Дельта инструмент", body)

        body = self.catalog("?sort=price_asc")
        positions = [body.index(name) for name in (
            "Гамма сантехника", "Альфа инструмент", "Бета инструмент", "Дельта инструмент"
        )]
        self.assertEqual(positions, sorted(positions))

        body = self.catalog("?is_new=1")
        self.assertIn("Найдено: 1", body)
        self.assertIn("Бета инструмент", body)
        self.assertNotIn("Альфа инструмент", body)

        body = self.catalog("?stock=on_order")
        self.assertIn("Найдено: 1", body)
        self.assertIn("Дельта инструмент", body)
        body = self.catalog("?stock=out")
        self.assertIn("Найдено: 1", body)
        self.assertIn("Гамма сантехника", body)

    def test_price_filter_uses_the_same_retail_fallback_as_product_cards(self):
        self.add_product(
            "FALLBACK-1", "Только розничная цена", category="Fallback",
            retail_price=7, wholesale_price=None,
        )
        body = self.catalog(
            "?category=Fallback&price_type=wholesale&price_max=9&sort=price_asc"
        )
        self.assertIn("Найдено: 1", body)
        self.assertIn("Только розничная цена", body)
        self.assertIn("розничная", body)

    def test_header_information_pages_and_price_export_are_available(self):
        for page in ("offers", "news", "partners", "certificates", "price-list", "hits", "compare", "favorites"):
            response = self.client.get(f"/store/info/{page}")
            self.assertEqual(response.status_code, 200, page)
        price_page = self.client.get("/store/info/price-list").get_data(as_text=True)
        self.assertIn("Скачать прайс CSV", price_page)
        self.assertEqual(self.client.get("/api/export?format=csv").status_code, 200)

    def test_reset_clears_price_type_and_pagination_preserves_it(self):
        body = self.catalog("?price_type=wholesale&category=Инструмент")
        reset_link = body.split(">Сбросить</a>", 1)[0].rsplit("<a ", 1)[-1]
        self.assertNotIn("price_type", reset_link)
        for number in range(25):
            self.add_product(
                f"PAGE-{number}", f"Страница {number}", category="Инструмент",
                wholesale_price=number + 1,
            )
        paginated = self.catalog("?price_type=wholesale&category=Инструмент&page=1")
        self.assertIn("Страница 1 из 2", paginated)
        self.assertIn("price_type=wholesale", paginated)
        self.assertIn("page=2", paginated)

    def test_selected_price_type_is_used_for_cart_and_order(self):
        product_id = self.products["A-1"]
        response = self.client.post(
            f"/store/cart/add/{product_id}?price_type=wholesale",
            data={"quantity": "2"},
        )
        self.assertEqual(response.status_code, 302)
        self.assertIn("price_type=wholesale", response.headers["Location"])
        cart = self.client.get(response.headers["Location"])
        self.assertIn("16.00 BYN", cart.get_data(as_text=True))

        response = self.client.post(
            "/store/checkout?price_type=wholesale",
            data={
                "customer_name": "Тест Цены",
                "customer_phone": "+375 29 123-45-67",
                "pickup_point": "mir",
            },
        )
        self.assertEqual(response.status_code, 302, response.get_data(as_text=True))
        order = self.client.get("/api/orders").get_json()["orders"][0]
        self.assertEqual(order["total"], 16.0)
        self.assertEqual(order["items"][0]["unit_price"], 8.0)

    def test_pagination_preserves_repeated_filters(self):
        for number in range(25):
            self.add_product(
                f"P-{number}",
                f"Товар пагинации {number:02d}",
                category="Пагинация",
                stock_state="in_stock",
                retail_price=number + 1,
            )
        body = self.catalog("?category=Пагинация&stock=available&stock=out&sort=name&page=1")
        self.assertIn("Страница 1 из 2", body)
        self.assertEqual(body.count("stock=available"), body.count("stock=out"))
        self.assertIn("stock=available&amp;stock=out", body)
        self.assertIn("page=2", body)


if __name__ == "__main__":
    unittest.main()
