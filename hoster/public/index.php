<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($path === '/' || $path === '/index.php' || $path === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    exit;
}

if (strpos($path, '/api/') !== 0) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

try {
    $repository = new ProductRepository(Database::connection(), maxProducts());

    if ($path === '/api/health' && $method === 'GET') {
        jsonResponse(['ok' => true, 'database' => 'mysql', 'max_products' => maxProducts()]);
    }
    if ($path === '/api/dashboard' && $method === 'GET') {
        jsonResponse($repository->dashboard());
    }
    if ($path === '/api/facets' && $method === 'GET') {
        jsonResponse($repository->facets());
    }
    if ($path === '/api/products' && $method === 'GET') {
        jsonResponse($repository->products($_GET));
    }
    if ($path === '/api/products' && $method === 'POST') {
        jsonResponse($repository->create(requestJson()), 201);
    }
    if ($path === '/api/imports' && $method === 'GET') {
        jsonResponse(['imports' => $repository->imports()]);
    }
    if ($path === '/api/import' && $method === 'POST') {
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            throw new CmsException('Выберите XLSX-файл.');
        }
        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new CmsException('Не удалось загрузить файл. Проверьте лимит upload_max_filesize.', 413);
        }
        $filename = basename(str_replace('\\', '/', (string)$file['name']));
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new CmsException('Поддерживаются только файлы .xlsx.');
        }
        if ((int)$file['size'] > 50 * 1024 * 1024) {
            throw new CmsException('Файл слишком большой. Максимум 50 МБ.', 413);
        }
        $importer = new XlsxImporter(Database::connection(), maxProducts());
        jsonResponse($importer->import((string)$file['tmp_name'], $filename), 201);
    }
    if ($path === '/api/export' && $method === 'GET') {
        $result = $repository->products($_GET, false);
        $format = strtolower((string)($_GET['format'] ?? 'csv'));
        if ($format === 'json') {
            header('Content-Disposition: attachment; filename=products.json');
            jsonResponse($result['products']);
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=products.csv');
        $output = fopen('php://output', 'w');
        fprintf($output, "\xEF\xBB\xBF");
        $fields = exportFields();
        fputcsv($output, array_column($fields, 1));
        foreach ($result['products'] as $product) {
            $row = [];
            foreach ($fields as [$field, $label]) {
                $row[] = $product[$field] ?? '';
            }
            fputcsv($output, $row);
        }
        fclose($output);
        exit;
    }
    if ($path === '/api/template' && $method === 'GET') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=import-template.csv');
        $output = fopen('php://output', 'w');
        fprintf($output, "\xEF\xBB\xBF");
        $fields = array_values(array_filter(exportFields(), static fn($item) => !in_array($item[0], ['stock_state', 'source_file', 'source_row'], true)));
        fputcsv($output, array_column($fields, 1));
        fclose($output);
        exit;
    }

    if (preg_match('#^/api/products/(\d+)/image$#', $path, $matches) && $method === 'GET') {
        // Bytes embedded in a supplier XLSX (see XlsxImporter/schema.sql).
        $image = $repository->getProductImage((int)$matches[1]);
        if ($image === null) {
            throw new CmsException('Изображение не найдено.', 404);
        }
        header('Content-Type: ' . $image['mime_type']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-cache');
        echo $image['data'];
        exit;
    }

    if (preg_match('#^/api/products/(\d+)$#', $path, $matches)) {
        $id = (int)$matches[1];
        if ($method === 'GET') {
            $product = $repository->find($id);
            if ($product === null) {
                throw new CmsException('Товар не найден.', 404);
            }
            jsonResponse($product);
        }
        if ($method === 'PUT') {
            jsonResponse($repository->update($id, requestJson()));
        }
        if ($method === 'DELETE') {
            if (!$repository->delete($id)) {
                throw new CmsException('Товар не найден.', 404);
            }
            jsonResponse(['ok' => true, 'id' => $id]);
        }
    }

    throw new CmsException('Маршрут не найден.', 404);
} catch (CmsException $error) {
    apiError($error->getMessage(), $error->status(), $error->details());
} catch (InvalidArgumentException $error) {
    apiError($error->getMessage(), 400);
} catch (PDOException $error) {
    if ((string)$error->getCode() === '23000') {
        apiError('Товар с таким артикулом уже существует.', 409);
    }
    error_log($error->getMessage());
    apiError('Ошибка подключения или работы с MySQL.', 500);
} catch (Throwable $error) {
    error_log($error->getMessage());
    apiError('Внутренняя ошибка сервера. Проверьте журнал PHP.', 500);
}

/** CSV columns use source XLSX labels wherever possible. */
function exportFields(): array
{
    return [
        ['sku', 'Артикул'],
        ['name', 'Наименование'],
        ['supplier', 'Поставщик'],
        ['category', 'Название категории'],
        ['subcategory', 'Название подкатегории'],
        ['barcode', 'Штрихкод'],
        ['brand', 'Бренд'],
        ['country', 'Страна изготовитель'],
        ['manufacturer', 'Производитель'],
        ['importer', 'Импортер'],
        ['retail_price', 'Розничная цена'],
        ['wholesale_price', 'Оптовая цена'],
        ['recommended_price', 'Рекомендованная цена'],
        ['stock_state', 'Статус наличия'],
        ['stock_note', 'Остаток товара'],
        ['stock_days', 'Остаток товара в днях'],
        ['is_new', 'Новинка'],
        ['unit', 'Единица измерения'],
        ['min_quantity', 'Минимальное количество'],
        ['image_url', 'Ссылка на картинку'],
        ['description', 'Описание'],
        ['short_description', 'Краткая характеристика'],
        ['characteristics', 'Полная характеристика'],
        ['delivery_time', 'Срок доставки'],
        ['delivery_cost', 'Стоимость доставки'],
        ['warranty_months', 'Срок гарантии в месяцах'],
        ['length', 'Длина товара'],
        ['width', 'Ширина товара'],
        ['height', 'Высота товара'],
        ['weight', 'Вес брутто'],
        ['source_file', 'Исходный файл'],
        ['source_row', 'Исходная строка'],
    ];
}
