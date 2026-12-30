from __future__ import annotations

import json
import tempfile
import unittest
from pathlib import Path

from flask import render_template_string

from app import create_app
from database import get_db


class SiteContentTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.database = str(Path(self.temp_dir.name) / "site-content.db")
        self.app = create_app({"TESTING": True, "DATABASE": self.database})
        self.client = self.app.test_client()

    def tearDown(self):
        self.temp_dir.cleanup()

    def test_defaults_are_stored_and_render_without_visual_changes(self):
        response = self.client.get("/api/site-content")
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))
        payload = response.get_json()
        self.assertEqual(payload["content"]["texts"]["common.site_name"], "СТРОЙМАРКЕТ")
        self.assertEqual(payload["content"]["texts"]["header.phone_display"], "+375(29)1228119")
        self.assertIn("about", payload["content"]["info_pages"])
        self.assertGreater(len(payload["fields"]), 200)
        with self.app.app_context():
            row = get_db().execute(
                "SELECT value FROM settings WHERE key = 'site_content'"
            ).fetchone()
            self.assertIsNotNone(row)
            self.assertEqual(json.loads(row["value"])["texts"]["common.site_name"], "СТРОЙМАРКЕТ")
        body = self.client.get("/store/").get_data(as_text=True)
        self.assertIn("СТРОЙМАРКЕТ", body)
        self.assertIn("+375(29)1228119", body)
        self.assertIn("ООО «МирСтройМаркет»", body)
        self.assertIn("Строительные материалы и товары для ремонта", body)
        with self.app.test_request_context("/store/"):
            blank_template = render_template_string(
                "{{ t('common.site_name') }}|{{ site_content.texts['header.cart'] }}"
            )
            self.assertEqual(blank_template, "СТРОЙМАРКЕТ|Корзина")

    def test_editor_updates_text_pages_and_preserves_them_after_restart(self):
        content = self.client.get("/api/site-content").get_json()["content"]
        content["texts"]["common.site_name"] = "Новый магазин"
        content["texts"]["header.phone_display"] = "+375 29 000-00-00"
        content["texts"]["footer.requisites.organization"] = "ООО «Новый магазин»"
        content["texts"]["catalog.hero.title"] = "Новый заголовок каталога"
        content["texts"]["cart.empty.title"] = "Новая пустая корзина"
        content["info_pages"]["about"]["title"] = "Новая страница о нас"
        content["info_pages"]["about"]["paragraphs"] = ["Первый новый абзац", "Второй новый абзац"]
        response = self.client.put("/api/site-content", json={"content": content})
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))

        home = self.client.get("/store/").get_data(as_text=True)
        self.assertIn("Новый магазин", home)
        self.assertIn("+375 29 000-00-00", home)
        self.assertIn("ООО «Новый магазин»", home)
        self.assertIn("Новый заголовок каталога", home)
        self.assertIn("Новая пустая корзина", self.client.get("/store/cart").get_data(as_text=True))
        about = self.client.get("/store/info/about").get_data(as_text=True)
        self.assertIn("Новая страница о нас", about)
        self.assertIn("Первый новый абзац", about)
        self.assertIn("Второй новый абзац", about)

        # init_db must not overwrite an administrator's saved values.
        restarted = create_app({"TESTING": True, "DATABASE": self.database})
        restarted_body = restarted.test_client().get("/store/").get_data(as_text=True)
        self.assertIn("Новый магазин", restarted_body)
        self.assertIn("Новый заголовок каталога", restarted_body)

    def test_partial_update_and_validation(self):
        response = self.client.put(
            "/api/site-content",
            json={"content": {"texts": {"common.site_name": "Частичное обновление"}}},
        )
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))
        saved = response.get_json()["content"]
        self.assertEqual(saved["texts"]["common.site_name"], "Частичное обновление")
        self.assertEqual(saved["texts"]["header.cart"], "Корзина")
        self.assertIn("about", saved["info_pages"])

        bad = self.client.put(
            "/api/site-content",
            json={"content": {"texts": {"not_a_real_field": "x"}}},
        )
        self.assertEqual(bad.status_code, 400)
        bad_page = self.client.put(
            "/api/site-content",
            json={"content": {"info_pages": {"bad slug": {"title": "x", "paragraphs": []}}}},
        )
        self.assertEqual(bad_page.status_code, 400)

    def test_pickup_points_are_editable_separate_entities(self):
        response = self.client.get("/api/pickup-points")
        self.assertEqual(response.status_code, 200)
        points = response.get_json()["pickup_points"]
        self.assertEqual(len(points), 2)
        self.assertIn("map_embed_url", points[0])
        mir = next(point for point in points if point["code"] == "mir")
        response = self.client.put(
            f"/api/pickup-points/{mir['id']}", json={"phone": "+375 29 111-22-33"}
        )
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))
        updated = response.get_json()
        self.assertEqual(updated["phone_href"], "+375291112233")
        body = self.client.get("/store/info/contacts").get_data(as_text=True)
        self.assertIn("+375 29 111-22-33", body)
        self.assertIn("tel:+375291112233", body)

        created = self.client.post(
            "/api/pickup-points",
            json={
                "code": "test-point",
                "name": "Тестовый пункт",
                "address": "Тестовый адрес",
                "schedule": "Ежедневно",
                "phone": "+375 29 444-55-66",
                "map_url": "https://example.com/map",
            },
        )
        self.assertEqual(created.status_code, 201, created.get_data(as_text=True))
        point_id = created.get_json()["id"]
        self.assertEqual(created.get_json()["phone_href"], "+375294445566")
        self.assertEqual(self.client.delete(f"/api/pickup-points/{point_id}").status_code, 200)
        self.assertEqual(self.client.delete(f"/api/pickup-points/{point_id}").status_code, 404)

        with self.app.app_context():
            db = get_db()
            db.execute(
                """INSERT INTO orders
                   (order_number, customer_name, customer_phone, pickup_point_id)
                   VALUES ('CMS-POINT-TEST', 'Тест', '+375 29 000-00-00', ?)""",
                (mir["id"],),
            )
            db.commit()
        self.assertEqual(self.client.delete(f"/api/pickup-points/{mir['id']}").status_code, 409)

    def test_site_api_is_admin_protected(self):
        app = create_app(
            {
                "TESTING": True,
                "DATABASE": str(Path(self.temp_dir.name) / "protected.db"),
                "ADMIN_AUTH_REQUIRED": True,
                "ADMIN_PASSWORD": "test-password",
                "CSRF_ENABLED": False,
            }
        )
        client = app.test_client()
        self.assertEqual(client.get("/api/site-content").status_code, 401)
        self.assertEqual(client.get("/api/pickup-points").status_code, 401)
        self.assertEqual(client.get("/store/").status_code, 200)


if __name__ == "__main__":
    unittest.main()
