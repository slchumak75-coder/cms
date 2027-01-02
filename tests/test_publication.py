from __future__ import annotations

import io
import re
import tempfile
import unittest
from pathlib import Path

import openpyxl

from app import create_app
from database import get_db


class PublicationWorkflowTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.database = str(Path(self.temp_dir.name) / "publication.db")
        self.app = create_app(
            {
                "TESTING": True,
                "DATABASE": self.database,
                "MAX_PRODUCTS": 5000,
            }
        )
        self.client = self.app.test_client()

    def tearDown(self):
        self.temp_dir.cleanup()

    def upload(
        self, sku="A-1", name="Черновик", price="10", filename="review.xlsx"
    ):
        workbook = openpyxl.Workbook()
        sheet = workbook.active
        sheet.append(["Артикул", "Наименование", "Розничная цена", "Остаток товара"])
        sheet.append([sku, name, price, "В наличии"])
        output = io.BytesIO()
        workbook.save(output)
        output.seek(0)
        response = self.client.post(
            "/api/import",
            data={"file": (output, filename)},
            content_type="multipart/form-data",
        )
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        return response.get_json()

    def cms_product(self, sku="A-1"):
        result = self.client.get("/api/products", query_string={"search": sku}).get_json()
        return next(product for product in result["products"] if product["sku"] == sku)

    def store_body(self):
        response = self.client.get("/store/")
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))
        return response.get_data(as_text=True)

    def test_xlsx_is_staged_and_each_publish_updates_the_site(self):
        self.upload(name="Черновик")
        product = self.cms_product()
        self.assertNotIn("Черновик", self.store_body())
        self.assertEqual(self.client.get(f"/store/product/{product['id']}").status_code, 404)

        published = self.client.post("/api/publish")
        self.assertEqual(published.status_code, 200, published.get_data(as_text=True))
        self.assertEqual(published.get_json()["site_count"], 1)
        self.assertIn("Черновик", self.store_body())
        self.assertEqual(self.client.get(f"/store/product/{product['id']}").status_code, 200)

        self.upload(name="Обновлённый черновик", price="20")
        self.assertEqual(self.cms_product()["name"], "Обновлённый черновик")
        body = self.store_body()
        self.assertIn("Черновик", body)
        self.assertNotIn("Обновлённый черновик", body)

        self.assertEqual(self.client.post("/api/publish").status_code, 200)
        body = self.store_body()
        self.assertNotIn("Черновик", body)
        self.assertIn("Обновлённый черновик", body)

    def test_publish_selects_one_import_even_when_filenames_match(self):
        first = self.upload(
            sku="YP-1", name="Товар Ю-Пласт", filename="supplier.xlsx"
        )
        second = self.upload(
            sku="TD-1", name="Товар ТД Комплект", filename="supplier.xlsx"
        )
        self.assertNotEqual(first["import_id"], second["import_id"])

        # The latest workbook is the default publish target.  A repeated
        # filename must not make the other supplier's product eligible.
        published = self.client.post("/api/publish")
        self.assertEqual(published.status_code, 200, published.get_data(as_text=True))
        payload = published.get_json()
        self.assertEqual(payload["import_id"], second["import_id"])
        self.assertEqual(payload["published_count"], 1)
        body = self.store_body()
        self.assertIn("Товар ТД Комплект", body)
        self.assertNotIn("Товар Ю-Пласт", body)
        self.assertEqual(self.client.get("/api/products").get_json()["total"], 2)

        # The history action can publish an older workbook explicitly.
        old = self.client.post(
            "/api/publish", json={"import_id": first["import_id"]}
        )
        self.assertEqual(old.status_code, 200, old.get_data(as_text=True))
        self.assertEqual(old.get_json()["published_count"], 1)
        body = self.store_body()
        self.assertIn("Товар Ю-Пласт", body)
        self.assertNotIn("Товар ТД Комплект", body)

        # This is the reported clear -> import -> publish workflow.
        self.assertEqual(self.client.post("/api/clear-site").status_code, 200)
        latest = self.client.post("/api/publish")
        self.assertEqual(latest.status_code, 200, latest.get_data(as_text=True))
        self.assertEqual(latest.get_json()["import_id"], second["import_id"])
        body = self.store_body()
        self.assertIn("Товар ТД Комплект", body)
        self.assertNotIn("Товар Ю-Пласт", body)
        self.assertEqual(self.client.get("/api/products").get_json()["total"], 2)

    def test_legacy_duplicate_filename_is_not_guessed(self):
        first = self.upload(
            sku="OLD-YP", name="Старый Ю-Пласт", filename="same.xlsx"
        )
        self.upload(sku="OLD-TD", name="Старый ТД", filename="same.xlsx")
        with self.app.app_context():
            db = get_db()
            # Simulate a database from before import_products existed.
            db.execute("DROP TABLE import_products")
            db.execute("ALTER TABLE imports DROP COLUMN products_linked")
            db.commit()

        restarted = create_app({"TESTING": True, "DATABASE": self.database})
        restarted_client = restarted.test_client()
        with restarted.app_context():
            db = get_db()
            self.assertEqual(
                db.execute("SELECT COUNT(*) FROM import_products").fetchone()[0], 0
            )
            self.assertEqual(
                db.execute(
                    "SELECT COUNT(*) FROM imports WHERE products_linked = 0"
                ).fetchone()[0],
                2,
            )

        # A filename is not proof of membership when it was uploaded twice.
        unknown = restarted_client.post(
            "/api/publish", json={"import_id": first["import_id"]}
        )
        self.assertEqual(unknown.status_code, 400)
        self.assertEqual(
            restarted_client.get("/api/publication").get_json()["site_count"], 0
        )

        # A fresh import has exact links and remains publishable.
        fresh = self.upload(
            sku="NEW-TD", name="Новый ТД Комплект", filename="new.xlsx"
        )
        published = restarted_client.post("/api/publish")
        self.assertEqual(published.status_code, 200, published.get_data(as_text=True))
        self.assertEqual(published.get_json()["import_id"], fresh["import_id"])
        body = restarted_client.get("/store/").get_data(as_text=True)
        self.assertIn("Новый ТД Комплект", body)
        self.assertNotIn("Старый Ю-Пласт", body)
        self.assertNotIn("Старый ТД", body)

    def test_cms_edit_after_import_waits_for_publish(self):
        self.upload(name="Опубликованное название")
        product = self.cms_product()
        self.assertEqual(self.client.post("/api/publish").status_code, 200)

        updated = self.client.put(
            f"/api/products/{product['id']}", json={"name": "Новое название в CMS"}
        )
        self.assertEqual(updated.status_code, 200)
        self.assertIn("Опубликованное название", self.store_body())
        self.assertNotIn("Новое название в CMS", self.store_body())

        self.assertEqual(self.client.post("/api/publish").status_code, 200)
        self.assertIn("Новое название в CMS", self.store_body())

    def test_clear_site_preserves_cms_orders_and_site_settings(self):
        created = self.client.post(
            "/api/products",
            json={"sku": "KEEP-1", "name": "Товар для заказа", "retail_price": 10},
        )
        self.assertEqual(created.status_code, 201)
        product_id = created.get_json()["id"]
        self.assertEqual(self.client.post("/api/publish").status_code, 200)
        self.assertEqual(
            self.client.post(f"/store/cart/add/{product_id}", data={"quantity": 1}).status_code,
            302,
        )
        order_response = self.client.post(
            "/store/checkout",
            data={
                "customer_name": "Тестовый Покупатель",
                "customer_phone": "+375 29 123-45-67",
                "contact_channels": ["sms"],
                "pickup_point": "mir",
            },
        )
        self.assertEqual(order_response.status_code, 302, order_response.get_data(as_text=True))
        orders_before = self.client.get("/api/orders").get_json()["orders"]
        self.assertEqual(len(orders_before), 1)
        content_before = self.client.get("/api/site-content").get_json()

        cleared = self.client.post("/api/clear-site")
        self.assertEqual(cleared.status_code, 200, cleared.get_data(as_text=True))
        self.assertEqual(cleared.get_json()["cleared_count"], 1)
        self.assertEqual(cleared.get_json()["site_count"], 0)
        self.assertEqual(cleared.get_json()["cms_count"], 1)
        self.assertNotIn("Товар для заказа", self.store_body())
        self.assertEqual(self.client.get(f"/store/product/{product_id}").status_code, 404)

        # The source catalog and all non-product site data remain available.
        self.assertEqual(self.client.get("/api/products").get_json()["total"], 1)
        self.assertEqual(
            self.client.get("/api/export?format=json&published=1").get_json(), []
        )
        self.assertEqual(len(self.client.get("/api/export?format=json").get_json()), 1)
        self.assertEqual(len(self.client.get("/api/orders").get_json()["orders"]), 1)
        self.assertEqual(self.client.get("/api/site-content").get_json(), content_before)
        self.assertEqual(self.client.get("/store/info/about").status_code, 200)
        with self.app.app_context():
            db = get_db()
            self.assertEqual(db.execute("SELECT COUNT(*) FROM products").fetchone()[0], 1)
            self.assertEqual(db.execute("SELECT COUNT(*) FROM orders").fetchone()[0], 1)
            self.assertEqual(db.execute("SELECT COUNT(*) FROM order_items").fetchone()[0], 1)
            self.assertEqual(db.execute("SELECT COUNT(*) FROM site_products").fetchone()[0], 0)

        # Clearing is reversible through the explicit publish action.
        self.assertEqual(self.client.post("/api/publish").status_code, 200)
        self.assertIn("Товар для заказа", self.store_body())

    def test_cleared_site_stays_empty_after_restart(self):
        self.upload(name="Сохранённый черновик")
        self.assertEqual(self.client.post("/api/publish").status_code, 200)
        self.assertEqual(self.client.post("/api/clear-site").status_code, 200)

        restarted = create_app({"TESTING": True, "DATABASE": self.database})
        body = restarted.test_client().get("/store/").get_data(as_text=True)
        self.assertNotIn("Сохранённый черновик", body)
        self.assertEqual(restarted.test_client().get("/api/products").get_json()["total"], 1)
        self.assertEqual(restarted.test_client().get("/api/publication").get_json()["site_count"], 0)

    def test_embedded_images_have_a_separate_published_snapshot(self):
        created = self.client.post(
            "/api/products", json={"sku": "IMG-1", "name": "Изображение"}
        )
        product_id = created.get_json()["id"]
        with self.app.app_context():
            db = get_db()
            db.execute(
                "UPDATE products SET image_url = ? WHERE id = ?",
                (f"/api/products/{product_id}/image", product_id),
            )
            db.execute(
                "INSERT INTO product_images(product_id, mime_type, data) VALUES(?, ?, ?)",
                (product_id, "image/png", b"old-image"),
            )
            db.commit()
        self.assertEqual(self.client.post("/api/publish").status_code, 200)
        site_image_url = f"/api/products/{product_id}/image?site=1"
        self.assertEqual(self.client.get(site_image_url).data, b"old-image")
        self.assertIn("site=1", self.store_body())

        with self.app.app_context():
            db = get_db()
            db.execute(
                "UPDATE product_images SET data = ? WHERE product_id = ?",
                (b"new-image", product_id),
            )
            db.commit()
        self.assertEqual(self.client.get(site_image_url).data, b"old-image")
        self.assertEqual(
            self.client.get(f"/api/products/{product_id}/image").data, b"new-image"
        )

        self.assertEqual(self.client.post("/api/publish").status_code, 200)
        self.assertEqual(self.client.get(site_image_url).data, b"new-image")
        self.assertEqual(self.client.post("/api/clear-site").status_code, 200)
        self.assertEqual(self.client.get(site_image_url).status_code, 404)
        self.assertEqual(
            self.client.get(f"/api/products/{product_id}/image").status_code, 200
        )

    def test_existing_catalog_is_snapshotted_only_once(self):
        created = self.client.post(
            "/api/products", json={"sku": "OLD-1", "name": "Старый каталог"}
        )
        self.assertEqual(created.status_code, 201)
        with self.app.app_context():
            db = get_db()
            db.execute("DROP TABLE site_product_images")
            db.execute("DROP TABLE site_products")
            db.execute("DELETE FROM settings WHERE key = 'catalog_publication'")
            db.commit()

        restarted = create_app({"TESTING": True, "DATABASE": self.database})
        restarted_client = restarted.test_client()
        self.assertEqual(restarted_client.get("/api/publication").get_json()["site_count"], 1)
        self.assertIn("Старый каталог", restarted_client.get("/store/").get_data(as_text=True))
        self.assertEqual(restarted_client.post("/api/clear-site").status_code, 200)

        restarted_again = create_app({"TESTING": True, "DATABASE": self.database})
        self.assertEqual(
            restarted_again.test_client().get("/api/publication").get_json()["site_count"], 0
        )
        self.assertEqual(restarted_again.test_client().get("/api/products").get_json()["total"], 1)

    def test_cms_product_reads_require_admin_in_review_mode(self):
        self.upload(name="Черновик")
        product = self.cms_product()
        self.app.config.update(ADMIN_AUTH_REQUIRED=True, ADMIN_PASSWORD="secret", CSRF_ENABLED=False)
        self.assertEqual(self.client.get("/api/products").status_code, 401)
        self.assertEqual(self.client.get(f"/api/products/{product['id']}").status_code, 401)
        self.assertEqual(self.client.get("/api/search-suggestions?search=Черновик").status_code, 200)
        login = self.client.post("/admin/login", data={"password": "secret"})
        self.assertEqual(login.status_code, 302)
        self.assertEqual(self.client.get("/api/products").status_code, 200)

    def test_publication_mutations_require_csrf(self):
        self.app.config["CSRF_ENABLED"] = True
        self.assertEqual(self.client.post("/api/publish").status_code, 400)
        self.assertEqual(self.client.post("/api/clear-site").status_code, 400)

        page = self.client.get("/").get_data(as_text=True)
        match = re.search(r'<meta name="csrf-token" content="([^"]+)"', page)
        self.assertIsNotNone(match)
        token = match.group(1)
        response = self.client.post("/api/publish", headers={"X-CSRF-Token": token})
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))


if __name__ == "__main__":
    unittest.main()
