<?php
declare(strict_types=1);

require_once __DIR__ . '/Unicode.php';

/**
 * Shared product normalization for the PHP/MySQL deployment.
 * Field names intentionally match the Python/SQLite version.
 */
final class Product
{
    public const FIELDS = [
        'sku', 'name', 'supplier', 'category', 'subcategory', 'brand', 'country',
        'manufacturer', 'importer', 'description', 'short_description', 'characteristics',
        'image_url', 'barcode', 'unit', 'min_quantity', 'retail_price', 'wholesale_price',
        'recommended_price', 'stock_state', 'stock_note', 'stock_days', 'is_new',
        'delivery_time', 'delivery_cost', 'warranty_months', 'length', 'width', 'height',
        'weight', 'source_file', 'source_row', 'raw_json',
    ];

    public const TEXT_FIELDS = [
        'sku', 'name', 'supplier', 'category', 'subcategory', 'brand', 'country',
        'manufacturer', 'importer', 'description', 'short_description', 'characteristics',
        'image_url', 'barcode', 'unit', 'stock_note', 'delivery_time', 'delivery_cost',
        'length', 'width', 'height', 'weight', 'source_file',
    ];

    public const PRICE_FIELDS = ['retail_price', 'wholesale_price', 'recommended_price'];
    public const INTEGER_FIELDS = ['min_quantity', 'stock_days', 'warranty_months', 'source_row'];
    public const STOCK_STATES = ['in_stock', 'low_stock', 'out_of_stock', 'unknown'];

    public const DEFAULTS = [
        'sku' => '', 'name' => '', 'supplier' => '', 'category' => '', 'subcategory' => '',
        'brand' => '', 'country' => '', 'manufacturer' => '', 'importer' => '',
        'description' => '', 'short_description' => '', 'characteristics' => '',
        'image_url' => '', 'barcode' => '', 'unit' => 'шт.', 'min_quantity' => 1,
        'retail_price' => null, 'wholesale_price' => null, 'recommended_price' => null,
        'stock_state' => 'unknown', 'stock_note' => '', 'stock_days' => null, 'is_new' => 0,
        'delivery_time' => '', 'delivery_cost' => '', 'warranty_months' => null,
        'length' => '', 'width' => '', 'height' => '', 'weight' => '',
        'source_file' => '', 'source_row' => null, 'raw_json' => '{}',
    ];

    public static function defaults(): array
    {
        return self::DEFAULTS;
    }

