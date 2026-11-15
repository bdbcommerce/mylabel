<?php

namespace App\Services\Documents;

/**
 * Who accepted an offer through its customer link (no login): the typed name and phone are evidence, not
 * authentication. The IP and browser are kept with them on the offer's history row (user, 2026-10-18).
 */
final readonly class CustomerAcceptance
{
    public function __construct(
        public string $name,
        public string $phone,
        public ?string $ip = null,
        public ?string $userAgent = null,
    ) {}

    /**
     * Meta for the offer's history row.
     *
     * @return array{customer_name: string, customer_phone: string, ip: ?string, user_agent: ?string}
     */
    public function offerMeta(): array
    {
        return [
            'customer_name' => $this->name,
            'customer_phone' => $this->phone,
            'ip' => $this->ip,
            'user_agent' => $this->userAgent === null ? null : mb_substr($this->userAgent, 0, 255),
        ];
    }

    /**
     * Meta for the created order's history row: who accepted, no IP or browser.
     *
     * @return array{customer_name: string, customer_phone: string}
     */
    public function orderMeta(): array
    {
        return ['customer_name' => $this->name, 'customer_phone' => $this->phone];
    }

    /**
     * Trim, drop control characters and collapse inner whitespace.
     */
    public static function cleanName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[\p{Cc}\p{Cf}]/u', '', $name) ?? '') ?? '');
    }

    /**
     * Digits only: "+998 90 123-45-67" → 998901234567; nine digits get 998 in front. A foreign number of
     * 10–15 digits is accepted only when typed with a leading +. Null = not a valid number.
     */
    public static function normalizePhone(string $phone): ?string
    {
        $typed = trim($phone);
        $digits = preg_replace('/\D+/', '', $typed);

        if (strlen($digits) === 9) {
            $digits = '998'.$digits;
        }

        if (preg_match('/^998\d{9}$/', $digits)) {
            return $digits;
        }

        if (str_starts_with($typed, '+') && ! str_starts_with($digits, '998') && preg_match('/^\d{10,15}$/', $digits)) {
            return $digits;
        }

        return null;
    }
}
