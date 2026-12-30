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
# Python (полная версия: сайт, заказы, админка)
.venv/bin/python -m unittest discover -s tests -q   # 69 тестов, все OK на 2026-12-30
.venv/bin/python -m py_compile app.py database.py storefront.py site_content.py site_admin.py security.py importer.py xlsx_images.py scripts/seed.py cms_paths.py
node --check static/app.js && node --check static/store.js && node --check static/orders.js
# Живой сервер (отдельная временная БД, пароль только из окружения):
CMS_DATABASE=/tmp/cms-live.db CMS_ADMIN_PASSWORD=... PORT=5000 .venv/bin/python app.py &
CMS_ADMIN_PASSWORD=... python3 tests/live_http_check.py http://127.0.0.1:5000   # 9 проверок, все OK

# PHP / OSPanel-вариант (hoster/)
php hoster/tests/smoke.php                          # нужен PHP с pdo_sqlite, zip, dom, mbstring
hoster/tests/mysql/setup-sandbox-mysql.sh &         # песочница: настоящий MySQL 5.7 на 127.0.0.1:3307
CMS_TEST_DB_PORT=3307 python3 hoster/tests/mysql/schema_check.py     # schema.sql на MySQL, 11 проверок
node hoster/tests/wasm/run-http-sqlite.mjs          # HTTP-роутинг index.php в PHP-Wasm, 16 проверок

git diff --check
```

Где что лежит для тестов PHP без OSPanel: `hoster/tests/wasm/` (PHP 8.3 в
WebAssembly, нужен `/tmp/phpwasm` с `@php-wasm/node@3.1.73`), `hoster/tests/mysql/`
(схема на реальном MySQL). Известный баг php-wasm с MySQL и воспроизведение —
`hoster/tests/wasm/repro-wasm-mysql-ok-packet.mjs`; подробности — `docs/OSPANEL.md`
и `HANDOFF.md`, раздел 91.

## Состояние на 2026-12-30 (раздел 91 HANDOFF)

- Ветка текущей работы: `arena/7a78ca57-cms` (от `main` cbb38f4). В неё влит код
  предыдущих веток `arena/71e28938-cms` (PR #1, открыт, не смержен) и
  `arena/f24210b2-cms` (подготовка к OSPanel). Старые ветки не удалять до
  решения пользователя.
- Claim предыдущего агента «на OSPanel нельзя протестировать» проверен: OSPanel
  (Windows GUI с Apache) в песочнице не запустить, но MySQL-сервер, PHP-код и
  HTTP-роутинг проверяются (см. таблицу в `docs/OSPANEL.md`).
- Сайт `/store/` (корзина, checkout, заказы, админка заказов) — **только в
  Python-версии**. PHP-вариант (`hoster/`) витрины не содержит. Это главный
  незакрытый пункт «доделать сайт для OSPanel».
- Следующие задачи (по приоритету): 1) пользователь проходит чек-лист
  `docs/OSPANEL.md` на реальном OSPanel и пишет результат в HANDOFF; 2) решение
  пользователя: портировать витрину в PHP (большая задача, 1914 строк
  `storefront.py`) или держать Python-версию рядом с OSPanel; 3) логин в
  PHP-админку до любой публикации; 4) баг php-wasm с MySQL — либо починить
  клиентский слой Wasm, либо проверять PHP против MySQL на CI (Ubuntu
  runner с MySQL 8 service).
