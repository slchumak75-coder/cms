"""CMS-managed content for the single storefront.

The storefront templates only render values from this module.  Existing text is
kept as the default value, so upgrading an existing database does not change the
appearance of the site.  Products, orders and pickup points deliberately remain
separate database entities.
"""
from __future__ import annotations

import copy
import json
import re
from typing import Any
from urllib.parse import urlsplit


SETTINGS_KEY = "site_content"

# Each entry is (template key, current visible value, admin section, kind).
# Keeping the values here also makes migrations of older databases safe: missing
# keys are filled with these values, while values already in settings win.
_TEXT_GROUPS: dict[str, list[tuple[str, str, str]]] = {
    "common": [
        ("common.site_name", "СТРОЙМАРКЕТ", "text"),
        ("common.demo_banner", "Локальный прототип для тестирования · текущий сайт не изменён", "text"),
        ("common.logo_url", "/static/store-logo.png?v=store-ui-24", "text"),
        ("common.logo_alt", "СТРОЙМАРКЕТ", "text"),
        ("common.logo_aria", "СТРОЙМАРКЕТ — на главную", "text"),
        ("common.currency", "BYN", "text"),
        ("common.unit", "шт.", "text"),
        ("common.no_image", "Нет фото", "text"),
        ("common.price_request", "Цена по запросу", "text"),
        ("common.retail", "розничная", "text"),
        ("common.retail_price", "розничная цена", "text"),
        ("common.free", "Бесплатно", "text"),
        ("common.delivery_pending", "Согласуется с менеджером", "text"),
        ("common.delivery_pending_short", "Согласуется", "text"),
        ("common.delivery_manager", "Стоимость доставки уточняйте у менеджера", "textarea"),
        ("common.delivery_fallback", "уточняется у менеджера", "text"),
        ("common.delivery_multiple", "Несколько сумм доставки требуют согласования", "textarea"),
    ],
    "header": [
        ("header.contacts", "Контакты", "text"),
        ("header.shop_label", "Торговый зал —", "text"),
        ("header.map_link", "Открыть в Яндекс Картах ↗", "text"),
        ("header.hours_title", "Режим работы", "text"),
        ("header.manager_hours", "Интернет-магазин — менеджер: пн–пт 08:30–17:00, сб–вс выходные", "textarea"),
        ("header.store_label", "Интернет-магазин", "text"),
        ("header.store_schedule", "8.30-17.00 пн-пт", "text"),
        ("header.phone_display", "+375(29)1228119", "text"),
        ("header.phone_href", "+375291228119", "text"),
        ("header.cart", "Корзина", "text"),
    ],
    "footer": [
        ("footer.tagline", "Мир и Кореличи · самовывоз после подтверждения заказа", "textarea"),
        ("footer.about.title", "О магазине", "text"),
        ("footer.about.text", "Наличие товаров и сроки получения уточняются при подтверждении заказа менеджером.", "textarea"),
        ("footer.about.link", "Подробнее о магазине", "text"),
        ("footer.stores.title", "Наши магазины", "text"),
        ("footer.stores.store_label", "Магазин в", "text"),
        ("footer.stores.map_link", "Открыть на карте ↗", "text"),
        ("footer.stores.note", "Самовывоз после подтверждения готовности заказа.", "textarea"),
        ("footer.requisites.title", "Реквизиты", "text"),
        ("footer.requisites.subtitle", "Информация о юридическом лице", "text"),
        ("footer.requisites.organization_label", "Наименование организации", "text"),
        ("footer.requisites.organization", "ООО «МирСтройМаркет»", "text"),
        ("footer.requisites.unp_label", "УНП", "text"),
        ("footer.requisites.unp", "501819945", "text"),
        ("footer.requisites.okpo_label", "ОКПО", "text"),
        ("footer.requisites.okpo", "2987680740", "text"),
        ("footer.requisites.legal_address_label", "Юридический адрес", "text"),
        ("footer.requisites.legal_address", "231444, Гродненская область, Кореличский район, г. п. Мир, ул. Красноармейская, 36а", "textarea"),
        ("footer.requisites.postal_address_label", "Почтовый адрес", "text"),
        ("footer.requisites.postal_address", "231444, Гродненская область, Кореличский район, г. п. Мир, ул. Красноармейская, 36а", "textarea"),
        ("footer.requisites.iban_label", "IBAN", "text"),
        ("footer.requisites.iban", "BY47AKBBB3012199450683420000", "text"),
        ("footer.requisites.bank_label", "Банк", "text"),
        ("footer.requisites.bank", "ОАО «АСБ Беларусбанк», г. Лида", "text"),
        ("footer.requisites.swift_label", "БИК / SWIFT", "text"),
        ("footer.requisites.swift", "AKBBBBY2X", "text"),
        ("footer.requisites.phone_prefix", "По вопросам и обращениям покупателям:", "textarea"),
        ("footer.requisites.phone_display", "+375 (29) 122-81-19", "text"),
        ("footer.requisites.phone_href", "+375291228119", "text"),
        ("footer.requisites.phone_suffix", "(уполномоченный по рассмотрению обращений покупателей).", "textarea"),
        ("footer.requisites.consumer_prefix", "Защита прав потребителей: отдел экономики Кореличского районного исполнительного комитета (231430, г. п. Кореличи, пп. 17 Сентября, 9), тел.", "textarea"),
        ("footer.requisites.consumer_phone_display", "8 (01596) 3-74-69", "text"),
        ("footer.requisites.consumer_phone_href", "+37515963746", "text"),
        ("footer.requisites.consumer_suffix", ".", "text"),
        ("footer.contacts.title", "Контакты", "text"),
        ("footer.contacts.manager_label", "Интернет-магазин — менеджер", "text"),
        ("footer.contacts.manager_phone_display", "+375 29 122-81-19", "text"),
        ("footer.contacts.manager_phone_href", "+375291228119", "text"),
        ("footer.contacts.hours_label", "Режим работы", "text"),
        ("footer.contacts.hours", "Ежедневно: 08:30–18:30", "text"),
        ("footer.contacts.manager_hours_label", "Интернет-магазин — менеджер", "text"),
        ("footer.contacts.manager_hours", "Пн–Пт: 08:30–17:00. Сб–Вс: выходные.", "textarea"),
        ("footer.contacts.stores_hours_label", "Торговые залы — Мир и Кореличи", "text"),
        ("footer.contacts.stores_hours", "Ежедневно: 08:30–18:30", "text"),
        ("footer.contacts.address_label", "Адрес", "text"),
        ("footer.contacts.store_address_label", "Магазин в", "text"),
        ("footer.contacts.map_link_prefix", "Магазин в", "text"),
        ("footer.contacts.map_link_suffix", "— Яндекс Карты ↗", "text"),
        ("footer.sales.title", "Условия продажи", "text"),
        ("footer.sales.text", "Цены, наличие и условия получения подтверждаются менеджером.", "textarea"),
        ("footer.sales.link", "Подробнее", "text"),
        ("footer.customers.title", "Покупателям", "text"),
        ("footer.customers.aria", "Покупателям", "text"),
        ("footer.customers.delivery", "Самовывоз", "text"),
        ("footer.customers.payment", "Оплата", "text"),
        ("footer.customers.returns", "Возврат товара", "text"),
        ("footer.customers.about", "О компании", "text"),
        ("footer.customers.contacts", "Контакты", "text"),
        ("footer.returns.title", "Возврат и обмен", "text"),
        ("footer.returns.text", "Условия возврата и обмена согласовываются с менеджером.", "textarea"),
        ("footer.returns.link", "Подробнее", "text"),
        ("footer.privacy.title", "Политика обработки персональных данных", "textarea"),
        ("footer.privacy.text", "Контактные данные заказа хранятся в локальной базе CMS.", "textarea"),
        ("footer.privacy.link", "Подробнее", "text"),
        ("footer.bottom.copyright", "© 2026 ·", "text"),
        ("footer.bottom.orders", "Заказы CMS", "text"),
        ("footer.bottom.admin", "Админ-панель CMS", "text"),
        ("footer.bottom.aria", "Служебные ссылки", "text"),
    ],
    "catalog": [
        ("catalog.page_title", "Каталог", "text"),
        ("catalog.hero.eyebrow", "Магазин строительных материалов", "text"),
        ("catalog.hero.title", "Строительные материалы и товары для ремонта в Мире и Кореличах", "textarea"),
        ("catalog.hero.text", "Строительные материалы, инструменты, крепёж и товары для ремонта. Выбирайте товары в каталоге и уточняйте наличие и условия заказа.", "textarea"),
        ("catalog.search.placeholder", "Название или артикул", "text"),
        ("catalog.search.aria", "Поиск товаров", "text"),
        ("catalog.search.suggestions_aria", "Подсказки товаров", "text"),
        ("catalog.search.button", "Найти", "text"),
        ("catalog.default_heading", "Каталог товаров", "text"),
        ("catalog.filters.aria", "Фильтры каталога", "text"),
        ("catalog.filters.category_dropdown", "Категория товаров", "text"),
        ("catalog.filters.all_categories", "Все категории", "text"),
        ("catalog.filters.all_category_products", "Все товары категории", "text"),
        ("catalog.filters.title_line1", "Фильтры", "text"),
        ("catalog.filters.title_line2", "товаров", "text"),
        ("catalog.filters.reset", "Сбросить", "text"),
        ("catalog.filters.found", "Найдено товаров:", "text"),
        ("catalog.filters.auto", "Фильтры применяются автоматически.", "text"),
        ("catalog.filters.sort", "Сортировка", "text"),
        ("catalog.filters.price", "Цена, BYN", "text"),
        ("catalog.filters.from", "От", "text"),
        ("catalog.filters.to", "До", "text"),
        ("catalog.filters.max_placeholder", "Максимум", "text"),
        ("catalog.filters.not_specified", "Не указано", "text"),
        ("catalog.filters.availability", "Наличие", "text"),
        ("catalog.filters.on_order_note", "Под заказ — наличие уточняется менеджером.", "textarea"),
        ("catalog.filters.brand", "Бренд", "text"),
        ("catalog.filters.all_brands", "Все бренды", "text"),
        ("catalog.filters.delivery", "Доставка", "text"),
        ("catalog.filters.all_delivery", "Все условия", "text"),
        ("catalog.filters.delivery_paid", "Платно", "text"),
        ("catalog.filters.delivery_free_from", "Бесплатно от суммы", "text"),
        ("catalog.filters.new_only", "Новинки", "text"),
        ("catalog.filters.all_products", "Все товары", "text"),
        ("catalog.filters.apply", "Применить фильтры", "text"),
        ("catalog.results.aria", "Товары", "text"),
        ("catalog.results.label", "Товары каталога", "text"),
        ("catalog.results.show", "Показывать", "text"),
        ("catalog.results.show_button", "Показать", "text"),
        ("catalog.page_size.all", "Все", "text"),
        ("catalog.price_type.retail", "Розничная", "text"),
        ("catalog.price_type.wholesale", "Оптовая", "text"),
        ("catalog.price_type.recommended", "Рекомендованная", "text"),
        ("catalog.sort.shuffle", "Перемешать", "text"),
        ("catalog.sort.newest", "Сначала новые", "text"),
        ("catalog.sort.price_asc", "Сначала дешевле", "text"),
        ("catalog.sort.price_desc", "Сначала дороже", "text"),
        ("catalog.sort.name", "По названию", "text"),
        ("catalog.stock.available", "В наличии", "text"),
        ("catalog.stock.on_order", "Под заказ", "text"),
        ("catalog.stock.out", "Нет в наличии", "text"),
        ("catalog.product.retail_note", "розничная", "text"),
        ("catalog.product.price_request", "Цена по запросу", "text"),
        ("catalog.product.stock_fallback", "Наличие уточняется у менеджера", "textarea"),
        ("catalog.product.delivery_prefix", "Доставка:", "text"),
        ("catalog.product.add_to_cart", "В корзину", "text"),
        ("catalog.product.new_badge", "Новинка", "text"),
        ("catalog.product.price_request_button", "Уточните цену у менеджера", "textarea"),
        ("catalog.empty.title", "Товары не найдены", "text"),
        ("catalog.empty.text", "Попробуйте изменить запрос или сбросить фильтры.", "textarea"),
        ("catalog.empty.button", "Показать все товары", "text"),
        ("catalog.pagination.aria", "Страницы каталога", "text"),
        ("catalog.pagination.back", "← Назад", "text"),
        ("catalog.pagination.page", "Страница", "text"),
        ("catalog.pagination.of", "из", "text"),
        ("catalog.pagination.forward", "Вперёд →", "text"),
        ("catalog.how.title", "Как заказать", "text"),
        ("catalog.how.step1.title", "Найдите товар", "text"),
        ("catalog.how.step1.text", "Используйте поиск, категории и фильтры слева.", "textarea"),
        ("catalog.how.step2.title", "Добавьте в корзину", "text"),
        ("catalog.how.step2.text", "Откройте корзину и проверьте количество выбранных позиций.", "textarea"),
        ("catalog.how.step3.title", "Оформите заказ", "text"),
        ("catalog.how.step3.text", "Укажите контакты и выберите самовывоз в Мире или Кореличах.", "textarea"),
        ("catalog.how.step4.title", "Дождитесь подтверждения", "text"),
        ("catalog.how.step4.text", "Менеджер подтвердит наличие, стоимость и готовность заказа.", "textarea"),
    ],
    "cart": [
        ("cart.page_title", "Корзина", "text"),
        ("cart.breadcrumbs_aria", "Навигация по магазину", "text"),
        ("cart.back", "← Вернуться в магазин", "text"),
        ("cart.title", "Корзина", "text"),
        ("cart.preorder", "Предзаказ", "text"),
        ("cart.items_word", "товара", "text"),
        ("cart.sku_prefix", "Арт.", "text"),
        ("cart.quantity", "Количество", "text"),
        ("cart.update", "Обновить", "text"),
        ("cart.delete", "Удалить", "text"),
        ("cart.summary.items", "Товары:", "text"),
        ("cart.summary.delivery", "Доставка:", "text"),
        ("cart.summary.total", "Итого", "text"),
        ("cart.summary.preorder_total", "Товары без доставки", "text"),
        ("cart.summary.delivery_note_prefix", "Условия доставки из загруженного файла:", "textarea"),
        ("cart.summary.preorder_note", "Это предзаказ. Менеджер согласует стоимость доставки и укажет её в заказе.", "textarea"),
        ("cart.summary.confirm_note", "Итоговую сумму и наличие менеджер подтвердит после оформления.", "textarea"),
        ("cart.summary.order_button", "Оформить заказ", "text"),
        ("cart.summary.preorder_button", "Оформить предзаказ", "text"),
        ("cart.summary.clear", "Очистить корзину", "text"),
        ("cart.empty.title", "Корзина пуста", "text"),
        ("cart.empty.text", "Добавьте товары из каталога.", "textarea"),
        ("cart.empty.button", "Перейти в каталог", "text"),
    ],
    "checkout": [
        ("checkout.preorder_title", "Оформление предзаказа", "text"),
        ("checkout.order_title", "Оформление заказа", "text"),
        ("checkout.back", "← Вернуться в корзину", "text"),
        ("checkout.check_errors", "Проверьте данные:", "text"),
        ("checkout.contacts", "Контакты", "text"),
        ("checkout.customer_name", "Имя покупателя", "text"),
        ("checkout.phone", "Телефон", "text"),
        ("checkout.email", "Электронная почта", "text"),
        ("checkout.pickup_legend", "Пункт самовывоза", "text"),
        ("checkout.comment", "Комментарий к заказу", "text"),
        ("checkout.comment_placeholder", "Удобное время или другие пожелания", "textarea"),
        ("checkout.payment_legend", "Способ оплаты", "text"),
        ("checkout.payment_erip", "ЕРИП", "text"),
        ("checkout.payment_store", "В магазине", "text"),
        ("checkout.payment_unspecified", "Не указан", "text"),
        ("checkout.submit_preorder", "Отправить предзаказ менеджеру", "text"),
        ("checkout.submit_order", "Оформить заказ", "text"),
        ("checkout.preorder_note", "Предзаказ будет отправлен менеджеру для согласования стоимости доставки. После её указания вы сможете оформить заказ повторно.", "textarea"),
        ("checkout.order_note", "Менеджер подтвердит наличие, стоимость и готовность заказа. Оплата не списывается автоматически.", "textarea"),
        ("checkout.summary_preorder", "Предзаказ", "text"),
        ("checkout.summary_order", "Ваш заказ", "text"),
        ("checkout.summary.items", "Товары", "text"),
        ("checkout.summary.delivery", "Доставка", "text"),
        ("checkout.summary.total", "Итого", "text"),
        ("checkout.summary.preorder_total", "Товары без доставки", "text"),
        ("checkout.summary.delivery_note_prefix", "Условия из файла:", "text"),
        ("checkout.summary.preorder_note", "Стоимость доставки будет согласована менеджером.", "textarea"),
        ("channels.email_label", "Email", "text"),
        ("channels.viber_label", "Viber", "text"),
        ("channels.telegram_label", "Telegram", "text"),
        ("channels.sms_label", "SMS", "text"),
        ("channels.legend", "Куда отправить ссылку на заказ", "textarea"),
        ("channels.note", "Выберите один или несколько способов. После согласования доставки менеджер отправит Вам ссылку.", "textarea"),
        ("channels.email", "Email для ссылки", "text"),
        ("channels.viber", "Телефон для Viber", "text"),
        ("channels.telegram", "Telegram", "text"),
        ("channels.sms", "Телефон для SMS", "text"),
        ("channels.email_placeholder", "name@example.com", "text"),
        ("channels.phone_placeholder", "+375 29 123-45-67", "text"),
        ("channels.telegram_placeholder", "Телефон или @nickname", "text"),
        ("channels.empty_note", "Пустое поле канала использует основной телефон или email выше. При повторном оформлении пустые поля сохраняют прежние контакты.", "textarea"),
    ],
    "product": [
        ("product.breadcrumb", "Каталог", "text"),
        ("product.image_zoom", "Увеличить изображение товара", "text"),
        ("product.image_close", "Закрыть увеличенное изображение", "text"),
        ("product.manager_note", "Срок получения подтвердит менеджер.", "textarea"),
        ("product.quantity", "Количество", "text"),
        ("product.add", "Добавить в корзину", "text"),
        ("product.cart_link", "Перейти в корзину", "text"),
        ("product.back_to_catalog", "Вернуться в каталог", "text"),
        ("product.price_request_note", "Цена по запросу. Свяжитесь с менеджером перед оформлением.", "textarea"),
        ("product.description", "Описание", "text"),
        ("product.details_fallback", "Подробности уточняйте у менеджера.", "textarea"),
        ("product.characteristics", "Характеристики", "text"),
    ],
    "success": [
        ("success.preorder_title", "Предзаказ", "text"),
        ("success.order_title", "Заказ оформлен", "text"),
        ("success.preorder_sent", "Предзаказ отправлен менеджеру", "textarea"),
        ("success.delivery_agreed", "Доставка согласована", "text"),
        ("success.preorder_number", "Номер предзаказа:", "text"),
        ("success.manager_will_agree", "Менеджер согласует стоимость доставки. После этого на этой странице появится возможность подтвердить заказ.", "textarea"),
        ("success.manager_agreed_text", "Менеджер указал стоимость доставки. Проверьте состав, контакты и пункт выдачи, затем подтвердите заказ.", "textarea"),
        ("success.order_number", "Номер заказа:", "text"),
        ("success.protected_page", "Это защищённая страница покупателя. Сохраните ссылку, чтобы вернуться к заказу.", "textarea"),
        ("success.order_composition", "Состав заказа", "text"),
        ("success.items_label", "Товары:", "text"),
        ("success.delivery_label", "Доставка:", "text"),
        ("success.delivery_pending", "согласуется с менеджером", "text"),
        ("success.delivery_note_prefix", "Условия из загруженного файла:", "text"),
        ("success.total_label", "Итого", "text"),
        ("success.preorder_total_label", "Товары без доставки", "text"),
        ("success.pickup_label", "Пункт выдачи:", "text"),
        ("success.confirmed_by_buyer", "Подтверждён покупателем:", "text"),
        ("success.link_manual", "Ссылка будет передана вручную:", "text"),
        ("success.confirmation_title", "Подтверждение заказа", "text"),
        ("success.finalize_button", "Оформить заказ и отправить менеджеру", "textarea"),
        ("success.receive_title", "Подтверждение получения", "text"),
        ("success.receive_text_prefix", "Подтвердите заказ и зафиксируйте пункт выдачи:", "textarea"),
        ("success.confirm_button", "Подтвердить заказ", "text"),
        ("success.already_confirmed", "Заказ подтверждён. Повторная отправка не требуется; время и адрес пункта выдачи зафиксированы.", "textarea"),
        ("success.manager_ready_note", "Менеджер подтвердит наличие и готовность заказа. Перед поездкой уточните время получения.", "textarea"),
        ("success.back_catalog", "Вернуться в каталог", "text"),
    ],
    "info": [
        ("info.price_export", "Скачать прайс CSV", "text"),
        ("info.map_title", "Яндекс Карта —", "text"),
        ("info.back", "← Вернуться в каталог", "text"),
    ],
}

