<?php

namespace App\Services\System;

/**
 * The one scrubber for credentials in stored or shown integration texts (S16 QA fix 1). Masks with "***":
 * the configured 1C token and its base64 form, the password half of a login:password token (and base64; the login
 * only in credential contexts), any
 * "Authorization: …" header value, Basic / Bearer / Token credentials, and user[:password]@ in any scheme://… URL.
 * Used before anything goes into integration_logs (IntegrationLog saving hook, OneCException) and again when the sync
 * page shows an error, for rows stored before.
 */
class SecretScrubber
{
    public const MASK = '***';

    public static function text(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $text = (string) preg_replace('/(Authorization\s*[:=]\s*)("?)[^"\r\n,;}]+/i', '$1$2'.self::MASK, $text);
        $text = (string) preg_replace('/\b(Basic|Bearer|Token|Digest)\s+[A-Za-z0-9+\/=._~\-]{6,}/i', '$1 '.self::MASK, $text);
        $text = (string) preg_replace('#\b([a-z][a-z0-9+.\-]*://)[^\s/@"\'<>]+@#i', '$1'.self::MASK.'@', $text);

        foreach (self::secrets() as $secret) {
            $text = str_replace($secret, self::MASK, $text);
        }

        return $text;
    }

    /**
     * Every string inside an array (request / response bodies), keys kept.
     */
    public static function value(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => self::text($value),
            is_array($value) => array_map(fn (mixed $item): mixed => self::value($item), $value),
            default => $value,
        };
    }

    /**
     * The configured secrets in every form they can appear in, longest first (so a whole token is masked before its
     * halves): the whole token and its base64 everywhere; for login:password the password (from 4 characters) and its
     * base64 everywhere, but the login only inside credential contexts (handled by the patterns above and the whole
     * "login:password" string), so a short login such as "crm" never masks ordinary paths like /hs/crm/item.
     *
     * @return list<string>
     */
    private static function secrets(): array
    {
        $token = (string) config('one_c.token');

        if ($token === '') {
            return [];
        }

        $secrets = [$token, base64_encode($token)];
        $parts = explode(':', $token, 2);

        if (count($parts) === 2) {
            [$login, $password] = $parts;

            if (mb_strlen($password) >= 4) {
                $secrets[] = $password;
                $secrets[] = base64_encode($password);
            }

            if (mb_strlen($login) >= 3) {
                $secrets[] = base64_encode($login);
            }
        }

        $secrets = array_values(array_unique(array_filter($secrets, fn (string $secret): bool => mb_strlen($secret) >= 4)));
        usort($secrets, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $secrets;
    }
}
