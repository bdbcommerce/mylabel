<?php

namespace App\Services\Documents;

use App\Models\Setting;

/**
 * The sales contract number format (Settings → Contracts, user 2026-10-21): text with tokens. {n} = the contract's
 * number, {nnnn} = the number padded to 4 digits, {yyyy} = the year, {yy} = the two-digit year. Besides tokens
 * only letters, digits, space and - / . _ № are allowed, 32 characters at most, with exactly one number token.
 * Numbers restart at 1 every year, so a format without a year token only warns. The issued number is stored as
 * text with the contract, so changing the format never changes issued contracts.
 */
class ContractNumberFormat
{
    public const SETTING_KEY = 'contracts.number_format';

    public const DEFAULT = '{n}/{yyyy}';

    public const MAX_LENGTH = 32;

    /**
     * @var list<string>
     */
    public const TOKENS = ['{n}', '{nnnn}', '{yyyy}', '{yy}'];

    public static function current(): string
    {
        $format = Setting::lookup(self::SETTING_KEY);

        return is_string($format) && self::errors($format) === [] ? $format : self::DEFAULT;
    }

    /**
     * The number as issued, e.g. format('{n}/{yyyy}', 42, 2026) = "42/2026", format('SH-{yyyy}-{nnnn}', 7, 2026) = "SH-2026-0007".
     */
    public static function format(string $format, int $number, int $year): string
    {
        return strtr($format, [
            '{nnnn}' => str_pad((string) $number, 4, '0', STR_PAD_LEFT),
            '{n}' => (string) $number,
            '{yyyy}' => (string) $year,
            '{yy}' => substr((string) $year, -2),
        ]);
    }

    /**
     * What blocks saving this format (translated messages), in field order; empty = valid.
     *
     * @return list<string>
     */
    public static function errors(string $format): array
    {
        $errors = [];
        $numberTokens = substr_count($format, '{n}') + substr_count($format, '{nnnn}');

        if (trim($format) === '' || $numberTokens === 0) {
            $errors[] = __('orders.settings.format_errors.no_number');
        } elseif ($numberTokens > 1) {
            $errors[] = __('orders.settings.format_errors.two_numbers');
        }

        $rest = str_replace(self::TOKENS, '', $format);

        if (preg_match('/^[\p{L}\p{N} \-\/._№]*$/u', $rest) !== 1) {
            $errors[] = __('orders.settings.format_errors.bad_character');
        }

        if (mb_strlen($format) > self::MAX_LENGTH) {
            $errors[] = __('orders.settings.format_errors.too_long', ['max' => self::MAX_LENGTH]);
        }

        return $errors;
    }

    /**
     * Allowed but worth a warning: no year token (15 of 2026 and 15 of 2027 would look the same).
     */
    public static function warning(string $format): ?string
    {
        return str_contains($format, '{yyyy}') || str_contains($format, '{yy}') ? null : __('orders.settings.format_warning_no_year');
    }
}
