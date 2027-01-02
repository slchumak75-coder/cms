<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';
require_once __DIR__ . '/Product.php';

/**
 * One-time, catalog-only migration from the Python SQLite database.
 *
 * The uploaded ZIP contains products, site_products and image files.  It does
 * not contain orders, order_items, cart sessions, settings or credentials.
 * Existing products are matched by SKU so their IDs (and therefore old order
 * links) remain stable.  No order table is read for writing or modified here.
 */
final class CatalogImport
{
    public const FORMAT = 'cms-php-catalog-v1';
    private const MAX_ZIP_SIZE = 100 * 1024 * 1024;
    private const IMAGE_MIMES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/bmp' => 'bmp',
    ];

    private PDO $pdo;
    private int $maxProducts;
    private string $storageDir;

    public function __construct(PDO $pdo, int $maxProducts = 5000, ?string $storageDir = null)
    {
        $this->pdo = $pdo;
        $this->maxProducts = max(1, $maxProducts);
        $this->storageDir = $storageDir ?? dirname(__DIR__) . '/storage';
    }

    public function bundledPath(): string
    {
        return $this->storageDir . '/catalog-import.zip';
    }

    /**
     * Import a catalog ZIP in one transaction.  Images are restored if the
     * database transaction fails, so a failed upload does not leave half a
     * catalog behind.
     */
    public function import(string $file, string $filename = 'catalog-import.zip'): array
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new CmsException('Файл импорта не найден.');
        }
        if (filesize($file) > self::MAX_ZIP_SIZE) {
            throw new CmsException('Архив слишком большой. Максимум 100 МБ.', 413);
        }
        if (!class_exists('ZipArchive')) {
            throw new CmsException('Для импорта нужен PHP-модуль Zip. Включите его в Open Server Panel.');
        }

        $zip = new ZipArchive();
        $opened = $zip->open($file);
        if ($opened !== true) {
            throw new CmsException('Не удалось открыть ZIP-архив.');
        }
        $imageBackups = [];
        $imageWritten = [];
        $transactionStarted = false;
        try {
            $manifest = $this->readJson($zip, 'manifest.json');
            $catalog = $this->readJson($zip, 'catalog.json');
            if (($manifest['format'] ?? '') !== self::FORMAT || ($catalog['format'] ?? '') !== self::FORMAT) {
                throw new CmsException('Это не архив каталога CMS.');
            }
            $products = $catalog['products'] ?? null;
            if (!is_array($products) || $products === []) {
                throw new CmsException('В архиве нет товаров.');
            }
            if (isset($manifest['product_count']) && (int)$manifest['product_count'] !== count($products)) {
                throw new CmsException('Повреждён архив: количество товаров не совпадает.');
            }

            $productRows = $this->pdo->query('SELECT id, sku FROM products')->fetchAll();
            $siteRows = $this->pdo->query('SELECT id, sku FROM site_products')->fetchAll();
            $productIds = [];
            $productSkus = [];
            foreach ($productRows as $row) {
                $id = (int)$row['id'];
                $productIds[$id] = (string)$row['sku'];
                $productSkus[(string)$row['sku']] = $id;
            }
            $siteIds = [];
            $siteSkus = [];
            foreach ($siteRows as $row) {
                $id = (int)$row['id'];
                $siteIds[$id] = (string)$row['sku'];
                $siteSkus[(string)$row['sku']] = $id;
            }
            $initialProductCount = count($productIds);
            $nextId = max($this->maxId($productRows), $this->maxId($siteRows)) + 1;
            $planned = [];
            $plannedIds = [];
            $archiveSkus = [];
            $newCount = 0;

            foreach ($products as $index => $record) {
                if (!is_array($record)) {
                    throw new CmsException('Повреждён архив: некорректная строка товара.');
                }
                $sourceId = (int)($record['_source_id'] ?? $record['id'] ?? 0);
                $sku = trim((string)($record['sku'] ?? ''));
                $name = trim((string)($record['name'] ?? ''));
                if ($sku === '' || $name === '') {
                    throw new CmsException('У товара в архиве пустой артикул или название.');
                }
                if (isset($archiveSkus[$sku])) {
                    throw new CmsException('В архиве повторяется артикул ' . $sku . '.');
                }
                $archiveSkus[$sku] = true;
                try {
                    $normalized = Product::normalize($record);
                } catch (Throwable $error) {
                    throw new CmsException('Не удалось прочитать товар ' . $sku . ': ' . $error->getMessage());
                }
                $normalized['sku'] = $sku;
                $normalized['name'] = $name;
                $image = $this->validateImage($zip, $record['_image'] ?? null);

                $existingId = $productSkus[$sku] ?? null;
                $siteId = $siteSkus[$sku] ?? null;
                if ($existingId !== null) {
                    $targetId = $existingId;
                    $productAction = 'update';
                    if (isset($siteIds[$targetId]) && $siteIds[$targetId] !== $sku) {
                        throw new CmsException('Конфликт ID товара ' . $sku . '. Импорт остановлен без изменений.');
                    }
                } elseif ($siteId !== null) {
                    // Recover a snapshot row if the working product was removed
                    // earlier, without creating a duplicate public SKU.
                    $targetId = $siteId;
                    if (isset($productIds[$targetId])) {
                        throw new CmsException('Конфликт ID товара ' . $sku . '. Импорт остановлен без изменений.');
                    }
                    $productAction = 'insert';
                    $newCount++;
                } else {
                    $productAction = 'insert';
                    $targetId = 0;
                    if ($sourceId > 0 && !isset($productIds[$sourceId]) && !isset($siteIds[$sourceId]) && !isset($plannedIds[$sourceId])) {
                        $targetId = $sourceId;
                    } else {
                        while (isset($productIds[$nextId]) || isset($siteIds[$nextId]) || isset($plannedIds[$nextId])) {
                            $nextId++;
                        }
                        $targetId = $nextId++;
                    }
                    $newCount++;
                }
                if ($initialProductCount + $newCount > $this->maxProducts) {
                    throw new CmsException('Достигнут лимит ' . $this->maxProducts . ' товаров. Импорт остановлен.', 409);
                }
                if (isset($plannedIds[$targetId])) {
                    throw new CmsException('В архиве повторяется ID товара.');
                }
                $plannedIds[$targetId] = true;
                $planned[] = [
                    'id' => $targetId,
                    'sku' => $sku,
                    'product_action' => $productAction,
                    'site_action' => isset($siteIds[$targetId]) ? 'update' : 'insert',
                    'data' => $normalized,
                    'image' => $image,
                ];
                // Reserve the ID for subsequent rows in this same archive.
                if ($productAction === 'insert') {
                    $productIds[$targetId] = $sku;
                }
                $siteIds[$targetId] = $sku;
            }

            // Write images before committing the database.  Backups let the
            // catch block restore the previous files if anything fails.
            $imageDir = $this->storageDir . '/images';
            if ($planned && !$this->ensureDirectory($imageDir)) {
                throw new CmsException('Не удалось создать папку для изображений.');
            }
            foreach ($planned as &$item) {
                if ($item['image'] === null) {
                    continue;
                }
                $data = $zip->getFromName($item['image']['file']);
                if ($data === false) {
                    throw new CmsException('Не найдено изображение ' . $item['image']['file'] . '.');
                }
                if (isset($item['image']['sha256']) && !hash_equals((string)$item['image']['sha256'], hash('sha256', $data))) {
                    throw new CmsException('Повреждён файл изображения ' . $item['image']['file'] . '.');
                }
                $mime = (string)$item['image']['mime'];
                if (!isset(self::IMAGE_MIMES[$mime])) {
                    throw new CmsException('Поддерживаются только PNG, JPEG, GIF, WebP и BMP изображения.');
                }
                $final = $imageDir . '/' . $item['id'] . '.' . self::IMAGE_MIMES[$mime];
                $backup = $imageDir . '/.backup-' . bin2hex(random_bytes(6)) . '-' . $item['id'];
                if (is_file($final) && !copy($final, $backup)) {
                    throw new CmsException('Не удалось сохранить старое изображение.');
                }
                if (is_file($final)) {
                    $imageBackups[$final] = $backup;
                }
                $imageWritten[$final] = true;
                if (file_put_contents($final, $data, LOCK_EX) === false) {
                    throw new CmsException('Не удалось записать изображение товара.');
                }
                $item['data']['image_url'] = '/api/products/' . $item['id'] . '/image';
            }
            unset($item);

            $this->pdo->beginTransaction();
            $transactionStarted = true;
            $fields = Product::FIELDS;
            $fieldList = implode(', ', $fields);
            $placeholders = implode(', ', array_fill(0, count($fields), '?'));
            $insertProduct = $this->pdo->prepare('INSERT INTO products (id, ' . $fieldList . ') VALUES (?, ' . $placeholders . ')');
            $updateProduct = $this->pdo->prepare('UPDATE products SET ' . implode(', ', array_map(static fn(string $field): string => $field . ' = ?', $fields)) . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $insertSite = $this->pdo->prepare('INSERT INTO site_products (id, ' . $fieldList . ') VALUES (?, ' . $placeholders . ')');
            $updateSite = $this->pdo->prepare('UPDATE site_products SET ' . implode(', ', array_map(static fn(string $field): string => $field . ' = ?', $fields)) . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $created = 0;
            $updated = 0;
            $images = 0;
            foreach ($planned as $item) {
                $values = [];
                foreach ($fields as $field) {
                    $values[] = $item['data'][$field] ?? null;
                }
                if ($item['product_action'] === 'insert') {
                    $insertProduct->execute(array_merge([$item['id']], $values));
                    $created++;
                } else {
                    $updateProduct->execute(array_merge($values, [$item['id']]));
                    $updated++;
                }
                if ($item['site_action'] === 'insert') {
                    $insertSite->execute(array_merge([$item['id']], $values));
                } else {
                    $updateSite->execute(array_merge($values, [$item['id']]));
                }
                if ($item['image'] !== null) {
                    $images++;
                }
            }
            $this->pdo->commit();
            $transactionStarted = false;
            foreach ($imageBackups as $backup) {
                if (is_file($backup)) {
                    unlink($backup);
                }
            }
            $zip->close();
            return [
                'ok' => true,
                'filename' => basename($filename),
                'created' => $created,
                'updated' => $updated,
                'images' => $images,
                'imported' => count($planned),
                'total_products' => (int)$this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn(),
                'total_site_products' => (int)$this->pdo->query('SELECT COUNT(*) FROM site_products')->fetchColumn(),
            ];
        } catch (Throwable $error) {
            if ($transactionStarted && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->restoreImages($imageWritten, $imageBackups);
            foreach ($imageBackups as $backup) {
                if (is_file($backup)) {
                    unlink($backup);
                }
            }
            $zip->close();
            if ($error instanceof CmsException) {
                throw $error;
            }
            error_log($error->getMessage());
            throw new CmsException('Не удалось импортировать каталог: ' . $error->getMessage(), 500);
        }
    }

    /** Return a public imported image without exposing arbitrary files. */
    public static function imageIn(string $storageDir, int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $directory = $storageDir . '/images';
        foreach (self::IMAGE_MIMES as $mime => $extension) {
            $file = $directory . '/' . $id . '.' . $extension;
            if (is_file($file)) {
                return ['path' => $file, 'mime' => $mime];
            }
        }
        return null;
    }

    private function readJson(ZipArchive $zip, string $name): array
    {
        $raw = $zip->getFromName($name);
        if ($raw === false) {
            throw new CmsException('В архиве отсутствует ' . $name . '.');
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            throw new CmsException('Повреждён файл ' . $name . '.');
        }
        if (!is_array($data)) {
            throw new CmsException('Повреждён файл ' . $name . '.');
        }
        return $data;
    }

    private function validateImage(ZipArchive $zip, $image): ?array
    {
        if ($image === null) {
            return null;
        }
        if (!is_array($image) || empty($image['file']) || empty($image['mime'])) {
            throw new CmsException('Повреждён архив: некорректные данные изображения.');
        }
        $file = (string)$image['file'];
        if (strpos($file, 'images/') !== 0 || strpos($file, '..') !== false || strpos($file, '\\') !== false || $zip->locateName($file) === false) {
            throw new CmsException('Повреждён архив: недопустимый путь изображения.');
        }
        return [
            'file' => $file,
            'mime' => (string)$image['mime'],
            'sha256' => isset($image['sha256']) ? (string)$image['sha256'] : null,
        ];
    }

    private function maxId(array $rows): int
    {
        $max = 0;
        foreach ($rows as $row) {
            $max = max($max, (int)$row['id']);
        }
        return $max;
    }

    private function ensureDirectory(string $directory): bool
    {
        return is_dir($directory) || mkdir($directory, 0775, true) || is_dir($directory);
    }

    private function restoreImages(array $written, array $backups): void
    {
        foreach (array_keys($written) as $file) {
            if (isset($backups[$file]) && is_file($backups[$file])) {
                copy($backups[$file], $file);
            } else {
                unlink($file);
            }
        }
    }
}
