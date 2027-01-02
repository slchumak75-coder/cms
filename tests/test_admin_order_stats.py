from __future__ import annotations

import tempfile
import unittest
from datetime import datetime, timezone
from pathlib import Path

from app import create_app
from database import get_db
from storefront import _order_status_statistics


class AdminOrderStatsTestCase(unittest.TestCase):
    def setUp(self):
        self.temp_dir = tempfile.TemporaryDirectory()
        self.app = create_app(
            {
                "TESTING": True,
                "DATABASE": str(Path(self.temp_dir.name) / "admin-stats.db"),
                "ADMIN_AUTH_REQUIRED": False,
                "CSRF_ENABLED": False,
            }
        )
        self.client = self.app.test_client()
        fixtures = [
            ("SM-TEST-DAY", "preorder", 46.60, "2026-12-29 10:00:00", 11.00, "preorder"),
            ("SM-TEST-NEW", "new", 100.00, "2026-12-23 10:00:00", 0.00, "order"),
            ("SM-TEST-CONFIRMED", "confirmed", 200.00, "2026-11-15 10:00:00", 0.00, "order"),
            ("SM-TEST-COMPLETED", "completed", 300.00, "2026-07-01 10:00:00", 0.00, "order"),
            ("SM-TEST-CANCELLED", "cancelled", 50.00, "2026-01-15 10:00:00", 0.00, "order"),
            ("SM-TEST-OLD", "cancelled", 25.00, "2025-12-29 10:00:00", 0.00, "order"),
        ]
        with self.app.app_context():
            db = get_db()
            pickup_id = db.execute("SELECT id FROM pickup_points ORDER BY id LIMIT 1").fetchone()[0]
            db.execute(
                "INSERT INTO products (sku, name, importer, image_url) VALUES ('TEST-SKU', 'Тестовый товар', 'Тестовый импортёр', 'https://example.com/test-product.jpg')"
            )
            for number, status, total, created_at, delivery, order_type in fixtures:
                cursor = db.execute(
                    """INSERT INTO orders
                       (order_number, customer_name, customer_phone, customer_token, pickup_point_id,
                        status, total, delivery_cost, created_at, order_type)
                       VALUES (?, 'Тестовый покупатель', '+375 29 000-00-00', ?, ?, ?, ?, ?, ?, ?)""",
                    (number, number + "-token", pickup_id, status, total, delivery, created_at, order_type),
                )
                if number == "SM-TEST-DAY":
                    db.execute(
                        """INSERT INTO order_items
                           (order_id, sku, name, quantity, unit_price, line_total)
                           VALUES (?, 'TEST-SKU', 'Тестовый товар', 2, 17.80, 35.60)""",
                        (cursor.lastrowid,),
                    )
            db.commit()

    def tearDown(self):
        self.temp_dir.cleanup()

    def test_statuses_have_all_time_counts_and_sums(self):
        expected = {
            "preorder": (1, 46.60),
            "new": (1, 100.00),
            "confirmed": (1, 200.00),
            "completed": (1, 300.00),
            "cancelled": (2, 75.00),
        }
        with self.app.app_context():
            stats = _order_status_statistics()
        self.assertEqual(set(stats), set(expected))
        for status, (count, total) in expected.items():
            with self.subTest(status=status):
                self.assertEqual(stats[status]["count"], count)
                self.assertEqual(stats[status]["total"], total)

    def test_admin_panel_has_five_status_blocks_and_bold_order_amounts(self):
        response = self.client.get("/admin/orders")
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))
        body = response.get_data(as_text=True)
        sidebar = body.split('<aside class="admin-orders-sidebar"', 1)[1].split("</aside>", 1)[0]
        self.assertEqual(sidebar.count('class="admin-status-stat admin-status-'), 5)
        self.assertNotIn("<nav", sidebar)
        self.assertNotIn("<h2", sidebar)
        self.assertNotIn("admin-period", body)
        self.assertNotIn("admin-stats-total", body)
        self.assertNotIn("admin-stats-note", body)
        for label in ("Предзаказ", "Новый", "Подтверждён", "Завершён", "Отменён"):
            self.assertIn(label, sidebar)
        for value in ("1 · 46.60 BYN", "1 · 100.00 BYN", "1 · 200.00 BYN", "1 · 300.00 BYN", "2 · 75.00 BYN"):
            self.assertIn(value, sidebar)
        self.assertIn('value="11.00"', body)
        self.assertIn('<strong>Доставка:</strong>', body)
        self.assertIn('<strong>Итого:</strong> <strong>46.60 BYN</strong>', body)
        expected_ms = int(datetime(2026, 12, 29, 10, tzinfo=timezone.utc).timestamp() * 1000)
        self.assertIn(f'data-created-at-ms="{expected_ms}"', body)
        self.assertIn('data-elapsed-value', body)
        self.assertIn('прошло', body)
        self.assertRegex(body, r"\d{2,}:\d{2}:\d{2}")
        self.assertIn("orders.js", body)
        self.assertIn("store-ui-73", body)
        self.assertIn("orders-5", body)
        self.assertIn('class="admin-contact-channels"', body)
        self.assertIn('class="admin-order-customer"', body)
        self.assertIn('class="admin-order-management"', body)
        self.assertNotIn('<h3>Товары</h3>', body)
        pickup = body.split('<p class="admin-order-pickup">', 1)[1].split('</p>', 1)[0]
        self.assertNotIn('<br>', pickup)
        self.assertIn('<span>', pickup)
        customer = body.split('<section class="admin-order-customer">', 1)[1].split('<section class="admin-order-management">', 1)[0]
        self.assertIn('class="admin-order-pickup"', customer)
        self.assertNotIn('class="admin-order-pickup-row"', body)
        self.assertLess(body.index('<section class="admin-order-management">'), body.index('class="admin-order-link"'))
        status_form_position = body.index('id="order-status-form-')
        self.assertLess(body.index('class="admin-order-link"'), status_form_position)
        self.assertLess(status_form_position, body.index('class="admin-order-grand-total"'))
        self.assertLess(body.index('class="admin-order-grand-total"'), body.index('class="admin-order-items"'))
        self.assertNotIn('admin-order-delivery-bottom', body)
        self.assertIn('data-delivery-choice', body)
        self.assertIn('data-delivery-mode', body)
        self.assertIn('data-delivery-save-status', body)
        self.assertIn('class="admin-delivery-control', body)
        self.assertNotIn('<button type="submit">Сохранить</button>', body)
        self.assertIn('value="free"', body)
        self.assertIn('value="amount"', body)
        self.assertIn('name="delivery_cost"', body)
        self.assertIn('class="admin-order-link-row"', body)
        self.assertIn('<h3>Ссылка покупателя</h3>', body)
        self.assertIn('class="admin-customer-primary-row"', body)
        self.assertIn('class="admin-customer-primary"', body)
        self.assertIn('class="admin-order-header-identity"', body)
        self.assertIn('class="admin-header-status"', body)
        self.assertIn('form="order-status-form-', body)
        self.assertIn('id="order-status-form-', body)
        self.assertNotIn('<h3>Статус</h3>', body)
        self.assertNotIn('<h3>Самовывоз</h3>', body)
        self.assertLess(body.index('class="admin-contact-channels"'), body.index('<p><strong>Способ оплаты:</strong>'))
        self.assertLess(body.index('<p><strong>Способ оплаты:</strong>'), body.index('class="admin-order-pickup"'))
        self.assertIn('class="admin-order-item-image admin-order-item-image-zoom"', body)
        self.assertIn('src="https://example.com/test-product.jpg"', body)
        self.assertIn('data-admin-order-image-zoom', body)
        self.assertIn('data-admin-order-image-lightbox', body)
        self.assertIn('data-admin-order-image-close', body)
        self.assertIn('class="admin-order-totals"', body)
        self.assertIn('class="admin-order-grand-total"', body)
        self.assertNotIn('class="admin-order-total"', body)
        self.assertIn('class="admin-order-item-calc"', body)
        self.assertIn('2 × 17.80 BYN', body)
        self.assertIn('= <strong class="admin-order-item-total">35.60 BYN</strong>', body)
        self.assertIn("Импортёр: Тестовый импортёр", body)
        self.assertIn('aria-label="Скопировать ссылку"', body)
        self.assertIn('class="admin-copy-button admin-copy-icon-button"', body)
        sku_position = body.index('<span class="admin-order-item-sku">TEST-SKU</span>')
        copy_position = body.index('data-copy-value="TEST-SKU"')
        name_position = body.index('<span class="admin-order-item-name">Тестовый товар</span>')
        self.assertLess(sku_position, copy_position)
        self.assertLess(copy_position, name_position)
        self.assertNotIn("Арт. TEST-SKU", body)
        api_response = self.client.get("/api/orders")
        self.assertEqual(api_response.status_code, 200)
        self.assertNotIn('"importer"', api_response.get_data(as_text=True))
        self.assertNotIn('"image_url"', api_response.get_data(as_text=True))
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        self.assertIn("grid-template-columns: repeat(5, minmax(0, 1fr))", css)
        self.assertIn("grid-template-columns: minmax(0, 1.35fr) minmax(260px, .65fr)", css)
        self.assertIn("position: sticky", css)
        self.assertIn("flex: 0 1 160px", css)
        self.assertIn("max-width: 160px", css)
        self.assertIn(".admin-customer-primary-row", css)
        self.assertIn(".admin-order-grid .admin-order-customer {", css)
        self.assertIn("grid-auto-rows: minmax(28px, auto)", css)
        self.assertIn("row-gap: 4px", css)
        self.assertIn(".admin-order-grid .admin-order-customer > p:not(.admin-order-confirmed)", css)
        self.assertIn(".admin-order-pickup > span", css)
        self.assertIn(".admin-order-link-row { display: flex; width: 100%; align-items: center; flex-wrap: nowrap;", css)
        self.assertIn(".admin-order-management .admin-order-link {", css)
        self.assertIn(".admin-order-management .admin-order-totals { display: contents; }", css)
        self.assertIn(".admin-order-grid .admin-order-management > .admin-order-link { grid-area: 1 / 2; }", css)
        self.assertIn(".admin-order-grid .admin-order-link-sent-row {", css)
        self.assertIn(".admin-order-grid .admin-order-management .admin-order-totals > .admin-delivery-choice { grid-area: 3 / 2; }", css)
        self.assertIn(".admin-order-grid .admin-order-management .admin-order-totals > .admin-order-grand-total { grid-area: 4 / 2; }", css)
        self.assertIn(".admin-delivery-choice {", css)
        self.assertIn(".admin-delivery-choice [data-delivery-amount][hidden]", css)
        self.assertIn("flex-direction: row", css)
        self.assertIn("flex: 0 1 120px", css)
        self.assertIn(".admin-delivery-control.is-amount", css)
        self.assertIn("font-size: 1rem", css)
        self.assertIn("font-weight: 700", css)
        self.assertIn(".admin-order-item-image", css)
        script = (Path(__file__).resolve().parents[1] / "static" / "orders.js").read_text(encoding="utf-8")
        self.assertIn("initOrderImageZoom", script)
        self.assertIn("initDeliveryChoices", script)
        self.assertIn("data-delivery-mode", script)
        self.assertIn("new FormData(choice)", script)
        self.assertIn("fetch(choice.action", script)
        self.assertIn("statusSelect.addEventListener('change'", script)
        self.assertIn("control.classList.toggle('is-amount'", script)
        self.assertIn("data-admin-order-image-lightbox", script)

    def test_status_cards_filter_orders_and_active_card_returns_all(self):
        response = self.client.get("/admin/orders?status=cancelled")
        self.assertEqual(response.status_code, 200, response.get_data(as_text=True))
        body = response.get_data(as_text=True)
        self.assertIn("SM-TEST-CANCELLED", body)
        self.assertIn("SM-TEST-OLD", body)
        for number in (
            "SM-TEST-DAY",
            "SM-TEST-NEW",
            "SM-TEST-CONFIRMED",
            "SM-TEST-COMPLETED",
        ):
            self.assertNotIn(number, body)
        sidebar = body.split('<aside class="admin-orders-sidebar"', 1)[1].split("</aside>", 1)[0]
        self.assertIn('class="admin-status-stat admin-status-cancelled active"', sidebar)
        self.assertIn('aria-current="true"', sidebar)
        self.assertIn('href="/admin/orders"', sidebar)
        self.assertIn('href="/admin/orders?status=preorder"', sidebar)
        with self.app.app_context():
            db = get_db()
            db.execute("DELETE FROM orders WHERE order_number = 'SM-TEST-CONFIRMED'")
            db.commit()
        empty_response = self.client.get("/admin/orders?status=confirmed")
        self.assertEqual(empty_response.status_code, 200)
        self.assertIn("Заказов с этим статусом нет", empty_response.get_data(as_text=True))
        self.assertEqual(self.client.get("/admin/orders?status=unknown").status_code, 400)


if __name__ == "__main__":
    unittest.main()
