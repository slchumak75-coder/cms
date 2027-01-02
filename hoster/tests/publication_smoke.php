<?php
declare(strict_types=1);

/**
 * Isolated direct-publication scenario using the real supplier XLSX.
 * Run from repository root: php hoster/tests/publication_smoke.php
 */
putenv('CMS_DB_DRIVER=sqlite');
putenv('CMS_SECRET_KEY=publication-smoke-test-secret-not-for-production');
putenv('CMS_ADMIN_AUTH_REQUIRED=0');
require __DIR__ . '/../src/bootstrap.php';

if (!extension_loaded('pdo_sqlite')) {
    throw new RuntimeException('Для publication smoke test нужен PHP расширение pdo_sqlite.');
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Schema::ensure($pdo);
$repository = new ProductRepository($pdo, 5000);
$shop = new Shop($pdo);
$catalog = new SiteCatalog($pdo);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$create = static function (array $data) use ($repository): array {
    return $repository->create(array_merge([
        'retail_price' => '10.00',
        'stock_note' => 'В наличии',
        'delivery_cost' => '',
    ], $data));
};

// Fresh installations retain the legacy immediate CRUD behavior.  The first
// XLSX import switches to staged mode without changing the public snapshot.
$first = $create(['sku' => 'PHP-MANUAL-1', 'name' => 'Ручной товар']);
$second = $create(['sku' => 'PHP-MANUAL-2', 'name' => 'Второй ручной товар']);
$assert($shop->catalog(['page_size' => 'all'])['total'] === 2, 'Manual products should initially be on the site.');

$filename = 'ООО_ТД_Комплект_(окончательно).xlsx';
$root = dirname(__DIR__, 2);
$report = (new XlsxImporter($pdo, 5000))->import($root . '/' . $filename, $filename);
$importId = (int)$report['import_id'];
$assert($report['valid_rows'] === 1650, 'Unexpected workbook row count.');
$assert(!array_key_exists('publication_status', $report), 'Import response still exposes the removed review model.');
$assert((int)$pdo->query('SELECT COUNT(*) FROM import_products WHERE import_id = ' . $importId)->fetchColumn() === 1650, 'Import membership was not saved.');
$assert($shop->catalog(['page_size' => 'all'])['total'] === 2, 'XLSX import changed the site before publication.');
$assert($shop->find((int)$first['id']) !== null, 'Manual product disappeared before publication.');

// A CMS edit after import is deliberately not a publication operation.
$repository->update((int)$first['id'], ['name' => 'Новое название в CMS']);
$assert($shop->find((int)$first['id'])['name'] === 'Ручной товар', 'CMS edit leaked before publication.');

$published = $catalog->publishImport($importId);
$assert($published === 1650, 'Publishing one workbook must publish exactly its linked rows.');
$assert($shop->catalog(['page_size' => 'all'])['total'] === 1650, 'Published workbook is incomplete.');
$assert($shop->find((int)$first['id']) === null, 'A product outside the selected workbook remained on the site.');
$assert($repository->find((int)$first['id']) !== null, 'Publishing deleted a CMS product instead of replacing the snapshot.');
$assert($repository->find((int)$second['id']) !== null, 'Publishing removed another CMS product.');
$assert((int)$pdo->query('SELECT COUNT(*) FROM site_products')->fetchColumn() === 1650, 'Site snapshot count mismatch.');

// Re-importing the same filename creates a new, independently publishable
// membership set; it never guesses from the filename.
$repeat = (new XlsxImporter($pdo, 5000))->import($root . '/' . $filename, $filename);
$assert($repeat['created_count'] === 0 && $repeat['updated_count'] === 1650, 'Repeat import counts are wrong.');
$repeatId = (int)$repeat['import_id'];
$assert($repeatId !== $importId, 'Repeat import did not create a new history row.');
$assert($shop->catalog(['page_size' => 'all'])['total'] === 1650, 'Repeat import changed the site before publication.');
$catalog->publishImport($repeatId);
$assert($shop->catalog(['page_size' => 'all'])['total'] === 1650, 'Repeat publication changed the selected snapshot size.');

// Explicit full-catalog publication and clear remain separate operations.
$all = $catalog->publishAll();
$assert($all === 1652, 'Full publication should include both manual and imported CMS rows.');
$assert($shop->find((int)$first['id']) !== null, 'Full publication omitted a manual CMS row.');
$cleared = $catalog->clearSite();
$assert($cleared === 1652 && $shop->catalog(['page_size' => 'all'])['total'] === 0, 'Clear did not empty only the public snapshot.');
$assert($repository->count() === 1652, 'Clear deleted CMS products.');
$assert($shop->find((int)$first['id']) === null, 'Cleared product is still readable on the storefront.');

echo json_encode([
    'ok' => true,
    'import_id' => $importId,
    'repeat_import_id' => $repeatId,
    'published_site_total' => $published,
    'full_site_total' => $all,
    'cleared_site_total' => $cleared,
    'cms_products_preserved' => $repository->count(),
    'membership_rows' => 1650,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
