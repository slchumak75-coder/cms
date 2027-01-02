<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';

/** Storefront texts and informational pages, matching site_content.py. */
final class SiteContent
{
    private static ?array $defaults = null;
    private static ?WeakMap $cache = null;

    public static function content(?PDO $pdo = null): array
    {
        if ($pdo === null) {
            try {
                $pdo = Database::connection();
            } catch (Throwable $error) {
                return self::defaultContent();
            }
        }
        self::cacheMap();
        if (isset(self::$cache[$pdo])) {
            return self::$cache[$pdo];
        }

        $content = self::defaultContent();
        try {
            $statement = $pdo->prepare('SELECT value FROM settings WHERE `key` = ?');
            $statement->execute(['site_content']);
            $value = $statement->fetchColumn();
            if ($value === false) {
                // get_site_content() creates a missing optional setting.
                return self::ensureStored($pdo);
            }
            if (is_string($value) && $value !== '') {
                $saved = json_decode($value, true);
                if (is_array($saved)) {
                    try {
                        $content = self::normalizeContent($saved, self::defaultContent());
                    } catch (Throwable $error) {
                        $content = self::defaultContent();
                    }
                }
            }
        } catch (Throwable $error) {
            // Content is optional; a broken settings row must not block the shop.
            $content = self::defaultContent();
        }
        self::$cache[$pdo] = $content;
        return $content;
    }

