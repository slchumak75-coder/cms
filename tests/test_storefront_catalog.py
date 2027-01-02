from __future__ import annotations

import re
import tempfile
import unittest
from html import unescape
from pathlib import Path
from urllib.parse import parse_qs, urlencode, urlsplit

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
        self.assertIn("store-header", body)
        self.assertIn("СТРОЙМАРКЕТ", body)
        header = body.split('<header class="store-header">', 1)[1].split('</header>', 1)[0]
        self.assertIn("store-logo-image", header)
        self.assertIn("store-logo.png", header)
        self.assertIn('alt="СТРОЙМАРКЕТ"', header)
        self.assertIn('width="368" height="55"', header)
        self.assertNotIn("store-logo-mark", header)
        logo_response = self.client.get("/static/store-logo.png")
        self.addCleanup(logo_response.close)
        self.assertEqual(logo_response.status_code, 200)
        self.assertEqual(logo_response.content_type, "image/png")
        self.assertTrue(logo_response.data.startswith(bytes.fromhex("89504e470d0a1a0a")))
        self.assertIn('<div class="store-header-contact">', header)
        self.assertIn('<details class="store-header-contacts">', header)
        self.assertIn('<summary class="store-contacts-button">Контакты', header)
        self.assertIn("store-header-contact-hours", header)
        self.assertIn("+375 15 963-63-85", header)
        self.assertIn("+375 15 967-10-57", header)
        self.assertIn("Гродненская область, г. п. Мир", header)
        self.assertIn("Гродненская область, г. п. Кореличи", header)
        self.assertIn("Ежедневно: 08:30–18:30", header)
        self.assertLess(
            header.index('<div class="store-header-contact">'),
            header.index('<a class="store-header-phone"'),
        )
        self.assertLess(
            header.index('<a class="store-header-phone"'),
            header.index('<details class="store-header-contacts">'),
        )
        self.assertLess(
            header.index('<details class="store-header-contacts">'),
            header.index('<a class="store-cart-link"'),
        )
        self.assertNotIn("store-nav", header)
        self.assertNotIn("Самовывоз", header)
        self.assertIn("Интернет-магазин", header)
        self.assertIn("+375(29)1228119", header)
        self.assertIn('<a class="store-header-phone" href="tel:+375291228119">+375(29)1228119</a>', header)
        contact_block = header.split('<div class="store-header-contact">', 1)[1].split("</div>", 1)[0]
        self.assertNotIn("+375(29)1228119", contact_block)
        self.assertIn("8.30-17.00 пн-пт", contact_block)
        self.assertIn("store-cart-link", header)
        self.assertIn("store-catalog-main", body)
        self.assertIn("store-hero", body)
        self.assertIn("Магазин строительных материалов", body)
        self.assertIn("Строительные материалы и товары для ремонта в Мире и Кореличах", body)
        self.assertIn("инструменты, крепёж и товары для ремонта", body)
        self.assertIn("store-search", body)
        self.assertIn("catalog-category-dropdown", body)
        self.assertIn("catalog-category-group", body)
        self.assertNotIn("store-categories", body)
        self.assertLess(body.index("catalog-category-dropdown"), body.index("catalog-filter-form"))
        self.assertNotIn("shop-header", body)
        self.assertIn("Инструмент", body)
        self.assertIn("Электро", body)
        self.assertIn("catalog-filter-form", body)
        filter_form = body.split('<form class="catalog-filter-form"', 1)[1].split("</form>", 1)[0]
        self.assertEqual(filter_form.count('<details class="catalog-filter-group"'), 5)
        for name in ("sort", "price_min", "price_max", "stock", "brand", "delivery", "is_new"):
            self.assertIn(f'name="{name}"', filter_form)
        for name in ("price_type", "category", "subcategory", "supplier"):
            self.assertNotIn(f'name="{name}"', filter_form)
        for label in ("Тип цены", "Категории", "Поставщик"):
            self.assertNotIn(label, filter_form)
        for label in ("Цена, BYN", "Наличие", "Новинки", "Все товары", "Бренд", "Доставка"):
            self.assertIn(label, filter_form)
        self.assertNotIn('<select name="brand"', filter_form)
        self.assertNotIn('<select name="delivery"', filter_form)
        self.assertIn('type="radio" name="brand"', filter_form)
        self.assertIn('type="radio" name="delivery"', filter_form)
        self.assertEqual(filter_form.count('type="radio" name="is_new"'), 2)
        self.assertIn('name="is_new" value="1"', filter_form)
        self.assertIn('name="is_new" value=""', filter_form)
        self.assertNotIn("Только новинки", filter_form)
        self.assertNotIn("Под заказ — наличие уточняется менеджером.", filter_form)
        self.assertNotIn("доступно для заказа", filter_form)
        self.assertNotIn("catalog-apply", filter_form)
        self.assertNotIn("Применить фильтры", filter_form)
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        self.assertIn(".catalog-results-meta, .catalog-page-size-form, .catalog-page-size-form label, .catalog-page-size-form select { color: var(--store-ink); font-family: inherit; font-size: 16px; font-weight: 400; }", css)
        self.assertIn(".catalog-page-size-form label { color: var(--store-ink); white-space: nowrap; }", css)
        self.assertNotIn(".catalog-new-filter", css)
        self.assertNotIn(".catalog-apply", css)
        self.assertIn("--store-header-control-height: 44px", css)
        self.assertIn("height: var(--store-header-control-height)", css)
        self.assertIn("--store-header-control-height: 40px", css)
        phone_css = css.split(".store-header-phone {", 1)[1].split("}", 1)[0]
        self.assertIn("font-size: 20px", phone_css)
        self.assertIn("font-weight: 700", phone_css)
        self.assertIn(".store-header-phone { order: 4; justify-content: center; width: 100%; }", css)
        contact_css = css.split(".store-header-contact {", 1)[1].split("}", 1)[0]
        self.assertIn("align-items: center", contact_css)
        self.assertIn("align-self: center", contact_css)
        self.assertIn("margin-left: auto", contact_css)
        self.assertIn("gap: 8px", contact_css)
        self.assertIn("text-align: center", contact_css)
        label_css = css.split(".store-header-contact > span {", 1)[1].split("}", 1)[0]
        self.assertIn("font-size: 16px", label_css)
        schedule_css = css.split(".store-header-contact small {", 1)[1].split("}", 1)[0]
        self.assertIn("font-size: 14px", schedule_css)
        contacts_css = css.split(".store-header-contacts {", 1)[1].split("}", 1)[0]
        self.assertIn("margin-left: 0", contacts_css)

    def test_filter_heading_is_single_line_with_icon_reset_and_no_extra_note(self):
        body = self.catalog()
        filter_form = body.split('<form class="catalog-filter-form"', 1)[1].split("</form>", 1)[0]
        heading = filter_form.split('<div class="catalog-filter-heading">', 1)[1].split("</div>", 1)[0]
        self.assertIn("Фильтры товаров", heading)
        self.assertNotIn("<br>", heading)
        self.assertIn("catalog-filter-reset", heading)
        self.assertIn("×", heading)
        self.assertNotIn(">Сбросить</a>", heading)
        self.assertNotIn("catalog-filter-note", filter_form)
        self.assertNotIn("Найдено товаров:", filter_form)
        self.assertNotIn("Фильтры применяются автоматически", filter_form)
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        heading_css = css.split(".catalog-filter-heading h2 {", 1)[1].split("}", 1)[0]
        self.assertIn("white-space: nowrap", heading_css)
        reset_css = css.split(".catalog-filter-reset {", 1)[1].split("}", 1)[0]
        self.assertIn("text-decoration: none", reset_css)

    def test_reset_collapses_all_groups_and_filter_controls_are_aligned(self):
        body = self.catalog()
        filter_form = body.split('<form class="catalog-filter-form"', 1)[1].split("</form>", 1)[0]
        groups = filter_form.split('<details class="catalog-filter-group"')[1:]
        self.assertEqual(len(groups), 5)
        for group in groups:
            self.assertNotIn("open", group.split(">", 1)[0])

        body = self.catalog("?price_min=5&stock=available&is_new=1")
        filter_form = body.split('<form class="catalog-filter-form"', 1)[1].split("</form>", 1)[0]
        for label in ("Цена, BYN", "Наличие", "Новинки"):
            self.assertIn(f'<details class="catalog-filter-group" open>\n        <summary>{label}</summary>', filter_form)

        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        heading_css = css.split(".catalog-filter-heading {", 1)[1].split("}", 1)[0]
        self.assertIn("padding-bottom: 14px", heading_css)
        reset_css = css.split(".catalog-filter-reset {", 1)[1].split("}", 1)[0]
        self.assertIn("border-radius: 50%", reset_css)
        self.assertIn("position: relative", reset_css)
        cross_css = css.split(".catalog-filter-reset::before,", 1)[1].split("}", 1)[0]
        self.assertIn("top: 50%", cross_css)
        self.assertIn("left: 50%", cross_css)
        self.assertIn("translate(-50%, -50%) rotate(45deg)", cross_css)
        self.assertIn("background: currentColor", cross_css)
        summary_css = css.split(".catalog-filter-group > summary {", 1)[1].split("}", 1)[0]
        self.assertIn("position: relative", summary_css)
        self.assertIn("padding: 16px 42px 16px 0", summary_css)
        arrow_css = css.split(".catalog-filter-group > summary::after {", 1)[1].split("}", 1)[0]
        self.assertIn("right: 0", arrow_css)
        self.assertIn("width: 32px", arrow_css)
        controls_css = css.split(".catalog-stock-options input, .catalog-new-options input {", 1)[1].split("}", 1)[0]
        self.assertIn("appearance: none", controls_css)
        self.assertIn("border-radius: 50%", controls_css)

    def test_sort_is_left_of_page_size_and_show_button_is_removed(self):
        body = self.catalog("?category=Инструмент&sort=name&page_size=20")
        filter_form = body.split('<form class="catalog-filter-form"', 1)[1].split("</form>", 1)[0]
        self.assertNotIn('<select name="sort"', filter_form)
        self.assertIn('name="sort" value="name"', filter_form)
        page_form = body.split('<form class="catalog-page-size-form"', 1)[1].split("</form>", 1)[0]
        self.assertIn("data-auto-submit", page_form)
        self.assertIn('<select name="sort"', page_form)
        self.assertLess(page_form.index('<select name="sort"'), page_form.index('for="catalog-page-size"'))
        self.assertEqual(page_form.count('name="sort"'), 1)
        self.assertNotIn(">Показать</button>", page_form)

    def test_header_hours_are_next_to_each_hall_phone_and_manager_is_separate(self):
        body = self.catalog()
        header = body.split('<header class="store-header">', 1)[1].split('</header>', 1)[0]
        cards = header.split('<section class="store-header-contact-point">')[1:]
        cards = [card.split('</section>', 1)[0] for card in cards]
        self.assertEqual(len(cards), 2)
        for card, phone in zip(cards, ("+375 15 963-63-85", "+375 15 967-10-57")):
            self.assertIn(phone, card)
            self.assertIn("Режим работы:", card)
            self.assertIn("Ежедневно: 08:30–18:30", card)
            self.assertIn("store-header-contact-point-hours", card)
            # The schedule belongs immediately after the hall's phone, before its address.
            self.assertLess(card.index(phone), card.index("store-header-contact-point-hours"))
            self.assertLess(card.index("store-header-contact-point-hours"), card.index("Гродненская область"))
        self.assertNotIn("Режим работы — Мир и Кореличи", header)
        self.assertNotIn("store-header-contact-halls-hours", header)
        manager = header.split(
            '<section class="store-header-contact-point store-header-contact-manager">', 1
        )[1].split('</section>', 1)[0]
        self.assertIn("Интернет-магазин — менеджер", manager)
        self.assertIn('+375 29 122-81-19', manager)
        self.assertIn('href="tel:+375291228119"', manager)
        self.assertIn("Режим работы:", manager)
        self.assertIn("Пн–Пт: 08:30–17:00. Сб–Вс: выходные.", manager)
        self.assertLess(manager.index("Интернет-магазин — менеджер"), manager.index("+375 29 122-81-19"))
        self.assertLess(manager.index("+375 29 122-81-19"), manager.index("store-header-contact-point-hours"))
        self.assertLess(header.index("store-header-contact-point-hours"), header.index("store-header-contact-manager"))
        # The request was a layout change, not removal of contact details.
        self.assertIn("Гродненская область, г. п. Мир", header)
        self.assertIn("Гродненская область, г. п. Кореличи", header)
        self.assertIn("store-header-map-link", header)

    def test_header_manager_card_uses_hall_contact_styles(self):
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        manager = css.split(".store-header-contact-manager {", 1)[1].split("}", 1)[0]
        self.assertIn("color: var(--store-ink)", manager)
        self.assertIn("font-weight: 400", manager)
        self.assertIn(".store-header-contact-manager.store-header-contact-point", css)
        last_card = css.split(
            ".store-header-contact-points > .store-header-contact-point:last-child {", 1
        )[1].split("}", 1)[0]
        self.assertIn("border-bottom: 0", last_card)
        self.assertIn("border-top: 1px solid var(--store-line)", manager)
        heading = css.split(".store-header-contact-manager > strong {", 1)[1].split("}", 1)[0]
        self.assertIn("font-weight: 700", heading)
        phone_link = css.split(".store-header-contact-point a {", 1)[1].split("}", 1)[0]
        self.assertIn("font-size: 16px", phone_link)
        self.assertIn(".store-header-contact-point-hours", css)

    def test_header_panel_alignment_and_logo_radius(self):
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        header = css.split(".store-header {", 1)[1].split("}", 1)[0]
        inner = css.split(".store-header-inner {", 1)[1].split("}", 1)[0]
        logo = css.split(".store-logo-image {", 1)[1].split("}", 1)[0]
        self.assertIn("max-width: 1240px", header)
        self.assertIn("padding: 0 24px", header)
        self.assertIn("border-radius: 16px", inner)
        self.assertIn("background: var(--store-navy)", inner)
        self.assertIn("body:has(.store-catalog-main) .store-header { max-width: none; }", css)
        self.assertIn("border-radius: 8px", logo)
        contacts = css.split(".store-contacts-button {", 1)[1].split("}", 1)[0]
        self.assertIn("border-radius: 8px", contacts)
        self.assertIn(".store-header { padding: 0 15px; }", css)

    def test_store_search_does_not_use_broad_subcategory_matches(self):
        self.add_product(
            "DRILL-1",
            "Набор сверл для бетона",
            subcategory="Сверление",
        )
        self.add_product(
            "DISC-1",
            "Алмазный круг для резки",
            subcategory="Алмазная резка, шлифование и сверление",
        )
        body = self.catalog("?search=сверл")
        self.assertIn("Набор сверл для бетона", body)
        self.assertNotIn("Алмазный круг для резки", body)
        self.assertEqual(body.count('<article class="product-card">'), 1)

    def test_delivery_filter_uses_imported_conditions(self):
        self.add_product("FREE-1", "Бесплатная позиция", delivery_cost="Бесплатно")
        self.add_product("PAID-1", "Платная позиция", delivery_cost="20 руб.")
        self.add_product(
            "CONDITIONAL-1",
            "Пороговая позиция",
            delivery_cost="бесплатно от суммы 300 руб.",
        )

        body = self.catalog()
        self.assertIn("Не указано", body)
        filter_form = body.split('<form class="catalog-filter-form"', 1)[1].split("</form>", 1)[0]
        self.assertNotIn('<select name="delivery"', filter_form)
        self.assertIn('type="radio" name="delivery"', filter_form)
        delivery_filter = body.split("<summary>Доставка</summary>", 1)[1].split("</details>", 1)[0]
        self.assertIn("<span>Платно</span>", delivery_filter)
        self.assertIn("<span>Бесплатно от суммы</span>", delivery_filter)
        self.assertNotIn("<span>20 руб.</span>", delivery_filter)
        self.assertNotIn("<span>Бесплатно от суммы 300 руб.</span>", delivery_filter)
        self.assertNotIn("(1)", delivery_filter)

        free = self.catalog("?delivery=Бесплатно")
        self.assertIn("Бесплатная позиция", free)
        self.assertNotIn("Платная позиция", free)
        self.assertNotIn("Альфа инструмент", free)

        paid_response = self.client.get("/store/", query_string={"delivery": "20 руб."})
        self.assertEqual(paid_response.status_code, 200)
        paid = paid_response.get_data(as_text=True)
        self.assertIn("Платная позиция", paid)
        self.assertNotIn("Бесплатная позиция", paid)

        blank = self.catalog("?delivery=__blank__")
        self.assertIn("Альфа инструмент", blank)
        self.assertNotIn("Бесплатная позиция", blank)

    def test_product_return_preserves_catalog_filters_and_card_anchor(self):
        catalog_query = urlencode(
            {"category": "Инструмент", "sort": "price_desc", "page": "1"}
        )
        catalog = self.catalog("?" + catalog_query)
        product_id = self.products["A-1"]
        self.assertIn(f'id="product-{product_id}"', catalog)
        match = re.search(
            r'<a class="product-name" href="([^"]+)"[^>]*>Альфа инструмент</a>',
            catalog,
        )
        self.assertIsNotNone(match)
        product_url = unescape(match.group(1))
        return_to = parse_qs(urlsplit(product_url).query)["return_to"][0]
        self.assertEqual(
            return_to,
            f"/store/?{catalog_query}#product-{product_id}",
        )

        detail = self.client.get(product_url)
        self.assertEqual(detail.status_code, 200)
        body = detail.get_data(as_text=True)
        form = body.split('<form class="add-to-cart-form"', 1)[1].split("</form>", 1)[0]
        self.assertLess(form.index("Добавить в корзину"), form.index("Перейти в корзину"))
        self.assertIn('class="product-cart-link store-button"', form)
        self.assertIn('class="product-back-catalog"', body)
        self.assertIn("Вернуться в каталог", body)
        self.assertIn(f'href="{return_to}"', unescape(body))
        returned = self.client.get(return_to)
        self.assertEqual(returned.status_code, 200)
        self.assertIn("Альфа инструмент", returned.get_data(as_text=True))

        unsafe = self.client.get(
            f"/store/product/{product_id}",
            query_string={"return_to": "https://example.com/"},
        ).get_data(as_text=True)
        self.assertNotIn('href="https://example.com/"', unsafe)

    def test_brand_filter_expands_all_brands_as_a_list(self):
        body = self.catalog()
        filter_form = body.split('<form class="catalog-filter-form"', 1)[1].split("</form>", 1)[0]
        self.assertNotIn('<select name="brand"', filter_form)
        self.assertIn('type="radio" name="brand"', filter_form)
        for label in ("BOSCH (1)", "MAKITA (1)", "GROHE (1)", "UNKNOWN (1)"):
            self.assertIn(label, filter_form)

        branded = self.catalog("?brand=BOSCH")
        self.assertIn("Альфа инструмент", branded)
        self.assertNotIn("Бета инструмент", branded)
        self.assertNotIn("Гамма сантехника", branded)

    def test_search_suggestions_use_product_names_and_skus(self):
        body = self.catalog()
        self.assertIn("data-search-autocomplete", body)
        self.assertIn('data-search-endpoint="/api/search-suggestions"', body)
        self.assertIn("/store/product/0", body)
        self.assertIn('role="combobox"', body)
        self.assertIn("store-search-suggestions", body)

        # A category match alone must not produce an unrelated name suggestion.
        self.add_product("CAT-1", "Другое название", category="Альфа")
        response = self.client.get(
            "/api/search-suggestions", query_string={"search": "Альфа"}
        )
        self.assertEqual(response.status_code, 200)
        products = response.get_json()["products"]
        self.assertEqual([product["name"] for product in products], ["Альфа инструмент"])

        sku_response = self.client.get(
            "/api/search-suggestions", query_string={"search": "A-1"}
        )
        self.assertEqual(sku_response.status_code, 200)
        self.assertEqual(sku_response.get_json()["products"][0]["sku"], "A-1")
        empty_response = self.client.get("/api/search-suggestions")
        self.assertEqual(empty_response.get_json(), {"products": []})

    def test_footer_sections_are_collapsible_and_keep_store_information(self):
        body = self.catalog()
        footer = body.split('<footer class="store-footer">', 1)[1]
        self.assertEqual(footer.count('<details class="store-footer-section'), 8)
        self.assertNotIn('<details class="store-footer-section" open', footer)
        for heading in (
            "О магазине", "Покупателям", "Наши магазины", "Контакты",
            "Реквизиты", "Условия продажи", "Возврат и обмен",
            "Политика обработки персональных данных",
        ):
            self.assertIn(heading, footer)
        self.assertIn("store-footer-requisites", footer)
        self.assertIn("Мир", footer)
        self.assertIn("Кореличи", footer)
        self.assertIn("yandex.by/maps", footer)
        self.assertIn("+375 15 963-63-85", footer)
        self.assertIn("+375 15 967-10-57", footer)
        expected_order = (
            "<span>О магазине</span>",
            "<span>Наши магазины</span>",
            "<span>Реквизиты <small>",
            "<span>Контакты</span>",
            "<span>Условия продажи</span>",
            "<span>Покупателям</span>",
            "<span>Возврат и обмен</span>",
            "<span>Политика обработки персональных данных</span>",
        )
        positions = [footer.index(heading) for heading in expected_order]
        self.assertEqual(positions, sorted(positions))
        second_row_start = footer.rfind(
            '<details class="store-footer-section', 0, footer.index(expected_order[4])
        )
        self.assertEqual(footer[:second_row_start].count('<details class="store-footer-section'), 4)
        self.assertEqual(footer[second_row_start:].count('<details class="store-footer-section'), 4)
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        self.assertIn(".store-footer-section > summary", css)
        self.assertIn(".store-footer-section[open]", css)
        self.assertIn("grid-template-columns: repeat(4, minmax(0, 1fr))", css)
        self.assertNotIn("store-footer-section-wide", footer)
        self.assertIn(".store-footer-requisites { display: grid; grid-template-columns: minmax(0, 1fr);", css)

    def test_catalog_uses_full_width_four_column_grid_on_desktop(self):
        self.assertIn("store-catalog-main", self.catalog())
        css_path = Path(__file__).resolve().parents[1] / "static" / "store.css"
        css = css_path.read_text(encoding="utf-8")
        self.assertIn(".store-catalog-main {", css)
        self.assertIn("max-width: none", css)
        self.assertIn("grid-template-columns: repeat(4, minmax(0, 1fr))", css)

    def test_category_dropdown_expands_sidebar_without_overlapping_cards(self):
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        dropdown = css.split(".catalog-category-dropdown-menu {", 1)[1].split("}", 1)[0]
        self.assertIn("position: static;", dropdown)
        self.assertIn("width: 100%;", dropdown)
        self.assertNotIn("position: absolute;", dropdown)
        self.assertNotIn("z-index", dropdown)
        self.assertIn(
            ".catalog-sidebar:has(.catalog-category-dropdown[open]) { position: static; }",
            css,
        )
        category_summary = css.split(".catalog-category-dropdown > summary {", 1)[1].split("}", 1)[0]
        self.assertIn("padding-right: 20px", category_summary)
        category_chevron = css.split(".catalog-category-dropdown > summary .catalog-dropdown-chevron {", 1)[1].split("}", 1)[0]
        self.assertIn("width: 32px", category_chevron)
        self.assertIn("justify-content: center", category_chevron)
        for selector in (
            ".catalog-category-all {",
            ".catalog-category-group > summary {",
            ".catalog-category-group > summary small {",
            ".catalog-category-group[open] > summary {",
            ".catalog-category-subcategories a {",
        ):
            rule = css.split(selector, 1)[1].split("}", 1)[0]
            self.assertIn("color: #000", rule)

    def test_stock_text_is_larger_and_out_of_stock_is_red(self):
        body = self.catalog("?category=Сантехника")
        self.assertIn('class="product-stock product-stock-out"', body)
        detail = self.client.get(f"/store/product/{self.products['A-3']}")
        self.assertEqual(detail.status_code, 200)
        self.assertIn('class="product-stock product-stock-out"', detail.get_data(as_text=True))
        self.assertNotIn('class="product-stock product-stock-out"', self.catalog("?category=Инструмент"))
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        stock_css = css.split(".product-stock {", 1)[1].split("}", 1)[0]
        self.assertIn("font-size: 14px", stock_css)
        out_css = css.split(".product-stock-out {", 1)[1].split("}", 1)[0]
        self.assertIn("color: #b42318", out_css)

    def test_out_of_stock_disables_purchase_controls(self):
        product_id = self.products["A-3"]
        detail = self.client.get(f"/store/product/{product_id}").get_data(as_text=True)
        form = detail.split('<form class="add-to-cart-form"', 1)[1].split("</form>", 1)[0]
        self.assertIn('name="quantity"', form)
        self.assertIn('value=""', form)
        self.assertIn('disabled aria-disabled="true"', form)
        self.assertIn('store-button-disabled', form)

        normal = self.client.get(f"/store/product/{self.products['A-1']}").get_data(as_text=True)
        normal_form = normal.split('<form class="add-to-cart-form"', 1)[1].split("</form>", 1)[0]
        self.assertIn('value="1"', normal_form)
        self.assertNotIn('store-button-disabled', normal_form)

        catalog = self.catalog("?category=Сантехника")
        self.assertIn('store-button-disabled', catalog)
        response = self.client.post(f"/store/cart/add/{product_id}", data={"quantity": "1"})
        self.assertEqual(response.status_code, 409)
        self.assertNotIn("Гамма сантехника", self.client.get("/store/cart").get_data(as_text=True))

        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        disabled_css = css.split(".store-button:disabled", 1)[1].split("}", 1)[0]
        self.assertIn("background: #9aa7b0", disabled_css)

    def test_how_to_section_and_footer_tagline_are_removed(self):
        body = self.catalog()
        self.assertNotIn('class="store-how"', body)
        self.assertNotIn('class="store-steps"', body)
        self.assertNotIn("Как заказать", body)
        self.assertNotIn("Найдите товар", body)
        self.assertNotIn("Мир и Кореличи · самовывоз после подтверждения заказа", body)
        self.assertIn('<div class="store-footer-brand">', body)
        self.assertIn("СТРОЙМАРКЕТ", body)

        detail = self.client.get(f"/store/product/{self.products['A-1']}").get_data(as_text=True)
        self.assertNotIn("Мир и Кореличи · самовывоз после подтверждения заказа", detail)
        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        self.assertNotIn(".store-how", css)
        self.assertNotIn(".store-steps", css)
        self.assertNotIn(".store-footer-brand p", css)

    def test_new_products_have_red_top_left_badge(self):
        catalog = self.catalog("?category=Инструмент")
        self.assertEqual(catalog.count('<span class="product-new-badge">Новинка</span>'), 1)
        self.assertIn("Бета инструмент", catalog)

        new_detail = self.client.get(f"/store/product/{self.products['A-2']}").get_data(as_text=True)
        self.assertIn('<div class="product-detail-image">', new_detail)
        self.assertIn('<span class="product-new-badge">Новинка</span>', new_detail)
        regular_detail = self.client.get(f"/store/product/{self.products['A-1']}").get_data(as_text=True)
        self.assertNotIn('class="product-new-badge"', regular_detail)

        css = (Path(__file__).resolve().parents[1] / "static" / "store.css").read_text(encoding="utf-8")
        badge_css = css.split(".product-new-badge {", 1)[1].split("}", 1)[0]
        self.assertIn("position: absolute", badge_css)
        self.assertIn("top: 10px", badge_css)
        self.assertIn("left: 10px", badge_css)
        self.assertIn("color: #fff", badge_css)
        self.assertIn("background: #d92d20", badge_css)
        self.assertIn(".product-detail-image .product-new-badge", css)

    def test_catalog_filters_stock_new_and_sorting(self):
        body = self.catalog(
            "?category=Инструмент&subcategory=Электро&stock=available"
            "&price_min=9&price_max=16&price_type=wholesale&sort=price_desc"
        )
        self.assertEqual(body.count('<article class="product-card">'), 1)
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
        self.assertEqual(body.count('<article class="product-card">'), 1)
        self.assertIn("Бета инструмент", body)
        self.assertNotIn("Альфа инструмент", body)

        body = self.catalog("?stock=on_order")
        self.assertEqual(body.count('<article class="product-card">'), 1)
        self.assertIn("Дельта инструмент", body)
        body = self.catalog("?stock=out")
        self.assertEqual(body.count('<article class="product-card">'), 1)
        self.assertIn("Гамма сантехника", body)

    def test_catalog_shuffles_products_without_losing_pagination(self):
        expected_names = [f"Shuffle {number:02d}" for number in range(25)]
        for number, name in enumerate(expected_names):
            self.add_product(
                f"SHUFFLE-{number}",
                name,
                category="Shuffle",
                retail_price=number + 1,
            )

        first = self.catalog("?category=Shuffle&page_size=20&page=1")
        second = self.catalog("?category=Shuffle&page_size=20&page=2")
        pattern = r'<a class="product-name"[^>]*>([^<]+)</a>'
        first_names = re.findall(pattern, first)
        second_names = re.findall(pattern, second)
        self.assertEqual(len(first_names), 20)
        self.assertEqual(len(second_names), 5)
        self.assertNotEqual(first_names, expected_names[:20])
        self.assertEqual(len(set(first_names + second_names)), 25)
        self.assertEqual(set(first_names + second_names), set(expected_names))
        self.assertIn('value="shuffle" selected', first)
        self.assertIn("Перемешать", first)

        repeated = self.catalog("?category=Shuffle&page_size=20&page=1")
        self.assertEqual(re.findall(pattern, repeated), first_names)

    def test_price_filter_uses_the_same_retail_fallback_as_product_cards(self):
        self.add_product(
            "FALLBACK-1", "Только розничная цена", category="Fallback",
            retail_price=7, wholesale_price=None,
        )
        body = self.catalog(
            "?category=Fallback&price_type=wholesale&price_max=9&sort=price_asc"
        )
        self.assertEqual(body.count('<article class="product-card">'), 1)
        self.assertIn("Только розничная цена", body)
        self.assertIn("розничная", body)

    def test_header_information_pages_and_price_export_are_available(self):
        for page in ("offers", "news", "partners", "certificates", "price-list", "hits", "compare", "favorites"):
            response = self.client.get(f"/store/info/{page}")
            self.assertEqual(response.status_code, 200, page)
        price_page = self.client.get("/store/info/price-list").get_data(as_text=True)
        self.assertIn("Скачать прайс CSV", price_page)
        self.assertEqual(self.client.get("/api/export?format=csv").status_code, 200)

    def test_catalog_page_size_options_20_100_and_all(self):
        for number in range(25):
            self.add_product(
                f"SIZE-{number}", f"Size product {number}", category="Size",
                retail_price=number + 1,
            )

        body = self.catalog("?category=Size")
        self.assertEqual(body.count('<article class="product-card">'), 20)
        self.assertIn("Страница 1 из 2", body)
        self.assertIn('name="page_size"', body)
        self.assertIn('value="20" selected', body)
        self.assertIn('value="100"', body)
        self.assertIn('value="all"', body)

        body = self.catalog("?category=Size&page_size=100")
        self.assertEqual(body.count('<article class="product-card">'), 25)
        self.assertNotIn("store-pagination", body)

        body = self.catalog("?category=Size&page_size=all")
        self.assertEqual(body.count('<article class="product-card">'), 25)
        self.assertNotIn("store-pagination", body)

        body = self.catalog("?category=Size&page_size=20&page=2")
        self.assertEqual(body.count('<article class="product-card">'), 5)
        self.assertIn("Страница 2 из 2", body)
        self.assertIn("page_size=20", body)

        body = self.catalog("?category=Size&page_size=999")
        self.assertEqual(body.count('<article class="product-card">'), 20)

    def test_reset_clears_price_type_and_pagination_preserves_it(self):
        body = self.catalog("?price_type=wholesale&category=Инструмент")
        reset_link = body.split('<a class="catalog-filter-reset"', 1)[1].split(">", 1)[0]
        self.assertIn("href=", reset_link)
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
                "contact_channels": ["sms"],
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
