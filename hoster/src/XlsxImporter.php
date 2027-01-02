<?php
declare(strict_types=1);

require_once __DIR__ . '/SiteCatalog.php';

/** Native XLSX reader: ZipArchive + DOM, no Composer dependencies. */
final class XlsxImporter
{
    private PDO $pdo;
    private int $maxProducts;
    private array $headerMap = [];
    private array $dateStyles = [];
    private bool $date1904 = false;

    private const HEADER_MAP_RAW = [
        'Поставщик' => 'supplier',
        'Срок доставки' => 'delivery_time',
        'Дата ближайшей поставки' => 'delivery_time',
        'Стоимость доставки' => 'delivery_cost',
        'Название категории' => 'category',
        'Название подкотегории' => 'subcategory',
        'Штрихкод' => 'barcode',
        'Артикул' => 'sku',
        'Ссылка на картинку' => 'image_url',
        'Наименование' => 'name',
        'Единица измерения' => 'unit',
        'Минимальное количество' => 'min_quantity',
        'Минимальное количество для продажи' => 'min_quantity',
        'Оптовая цена' => 'wholesale_price',
        'Розничная цена' => 'retail_price',
        'Рекомендованная цена' => 'recommended_price',
        'Остаток товара' => 'stock_note',
        'Остаток товара в днях' => 'stock_days',
        'Новинка' => 'is_new',
        'Бренд' => 'brand',
        'Страна изготовитель' => 'country',
        'Производитель' => 'manufacturer',
        'Импортер' => 'importer',
        'Описание' => 'description',
        'Краткая характеристика' => 'short_description',
        'Полная характеристика' => 'characteristics',
        'Срок гарантии в месяцах' => 'warranty_months',
        'Длина товара' => 'length',
        'Ширина товара' => 'width',
        'Высота товара' => 'height',
        'Вес брутто' => 'weight',
        'Вес брутто в кг' => 'weight',
    ];

    public function __construct(PDO $pdo, int $maxProducts = 5000)
    {
        $this->pdo = $pdo;
        $this->maxProducts = $maxProducts;
        foreach (self::HEADER_MAP_RAW as $header => $field) {
            $this->headerMap[$this->normalizeHeader($header)] = $field;
        }
    }

