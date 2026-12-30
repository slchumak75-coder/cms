# AGENTS.md — правила продолжения работы для любого агента

Этот файл — короткая карта для нового агента. Полная хронология и детали:
[`HANDOFF.md`](HANDOFF.md) (разделы идут по порядку; последний раздел —
актуальный статус). Быстрый запуск и возможности: [`README.md`](README.md).
Установка на OSPanel/хостинг: [`docs/OSPANEL.md`](docs/OSPANEL.md),
[`hoster/README.md`](hoster/README.md).

## Что в репозитории (две реализации одного каталога)

| Часть | Стек | Что умеет | Запуск |
|---|---|---|---|
| Корень: `app.py`, `storefront.py`, `database.py`, `importer.py`, `xlsx_images.py`, `site_content.py`, `site_admin.py`, `security.py` | Python 3.11+, Flask, SQLite | **Полная версия**: CMS-админка (`/`), витрина `/store/` (каталог, корзина, checkout, заказы, предзаказ, токен-ссылки), админ заказов, содержимое сайта из CMS | `python scripts/seed.py && python app.py` (порт 5000) или `CMS.exe` / `START_CMS.bat` на Windows |
| `hoster/` | PHP 8.0+ (рекомендуется 8.2/8.3), PDO MySQL, без Composer | Только админка каталога: товары, импорт XLSX, экспорт, dashboard. **Витрины и заказов нет** | OSPanel/хостинг: docroot = `hoster/public` |

Данные: два исходных XLSX в корне (**не изменять**), итого **1 978** товаров
(ТД Комплект 1 650 + Ю-Пласт 328), лимит каталога 5 000. Уникальность —
по `sku` в обеих реализациях.

## Жёсткие правила

1. Исходные XLSX в корне не редактировать и не переименовывать без задачи
   пользователя.
2. Не коммитить: `data/` (SQLite-базы), `*.db/*.sqlite`, `.venv/`,
   `hoster/config/database.php` (пароли БД), `CMS.spec`, `build/`, `dist/`.
   Всё перечисленное уже в `.gitignore` — если файл просится в коммит
   вопреки списку, остановиться и разобраться.
3. Пароли и доступы в чат/коммиты не писать. Пароль администратора
   Python-версии задаётся env-переменной (см. README), не в коде.
4. Изменения полей товара/схемы/импорта делать **в обеих реализациях**
   (Python и PHP) и обновлять тесты обеих; расхождение уже было причиной
   бага (встроенные картинки Ю-Пласта отсутствовали в PHP — исправлено
   портом `xlsx_images.py` в `XlsxImporter.php`, 2026-12-30).
5. После изменений прогонять проверки (ниже) и дописывать новый раздел в
   `HANDOFF.md`, а не переписывать старые разделы.
6. Не выдумывать товары, цены, заказы и «успешные» проверки: если окружение
   не позволяет что-то проверить (например, настоящий OSPanel/MySQL в
   песочнице), честно записать это в HANDOFF и в чек-лист для пользователя.

## Проверки перед коммитом

```bash
.venv/bin/python -m unittest discover -s tests -q   # Python: 69 тестов
.venv/bin/python -m py_compile app.py database.py storefront.py site_content.py site_admin.py security.py importer.py xlsx_images.py scripts/seed.py cms_paths.py
node --check static/app.js && node --check static/store.js && node --check static/orders.js
php hoster/tests/smoke.php                         # нужен PHP с pdo_sqlite, zip, dom, mbstring
git diff --check
```

## Состояние на 2026-12-30

- Ветка `arena/71e28938-cms` (PR #1 «Complete storefront and order
  management», **открыт, не смержен**) — CMS предыдущего агента, взята за
  основу текущей работы.
- Текущая работа: ветка `arena/f24210b2-cms` поверх ветки PR #1 (merge),
  PR на неё — stacked, базу смотри в `gh pr list`.
- Подготовлено для OSPanel: PHP-импорт встроенных картинок, smoke-тест
  расширен, инструкция `docs/OSPANEL.md` с чек-листом для реальной машины.
  Реальный OSPanel в песочнице недоступен — клик-тест за пользователем.
- Следующие задачи (по приоритету): 1) пройти чек-лист `docs/OSPANEL.md`
  на реальной машине и записать результат в HANDOFF; 2) добавить логин в
  PHP-админку перед любой публикацией; 3) при необходимости портировать
  витрину/заказы в PHP либо держать Python-версию рядом на Windows.