SECTION_LABELS = {
    "common": "Основное",
    "header": "Шапка и контакты",
    "footer": "Подвал и юридические сведения",
    "catalog": "Главная и каталог",
    "cart": "Корзина",
    "checkout": "Оформление и каналы связи",
    "product": "Карточка товара",
    "success": "Страница заказа",
    "info": "Информационные страницы",
}

_TEXT_FIELDS: list[tuple[str, str, str, str]] = []
for _section, _items in _TEXT_GROUPS.items():
    for _key, _value, _kind in _items:
        _TEXT_FIELDS.append((_key, _value, _section, _kind))

TEXT_DEFAULTS = {key: value for key, value, _section, _kind in _TEXT_FIELDS}
FIELD_TYPES = {key: kind for key, _value, _section, kind in _TEXT_FIELDS}


def _field_label(key: str, value: str) -> str:
    # Use the current Russian text as the editor label, including for long
    # paragraphs.  The stable key remains available in the API for integrations.
    compact = " ".join(value.split())
    if not compact:
        return key
    if len(compact) <= 70:
        return compact
    return compact[:67].rstrip() + "…"


SITE_FIELD_DEFINITIONS = [
    {
        "key": key,
        "label": _field_label(key, value),
        "section": section,
        "section_label": SECTION_LABELS[section],
        "type": FIELD_TYPES[key],
    }
    for key, value, section, _kind in _TEXT_FIELDS
]

