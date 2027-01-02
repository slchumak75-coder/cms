<?php
declare(strict_types=1);

/** Unicode operations shared by importer, search and SQLite CASEFOLD. */
final class Unicode
{
    public static function casefold(string $value): string
    {
        // MB_CASE_FOLD is PHP's Unicode case-fold operation, including the
        // multi-character mappings used by Python's str.casefold().
        if (function_exists('mb_convert_case') && defined('MB_CASE_FOLD')) {
            return mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
        }
        if (function_exists('mb_strtolower')) {
            $value = mb_strtolower($value, 'UTF-8');
        } else {
            $value = strtolower($value);
        }
        // The deployment requirements include mbstring.  These common
        // expansions keep the fallback useful on a minimal PHP installation.
        return str_replace(['ß', 'ẞ', 'ς', 'ﬀ', 'ﬁ', 'ﬂ', 'ﬃ', 'ﬄ', 'ﬅ', 'ﬆ'], ['ss', 'ss', 'σ', 'ff', 'fi', 'fl', 'ffi', 'ffl', 'st', 'st'], $value);
    }
}