    /** Create or normalize the optional setting just like init_db() does. */
    public static function ensureStored(?PDO $pdo = null): array
    {
        if ($pdo === null) {
            $pdo = Database::connection();
        }
        $content = self::defaultContent();
        try {
            $statement = $pdo->prepare('SELECT value FROM settings WHERE `key` = ?');
            $statement->execute(['site_content']);
            $value = $statement->fetchColumn();
            if ($value !== false && is_string($value) && $value !== '') {
                $saved = json_decode($value, true);
                if (is_array($saved)) {
                    try {
                        $content = self::normalizeContent($saved, self::defaultContent());
                    } catch (Throwable $error) {
                        $content = self::defaultContent();
                    }
                }
            }
            $json = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $statement = $pdo->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET value = excluded.value');
            } else {
                $statement = $pdo->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
            }
            $statement->execute(['site_content', $json]);
        } catch (Throwable $error) {
            // Keep content optional during schema initialization.
        }
        self::cacheMap();
        self::$cache[$pdo] = $content;
        return $content;
    }

    public static function text(string $key, ?PDO $pdo = null): string
    {
        $content = self::content($pdo);
        $value = $content['texts'][$key] ?? $key;
        return is_string($value) ? $value : $key;
    }

    public static function infoPages(?PDO $pdo = null): array
    {
        return self::content($pdo)['info_pages'];
    }

    private static function defaultContent(): array
    {
        if (self::$defaults !== null) {
            return self::$defaults;
        }
        $file = __DIR__ . '/site_content.json';
        $decoded = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        self::$defaults = is_array($decoded) && isset($decoded['texts'], $decoded['info_pages'])
            ? $decoded
            : ['texts' => [], 'info_pages' => []];
        return self::$defaults;
    }

    private static function cacheMap(): void
    {
        if (self::$cache === null) {
            self::$cache = new WeakMap();
        }
    }

    /** Validate and fill missing values exactly as normalize_content() does. */
    public static function normalizeContent(array $raw, ?array $base = null): array
    {
        $baseContent = $base ?? self::defaultContent();
        $baseTexts = isset($baseContent['texts']) && is_array($baseContent['texts'])
            ? $baseContent['texts'] : self::defaultContent()['texts'];
        $rawTexts = array_key_exists('texts', $raw) ? $raw['texts'] : [];
        if (!is_array($rawTexts)) {
            throw new CmsException('Поле texts должно быть объектом');
        }
        $known = array_keys(self::defaultContent()['texts']);
        $unknown = array_diff(array_keys($rawTexts), $known);
        if ($unknown) {
            $unknown = array_map('strval', $unknown);
            sort($unknown, SORT_STRING);
            throw new CmsException('Неизвестные поля содержимого: ' . implode(', ', $unknown));
        }
        $texts = [];
        foreach (self::defaultContent()['texts'] as $key => $default) {
            $value = array_key_exists($key, $rawTexts) ? $rawTexts[$key] : ($baseTexts[$key] ?? $default);
            if (!is_string($value)) {
                throw new CmsException('Поле ' . $key . ' должно быть текстом');
            }
            if (self::length($value) > 20000) {
                throw new CmsException('Поле ' . $key . ' слишком длинное');
            }
            $texts[$key] = $value;
        }
        $logo = $texts['common.logo_url'] ?? '';
        if ($logo !== '') {
            $parts = parse_url($logo);
            $local = $parts !== false && empty($parts['scheme']) && str_starts_with($logo, '/') && !str_starts_with($logo, '//');
            $remote = $parts !== false && isset($parts['scheme'], $parts['host']) && in_array($parts['scheme'], ['http', 'https'], true);
            if (!$local && !$remote) {
                throw new CmsException('Ссылка на логотип должна быть локальной или HTTP(S)');
            }
        }

        $rawPages = array_key_exists('info_pages', $raw)
            ? $raw['info_pages']
            : ($baseContent['info_pages'] ?? self::defaultContent()['info_pages']);
        if (!is_array($rawPages)) {
            throw new CmsException('info_pages должно быть объектом.');
        }
        $pages = [];
        foreach ($rawPages as $slug => $page) {
            if (!is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $slug)) {
                throw new CmsException('Некорректный адрес информационной страницы: ' . $slug);
            }
            if (!is_array($page)) {
                throw new CmsException('Страница ' . $slug . ' должна быть объектом');
            }
            $title = $page['title'] ?? '';
            $paragraphs = $page['paragraphs'] ?? [];
            if (!is_string($title) || trim($title) === '') {
                throw new CmsException('Укажите заголовок страницы ' . $slug);
            }
            if (self::length($title) > 500) {
                throw new CmsException('Заголовок страницы ' . $slug . ' слишком длинный');
            }
            if (!is_array($paragraphs) || !self::isList($paragraphs) || count($paragraphs) > 100) {
                throw new CmsException('Страница ' . $slug . ' должна содержать список абзацев');
            }
            $clean = [];
            foreach ($paragraphs as $paragraph) {
                if (!is_string($paragraph) || self::length($paragraph) > 20000) {
                    throw new CmsException('Некорректный абзац на странице ' . $slug);
                }
                $clean[] = $paragraph;
            }
            $pages[$slug] = ['title' => $title, 'paragraphs' => $clean];
        }
        if ($pages === []) {
            throw new CmsException('Должна остаться хотя бы одна информационная страница');
        }
        return ['texts' => $texts, 'info_pages' => $pages];
    }

    private static function isList(array $value): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($value);
        }
        return array_keys($value) === range(0, count($value) - 1);
    }

    public static function fieldDefinitions(): array
    {
        $file = __DIR__ . '/site_fields.json';
        $decoded = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        return is_array($decoded) ? $decoded : ['fields' => [], 'sections' => []];
    }

    /** Merge a partial API payload, validate it, and save the complete object. */
    public static function updateContent(array $incoming, ?PDO $pdo = null): array
    {
        if ($pdo === null) {
            $pdo = Database::connection();
        }
        $current = self::content($pdo);
        $texts = $current['texts'];
        $pages = $current['info_pages'];
        if (array_key_exists('texts', $incoming)) {
            if (!is_array($incoming['texts'])) {
                throw new CmsException('texts должно быть объектом');
            }
            $texts = array_replace($texts, $incoming['texts']);
        }
        if (array_key_exists('info_pages', $incoming)) {
            if (!is_array($incoming['info_pages'])) {
                throw new CmsException('info_pages должно быть объектом.');
            }
            $pages = array_replace($pages, $incoming['info_pages']);
        }
        $normalized = self::normalizeContent(['texts' => $texts, 'info_pages' => $pages], $current);
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $statement = $pdo->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET value = excluded.value');
        } else {
            $statement = $pdo->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
        }
        $statement->execute(['site_content', $json]);
        self::cacheMap();
        self::$cache[$pdo] = $normalized;
        return $normalized;
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}
