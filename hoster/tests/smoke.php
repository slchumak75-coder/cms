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
require __DIR__ . '/../src/Schema.php';
require __DIR__ . '/../src/ProductRepository.php';
require __DIR__ . '/../src/XlsxImporter.php';

if (!extension_loaded('pdo_sqlite')) {
    throw new RuntimeException('Для smoke test нужен PHP расширение pdo_sqlite.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
Schema::ensure($pdo);

$files = [
    'ООО_ТД_Комплект_(окончательно).xlsx' => [1650, 31],
    'Ю-Пласт общий загрузочный файл.xlsx' => [328, 0],
];
$reports = [];
foreach ($files as $filename => [$expectedRows, $expectedBlank]) {
    $importer = new XlsxImporter($pdo, 5000);
    $report = $importer->import($root . '/' . $filename, $filename);
    if ($report['valid_rows'] !== $expectedRows || $report['blank_rows'] !== $expectedBlank || $report['skipped_count'] !== 0) {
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
$dateStatement = $pdo->prepare('SELECT delivery_time FROM products WHERE sku = ?');
$dateStatement->execute(['ИДФР298135001-07']);
$excelDate = $dateStatement->fetchColumn();
if ($excelDate !== '2026-12-23T00:00:00') {
    throw new RuntimeException('Excel date normalization failed: ' . $excelDate);
}
$rawStatement = $pdo->prepare('SELECT raw_json FROM products WHERE sku = ?');
$rawStatement->execute(['ИДФР298135001-07']);
$dateRaw = json_decode((string)$rawStatement->fetchColumn(), true);
if (($dateRaw['Срок доставки'] ?? null) !== '2026-12-23T00:00:00') {
    throw new RuntimeException('raw_json did not preserve the Excel datetime.');
}
$rawStatement->execute(['2608P00233']);
$textRaw = json_decode((string)$rawStatement->fetchColumn(), true);
if (($textRaw['Минимальное количество'] ?? null) !== ' Минимальный заказ 1 шт.') {
    throw new RuntimeException('raw_json trimmed an original string.');
}
$rawStatement->execute(['КБ-1-1-1']);
$numberRaw = json_decode((string)$rawStatement->fetchColumn(), true);
if (($numberRaw['Длина товара'] ?? null) !== 3050 || ($numberRaw['Ширина товара'] ?? null) !== 230) {
    throw new RuntimeException('raw_json did not preserve numeric cell types.');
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
    'crud' => 'ok',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
