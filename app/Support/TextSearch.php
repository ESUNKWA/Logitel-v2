<?php

namespace App\Support;

/**
 * Words of a free-text search (client requests 2026-11-28: « À encaisser », the services' sales and
 * venue bookings): every word must be found in one of the line's texts. Lower-cased, LIKE
 * wildcards dropped (their escaping differs between PostgreSQL and SQLite), at most 6 words.
 */
final class TextSearch
{
    /** @return list<array{like: string, digits: string}> one LIKE pattern (and the word's digits, for phones) per word */
    public static function words(string $text): array
    {
        $words = array_slice(array_values(array_filter(preg_split('/\s+/u', mb_strtolower(str_replace(['%', '_'], ' ', trim($text)))) ?: [])), 0, 6);

        return array_map(fn (string $word) => ['like' => '%'.$word.'%', 'digits' => preg_replace('/\D/', '', $word) ?? ''], $words);
    }

    /** SQL of a phone column without spaces, dots or dashes (« 07 48 22 » matches « 074822 »). */
    public static function phoneColumn(string $column): string
    {
        return "replace(replace(replace({$column}, ' ', ''), '.', ''), '-', '')";
    }
}
