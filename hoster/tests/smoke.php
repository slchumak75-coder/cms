<?php
declare(strict_types=1);

/**
 * Local PHP smoke test using an in-memory SQLite database.
 * It tests the same importer/repository code; MySQL schema is tested separately
 * on the hosting account because this file deliberately needs no credentials.
 *
 * Run from repository root: php hoster/tests/smoke.php
 */
$root = dirname(__DIR__, 2);
require __DIR__ . '/../src/CmsException.php';
require __DIR__ . '/../src/Product.php';
require __DIR__ . '/../src/ProductRepository.php';
require __DIR__ . '/../src/XlsxImporter.php';

if (!extension_loaded('pdo_sqlite')) {
    throw new RuntimeException('Для smoke test нужен PHP расширение pdo_sqlite.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$columns = ['id INTEGER PRIMARY KEY AUTOINCREMENT'];
foreach (Product::FIELDS as $field) {
    $columns[] = $field . ' TEXT' . ($field === 'sku' ? ' UNIQUE' : '');
}
$columns[] = 'created_at TEXT DEFAULT CURRENT_TIMESTAMP';
$columns[] = 'updated_at TEXT DEFAULT CURRENT_TIMESTAMP';
$pdo->exec('CREATE TABLE products (' . implode(', ', $columns) . ')');
$pdo->exec(
    'CREATE TABLE product_images (
        product_id INTEGER PRIMARY KEY,
        mime_type TEXT NOT NULL,
        data BLOB NOT NULL,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);
$pdo->exec(
    'CREATE TABLE imports (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename TEXT, supplier TEXT, rows_read INTEGER, valid_rows INTEGER,
        created_count INTEGER, updated_count INTEGER, skipped_count INTEGER,
        status TEXT, errors_json TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);

$files = [
    // filename => [valid_rows, blank_rows, embedded_images]
    'ООО_ТД_Комплект_(окончательно).xlsx' => [1650, 31, 0],
    'Ю-Пласт общий загрузочный файл.xlsx' => [328, 0, 328],
];
$reports = [];
foreach ($files as $filename => [$expectedRows, $expectedBlank, $expectedImages]) {
    $importer = new XlsxImporter($pdo, 5000);
    $report = $importer->import($root . '/' . $filename, $filename);
    if ($report['valid_rows'] !== $expectedRows || $report['blank_rows'] !== $expectedBlank || $report['skipped_count'] !== 0
        || ($report['embedded_images'] ?? null) !== $expectedImages || ($report['images_imported'] ?? null) !== $expectedImages) {
        throw new RuntimeException('Unexpected import report for ' . $filename . ': ' . json_encode($report));
    }
    $reports[$filename] = $report;
}

$repository = new ProductRepository($pdo, 5000);
if ($repository->count() !== 1978) {
    throw new RuntimeException('Expected 1978 products after initial import.');
}
$repeat = (new XlsxImporter($pdo, 5000))->import($root . '/ООО_ТД_Комплект_(окончательно).xlsx', 'ООО_ТД_Комплект_(окончательно).xlsx');
if ($repeat['created_count'] !== 0 || $repeat['updated_count'] !== 1650 || $repository->count() !== 1978) {
    throw new RuntimeException('Repeat import created duplicates or incorrect counts.');
}
$repeatYu = (new XlsxImporter($pdo, 5000))->import($root . '/Ю-Пласт общий загрузочный файл.xlsx', 'Ю-Пласт общий загрузочный файл.xlsx');
if ($repeatYu['created_count'] !== 0 || $repeatYu['updated_count'] !== 328 || $repeatYu['images_imported'] !== 328
    || (int)$pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn() !== 328) {
    throw new RuntimeException('Repeat Yu-Plast import must refresh 328 images without duplicates.');
}
$dateStatement = $pdo->prepare('SELECT delivery_time FROM products WHERE sku = ?');
$dateStatement->execute(['ИДФР298135001-07']);
$excelDate = $dateStatement->fetchColumn();
if ($excelDate !== '2026-12-23T00:00:00') {
    throw new RuntimeException('Excel date normalization failed: ' . $excelDate);
}
$search = $repository->products(['search' => 'BOSCH', 'page_size' => 2]);
if ($search['total'] !== 41) {
    throw new RuntimeException('Unexpected BOSCH search count: ' . $search['total']);
}
$created = $repository->create([
    'sku' => 'PHP-SMOKE-1', 'name' => 'PHP smoke test', 'retail_price' => '10,50',
    'stock_note' => 'В наличии. Много',
]);
$updated = $repository->update($created['id'], ['name' => 'PHP smoke test updated']);
if ($updated['name'] !== 'PHP smoke test updated' || $updated['retail_price'] !== 10.5) {
    throw new RuntimeException('CRUD update failed.');
}
if (!$repository->delete($created['id'])) {
    throw new RuntimeException('CRUD delete failed.');
}
$dashboard = $repository->dashboard();
if ($dashboard['total'] !== 1978) {
    throw new RuntimeException('Dashboard count mismatch.');
}
// After embedded-image import only the 6 ТД Комплект rows without any
// source image URL may still miss an image (Python version reports the same 6).
if ($dashboard['quality']['missing_image'] !== 6) {
    throw new RuntimeException('Expected missing_image=6, got ' . $dashboard['quality']['missing_image']);
}
$yuStatement = $pdo->prepare('SELECT id, image_url FROM products WHERE sku = ?');
$yuStatement->execute(['КБ-1-1-1']);
$yuProduct = $yuStatement->fetch(PDO::FETCH_ASSOC);
if ($yuProduct === false || $yuProduct['image_url'] !== '/api/products/' . $yuProduct['id'] . '/image') {
    throw new RuntimeException('Embedded Yu-Plast image_url was not rewritten to the image route.');
}
$yuImage = $repository->getProductImage((int)$yuProduct['id']);
if ($yuImage === null || $yuImage['mime_type'] !== 'image/png' || strncmp((string)$yuImage['data'], "\x89PNG\r\n\x1a\n", 8) !== 0) {
    throw new RuntimeException('Embedded Yu-Plast image bytes/mime are invalid.');
}
if ($repository->getProductImage(999999999) !== null) {
    throw new RuntimeException('Missing product image must return null.');
}

echo json_encode([
    'ok' => true,
    'products' => $repository->count(),
    'imports' => array_map(static fn($report) => [
        'valid_rows' => $report['valid_rows'],
        'blank_rows' => $report['blank_rows'],
        'created_count' => $report['created_count'],
    ], $reports),
    'repeat_updated' => $repeat['updated_count'],
    'search_bosch' => $search['total'],
    'excel_date' => $excelDate,
    'images_imported' => array_sum(array_column($reports, 'images_imported')),
    'missing_image' => $dashboard['quality']['missing_image'],
    'crud' => 'ok',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