    public function import(string $path, string $filename): array
    {
        if (!is_file($path)) {
            throw new CmsException('Загруженный файл не найден.');
        }
        [$records, $stats] = $this->readWorkbook($path, $filename);
        $existingRows = $this->pdo->query('SELECT id, sku FROM products')->fetchAll();
        $existing = [];
        foreach ($existingRows as $row) {
            $existing[(string)$row['sku']] = (int)$row['id'];
        }
        $newSkus = [];
        foreach ($records as $record) {
            $sku = (string)$record['sku'];
            if (!isset($existing[$sku])) {
                $newSkus[$sku] = true;
            }
        }
        $projected = count($existing) + count($newSkus);
        if ($projected > $this->maxProducts) {
            throw new CmsException(
                'Импорт превысит лимит ' . $this->maxProducts . ' товаров: будет ' . $projected . '.',
                409,
                ['current' => count($existing), 'new' => count($newSkus), 'projected' => $projected, 'max_products' => $this->maxProducts]
            );
        }

        $created = 0;
        $updated = 0;
        $imagesImported = 0;
        $productIds = [];
        $this->pdo->beginTransaction();
        try {
            $find = $this->pdo->prepare('SELECT id FROM products WHERE sku = ?');
            $fields = Product::FIELDS;
            $insert = $this->pdo->prepare(
                'INSERT INTO products (' . implode(', ', $fields) . ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')'
            );
            $updateFields = array_values(array_diff($fields, ['sku']));
            $update = $this->pdo->prepare(
                'UPDATE products SET ' . implode(', ', array_map(static fn($field) => $field . ' = ?', $updateFields)) .
                ', updated_at = CURRENT_TIMESTAMP WHERE sku = ?'
            );
            $saveImage = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? $this->pdo->prepare(
                    'INSERT INTO product_images (product_id, mime_type, data, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP) ' .
                    'ON CONFLICT(product_id) DO UPDATE SET mime_type = excluded.mime_type, data = excluded.data, updated_at = CURRENT_TIMESTAMP'
                )
                : $this->pdo->prepare(
                    'INSERT INTO product_images (product_id, mime_type, data, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP) ' .
                    'ON DUPLICATE KEY UPDATE mime_type = VALUES(mime_type), data = VALUES(data), updated_at = CURRENT_TIMESTAMP'
                );
            $setImageUrl = $this->pdo->prepare('UPDATE products SET image_url = ? WHERE id = ?');

            foreach ($records as $record) {
                $find->execute([$record['sku']]);
                $existingId = $find->fetchColumn();
                if ($existingId !== false) {
                    $productId = (int)$existingId;
                    $values = [];
                    foreach ($updateFields as $field) {
                        $values[] = $record[$field] ?? null;
                    }
                    $values[] = $record['sku'];
                    $update->execute($values);
                    $updated++;
                } else {
                    $values = [];
                    foreach ($fields as $field) {
                        $values[] = $record[$field] ?? null;
                    }
                    $insert->execute($values);
                    $productId = (int)$this->pdo->lastInsertId();
                    $created++;
                }
                $productIds[(string)$record['sku']] = $productId;

                $embedded = $record['_embedded_image'] ?? null;
                if (is_array($embedded)) {
                    $saveImage->execute([$productId, $embedded['mime_type'], $embedded['data']]);
                    $setImageUrl->execute(['/api/products/' . $productId . '/image', $productId]);
                    $imagesImported++;
                }
            }

            $supplier = $records ? ($records[0]['supplier'] ?? '') : '';
            $status = $stats['skipped_count'] > 0 ? 'completed_with_errors' : 'completed';
            $historyFields = ['filename', 'supplier', 'rows_read', 'valid_rows', 'created_count', 'updated_count', 'skipped_count', 'status', 'errors_json'];
            $historyValues = [
                $filename, $supplier, $stats['rows_read'], $stats['valid_rows'], $created, $updated,
                $stats['skipped_count'], $status, json_encode($stats['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
            if (in_array('products_linked', $this->tableColumns('imports'), true)) {
                $historyFields[] = 'products_linked';
                $historyValues[] = 1;
            }
            $history = $this->pdo->prepare(
                'INSERT INTO imports (' . implode(', ', $historyFields) . ') VALUES (' . implode(', ', array_fill(0, count($historyFields), '?')) . ')'
            );
            $history->execute($historyValues);
            $importId = (int)$this->pdo->lastInsertId();

            // Membership is exactly the Python import_products shape.  Do not
            // retain the old review-plan columns (action/data_json) in new
            // imports: publication selects products only through these pairs.
            $ignore = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            $membership = $this->pdo->prepare($ignore . ' INTO import_products (import_id, product_id) VALUES (?, ?)');
            foreach ($productIds as $productId) {
                $membership->execute([$importId, $productId]);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

        // The public snapshot is deliberately untouched until /api/publish.
        (new SiteCatalog($this->pdo))->markStaged();
        $stats['import_id'] = $importId;
        $stats['created_count'] = $created;
        $stats['updated_count'] = $updated;
        $stats['images_imported'] = $imagesImported;
        $stats['status'] = $status;
        $stats['projected_count'] = $projected;
        return $stats;
    }

    private function readWorkbook(string $path, string $filename): array
    {
        if (!class_exists('ZipArchive') || !class_exists('DOMDocument')) {
            throw new CmsException('Загруженный файл не найден. На хостинге должны быть включены PHP-расширения Zip и DOM.');
        }
        $zip = new ZipArchive();
        $openResult = $zip->open($path);
        if ($openResult !== true) {
            throw new CmsException('Не удалось открыть XLSX. Проверьте, что файл не повреждён.');
        }
        try {
            $sharedStrings = $this->sharedStrings($zip);
            $this->loadStyles($zip);
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $workbookPr = (new DOMXPath($workbook))->query('//*[local-name()="workbookPr"]')->item(0);
            $this->date1904 = $workbookPr !== null && in_array(strtolower($workbookPr->getAttribute('date1904')), ['1', 'true'], true);
            $relationships = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $workbookXPath = new DOMXPath($workbook);
            $relationshipMap = [];
            foreach ((new DOMXPath($relationships))->query('//*[local-name()="Relationship"]') as $relationship) {
                $relationshipMap[$relationship->getAttribute('Id')] = $relationship->getAttribute('Target');
            }
            $sheets = $workbookXPath->query('//*[local-name()="sheets"]/*[local-name()="sheet"]');
            foreach ($sheets as $sheet) {
                $relationshipId = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                if ($relationshipId === '') {
                    $relationshipId = $sheet->getAttribute('r:id');
                }
                $target = $relationshipMap[$relationshipId] ?? '';
                $worksheetPath = $this->worksheetPath($target);
                if ($worksheetPath === '' || $zip->locateName($worksheetPath) === false) {
                    continue;
                }
                $rows = $this->readWorksheet($zip, $worksheetPath, $sharedStrings);
                $header = $this->findHeader($rows);
                if ($header === null) {
                    continue;
                }
                [$headerRow, $fields] = $header;
                $imageColumn = array_search('image_url', $fields, true);
                $embeddedImages = $imageColumn === false ? [] : $this->readEmbeddedImages($zip, $worksheetPath, (int)$imageColumn);
                return $this->parseRows($rows, $headerRow, $fields, $filename, (string)$sheet->getAttribute('name'), $embeddedImages);
            }
            throw new CmsException('Не найдена строка заголовков. Нужны колонки «Артикул» и «Наименование».');
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $path): DOMDocument
    {
        $content = $zip->getFromName($path);
        if ($content === false) {
            throw new CmsException('В XLSX отсутствует обязательный XML-файл: ' . $path);
        }
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument();
        $loaded = $document->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new CmsException('Не удалось разобрать XML внутри XLSX.');
        }
        return $document;
    }

    private function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $document = $this->xml($zip, 'xl/sharedStrings.xml');
        $xpath = new DOMXPath($document);
        $result = [];
        foreach ($xpath->query('//*[local-name()="si"]') as $item) {
            $text = '';
            foreach ($xpath->query('.//*[local-name()="t"]', $item) as $node) {
                $text .= $node->textContent;
            }
            $result[] = $text;
        }
        return $result;
    }

    private function readWorksheet(ZipArchive $zip, string $path, array $sharedStrings): array
    {
        $document = $this->xml($zip, $path);
        $xpath = new DOMXPath($document);
        $rows = [];
        $rowNodes = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');
        foreach ($rowNodes as $rowNode) {
            $rowNumber = (int)$rowNode->getAttribute('r');
            $cells = [];
            $fallbackIndex = 0;
            foreach ($xpath->query('./*[local-name()="c"]', $rowNode) as $cell) {
                $reference = $cell->getAttribute('r');
                $column = preg_replace('/\d+/', '', $reference);
                $index = $column !== '' ? $this->columnIndex($column) : $fallbackIndex;
                $fallbackIndex = $index + 1;
                $type = $cell->getAttribute('t');
                $valueNode = $xpath->query('./*[local-name()="v"]', $cell)->item(0);
                $value = $valueNode ? $valueNode->textContent : null;
                if ($type === 'inlineStr') {
                    $value = '';
                    foreach ($xpath->query('.//*[local-name()="t"]', $cell) as $textNode) {
                        $value .= $textNode->textContent;
                    }
                } elseif ($type === 's' && $value !== null && $value !== '') {
                    // Keep the original string, including leading/trailing
                    // whitespace and literal _x000D_ sequences for raw_json.
                    $value = $sharedStrings[(int)$value] ?? '';
                } elseif ($type === 'b') {
                    $value = $value === '1';
                } elseif ($type === 'd') {
                    $value = $this->isoDate((string)$value);
                } elseif ($type === '' || $type === 'n') {
                    $style = (int)$cell->getAttribute('s');
                    if ($value === null || $value === '') {
                        $value = null;
                    } elseif (!empty($this->dateStyles[$style])) {
                        $value = $this->excelDate((float)$value);
                    } else {
                        $value = $this->numericValue($value);
                    }
                }
                $cells[$index] = $value;
            }
            if ($rowNumber > 0) {
                $rows[$rowNumber] = $cells;
            }
        }
        $dimension = $xpath->query('//*[local-name()="dimension"]')->item(0);
        if ($dimension) {
            $reference = $dimension->getAttribute('ref');
            if (preg_match('/(\\d+)$/', $reference, $matches)) {
                $maxRow = (int)$matches[1];
                if ($maxRow > 0 && $maxRow <= 100000) {
                    for ($rowNumber = 1; $rowNumber <= $maxRow; $rowNumber++) {
                        if (!isset($rows[$rowNumber])) {
                            $rows[$rowNumber] = [];
                        }
                    }
                }
            }
        }
        ksort($rows);
        return $rows;
    }

    /** Read the style table so numeric Excel dates become datetime values. */
    private function loadStyles(ZipArchive $zip): void
    {
        $this->dateStyles = [];
        $this->date1904 = false;
        if ($zip->locateName('xl/styles.xml') === false) {
            return;
        }
        $document = $this->xml($zip, 'xl/styles.xml');
        $xpath = new DOMXPath($document);
        $formats = [];
        foreach ($xpath->query('//*[local-name()="numFmts"]/*[local-name()="numFmt"]') as $format) {
            $formats[(int)$format->getAttribute('numFmtId')] = $format->getAttribute('formatCode');
        }
        $index = 0;
        foreach ($xpath->query('//*[local-name()="cellXfs"]/*[local-name()="xf"]') as $style) {
            $formatId = (int)$style->getAttribute('numFmtId');
            $this->dateStyles[$index] = $this->isDateFormat($formatId, $formats[$formatId] ?? '');
            $index++;
        }
    }

    private function isDateFormat(int $formatId, string $format): bool
    {
        $builtin = array_merge(range(14, 22), range(27, 36), [45, 46, 47], range(50, 58));
        if (in_array($formatId, $builtin, true)) {
            return true;
        }
        // Remove quoted literals, locale/color sections and escaped characters
        // before looking for date/time tokens in a custom number format.
        $format = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./u', '', $format) ?? $format;
        return (bool)preg_match('/[ymdhs]/i', $format);
    }

    private function numericValue(string $value)
    {
        if (preg_match('/^-?\d+$/D', $value)) {
            $number = (int)$value;
            if ((string)$number === ltrim($value, '+') || $value === '0' || $value === '-0') {
                return $number;
            }
        }
        return is_numeric($value) ? (float)$value : $value;
    }

    private function isoDate(string $value): string
    {
        try {
            $date = new DateTimeImmutable($value);
            $result = $date->format('Y-m-d\\TH:i:s');
            $microseconds = (int)$date->format('u');
            return $microseconds > 0 ? $result . '.' . $date->format('u') : $result;
        } catch (Throwable $error) {
            return $value;
        }
    }

    private function excelDate(float $serial): string
    {
        $base = $this->date1904 ? '1904-01-01 00:00:00' : '1899-12-30 00:00:00';
        $days = (int)floor($serial);
        $microseconds = (int)round(($serial - $days) * 86400 * 1000000);
        $date = new DateTimeImmutable($base, new DateTimeZone('UTC'));
        $date = $date->modify('+' . $days . ' days')->modify('+' . $microseconds . ' microseconds');
        return $date->format($microseconds % 1000000 === 0 ? 'Y-m-d\\TH:i:s' : 'Y-m-d\\TH:i:s.u');
    }

    private function findHeader(array $rows): ?array
    {
        $checked = 0;
        foreach ($rows as $rowNumber => $cells) {
            if ($checked >= 50) {
                break;
            }
            $checked++;
            $fields = [];
            foreach ($cells as $index => $value) {
                $fields[$index] = $this->headerMap[$this->normalizeHeader($value)] ?? null;
            }
            if (in_array('sku', $fields, true) && in_array('name', $fields, true)) {
                return [(int)$rowNumber, $fields];
            }
        }
        return null;
    }

    private function parseRows(array $rows, int $headerRow, array $fields, string $filename, string $sheet, array $embeddedImages): array
    {
        $rawHeaders = [];
        foreach ($rows[$headerRow] as $index => $value) {
            $rawHeaders[$index] = Product::text($value) !== '' ? Product::text($value) : 'Колонка ' . ($index + 1);
        }
        $records = [];
        $errors = [];
        $seen = [];
        $presentSkus = [];
        $rowsRead = 0;
        $blankRows = 0;
        $skipped = 0;
        $embeddedCount = 0;
        foreach ($rows as $rowNumber => $cells) {
            if ($rowNumber <= $headerRow) {
                continue;
            }
            $empty = true;
            foreach ($cells as $value) {
                // openpyxl treats whitespace and numeric zero as non-empty;
                // only None and the empty string make a row blank.
                if ($value !== null && $value !== '') {
                    $empty = false;
                    break;
                }
            }
            if ($empty) {
                $blankRows++;
                continue;
            }
            $rowsRead++;
            $values = [];
            $raw = [];
            $maxIndex = $cells ? max(array_keys($cells)) : -1;
            for ($index = 0; $index <= $maxIndex; $index++) {
                $value = $cells[$index] ?? null;
                $field = $fields[$index] ?? null;
                if ($field !== null) {
                    $values[$field] = $value;
                }
                if ($value !== null && $value !== '') {
                    $header = $rawHeaders[$index] ?? ('Колонка ' . ($index + 1));
                    // _json_value() in importer.py preserves strings and
                    // numeric/bool types instead of cleaning them a second time.
                    $raw[$header] = $value;
                }
            }
            $sku = Product::singleLine($values['sku'] ?? '');
            $name = Product::singleLine($values['name'] ?? '');
            if ($sku !== '') {
                $presentSkus[$sku] = true;
            }
            if ($sku === '' || $name === '') {
                $skipped++;
                $this->addError($errors, $rowNumber, 'Пустой артикул или наименование');
                continue;
            }
            if (isset($seen[$sku])) {
                $skipped++;
                $this->addError($errors, $rowNumber, 'Дублирующийся артикул: ' . $sku);
                continue;
            }
            $seen[$sku] = true;
            try {
                $record = Product::fromCanonical($values, $filename, $rowNumber, $raw);
                $embedded = $embeddedImages[$rowNumber] ?? null;
                if (is_array($embedded) && ($record['image_url'] ?? '') === '') {
                    $record['_embedded_image'] = $embedded;
                    $embeddedCount++;
                }
                $records[] = $record;
            } catch (Throwable $error) {
                $skipped++;
                $this->addError($errors, $rowNumber, $error->getMessage());
            }
        }
        $stats = [
            'filename' => $filename,
            'sheet' => $sheet,
            'header_row' => $headerRow,
            'rows_read' => $rowsRead,
            'blank_rows' => $blankRows,
            'valid_rows' => count($records),
            'skipped_count' => $skipped,
            'embedded_images' => $embeddedCount,
            'errors' => $errors,
        ];
        return [$records, $stats, $presentSkus];
    }

    /** Extract images anchored in the image_url column of the selected sheet. */
    private function readEmbeddedImages(ZipArchive $zip, string $worksheetPath, int $imageColumn): array
    {
        if ($imageColumn < 0 || $zip->locateName($worksheetPath) === false) {
            return [];
        }
        $sheet = $this->xml($zip, $worksheetPath);
        $xpath = new DOMXPath($sheet);
        $drawing = $xpath->query('//*[local-name()="drawing"]')->item(0);
        if (!$drawing) {
            return [];
        }
        $drawingId = $drawing->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        if ($drawingId === '') {
            $drawingId = $drawing->getAttribute('r:id');
        }
        $relationships = $this->relationships($zip, $worksheetPath);
        $target = $relationships[$drawingId] ?? '';
        if ($target === '') {
            return [];
        }
        $drawingPath = $this->resolvePart($worksheetPath, $target);
        if ($zip->locateName($drawingPath) === false) {
            return [];
        }
        $drawing = $this->xml($zip, $drawingPath);
        $drawingXPath = new DOMXPath($drawing);
        $drawingRelationships = $this->relationships($zip, $drawingPath);
        $images = [];
        $anchors = $drawingXPath->query('//*[local-name()="oneCellAnchor" or local-name()="twoCellAnchor" or local-name()="absoluteAnchor"]');
        foreach ($anchors as $anchor) {
            $from = $drawingXPath->query('.//*[local-name()="from"]', $anchor)->item(0);
            $blip = $drawingXPath->query('.//*[local-name()="blip"]', $anchor)->item(0);
            if (!$from || !$blip) {
                continue;
            }
            $rowNode = $drawingXPath->query('./*[local-name()="row"]', $from)->item(0);
            $columnNode = $drawingXPath->query('./*[local-name()="col"]', $from)->item(0);
            if (!$rowNode || !$columnNode) {
                continue;
            }
            $row = (int)$rowNode->textContent + 1;
            $column = (int)$columnNode->textContent;
            if ($column !== $imageColumn || isset($images[$row])) {
                continue;
            }
            $relationshipId = $blip->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed');
            if ($relationshipId === '') {
                $relationshipId = $blip->getAttribute('r:embed');
            }
            $imageTarget = $drawingRelationships[$relationshipId] ?? '';
            if ($imageTarget === '') {
                continue;
            }
            $imagePath = $this->resolvePart($drawingPath, $imageTarget);
            $data = $zip->getFromName($imagePath);
            if ($data === false) {
                continue;
            }
            $type = $this->imageType($data);
            if ($type === null) {
                continue;
            }
            $images[$row] = ['data' => $data, 'mime_type' => $type[0], 'extension' => $type[1]];
        }
        return $images;
    }

    private function relationships(ZipArchive $zip, string $sourcePart): array
    {
        $part = $this->relationshipsPart($sourcePart);
        if ($zip->locateName($part) === false) {
            return [];
        }
        $document = $this->xml($zip, $part);
        $result = [];
        foreach ((new DOMXPath($document))->query('//*[local-name()="Relationship"]') as $relationship) {
            if ($relationship->getAttribute('TargetMode') === 'External') {
                continue;
            }
            $result[$relationship->getAttribute('Id')] = $relationship->getAttribute('Target');
        }
        return $result;
    }

    private function relationshipsPart(string $sourcePart): string
    {
        return dirname($sourcePart) . '/_rels/' . basename($sourcePart) . '.rels';
    }

    private function resolvePart(string $sourcePart, string $target): string
    {
        $target = str_replace('\\', '/', $target);
        if ($target === '') {
            return '';
        }
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : dirname($sourcePart) . '/' . $target;
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }
        return implode('/', $parts);
    }

    private function imageType(string $data): ?array
    {
        if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return ['image/png', '.png'];
        }
        if (str_starts_with($data, "\xFF\xD8\xFF")) {
            return ['image/jpeg', '.jpg'];
        }
        if (str_starts_with($data, 'GIF87a') || str_starts_with($data, 'GIF89a')) {
            return ['image/gif', '.gif'];
        }
        if (strlen($data) >= 12 && str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
            return ['image/webp', '.webp'];
        }
        if (str_starts_with($data, 'BM')) {
            return ['image/bmp', '.bmp'];
        }
        return null;
    }

    private function addError(array &$errors, int $row, string $message): void
    {
        if (count($errors) < 50) {
            $errors[] = ['row' => $row, 'message' => $message];
        }
    }

    private function normalizeHeader($value): string
    {
        $text = Product::lower(Product::text($value));
        $text = str_replace('ё', 'е', $text);
        $text = preg_replace('/[^a-z0-9а-я]+/u', ' ', $text) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function columnIndex(string $column): int
    {
        $index = 0;
        $column = strtoupper($column);
        $length = strlen($column);
        for ($i = 0; $i < $length; $i++) {
            $index = $index * 26 + (ord($column[$i]) - 64);
        }
        return max(0, $index - 1);
    }

    private function worksheetPath(string $target): string
    {
        $target = str_replace('\\', '/', $target);
        if ($target === '') {
            return '';
        }
        if ($target[0] === '/') {
            $path = ltrim($target, '/');
        } elseif (str_starts_with($target, 'xl/')) {
            $path = $target;
        } else {
            $path = 'xl/' . $target;
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }
        return implode('/', $parts);
    }

    private function tableColumns(string $table): array
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return array_map(static fn(array $column): string => (string)$column['name'], $this->pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll());
        }
        return array_map(static fn(array $column): string => (string)$column['Field'], $this->pdo->query('SHOW COLUMNS FROM ' . $table)->fetchAll());
    }
}
