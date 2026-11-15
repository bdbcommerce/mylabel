<?php

namespace App\Services\Settings;

use App\Models\Setting;
use App\Models\User;

/**
 * Our one legal entity (Settings → Company details), stored as the `company` setting. Shown on every offer
 * document and customer link, sent ones included: always the current values (user, 2026-10-18).
 */
class CompanyDetails
{
    public const SETTING_KEY = 'company';

    /**
     * Field => max length. Digits-only fields are normalised on save.
     */
    public const FIELDS = [
        'legal_name' => 255,
        'address' => 500,
        'tax_id' => 9,
        'vat_code' => 20,
        'bank_name' => 255,
        'bank_account' => 20,
        'bank_mfo' => 5,
        'oked' => 10,
        'phone' => 20,
        'email' => 255,
        'website' => 255,
        'director_name' => 255,
        'logo_path' => 255,
    ];

    /**
     * @param  array<string, ?string>  $values
     */
    public function __construct(public array $values = []) {}

    public static function current(): self
    {
        $stored = Setting::lookup(self::SETTING_KEY, []);

        return new self(is_array($stored) ? $stored : []);
    }

    /**
     * @param  array<string, ?string>  $values
     */
    public static function save(array $values, ?User $by = null): self
    {
        $clean = collect(self::FIELDS)
            ->mapWithKeys(fn (int $max, string $field): array => [$field => filled($values[$field] ?? null) ? trim((string) $values[$field]) : null])
            ->all();

        Setting::updateOrCreate(['key' => self::SETTING_KEY], ['value' => $clean, 'updated_by' => $by?->id]);

        return new self($clean);
    }

    public function get(string $field): ?string
    {
        $value = $this->values[$field] ?? null;

        return filled($value) ? (string) $value : null;
    }

    public function phoneDigits(): ?string
    {
        $phone = $this->get('phone');

        return $phone === null ? null : User::normalizePhone($phone);
    }

    /**
     * A short display name: the legal name without the quotes and legal form ("MYLABEL TRADE").
     */
    public function brandName(): string
    {
        $name = (string) $this->get('legal_name');
        $stripped = trim(preg_replace('/\b(MChJ|AJ|XK|OOO|ООО|LLC|QK)\b/u', '', str_replace(['"', '«', '»', '“', '”'], '', $name)));

        return $stripped !== '' ? $stripped : config('app.name');
    }

    /**
     * "+998 71 200 45 45" from stored digits; anything else is returned as typed.
     */
    public static function formatPhone(?string $digits): ?string
    {
        if ($digits === null || $digits === '') {
            return null;
        }

        $digits = User::normalizePhone($digits);

        if (strlen($digits) === 12 && str_starts_with($digits, '998')) {
            return sprintf('+998 %s %s %s %s', substr($digits, 3, 2), substr($digits, 5, 3), substr($digits, 8, 2), substr($digits, 10, 2));
        }

        return '+'.$digits;
    }
}
