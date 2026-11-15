<?php

namespace App\Services\Shop;

use Illuminate\Support\Str;

/**
 * URL slugs for products, categories and brands: lower-case ASCII words joined by "-". Uzbek oʻ/gʻ lose the
 * apostrophe, and a size sign "×" becomes "x": between numbers it joins them ("58×40" and "100 × 150" give "58x40"
 * and "100x150" instead of "5840" / "100-150"), elsewhere it is a word of its own ("110 mm × 300 m" gives
 * "110-mm-x-300-m").
 */
class Slug
{
    public static function from(string $text): string
    {
        $text = preg_replace('/(\d)\s*×\s*(?=\d)/u', '$1x', $text) ?? $text;
        $text = str_replace('×', ' x ', $text);

        return Str::slug(str_replace(['ʻ', '‘', '’', '`', 'ʼ', "'"], '', $text));
    }
}
