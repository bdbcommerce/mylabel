<?php

namespace App\Services\Telegram;

/**
 * Validates Telegram Mini App initData (https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app):
 * the data-check-string (every field but "hash", sorted by key, "key=value" joined by "\n") signed with
 * HMAC-SHA256 under the key HMAC-SHA256("WebAppData", bot token) must equal "hash", and auth_date must be recent.
 */
class InitData
{
    /**
     * @return array{user: array<string, mixed>, auth_date: int, fields: array<string, string>}
     *
     * @throws InvalidInitData
     */
    public static function validate(string $raw, ?string $botToken, int $maxAgeSeconds): array
    {
        if (blank($botToken)) {
            throw new InvalidInitData('No bot token is configured.');
        }

        $fields = self::parse($raw);
        $hash = $fields['hash'] ?? null;

        if (! is_string($hash) || $hash === '') {
            throw new InvalidInitData('initData has no hash.');
        }

        unset($fields['hash']);
        ksort($fields, SORT_STRING);

        $dataCheckString = collect($fields)->map(fn (string $value, string $key): string => "{$key}={$value}")->implode("\n");
        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);

        if (! hash_equals(hash_hmac('sha256', $dataCheckString, $secretKey), strtolower($hash))) {
            throw new InvalidInitData('initData signature does not match.');
        }

        $authDate = (int) ($fields['auth_date'] ?? 0);

        if ($authDate <= 0 || now()->getTimestamp() - $authDate > $maxAgeSeconds || $authDate > now()->getTimestamp() + 60) {
            throw new InvalidInitData('initData is expired.');
        }

        $user = json_decode($fields['user'] ?? '', true);

        if (! is_array($user) || ! isset($user['id']) || ! is_int($user['id'])) {
            throw new InvalidInitData('initData has no user.');
        }

        return ['user' => $user, 'auth_date' => $authDate, 'fields' => $fields];
    }

    /**
     * Sign fields the way Telegram does (tests and local Mini App development).
     *
     * @param  array<string, string>  $fields
     */
    public static function sign(array $fields, string $botToken): string
    {
        ksort($fields, SORT_STRING);
        $dataCheckString = collect($fields)->map(fn (string $value, string $key): string => "{$key}={$value}")->implode("\n");
        $fields['hash'] = hash_hmac('sha256', $dataCheckString, hash_hmac('sha256', $botToken, 'WebAppData', true));

        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * A plain query-string split (parse_str would rewrite keys containing dots or brackets).
     *
     * @return array<string, string>
     */
    private static function parse(string $raw): array
    {
        $fields = [];

        foreach (explode('&', $raw) as $pair) {
            if ($pair === '' || ! str_contains($pair, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $pair, 2);
            $fields[rawurldecode($key)] = rawurldecode(str_replace('+', '%20', $value));
        }

        return $fields;
    }
}