DEFAULT_INFO_PAGES = {
    "about": {
        "title": "О магазине",
        "paragraphs": [
            "СТРОЙМАРКЕТ — каталог строительных материалов и товаров для ремонта.",
            "Это локальный прототип витрины, собранный на базе каталога CMS.",
        ],
    },
    "delivery": {
        "title": "Самовывоз",
        "paragraphs": [
            "Готовность заказа и место получения подтверждает менеджер.",
            "Если в загруженных данных указана стоимость доставки, она показывается отдельной строкой в корзине. Неясные условия согласуются через предзаказ.",
            "Доступны пункты выдачи в Мире и Кореличах.",
        ],
    },
    "payment": {
        "title": "Оплата",
        "paragraphs": [
            "Оформление заказа не означает списание средств.",
            "Способ оплаты и итоговую стоимость менеджер подтверждает после оформления заказа.",
        ],
    },
    "contacts": {
        "title": "Контакты и пункты выдачи",
        "paragraphs": [
            "Пункты самовывоза расположены в Мире и Кореличах.",
            "Перед поездкой уточните готовность заказа у менеджера.",
        ],
    },
    "offers": {
        "title": "Акции и распродажи",
        "paragraphs": [
            "Действующие скидки и акции подтверждает менеджер перед оформлением заказа.",
            "В загруженных данных не рассчитана скидка по полям оптовой и рекомендованной цены.",
        ],
    },
    "news": {
        "title": "Новости",
        "paragraphs": [
            "Новости локального каталога и изменения в загруженных товарах публикуются здесь.",
            "Актуальные условия доставки и самовывоза уточняйте у менеджера.",
        ],
    },
    "partners": {
        "title": "Партнёры",
        "paragraphs": [
            "В каталоге загружены товары поставщиков ТД Комплект и Ю-Пласт.",
            "Производители и бренды указаны в карточках товаров.",
        ],
    },
    "certificates": {
        "title": "Сертификаты",
        "paragraphs": [
            "Сертификаты и паспорта на товары предоставляются по запросу у менеджера.",
            "Уточните нужный документ перед оплатой или доставкой.",
        ],
    },
    "price-list": {
        "title": "Прайс",
        "paragraphs": [
            "Прайс формируется из товаров, загруженных в локальную CMS.",
            "Нажмите «Скачать прайс», чтобы получить CSV-файл с текущими данными.",
        ],
    },
    "hits": {
        "title": "Хиты продаж",
        "paragraphs": [
            "Подборку популярных товаров подтвердит менеджер.",
            "В загруженных данных нет отдельного признака хитов продаж.",
        ],
    },
    "compare": {
        "title": "Сравнение товаров",
        "paragraphs": [
            "Раздел сравнения пока является информационной заглушкой локального прототипа.",
            "Характеристики товаров доступны в их карточках.",
        ],
    },
    "favorites": {
        "title": "Избранное",
        "paragraphs": [
            "Раздел избранного пока является информационной заглушкой локального прототипа.",
            "Товары можно добавить в корзину и оформить заказ.",
        ],
    },
    "returns": {
        "title": "Возврат товаров",
        "paragraphs": [
            "Условия возврата согласовываются с менеджером после подтверждения заказа.",
        ],
    },
    "privacy": {
        "title": "Конфиденциальность",
        "paragraphs": [
            "В локальном прототипе контактные данные заказа хранятся только в локальной базе CMS.",
        ],
    },
    "terms": {
        "title": "Условия использования",
        "paragraphs": [
            "Это демонстрационная витрина. Цены, наличие и условия получения подтверждаются менеджером.",
        ],
    },
}