    public static function text($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'Да' : 'Нет';
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $encoded === false ? '' : $encoded;
        }
        if (is_float($value) && floor($value) === $value) {
            $value = (int)$value;
        }
        $text = str_replace(["\r\n", "\r"], "\n", (string)$value);
        $text = str_replace(['_x000D_', '_x000A_', '_x0009_'], ["\n", "\n", "\t"], $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text);
        return trim($text ?? '');
    }

    public static function singleLine($value): string
    {
        return trim(preg_replace('/\s+/u', ' ', self::text($value)) ?? '');
    }

    public static function lower(string $value): string
    {
        return Unicode::casefold($value);
    }

    public static function decimal($value): ?float
    {
        if ($value === null || is_bool($value)) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return is_finite((float)$value) ? (float)$value : null;
        }
        $text = str_replace(["\xC2\xA0", ' '], '', self::text($value));
        $text = str_replace(',', '.', $text);
        if (!preg_match('/-?\d+(?:\.\d+)?/', $text, $matches)) {
            return null;
        }
        return is_numeric($matches[0]) ? (float)$matches[0] : null;
    }

    public static function integer($value, ?int $default = null): ?int
    {
        $number = self::decimal($value);
        return $number === null ? $default : (int)$number;
    }

    public static function boolean($value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        $text = self::lower(self::text($value));
        return in_array($text, ['1', 'да', 'yes', 'true', 'новинка', 'новое'], true) ? 1 : 0;
    }

    public static function excelDate($value): ?string
    {
        if (!is_numeric($value)) {
            return null;
        }
        $serial = (float)$value;
        // Excel's 1900 date system; values below this range are ordinary
        // numbers (for example, delivery times expressed as days).
        if ($serial < 20000 || $serial > 2958465) {
            return null;
        }
        $days = (int)floor($serial);
        $seconds = (int)round(($serial - $days) * 86400);
        $date = new DateTimeImmutable('1899-12-30 00:00:00', new DateTimeZone('UTC'));
        $date = $date->modify('+' . $days . ' days');
        if ($seconds > 0) {
            $date = $date->modify('+' . $seconds . ' seconds');
        }
        return $date->format('Y-m-d\TH:i:s');
    }

    public static function stockState($note, $days = null): string
    {
        $text = self::lower(self::text($note));
        if (mb_strpos($text, 'нет в наличии') !== false || mb_strpos($text, 'отсутств') !== false) {
            return 'out_of_stock';
        }
        if (mb_strpos($text, 'в наличии') !== false && mb_strpos($text, 'мало') !== false) {
            return 'low_stock';
        }
        if (mb_strpos($text, 'в наличии') !== false || mb_strpos($text, 'много') !== false) {
            return 'in_stock';
        }
        $number = self::decimal($days);
        if ($number !== null) {
            return $number > 0 ? 'in_stock' : 'out_of_stock';
        }
        return 'unknown';
    }

    /** Normalize JSON/form input. With $partial=true only supplied fields are returned. */
    public static function normalize(array $data, bool $partial = false): array
    {
        $result = $partial ? [] : self::defaults();
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if (in_array($field, self::TEXT_FIELDS, true)) {
                $result[$field] = in_array($field, ['sku', 'name'], true) ? self::singleLine($value) : self::text($value);
            } elseif (in_array($field, self::PRICE_FIELDS, true)) {
                $result[$field] = self::decimal($value);
            } elseif (in_array($field, self::INTEGER_FIELDS, true)) {
                $result[$field] = self::integer($value);
            } elseif ($field === 'is_new') {
                $result[$field] = self::boolean($value);
            } elseif ($field === 'stock_state') {
                $state = self::lower(self::text($value));
                $result[$field] = in_array($state, self::STOCK_STATES, true) ? $state : 'unknown';
            } elseif ($field === 'raw_json') {
                if (is_array($value) || is_object($value)) {
                    $result[$field] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } else {
                    $result[$field] = self::text($value) !== '' ? self::text($value) : '{}';
                }
            }
        }
        if ((!$partial || array_key_exists('stock_note', $data)) && !array_key_exists('stock_state', $data)) {
            $note = $result['stock_note'] ?? ($data['stock_note'] ?? '');
            $days = $result['stock_days'] ?? ($data['stock_days'] ?? null);
            $result['stock_state'] = self::stockState($note, $days);
        }
        if (array_key_exists('min_quantity', $result) && empty($result['min_quantity'])) {
            $result['min_quantity'] = 1;
        }
        if (array_key_exists('unit', $result) && $result['unit'] === '') {
            $result['unit'] = 'шт.';
        }
        return $result;
    }

    public static function fromCanonical(array $values, string $filename, int $sourceRow, array $raw): array
    {
        if (isset($values['delivery_time'])) {
            $excelDate = self::excelDate($values['delivery_time']);
            if ($excelDate !== null) {
                $values['delivery_time'] = $excelDate;
            }
        }
        $product = self::normalize($values);
        $product['sku'] = self::singleLine($values['sku'] ?? '');
        $product['name'] = self::singleLine($values['name'] ?? '');
        if ($product['sku'] === '' || $product['name'] === '') {
            throw new InvalidArgumentException('Не заполнены артикул и/или наименование');
        }
        $product['stock_state'] = self::stockState($values['stock_note'] ?? '', $values['stock_days'] ?? null);
        $product['source_file'] = $filename;
        $product['source_row'] = $sourceRow;
        $product['raw_json'] = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        return $product;
    }
}
