<?php
/**
 * Shared Text & Casing Normalization Helpers
 */

if (!function_exists('normalize_whitespace')) {
    function normalize_whitespace($value): string
    {
        if ($value === null) {
            return '';
        }

        $str = (string)$value;
        $collapsed = preg_replace('/[\p{Z}\s]+/u', ' ', $str);
        if ($collapsed === null) {
            $collapsed = preg_replace('/\s+/', ' ', $str);
        }

        return trim((string)$collapsed);
    }
}

if (!function_exists('normalize_upper')) {
    function normalize_upper($value): string
    {
        $clean = normalize_whitespace($value);
        if ($clean === '') {
            return '';
        }

        return function_exists('mb_strtoupper')
            ? mb_strtoupper($clean, 'UTF-8')
            : strtoupper($clean);
    }
}

if (!function_exists('normalize_upper_nullable')) {
    function normalize_upper_nullable($value): ?string
    {
        if ($value === null) {
            return null;
        }

        return normalize_upper($value);
    }
}

if (!function_exists('normalize_email')) {
    function normalize_email($value): string
    {
        if ($value === null) {
            return '';
        }

        $clean = normalize_whitespace($value);
        if ($clean === '') {
            return '';
        }

        return function_exists('mb_strtolower')
            ? mb_strtolower($clean, 'UTF-8')
            : strtolower($clean);
    }
}

if (!function_exists('normalize_note')) {
    function normalize_note($value): string
    {
        if ($value === null) {
            return '';
        }

        return trim((string)$value);
    }
}

if (!function_exists('normalize_upper_array')) {
    function normalize_upper_array($values): array
    {
        if (!is_array($values)) {
            $values = $values !== null ? [$values] : [];
        }

        return array_map('normalize_upper', $values);
    }
}

if (!function_exists('mdash_sanitize_csv_cell')) {
    /**
     * Neutralize spreadsheet formula injection (=, +, -, @, tab, CR) on CSV export cells.
     */
    function mdash_sanitize_csv_cell($value): string
    {
        if ($value === null) {
            return '';
        }
        $str = (string)$value;
        $trimmed = ltrim($str, "\0\x0B");
        if ($trimmed !== '' && preg_match('/^[=+\-@\t\r]/', $trimmed)) {
            return "'" . $str;
        }
        return $str;
    }
}

if (!function_exists('mdash_sanitize_csv_row')) {
    /**
     * Sanitize every cell in an exported CSV row against formula injection.
     */
    function mdash_sanitize_csv_row(array $row): array
    {
        return array_map('mdash_sanitize_csv_cell', $row);
    }
}
