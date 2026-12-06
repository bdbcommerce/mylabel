<?php

namespace App\Services\OneC;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The one HTTP client of the 1C HTTP-service: base URL, token and auth style, timeout and retries all come from
 * config/one_c.php (.env). Connection errors and 5xx replies are retried; any other non-2xx throws.
 */
class OneCClient
{
    /**
     * Base URL and token are both set (.env ONE_C_BASE_URL, ONE_C_TOKEN).
     */
    public static function isConfigured(): bool
    {
        return filled(config('one_c.base_url')) && filled(config('one_c.token'));
    }

    /**
     * Send one request and return the decoded JSON body.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $headers
     * @return array<mixed>
     *
     * @throws OneCException
     */
    public function send(string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
    {
        if (! self::isConfigured()) {
            throw new OneCException(__('crm.sync.errors.not_configured'));
        }

        $method = strtoupper($method);

        try {
            $response = $this->request()->withHeaders($headers)->send($method, ltrim($path, '/'), array_filter([
                'query' => array_merge($query, $this->authQuery()) ?: null,
                'json' => $method === 'GET' ? null : ($body ?? []),
            ], fn (mixed $value): bool => $value !== null))->throw();
        } catch (RequestException $exception) {
            throw OneCException::fromResponse($exception->response);
        } catch (ConnectionException $exception) {
            throw new OneCException(__('crm.sync.errors.connection', ['message' => $exception->getMessage()]));
        }

        return $this->decode($response);
    }

    private function request(): PendingRequest
    {
        $request = Http::baseUrl(rtrim((string) config('one_c.base_url'), '/').'/')
            ->acceptJson()
            ->timeout(max(1, (int) config('one_c.timeout', 30)))
            ->retry(
                max(1, (int) config('one_c.retries', 2) + 1),
                max(0, (int) config('one_c.retry_sleep_ms', 1000)),
                fn (Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()),
            );

        $token = (string) config('one_c.token');

        return match (config('one_c.auth_style', 'bearer')) {
            'basic' => $request->withBasicAuth(...array_pad(explode(':', $token, 2), 2, '')),
            'header' => $request->withHeaders([(string) (config('one_c.auth_header') ?: 'X-Token') => $token]),
            'query' => $request,
            default => $request->withToken($token),
        };
    }

    /**
     * @return array<string, string>
     */
    private function authQuery(): array
    {
        return config('one_c.auth_style') === 'query'
            ? [(string) (config('one_c.auth_query_param') ?: 'token') => (string) config('one_c.token')]
            : [];
    }

    /**
     * @return array<mixed>
     *
     * @throws OneCException
     */
    private function decode(Response $response): array
    {
        // S16: the 1C HTTP-service may start its JSON with a UTF-8 byte-order mark, which json_decode refuses.
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $response->body()) ?? '';

        if (trim($body) === '') {
            return [];
        }

        $data = json_decode($body, true);

        if (! is_array($data)) {
            throw new OneCException(__('crm.sync.errors.not_json'), $response->status());
        }

        return $data;
    }
}
