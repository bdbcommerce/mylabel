<?php

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Builder;

/**
 * Picker searches (clients, products on the offer editor; user, 2026-10-20): they start after 3 characters and
 * return at most 20 rows. Uzbek Latin oʻ/gʻ are typed with several apostrophe characters (ʻ ' ‘ ’ `), so a term
 * that contains one also matches the other spellings; ё and е are the same letter (like()).
 */
class SearchTerm
{
    public const MIN_LENGTH = 3;

    public const LIMIT = 20;

    private const APOSTROPHES = ['ʻ', "'", '‘', '’', '`', 'ʼ'];

    public static function clean(?string $term): string
    {
        return trim((string) $term);
    }

    public static function isLongEnough(?string $term): bool
    {
        return mb_strlen(self::clean($term)) >= self::MIN_LENGTH;
    }

    /**
     * A text reduced for matching in PHP (lists too small for SQL, e.g. category names): lower case, ё as е, every
     * apostrophe character as "'" and runs of spaces as one. fold($haystack) contains fold($term) ⇔ the same match
     * rules as like() + variants().
     */
    public static function fold(string $text): string
    {
        $text = str_replace(['ё', 'Ё'], ['е', 'Е'], trim($text));
        $text = str_replace(self::APOSTROPHES, "'", $text);

        return (string) preg_replace('/\s+/u', ' ', mb_strtolower($text));
    }

    /**
     * A PCRE pattern (flags iu) that finds the term in a text with the same rules as fold(): any apostrophe
     * character, ё = е, any run of spaces, any case. Used to mark the matched part of a result (top-bar search).
     */
    public static function pattern(string $term): string
    {
        $apostrophes = '['.preg_quote(implode('', self::APOSTROPHES), '/').']';
        $pattern = '';

        foreach (mb_str_split(self::clean($term)) as $char) {
            $pattern .= match (true) {
                in_array($char, self::APOSTROPHES, true) => $apostrophes,
                in_array($char, ['е', 'ё', 'Е', 'Ё'], true) => '[еёЕЁ]',
                preg_match('/\s/u', $char) === 1 => '\s+',
                default => preg_quote($char, '/'),
            };
        }

        return '/'.preg_replace('/(\\\\s\+)+/', '\\s+', $pattern).'/iu';
    }

    /**
     * The term plus its spellings with each other apostrophe character.
     *
     * @return list<string>
     */
    public static function variants(string $term): array
    {
        $term = self::clean($term);
        $pattern = '/['.preg_quote(implode('', self::APOSTROPHES), '/').']/u';

        $spellings = preg_match($pattern, $term) === 1
            ? array_map(fn (string $apostrophe): string => (string) preg_replace($pattern, $apostrophe, $term), self::APOSTROPHES)
            : [$term];

        // SQLite's LIKE ignores case for ASCII only: also try lower case, a capital first letter (Cyrillic names) and
        // all capitals (Cyrillic 1C / contract numbers such as "ЗК-000379").
        $variants = [];

        foreach ($spellings as $spelling) {
            $lower = mb_strtolower($spelling);
            array_push($variants, $spelling, $lower, mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1), mb_strtoupper($spelling));
        }

        return array_values(array_unique($variants));
    }

    /**
     * "column LIKE %term%" (OR-ed when $or) with ё treated as е on both sides (QA 2026-10-20). % and _ in the term
     * match themselves (escaped with "!", which needs no extra quoting on SQLite or MySQL).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function like(Builder $query, string $column, string $term, bool $or = false): void
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn($column));
        $normalized = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], str_replace(['ё', 'Ё'], ['е', 'Е'], $term));

        $query->{$or ? 'orWhereRaw' : 'whereRaw'}("replace(replace({$wrapped}, 'ё', 'е'), 'Ё', 'Е') like ? escape '!'", ["%{$normalized}%"]);
    }

    /**
     * Apply $search (one spelling) for every spelling of the term, OR-ed together.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(Builder<TModel>, string): mixed  $search
     */
    public static function apply(Builder $query, string $term, callable $search): void
    {
        $query->where(function (Builder $query) use ($term, $search): void {
            foreach (self::variants($term) as $variant) {
                $query->orWhere(fn (Builder $query) => $search($query, $variant));
            }
        });
    }
}
