<?php

namespace App\Services\OneC;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A failed 1C call or run, with a message fit for the sync page and the HTTP status when there was one.
 */
class OneCException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $detail = $response->json('message') ?? $response->json('error') ?? Str::limit(trim(strip_tags($response->body())), 300);

        return new self(__('crm.sync.errors.http', [
            'status' => $response->status(),
            'message' => is_string($detail) && $detail !== '' ? $detail : '—',
        ]), $response->status());
    }
}
