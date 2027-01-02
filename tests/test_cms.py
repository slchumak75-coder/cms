from __future__ import annotations

import io
import tempfile
import unittest
from pathlib import Path

import openpyxl

from app import create_app
from database import get_db, scalar


class CmsTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.app = create_app(
            {
                "TESTING": True,
                "DATABASE": str(Path(self.temp_dir.name) / "test.db"),
                "MAX_PRODUCTS": 5000,
            }
        )
        self.client = self.app.test_client()

    def tearDown(self):
        self.temp_dir.cleanup()

    @staticmethod
    def workbook_bytes(rows, header_row=1):
        workbook = openpyxl.Workbook()
        sheet = workbook.active
        sheet.title = "data"
        for _ in range(header_row - 1):
            sheet.append(["service note"])
        headers = [
            "Поставщик",
            "Название категории",
            "Название подкотегории",
            "Артикул",
            "Наименование",
            "Розничная цена",
            "Остаток товара",
            "Полная характеристика",
        ]
        sheet.append(headers)
        for row in rows:
            sheet.append(row)
        output = io.BytesIO()
        workbook.save(output)
        output.seek(0)
        return output

    def upload(self, rows, filename="test.xlsx", header_row=1):
        return self.client.post(
            "/api/import",
            data={"file": (self.workbook_bytes(rows, header_row), filename)},
            content_type="multipart/form-data",
        )

    def test_import_normalizes_and_upserts_by_sku(self):
        rows = [
            ["Поставщик А", "Инструмент", "Ручной", "A-1", "Товар один", "1 234,56", "В наличии. Много", "Характеристика"],
            [None] * 8,
            ["Поставщик А", "Инструмент", "Ручной", "A-1", "Дубликат", "10", "В наличии", ""],
            ["Поставщик А", "Инструмент", "Ручной", "A-2", None, "10", "В наличии", ""],
            ["Поставщик А", "Инструмент", "Ручной", "A-3", "Товар три", "20", "Нет в наличии", ""],
        ]
        response = self.upload(rows, header_row=3)
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        result = response.get_json()
        self.assertEqual(result["created_count"], 2)
        self.assertEqual(result["updated_count"], 0)
        self.assertEqual(result["skipped_count"], 2)
        self.assertEqual(result["blank_rows"], 1)
        self.assertEqual(result["header_row"], 3)

        products = self.client.get("/api/products").get_json()
        self.assertEqual(products["total"], 2)
        first = self.client.get("/api/products?search=A-1").get_json()["products"][0]
        self.assertEqual(first["retail_price"], 1234.56)
        self.assertEqual(first["stock_state"], "in_stock")
        self.assertEqual(first["source_row"], 4)
        self.assertIn("Поставщик А", first["raw_json"].values())

        second_response = self.upload(rows, header_row=3)
        self.assertEqual(second_response.status_code, 201)
        second = second_response.get_json()
        self.assertEqual(second["created_count"], 0)
        self.assertEqual(second["updated_count"], 2)
        self.assertEqual(self.client.get("/api/products").get_json()["total"], 2)

    def test_y_plast_embedded_images_are_imported(self):
        filename = Path(__file__).resolve().parents[1] / "Ю-Пласт общий загрузочный файл.xlsx"
        with filename.open("rb") as handle:
            response = self.client.post(
                "/api/import",
                data={"file": (handle, filename.name)},
                content_type="multipart/form-data",
            )
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        result = response.get_json()
        self.assertEqual(result["created_count"], 328)
        self.assertEqual(result["embedded_images"], 328)
        self.assertEqual(result["images_imported"], 328)

        with self.app.app_context():
            self.assertEqual(scalar("SELECT COUNT(*) FROM products"), 328)
            self.assertEqual(scalar("SELECT COUNT(*) FROM product_images"), 328)
            product = get_db().execute(
                "SELECT id, image_url FROM products WHERE sku = ?", ("КБ-1-1-1",)
            ).fetchone()
            self.assertIsNotNone(product)
            self.assertTrue(product["image_url"].startswith("/api/products/"))
            image = get_db().execute(
                "SELECT mime_type, data FROM product_images WHERE product_id = ?",
                (product["id"],),
            ).fetchone()
            self.assertEqual(image["mime_type"], "image/png")
            self.assertTrue(image["data"].startswith(b"\x89PNG\r\n\x1a\n"))
            image_url = product["image_url"]

        image_response = self.client.get(image_url)
        self.assertEqual(image_response.status_code, 200)
        self.assertEqual(image_response.content_type, "image/png")
        self.assertTrue(image_response.data.startswith(b"\x89PNG\r\n\x1a\n"))

        with filename.open("rb") as handle:
            repeated = self.client.post(
                "/api/import",
                data={"file": (handle, filename.name)},
                content_type="multipart/form-data",
            )
        self.assertEqual(repeated.status_code, 201)
        self.assertEqual(repeated.get_json()["created_count"], 0)
        self.assertEqual(repeated.get_json()["updated_count"], 328)
        products = self.client.get(
            "/api/products", query_string={"supplier": "Ю-Пласт"}
        ).get_json()
        self.assertEqual(products["total"], 328)

    def test_cyrillic_search_filters_and_crud(self):
        created = self.client.post(
            "/api/products",
            json={
                "sku": "TEST-1",
                "name": "Тестовый товар",
                "category": "Инструмент",
                "brand": "BOSCH",
                "retail_price": "1 234,56",
                "stock_note": "В наличии. Много",
            },
        )
        self.assertEqual(created.status_code, 201, created.get_data(as_text=True))
        product_id = created.get_json()["id"]
        self.assertEqual(created.get_json()["retail_price"], 1234.56)
        self.assertEqual(created.get_json()["stock_state"], "in_stock")

        search = self.client.get("/api/products?search=тестовый").get_json()
        self.assertEqual(search["total"], 1)
        brand = self.client.get("/api/products?brand=bosch").get_json()
        self.assertEqual(brand["total"], 1)
        category = self.client.get("/api/products?category=инструмент").get_json()
        self.assertEqual(category["total"], 1)

        updated = self.client.put(
            f"/api/products/{product_id}",
            json={"name": "Обновлённый товар", "retail_price": "10,50"},
        )
        self.assertEqual(updated.status_code, 200)
        self.assertEqual(updated.get_json()["name"], "Обновлённый товар")
        self.assertEqual(updated.get_json()["retail_price"], 10.5)
        self.assertEqual(updated.get_json()["sku"], "TEST-1")

        duplicate = self.client.post("/api/products", json={"sku": "TEST-1", "name": "Дубль"})
        self.assertEqual(duplicate.status_code, 409)
        self.assertEqual(self.client.delete(f"/api/products/{product_id}").status_code, 200)
        self.assertEqual(self.client.get(f"/api/products/{product_id}").status_code, 404)

    def test_pickup_seed_preserves_natural_autoincrement(self):
        database = self.app.config["DATABASE"]
        with self.app.app_context():
            db = get_db()
            db.execute("UPDATE sqlite_sequence SET seq = 100 WHERE name = 'pickup_points'")
            db.commit()

        restarted = create_app({"TESTING": True, "DATABASE": database})
        with restarted.app_context():
            self.assertEqual(
                scalar("SELECT seq FROM sqlite_sequence WHERE name = 'pickup_points'"),
                100,
            )

        response = restarted.test_client().post(
            "/api/pickup-points",
            json={
                "code": "natural-id",
                "name": "Natural ID",
                "address": "Test address",
                "schedule": "",
                "phone": "",
                "phone_href": "",
                "map_url": "",
                "map_embed_url": "",
            },
        )
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        self.assertEqual(response.get_json()["id"], 101)

    def test_capacity_is_enforced_without_partial_import(self):
        self.app.config["MAX_PRODUCTS"] = 1
        rows = [
            ["П", "К", "П", "A-1", "Первый", "10", "В наличии", ""],
            ["П", "К", "П", "A-2", "Второй", "20", "В наличии", ""],
        ]
        response = self.upload(rows)
        self.assertEqual(response.status_code, 409)
        self.assertEqual(response.get_json()["details"]["projected"], 2)
        self.assertEqual(self.client.get("/api/products").get_json()["total"], 0)

    def test_export_and_template_are_downloadable(self):
        self.client.post("/api/products", json={"sku": "EX-1", "name": "Экспорт"})
        csv_response = self.client.get("/api/export?format=csv")
        self.assertEqual(csv_response.status_code, 200)
        self.assertTrue(csv_response.data.startswith(b"\xef\xbb\xbf"))
        self.assertIn("EX-1".encode(), csv_response.data)
        json_response = self.client.get("/api/export?format=json")
        self.assertEqual(json_response.status_code, 200)
        self.assertEqual(json_response.get_json()[0]["sku"], "EX-1")
        template_response = self.client.get("/api/template")
        self.assertEqual(template_response.status_code, 200)
        self.assertIn("Артикул".encode(), template_response.data)
        self.assertIn("Название категории".encode(), template_response.data)


if __name__ == "__main__":
    unittest.main()
