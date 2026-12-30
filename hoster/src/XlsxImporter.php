<?php
declare(strict_types=1);

/** Native XLSX reader: ZipArchive + DOM, no Composer dependencies. */
final class XlsxImporter
{
    private PDO $pdo;
    private int $maxProducts;
    private array $headerMap = [];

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
        $existingRows = $this->pdo->query('SELECT sku FROM products')->fetchAll(PDO::FETCH_COLUMN);
        $existing = array_fill_keys(array_map('strval', $existingRows), true);
        $newSkus = [];
        foreach ($records as $record) {
            if (!isset($existing[$record['sku']])) {
                $newSkus[$record['sku']] = true;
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
        $imageUpsert = null;
        $imageUrlUpdate = null;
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
            foreach ($records as $record) {
                $find->execute([$record['sku']]);
                $found = $find->fetch(PDO::FETCH_ASSOC);
                if ($found) {
                    $productId = (int)$found['id'];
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
                    $existing[$record['sku']] = true;
                    $created++;
                }
                // Embedded XLSX image (only attached by parseRows when the
                // cell has no URL): store the bytes once, then point
                // image_url at the serving route — same as the Python version.
                $embedded = $record['_embedded_image'] ?? null;
                if (is_array($embedded)) {
                    if ($imageUpsert === null) {
                        $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                        $imageUpsert = $driver === 'sqlite'
                            ? $this->pdo->prepare(
                                'INSERT INTO product_images (product_id, mime_type, data, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP) '
                                . 'ON CONFLICT(product_id) DO UPDATE SET mime_type = excluded.mime_type, data = excluded.data, updated_at = CURRENT_TIMESTAMP'
                            )
                            : $this->pdo->prepare(
                                'INSERT INTO product_images (product_id, mime_type, data, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP) '
                                . 'ON DUPLICATE KEY UPDATE mime_type = VALUES(mime_type), data = VALUES(data), updated_at = CURRENT_TIMESTAMP'
                            );
                        $imageUrlUpdate = $this->pdo->prepare('UPDATE products SET image_url = ? WHERE id = ?');
                    }
                    $imageUpsert->bindValue(1, $productId, PDO::PARAM_INT);
                    $imageUpsert->bindValue(2, $embedded['mime_type']);
                    $imageUpsert->bindValue(3, $embedded['data'], PDO::PARAM_LOB);
                    $imageUpsert->execute();
                    $imageUrlUpdate->execute(['/api/products/' . $productId . '/image', $productId]);
                    $imagesImported++;
                }
            }
            $status = $stats['skipped_count'] > 0 ? 'completed_with_errors' : 'completed';
            $supplier = $records ? ($records[0]['supplier'] ?? '') : '';
            $history = $this->pdo->prepare(
                'INSERT INTO imports (filename, supplier, rows_read, valid_rows, created_count, updated_count, skipped_count, status, errors_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $history->execute([
                $filename, $supplier, $stats['rows_read'], $stats['valid_rows'], $created, $updated,
                $stats['skipped_count'], $status, json_encode($stats['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $importId = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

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
            throw new CmsException('На хостинге должны быть включены PHP-расширения Zip и DOM.');
        }
        $zip = new ZipArchive();
        $openResult = $zip->open($path);
        if ($openResult !== true) {
            throw new CmsException('Не удалось открыть XLSX. Проверьте, что файл не повреждён.');
        }
        try {
            $sharedStrings = $this->sharedStrings($zip);
            $workbook = $this->xml($zip, 'xl/workbook.xml');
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
                $embeddedImages = $this->readEmbeddedImages(
                    $zip,
                    $worksheetPath,
                    $imageColumn === false ? null : (int)$imageColumn
                );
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
                $value = $valueNode ? $valueNode->textContent : '';
                if ($type === 'inlineStr') {
                    $value = '';
                    foreach ($xpath->query('.//*[local-name()="t"]', $cell) as $textNode) {
                        $value .= $textNode->textContent;
                    }
                } elseif ($type === 's' && $value !== '') {
                    $value = $sharedStrings[(int)$value] ?? '';
                } elseif ($type === 'b') {
                    $value = $value === '1' ? 'Да' : 'Нет';
                }
                $cells[$index] = $value;
            }
            if ($rowNumber > 0) {
                $rows[$rowNumber] = $cells;
            }
        }
        // Some Excel writers omit completely empty <row> elements. The
        // worksheet dimension still includes them; restore those rows so
        // blank_row statistics match openpyxl and the Python importer.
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

    private function parseRows(array $rows, int $headerRow, array $fields, string $filename, string $sheet, array $embeddedImages = []): array
    {
        $rawHeaders = [];
        foreach ($rows[$headerRow] as $index => $value) {
            $rawHeaders[$index] = Product::text($value) !== '' ? Product::text($value) : 'Колонка ' . ($index + 1);
        }
        $records = [];
        $errors = [];
        $seen = [];
        $rowsRead = 0;
        $blankRows = 0;
        $skipped = 0;
        foreach ($rows as $rowNumber => $cells) {
            if ($rowNumber <= $headerRow) {
                continue;
            }
            $empty = true;
            foreach ($cells as $value) {
                if (Product::text($value) !== '') {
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
                if ($value !== null && Product::text($value) !== '') {
                    $header = $rawHeaders[$index] ?? ('Колонка ' . ($index + 1));
                    $raw[$header] = Product::text($value);
                }
            }
            $sku = Product::singleLine($values['sku'] ?? '');
            $name = Product::singleLine($values['name'] ?? '');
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
                $product = Product::fromCanonical($values, $filename, $rowNumber, $raw);
                // Excel row number -> embedded image, only when the cell has no URL.
                if (isset($embeddedImages[$rowNumber]) && trim((string)$product['image_url']) === '') {
                    $product['_embedded_image'] = $embeddedImages[$rowNumber];
                }
                $records[] = $product;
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
            'embedded_images' => count(array_filter($records, static fn($r) => isset($r['_embedded_image']))),
            'errors' => $errors,
        ];
        return [$records, $stats];
    }

    /**
     * Embedded images for the image column: {excel_row: {mime_type, data}}.
     * Port of xlsx_images.read_embedded_images() from the Python version.
     * Returns [] when the workbook has no drawing (e.g. ТД Комплект URLs).
     */
    private function readEmbeddedImages(ZipArchive $zip, string $sheetPath, ?int $imageColumn): array
    {
        if ($imageColumn === null || $imageColumn < 0) {
            return [];
        }
        try {
            $sheet = $this->xml($zip, $sheetPath);
            $sheetXPath = new DOMXPath($sheet);
            $drawingNode = $sheetXPath->query('//*[local-name()="drawing"]')->item(0);
            if (!$drawingNode instanceof DOMElement) {
                return [];
            }
            $drawingId = $drawingNode->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if ($drawingId === '') {
                $drawingId = $drawingNode->getAttribute('r:id');
            }
            $sheetRels = $this->relationships($zip, $this->relsPart($sheetPath));
            $drawingTarget = $sheetRels[$drawingId] ?? '';
            if ($drawingTarget === '') {
                return [];
            }
            $drawingPart = $this->resolveTarget($sheetPath, $drawingTarget);
            if ($zip->locateName($drawingPart) === false) {
                return [];
            }
            $drawing = $this->xml($zip, $drawingPart);
            $drawingXPath = new DOMXPath($drawing);
            $drawingRels = $this->relationships($zip, $this->relsPart($drawingPart));

            $images = [];
            foreach ($drawingXPath->query('//*[local-name()="blip"]') as $blip) {
                if (!$blip instanceof DOMElement) {
                    continue;
                }
                // Walk up to the anchor element that also holds <from>.
                $anchor = $blip;
                $from = null;
                while ($anchor !== null) {
                    $candidate = $anchor instanceof DOMElement
                        ? (new DOMXPath($anchor->ownerDocument))->query('./*[local-name()="from"]', $anchor)->item(0)
                        : null;
                    if ($candidate !== null) {
                        $from = $candidate;
                        break;
                    }
                    $anchor = $anchor->parentNode;
                }
                if ($from === null) {
                    continue;
                }
                $rowText = '';
                $colText = '';
                foreach ($from->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName === 'row') {
                        $rowText = trim($child->textContent);
                    } elseif ($child instanceof DOMElement && $child->localName === 'col') {
                        $colText = trim($child->textContent);
                    }
                }
                if ($rowText === '' || $colText === '' || !ctype_digit(ltrim($rowText, '-')) || !ctype_digit(ltrim($colText, '-'))) {
                    continue;
                }
                $row = (int)$rowText + 1; // drawing rows are 0-based
                $column = (int)$colText;
                if ($column !== $imageColumn || isset($images[$row])) {
                    continue;
                }
                $embed = $blip->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed');
                if ($embed === '') {
                    $embed = $blip->getAttribute('r:embed');
                }
                $target = $drawingRels[$embed] ?? '';
                if ($target === '') {
                    continue;
                }
                $imagePart = $this->resolveTarget($drawingPart, $target);
                $data = $zip->getFromName($imagePart);
                if ($data === false || $data === '') {
                    continue;
                }
                $mimeType = $this->imageMimeType($data);
                if ($mimeType === null) {
                    continue;
                }
                $images[$row] = ['mime_type' => $mimeType, 'data' => $data];
            }
            return $images;
        } catch (Throwable $error) {
            // A malformed/absent drawing must not break text import:
            // the Python version behaves the same way for missing parts.
            return [];
        }
    }

    private function relationships(ZipArchive $zip, string $relsPath): array
    {
        if ($zip->locateName($relsPath) === false) {
            return [];
        }
        $document = $this->xml($zip, $relsPath);
        $map = [];
        foreach ((new DOMXPath($document))->query('//*[local-name()="Relationship"]') as $relationship) {
            $id = $relationship->getAttribute('Id');
            $target = $relationship->getAttribute('Target');
            if ($id !== '' && $target !== '') {
                $map[$id] = $target;
            }
        }
        return $map;
    }

    private function relsPart(string $part): string
    {
        $dir = str_replace('\\', '/', dirname($part));
        return ($dir === '.' ? '' : $dir . '/') . '_rels/' . basename($part) . '.rels';
    }

    private function resolveTarget(string $sourcePart, string $target): string
    {
        $target = str_replace('\\', '/', $target);
        if (str_starts_with($target, '/')) {
            $path = ltrim($target, '/');
        } else {
            $dir = str_replace('\\', '/', dirname($sourcePart));
            $path = ($dir === '.' ? '' : $dir . '/') . $target;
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

    private function imageMimeType(string $data): ?string
    {
        if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($data, "\xff\xd8\xff")) {
            return 'image/jpeg';
        }
        if (str_starts_with($data, 'GIF87a') || str_starts_with($data, 'GIF89a')) {
            return 'image/gif';
        }
        if (strlen($data) >= 12 && substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (str_starts_with($data, 'BM')) {
            return 'image/bmp';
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
        } elseif (strpos($target, 'xl/') === 0) {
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
}
