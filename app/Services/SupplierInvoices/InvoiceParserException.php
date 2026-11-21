<?php

namespace App\Services\SupplierInvoices;

use RuntimeException;

/**
 * Reading a supplier invoice failed. $reason is a short code kept as the invoice's parse_error (never a secret, never a
 * request or response body); $retryable = the job tries again later (network, rate limit, overload, 5xx).
 */
class InvoiceParserException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $retryable = false, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }

    public static function retryable(string $reason, string $message = ''): self
    {
        return new self($reason, true, $message);
    }

    public static function permanent(string $reason, string $message = ''): self
    {
        return new self($reason, false, $message);
    }
}
