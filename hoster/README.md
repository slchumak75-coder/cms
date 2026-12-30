# Hoster.by Lite — PHP + MySQL deployment

Это отдельная deployment-версия CMS для тарифа **Hoster.by «Лайт»**. Локальный Flask preview из корня репозитория продолжает работать независимо; для hosting используется только содержимое этого каталога.

## Что проверено у провайдера

- Страница тарифа [Лайт](https://hoster.by/service/hosting/unix/lite/) указывает: 5 сайтов, 3 ГБ Fast SSD/NVMe, база данных, SSL Let's Encrypt и backup-менеджер.
- Общая страница [Unix-хостинга](https://hoster.by/service/hosting/unix/) указывает MultiPHP 8.0–8.4, MySQL 5.7/8.0/8.4, Apache/Nginx, `mod_rewrite` и cron.
- Конкретные лимиты панели (количество баз, `upload_max_filesize`, `max_execution_time`, доступные расширения) нужно проверить в ispmanager вашего аккаунта: публичная страница Лайта их не перечисляет.

## Требования к PHP

Рекомендуем **PHP 8.2 или 8.3** и **MySQL 8.0**. Код также рассчитан на PHP 8.0+ и MySQL 5.7+.

Нужны расширения:

- `pdo_mysql`;
- `mbstring`;
- `zip` (`ZipArchive`);
- `dom` (`DOMDocument`, `DOMXPath`).

Composer и PhpSpreadsheet не нужны: XLSX читается нативно через ZIP/XML.

## Структура для загрузки

```text
hoster/
├── public/                 # document root
│   ├── index.html
│   ├── index.php
│   ├── .htaccess
│   └── static/
├── src/                    # PHP backend; не должен быть доступен извне
├── config/
│   └── database.php.example
└── database/
    └── schema.sql
```

В панели hosting укажите document root именно на **`public`**, а не на корень репозитория. Так `src/`, `config/` и SQL-файлы не будут публично доступны.

## Развёртывание

1. В ispmanager создайте одну MySQL-базу и пользователя, дайте пользователю права на эту базу. Сохраните host, port, имя базы, пользователя и пароль из панели.
2. Загрузите содержимое `hoster/` на аккаунт, сохранив структуру. Документный корень сайта — `public/`.
3. Скопируйте `config/database.php.example` в `config/database.php` и заполните данные локально. Не присылайте пароль в чат и не коммитьте `config/database.php`.
4. Выберите PHP 8.2/8.3 в MultiPHP и включите указанные расширения.
5. Импортируйте `database/schema.sql` через web-интерфейс базы данных (phpMyAdmin или аналог из панели).
6. Убедитесь, что `.htaccess` загружен и `mod_rewrite` включён. API должен перенаправляться в `public/index.php`. Если для сайта выбран только Nginx без Apache, нужен эквивалентный rewrite rule в конфигурации Nginx или обратитесь в поддержку hosting.
7. Откройте `https://ваш-домен/api/health`. Должен вернуться JSON с `"ok": true` и `"database": "mysql"`.
8. В разделе **Импорт XLSX** загрузите исходные файлы по очереди:
   - `ООО_ТД_Комплект_(окончательно).xlsx` — ожидается 1 650 созданных, картинок 0 (у ТД внешние URL);
   - `Ю-Пласт общий загрузочный файл.xlsx` — ожидается ещё 328 созданных и **328 встроенных картинок** (`images_imported=328`, хранятся в `product_images`, отдаются с `/api/products/<id>/image`).
9. Проверьте `/api/dashboard`: всего должно быть **1 978 товаров**, лимит — 5 000, `missing_image` = **6** (только строки ТД без исходной ссылки).

> Если база была создана схемой без таблицы `product_images` (версии до
> 2026-12-30), сначала повторно импортируйте актуальный `database/schema.sql`
> в существующую базу (он только добавит таблицу), затем повторно импортируйте XLSX Ю-Пласта.

Можно использовать переменные окружения `CMS_DB_HOST`, `CMS_DB_PORT`, `CMS_DB_NAME`, `CMS_DB_USER`, `CMS_DB_PASSWORD`, `CMS_MAX_PRODUCTS` вместо заполнения config файла, если панель их поддерживает.

## Проверка перед публикацией

- Проверьте фактические лимиты панели: второй XLSX весит около 12,5 МБ, а код принимает файлы до 50 МБ. Если `upload_max_filesize` меньше, временно увеличьте его или загрузите файл через файловый менеджер и импортируйте локально.
- Проверьте `max_execution_time`: большой импорт выполняется синхронно в HTTP-запросе. Для 1 978 строк обычно достаточно стандартного лимита, но на слабом тарифе может потребоваться увеличение.
- Проверьте кодировку `utf8mb4_unicode_ci` и поиск по кириллице.
- Проверьте внешние URL изображений: они не кэшируются локально.
- Перед открытием панели наружу добавьте аутентификацию. Сейчас это локальная admin CMS без ролей и авторизации.
- Сделайте резервную копию базы и файлов; на hosting также есть ежедневные backup-менеджер.

## API

Frontend использует те же routes, что и Flask-версия:

- `GET /api/health`, `/api/dashboard`, `/api/facets`;
- `GET|POST /api/products`, `GET|PUT|DELETE /api/products/<id>`;
- `GET /api/products/<id>/image` — картинка, встроенная в XLSX поставщика (таблица `product_images`);
- `POST /api/import` (multipart `file`);
- `GET /api/imports`;
- `GET /api/export?format=csv|json`;
- `GET /api/template`.

## Повторяемый smoke test

Из корня репозитория при установленном PHP с `pdo_sqlite`, `zip`, `dom` и `mbstring` выполните:

```bash
php hoster/tests/smoke.php
```

Тест использует временную in-memory SQLite-базу и не требует MySQL-credentials. Он проверяет реальные XLSX, повторный импорт, поиск, CRUD и dashboard.

## Локально на OSPanel (Windows)

Та же папка `hoster/` ставится в OSPanel как локальный сайт: домен с
document root **`hoster\public`**, Apache + PHP 8.2/8.3 + MySQL 8.0,
база и схема — через phpMyAdmin, доступы — в `config/database.php`
(host лучше `127.0.0.1`), лимиты PHP (`upload_max_filesize`,
`post_max_size`, `max_execution_time`, `memory_limit`) поднять под импорт.
Пошагово с чек-листом и таблицей ошибок: [`docs/OSPANEL.md`](../docs/OSPANEL.md)
в корне репозитория (при загрузке одного только `hoster/` на сервер этот
файл не нужен — шаги выше самодостаточны).

## Проверки выполнены в sandbox

- Все PHP-файлы успешно разобраны PHP Parser.
- Нативный XLSX importer прочитал оба реальных файла: 1 650 и 328 записей; пустых строк учтено 31 и 0 соответственно.
- Excel-dates преобразуются в ISO: проверено значение `2026-12-23T00:00:00`.
- Полный цикл импорта, повторного импорта, поиска, CRUD и dashboard проверен на временной SQLite-схеме через PHP WebAssembly: итого 1 978, повторная загрузка не создаёт дубликаты.
- Повторная проверка 2026-12-30 (PHP 8.3 Wasm, `@php-wasm/node`): smoke-тест расширен встроенными картинками — импортировано **328** PNG Ю-Пласта, `missing_image = 6`; HTTP-роутинг `public/index.php` прогнан на временной SQLite-копии (health/dashboard/поиск/карточка/роут картинки/404/экспорт — OK); `schema.sql` загружен после механического перевода в SQLite-DDL.
- 2026-12-30 (сессия 91 HANDOFF): **настоящий MySQL 5.7.29** в песочнице
  (`tests/mysql/setup-sandbox-mysql.sh`): `schema.sql` выполняется, UTF-8 поиск,
  FK-каскад `product_images` — `tests/mysql/schema_check.py`, 11/11. HTTP-роутинг
  `public/index.php` — `tests/wasm/run-http-sqlite.mjs`, 16/16 (SQLite-драйвер в
  временной копии). PHP против MySQL внутри Wasm не работает из-за бага php-wasm
  (воспроизведение: `tests/wasm/repro-wasm-mysql-ok-packet.mjs`).
- Реальное подключение к MySQL, `.htaccess` на Hoster.by/OSPanel и браузерная multipart-загрузка здесь не тестировались: нет credentials, Windows/OSPanel и PHP/MySQL server в sandbox. Обязательно сделайте smoke test на тестовой базе перед переносом production данных (для OSPanel — чек-лист в `docs/OSPANEL.md`).

## Безопасность

- `config/database.php` намеренно игнорируется Git; в репозитории только example.
- Не загружайте корень репозитория как document root: исходные XLSX, Python-файлы, tests и handoff не должны быть публичными.
- Не логируйте пароли и содержимое `raw_json` в общедоступных журналах.
