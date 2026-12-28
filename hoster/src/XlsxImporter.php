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
                $exists = (bool)$find->fetch();
                if ($exists) {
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
                    $existing[$record['sku']] = true;
                    $created++;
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
                return $this->parseRows($rows, $headerRow, $fields, $filename, (string)$sheet->getAttribute('name'));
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

    private function parseRows(array $rows, int $headerRow, array $fields, string $filename, string $sheet): array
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
                $records[] = Product::fromCanonical($values, $filename, $rowNumber, $raw);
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
            'errors' => $errors,
        ];
        return [$records, $stats];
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
