<?php
declare(strict_types=1);

require_once __DIR__ . '/Product.php';

/** Presentation helpers shared by the PHP storefront templates. */
final class Storefront
{
    private const PRICE_FIELDS = [
        'retail' => 'retail_price',
        'wholesale' => 'wholesale_price',
        'recommended' => 'recommended_price',
    ];

    public static function present(array $product, string $priceType = 'retail'): array
    {
        if (!isset(self::PRICE_FIELDS[$priceType])) {
            $priceType = 'retail';
        }
        $product['price_type'] = $priceType;
        $product['card_name'] = self::cardName($product);
        $selected = $product[self::PRICE_FIELDS[$priceType]] ?? null;
        $product['price_fallback'] = ($selected === null || $selected === '') && $priceType !== 'retail';
        if ($product['price_fallback']) {
            $selected = $product['retail_price'] ?? null;
        }
        $product['display_price'] = $selected === '' ? null : $selected;
        $product['price_available'] = $selected !== null && $selected !== '';
        $product['delivery_text'] = self::deliveryText($product);
        $product['delivery_html'] = self::deliveryHtml($product);
        $product['stock_text'] = trim((string)($product['stock_note'] ?? '')) !== ''
            ? (string)$product['stock_note']
            : SiteContent::text('catalog.product.stock_fallback');
        return $product;
    }

    public static function cardName(array $product): string
    {
        $name = (string)($product['name'] ?? '');
        $sku = trim((string)($product['sku'] ?? ''));
        if ($sku === '') {
            return $name;
        }
        $result = preg_replace('/\s*\(\s*' . preg_quote($sku, '/') . '\s*\)\s*$/iu', '', $name);
        $result = $result === null ? $name : rtrim($result);
        return $result !== '' ? $result : $name;
    }

    public static function money($value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        return number_format((float)$value, 2, '.', '') . ' ' . SiteContent::text('common.currency');
    }

    public static function deliveryText(array $product): string
    {
        $parts = [];
        $time = trim((string)($product['delivery_time'] ?? ''));
        if ($time !== '') {
            $parts[] = function_exists('formatDate') ? formatDate($time, false) : $time;
        }
        $cost = self::deliveryCost($product);
        if ($cost !== '') {
            $parts[] = $cost;
        }
        return $parts ? implode(' · ', $parts) : SiteContent::text('common.delivery_fallback');
    }

    public static function deliveryHtml(array $product): string
    {
        $text = self::deliveryText($product);
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Only the amount is highlighted.  The source text was escaped first,
        // so imported delivery notes cannot inject markup.
        return preg_replace_callback(
            '/\d+(?:[.,]\d+)?\s*руб\.?/iu',
            static fn(array $match): string => '<strong class="delivery-amount">' . $match[0] . '</strong>',
            $escaped
        ) ?? $escaped;
    }

    public static function catalogUrl(array $query, ?int $page = null): string
    {
        $query = array_filter($query, static fn($value): bool => $value !== null && $value !== '');
        if ($page !== null) {
            $query['page'] = $page;
        } else {
            unset($query['page']);
        }
        return '/store/' . ($query ? '?' . http_build_query($query) : '');
    }

    public static function safeReturnTo($value): ?string
    {
        $value = trim((string)($value ?? ''));
        if ($value === '' || strpos($value, '\\') !== false || preg_match('/[\x00-\x1F]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || !in_array($parts['path'] ?? '', ['/store', '/store/'], true)) {
            return null;
        }
        return $value;
    }

    private static function deliveryCost(array $product): string
    {
        $text = trim((string)($product['delivery_cost'] ?? ''));
        if ($text === '') {
            return '';
        }
        $folded = Product::lower($text);
        if (strpos($folded, 'менеджер') !== false || strpos($folded, 'уточн') !== false || strpos($folded, 'соглас') !== false) {
            return SiteContent::text('common.delivery_manager');
        }
        if (strpos($folded, 'бесплатн') === 0) {
            if (function_exists('mb_substr') && function_exists('mb_strtoupper')) {
                return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
            }
            return ucfirst($text);
        }
        return $text;
    }
}