# Pickup points stay in their own table. These values are used only when a new
# database is created or when old rows receive newly added columns.
DEFAULT_PICKUP_POINTS = [
    {
        "code": "mir",
        "name": "Мир",
        "address": "Гродненская область, г. п. Мир, ул. Красноармейская, 36а",
        "schedule": "Ежедневно: 08:30–18:30",
        "phone": "+375 15 963-63-85",
        "phone_href": "+37515963385",
        "map_url": "https://yandex.by/maps/org/stroitelny_magazin/107359312058/",
        "map_embed_url": "https://yandex.by/map-widget/v1/org/stroitelny_magazin/107359312058/?ll=26.454361%2C53.456744&z=16",
    },
    {
        "code": "korelichi",
        "name": "Кореличи",
        "address": "Гродненская область, г. п. Кореличи, ул. Школьная, 20",
        "schedule": "Ежедневно: 08:30–18:30",
        "phone": "+375 15 967-10-57",
        "phone_href": "+37515967105",
        "map_url": "https://yandex.by/maps/org/stroymarket/188974079429/",
        "map_embed_url": "https://yandex.by/map-widget/v1/org/stroymarket/188974079429/?ll=26.146320%2C53.573627&z=16",
    },
]


def default_content() -> dict[str, Any]:
    return {
        "texts": copy.deepcopy(TEXT_DEFAULTS),
        "info_pages": copy.deepcopy(DEFAULT_INFO_PAGES),
    }


