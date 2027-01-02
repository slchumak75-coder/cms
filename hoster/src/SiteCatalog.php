<?php
declare(strict_types=1);

require_once __DIR__ . '/CmsException.php';
require_once __DIR__ . '/Product.php';

/**
 * Python-compatible public catalog snapshot.
 *
 * products is the administrator's working catalog. site_products is the
 * snapshot read by the storefront. Publishing one import replaces that
 * snapshot with exactly the products linked to the selected workbook; it does
 * not copy the whole working catalog and does not delete CMS rows or orders.
 */
final class SiteCatalog
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function driver(): string
    {
        return (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    private function defaultStatus(): array
    {
        return [
            'mode' => 'auto',
            'last_published_at' => null,
            'last_published_count' => 0,
            'last_cleared_at' => null,
            'last_cleared_count' => 0,
        ];
    }

    private function savedStatus(): ?array
    {
        $statement = $this->pdo->prepare('SELECT value FROM settings WHERE `key` = ?');
        $statement->execute(['catalog_publication']);
        $value = $statement->fetchColumn();
        if (!is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return null;
        }
        return array_merge($this->defaultStatus(), $decoded);
    }

    private function status(): array
    {
        return $this->savedStatus() ?? $this->defaultStatus();
    }

    private function saveStatus(array $status): void
    {
        $json = json_encode($status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->driver() === 'sqlite') {
            $statement = $this->pdo->prepare(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ' .
                'ON CONFLICT(`key`) DO UPDATE SET value = excluded.value'
            );
        } else {
            $statement = $this->pdo->prepare(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ' .
                'ON DUPLICATE KEY UPDATE value = VALUES(value)'
            );
        }
        $statement->execute(['catalog_publication', $json]);
    }

    private function utcNow(): string
    {
        return gmdate('Y-m-d\\TH:i:sP');
    }

    /** Return the same public metadata shape as catalog_publication.py. */
    public function publicationStatus(): array
    {
        $status = $this->status();
        $cmsCount = (int)$this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
        $siteCount = (int)$this->pdo->query('SELECT COUNT(*) FROM site_products')->fetchColumn();
        $latest = $this->pdo->query(
            'SELECT id, filename, valid_rows, products_linked FROM imports ORDER BY id DESC LIMIT 1'
        )->fetch();
        $nextImport = null;
        if ($latest) {
            $nextImport = [
                'id' => (int)$latest['id'],
                'filename' => (string)$latest['filename'],
                'valid_rows' => (int)$latest['valid_rows'],
                'products_linked' => (int)$latest['products_linked'],
            ];
        }
        return [
            'ok' => true,
            'mode' => $status['mode'] ?? 'staged',
            'cms_count' => $cmsCount,
            'site_count' => $siteCount,
            'published_count' => $siteCount,
            'last_published_at' => $status['last_published_at'] ?? null,
            'last_published_count' => $status['last_published_count'] ?? 0,
            'last_cleared_at' => $status['last_cleared_at'] ?? null,
            'last_cleared_count' => $status['last_cleared_count'] ?? 0,
            'next_import' => $nextImport,
            'publish_scope' => $nextImport !== null ? 'import' : 'all',
        ];
    }

    /** Opt into review mode without changing the current public snapshot. */
    public function markStaged(): void
    {
        $status = $this->status();
        $status['mode'] = 'staged';
        $this->saveStatus($status);
    }

    /**
     * Initialize metadata and, only for a genuinely new snapshot table, copy
     * the old working catalog. An intentionally empty existing snapshot stays
     * empty after restarts, just as in Python.
     */
    public function initializeSnapshot(bool $siteTableExisted): void
    {
        if ($siteTableExisted) {
            if ($this->savedStatus() === null) {
                $status = $this->defaultStatus();
                $siteCount = (int)$this->pdo->query('SELECT COUNT(*) FROM site_products')->fetchColumn();
                $productCount = (int)$this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
                if ($siteCount > 0) {
                    $status['mode'] = 'staged';
                    $status['last_published_count'] = $siteCount;
                } elseif ($productCount > 0) {
                    $status['mode'] = 'staged';
                }
                $this->saveStatus($status);
            }
            return;
        }

        $products = $this->pdo->query('SELECT * FROM products ORDER BY id')->fetchAll();
        $publishedAt = $this->utcNow();
        if ($products) {
            $this->replaceSiteProducts($products, $publishedAt);
        }
        $status = $this->defaultStatus();
        if ($products) {
            $status['mode'] = 'staged';
            $status['last_published_at'] = $publishedAt;
            $status['last_published_count'] = count($products);
        }
        $this->saveStatus($status);
    }

    private function isCmsImageUrl(int $productId, $value): bool
    {
        $prefix = '/api/products/' . $productId . '/image';
        $value = (string)($value ?? '');
        return $value === $prefix || str_starts_with($value, $prefix . '?');
    }

    private function copySiteImage(array $product): void
    {
        $productId = (int)$product['id'];
        $statement = $this->pdo->prepare('SELECT mime_type, data, updated_at FROM product_images WHERE product_id = ?');
        $statement->execute([$productId]);
        $image = $statement->fetch();
        if (!$image || !$this->isCmsImageUrl($productId, $product['image_url'] ?? '')) {
            $this->pdo->prepare('DELETE FROM site_product_images WHERE product_id = ?')->execute([$productId]);
            return;
        }
        if ($this->driver() === 'sqlite') {
            $statement = $this->pdo->prepare(
                'INSERT INTO site_product_images (product_id, mime_type, data, updated_at) VALUES (?, ?, ?, ?) ' .
                'ON CONFLICT(product_id) DO UPDATE SET mime_type = excluded.mime_type, data = excluded.data, updated_at = excluded.updated_at'
            );
        } else {
            $statement = $this->pdo->prepare(
                'INSERT INTO site_product_images (product_id, mime_type, data, updated_at) VALUES (?, ?, ?, ?) ' .
                'ON DUPLICATE KEY UPDATE mime_type = VALUES(mime_type), data = VALUES(data), updated_at = VALUES(updated_at)'
            );
        }
        $statement->execute([
            $productId,
            $image['mime_type'],
            $image['data'],
            $image['updated_at'] ?? null,
        ]);
        $this->pdo->prepare('UPDATE site_products SET image_url = ? WHERE id = ?')->execute([
            '/api/products/' . $productId . '/image?site=1',
            $productId,
        ]);
    }

    private function siteColumns(): array
    {
        return array_merge(['id'], Product::FIELDS, ['created_at', 'updated_at']);
    }

    private function writeNewSiteProduct(array $product, string $publishedAt): void
    {
        $columns = $this->siteColumns();
        $columns[] = 'published_at';
        $values = [];
        foreach ($columns as $column) {
            if ($column === 'published_at') {
                $values[] = $publishedAt;
            } else {
                $values[] = $product[$column] ?? null;
            }
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO site_products (' . implode(', ', $columns) . ') VALUES (' .
            implode(', ', array_fill(0, count($columns), '?')) . ')'
        );
        $statement->execute($values);
        $this->copySiteImage($product);
    }

    private function upsertSiteProduct(array $product): void
    {
        $productId = (int)$product['id'];
        $find = $this->pdo->prepare('SELECT id FROM site_products WHERE id = ?');
        $find->execute([$productId]);
        if (!$find->fetchColumn()) {
            $this->writeNewSiteProduct($product, $this->utcNow());
            return;
        }
        $fields = array_merge(Product::FIELDS, ['created_at', 'updated_at']);
        $values = [];
        foreach ($fields as $field) {
            $values[] = $product[$field] ?? null;
        }
        $values[] = $productId;
        $this->pdo->prepare(
            'UPDATE site_products SET ' . implode(', ', array_map(
                static fn(string $field): string => $field . ' = ?', $fields
            )) . ', published_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute($values);
        $this->copySiteImage($product);
    }

    /** Atomically replace the public snapshot with the supplied CMS rows. */
    private function replaceSiteProducts(array $products, string $publishedAt): int
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec('DELETE FROM site_product_images');
            $this->pdo->exec('DELETE FROM site_products');
            foreach ($products as $product) {
                $this->writeNewSiteProduct($product, $publishedAt);
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return count($products);
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function recordPublication(int $count, ?int $importId, ?string $filename, string $scope, string $publishedAt): void
    {
        $status = $this->status();
        $status['mode'] = 'staged';
        $status['last_published_at'] = $publishedAt;
        $status['last_published_count'] = $count;
        $status['last_publish_scope'] = $scope;
        $status['last_publish_import_id'] = $importId;
        $status['last_publish_filename'] = $filename;
        $this->saveStatus($status);
    }

    /** Publish exactly one workbook, including its embedded image blobs. */
    public function publishImport(int $importId): int
    {
        $statement = $this->pdo->prepare('SELECT * FROM imports WHERE id = ?');
        $statement->execute([$importId]);
        $import = $statement->fetch();
        if (!$import) {
            throw new CmsException('Выбранный импорт не найден');
        }
        $hasLinkedColumn = array_key_exists('products_linked', $import);
        $linked = $hasLinkedColumn ? (int)$import['products_linked'] : 0;
        // Python treats products_linked=0 plus an empty workbook as an
        // authoritative empty import.  Only a non-empty legacy import with no
        // recoverable membership is ambiguous and must be uploaded again.
        if (!$linked && (int)$import['valid_rows'] === 0) {
            $products = [];
            $publishedAt = $this->utcNow();
            $count = $this->replaceSiteProducts($products, $publishedAt);
            $this->recordPublication($count, $importId, (string)$import['filename'], 'import', $publishedAt);
            return $count;
        }
        $items = $this->pdo->prepare('SELECT product_id FROM import_products WHERE import_id = ? ORDER BY product_id');
        $items->execute([$importId]);
        $ids = array_map('intval', $items->fetchAll(PDO::FETCH_COLUMN));
        if (!$linked) {
            throw new CmsException(
                'Для старого импорта с повторным именем файла связь с товарами не восстановлена автоматически. ' .
                'Загрузите XLSX заново и опубликуйте новый импорт.'
            );
        }
        $products = [];
        if ($ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $statement = $this->pdo->prepare(
                'SELECT * FROM products WHERE id IN (' . $placeholders . ') ORDER BY id'
            );
            $statement->execute($ids);
            $products = $statement->fetchAll();
        }
        $publishedAt = $this->utcNow();
        $count = $this->replaceSiteProducts($products, $publishedAt);
        $this->recordPublication($count, $importId, (string)$import['filename'], 'import', $publishedAt);
        return $count;
    }

    /** Full snapshot publication is used only by initial seeding/tests. */
    public function publishAll(): int
    {
        $products = $this->pdo->query('SELECT * FROM products ORDER BY id')->fetchAll();
        $publishedAt = $this->utcNow();
        $count = $this->replaceSiteProducts($products, $publishedAt);
        $this->recordPublication($count, null, null, 'all', $publishedAt);
        return $count;
    }

    /** Direct CRUD synchronization is active only in auto mode. */
    public function syncManualProduct(int $productId): bool
    {
        if (($this->status()['mode'] ?? 'auto') !== 'auto') {
            return false;
        }
        $statement = $this->pdo->prepare('SELECT * FROM products WHERE id = ?');
        $statement->execute([$productId]);
        $product = $statement->fetch();
        if (!$product) {
            $this->pdo->prepare('DELETE FROM site_product_images WHERE product_id = ?')->execute([$productId]);
            $this->pdo->prepare('DELETE FROM site_products WHERE id = ?')->execute([$productId]);
            return true;
        }
        $this->upsertSiteProduct($product);
        return true;
    }

    public function deleteSiteProduct(int $productId): void
    {
        if (($this->status()['mode'] ?? 'auto') !== 'auto') {
            return;
        }
        $this->pdo->prepare('DELETE FROM site_product_images WHERE product_id = ?')->execute([$productId]);
        $this->pdo->prepare('DELETE FROM site_products WHERE id = ?')->execute([$productId]);
    }

    /** Clear only the public snapshot and its token-based carts. */
    public function clearSite(): int
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $count = (int)$this->pdo->query('SELECT COUNT(*) FROM site_products')->fetchColumn();
            $this->pdo->exec('DELETE FROM site_product_images');
            $this->pdo->exec('DELETE FROM site_products');
            $this->pdo->exec('DELETE FROM cart_sessions');
            $status = $this->status();
            $status['mode'] = 'staged';
            $status['last_cleared_at'] = $this->utcNow();
            $status['last_cleared_count'] = $count;
            $this->saveStatus($status);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $count;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }
}
