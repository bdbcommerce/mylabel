<?php

namespace App\Services\EDocuments;

/**
 * The form a document number is compared in (review §2): trimmed, lower-case, inner spaces removed; an all-digit
 * number without its leading zeros ("00000123" = "123").
 */
final class NumberKey
{
    public static function from(?string $number): string
    {
        $key = mb_strtolower(preg_replace('/\s+/u', '', trim((string) $number)) ?? '');

        if ($key !== '' && ctype_digit($key)) {
            $key = ltrim($key, '0');

            return $key === '' ? '0' : $key;
        }

        return mb_substr($key, 0, 64);
    }
}