def normalize_content(raw: Any, *, base: dict[str, Any] | None = None) -> dict[str, Any]:
    """Validate and fill missing CMS values without discarding existing ones."""
    if not isinstance(raw, dict):
        raise ValueError("Содержимое сайта должно быть объектом JSON")
    base_content = base if isinstance(base, dict) else default_content()
    raw_texts = raw.get("texts", {})
    base_texts = base_content.get("texts", TEXT_DEFAULTS)
    if not isinstance(raw_texts, dict):
        raise ValueError("Поле texts должно быть объектом")
    unknown = set(raw_texts) - set(TEXT_DEFAULTS)
    if unknown:
        raise ValueError(f"Неизвестные поля содержимого: {', '.join(sorted(unknown))}")
    texts: dict[str, str] = {}
    for key, default in TEXT_DEFAULTS.items():
        value = raw_texts.get(key, base_texts.get(key, default))
        if not isinstance(value, str):
            raise ValueError(f"Поле {key} должно быть текстом")
        if len(value) > 20000:
            raise ValueError(f"Поле {key} слишком длинное")
        texts[key] = value

    logo_url = texts["common.logo_url"]
    if logo_url:
        try:
            parsed_logo = urlsplit(logo_url)
        except ValueError:
            parsed_logo = None
        is_local = (
            parsed_logo is not None
            and not parsed_logo.scheme
            and logo_url.startswith("/")
            and not logo_url.startswith("//")
        )
        is_remote = (
            parsed_logo is not None
            and parsed_logo.scheme in {"http", "https"}
            and bool(parsed_logo.netloc)
        )
        if not (is_local or is_remote):
            raise ValueError("Ссылка на логотип должна быть локальной или HTTP(S)")

    raw_pages = raw.get("info_pages", base_content.get("info_pages", DEFAULT_INFO_PAGES))
    if not isinstance(raw_pages, dict):
        raise ValueError("info_pages должно быть объектом")
    pages: dict[str, dict[str, Any]] = {}
    for slug, page in raw_pages.items():
        if not isinstance(slug, str) or not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,63}", slug):
            raise ValueError(f"Некорректный адрес информационной страницы: {slug}")
        if not isinstance(page, dict):
            raise ValueError(f"Страница {slug} должна быть объектом")
        title = page.get("title", "")
        paragraphs = page.get("paragraphs", [])
        if not isinstance(title, str) or not title.strip():
            raise ValueError(f"Укажите заголовок страницы {slug}")
        if len(title) > 500:
            raise ValueError(f"Заголовок страницы {slug} слишком длинный")
        if not isinstance(paragraphs, list) or len(paragraphs) > 100:
            raise ValueError(f"Страница {slug} должна содержать список абзацев")
        clean_paragraphs: list[str] = []
        for paragraph in paragraphs:
            if not isinstance(paragraph, str) or len(paragraph) > 20000:
                raise ValueError(f"Некорректный абзац на странице {slug}")
            clean_paragraphs.append(paragraph)
        pages[slug] = {"title": title, "paragraphs": clean_paragraphs}
    if not pages:
        raise ValueError("Должна остаться хотя бы одна информационная страница")
    return {"texts": texts, "info_pages": pages}


def ensure_site_content(db) -> None:
    """Create or migrate the single site-content setting without overwriting edits."""
    row = db.execute("SELECT value FROM settings WHERE key = ?", (SETTINGS_KEY,)).fetchone()
    defaults = default_content()
    if row is None:
        value = defaults
    else:
        try:
            value = normalize_content(json.loads(row["value"]), base=defaults)
        except (TypeError, json.JSONDecodeError, ValueError):
            # A damaged optional content setting must not make the storefront
            # unavailable.  Product/order data is never touched here.
            value = defaults
    db.execute(
        """INSERT INTO settings(key, value) VALUES(?, ?)
           ON CONFLICT(key) DO UPDATE SET value = excluded.value""",
        (SETTINGS_KEY, json.dumps(value, ensure_ascii=False)),
    )


def get_site_content() -> dict[str, Any]:
    """Read CMS content in the current Flask application context."""
    from flask import g
    from database import get_db

    cached = getattr(g, "_cms_site_content", None)
    if cached is not None:
        return cached
    db = get_db()
    row = db.execute("SELECT value FROM settings WHERE key = ?", (SETTINGS_KEY,)).fetchone()
    if row is None:
        ensure_site_content(db)
        db.commit()
        row = db.execute("SELECT value FROM settings WHERE key = ?", (SETTINGS_KEY,)).fetchone()
    try:
        content = normalize_content(json.loads(row["value"]), base=default_content())
    except (TypeError, json.JSONDecodeError, ValueError):
        content = default_content()
    g._cms_site_content = content
    return content


def save_site_content(db, content: dict[str, Any]) -> dict[str, Any]:
    normalized = normalize_content(content, base=get_site_content())
    db.execute(
        """INSERT INTO settings(key, value) VALUES(?, ?)
           ON CONFLICT(key) DO UPDATE SET value = excluded.value""",
        (SETTINGS_KEY, json.dumps(normalized, ensure_ascii=False)),
    )
    db.commit()
    from flask import g

    g._cms_site_content = normalized
    return normalized
